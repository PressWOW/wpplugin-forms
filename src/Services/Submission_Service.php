<?php
/**
 * Submission service.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Admin\Settings_Page;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Options\Settings_Repository;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Plan;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Results;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Actions\Transient_Field_Bag;
use PressWOW\Forms\Services\Formulas\Field_Default_Resolver;
use PressWOW\Forms\Services\Validation\Field_Validation;
use PressWOW\Forms\Services\Validation\Validation_Value;
use PressWOW\Forms\Services\Visibility\Visibility_Evaluator;
use PressWOW\Forms\Services\Visibility\Visibility_Result;

/**
 * Stores submissions.
 */
final class Submission_Service {

	/**
	 * Constructor.
	 *
	 * The three spam dependencies are nullable and lazily built when omitted so
	 * the service stays trivially constructable in isolation (e.g. unit tests).
	 * Production wiring in Plugin.php always injects them. With Akismet absent or
	 * disabled and no rate limit hit, behaviour is identical to pre-W4.
	 *
	 * @param Form_Schema_Parser                   $schema_parser            Form schema parser.
	 * @param Email_Service                        $email_service            Email service.
	 * @param Client_IP|null                       $client_ip                Client IP resolver.
	 * @param Akismet_Service|null                 $akismet                  Akismet spam-checking service.
	 * @param Settings_Repository|Settings_Page|null $settings               Plugin settings (Akismet toggle).
	 * @param Action_Runner|null                   $action_runner            Action execution layer.
	 * @param Action_Resolver|null                 $action_resolver          Effective-actions resolver.
	 * @param Embed_Settings_Resolver|null         $embed_resolver           Tamper-safe per-embed override resolver (WX-3).
	 * @param Field_Default_Resolver|null          $default_resolver         Calculated-default resolver.
	 * @param Visibility_Evaluator|null            $visibility_evaluator     Server-authoritative visibility evaluator.
	 * @param Field_Validation|null                $field_validation         Shared ordered-rule evaluator.
	 * @param \Closure|null                        $validation_clock_factory Testable request-clock factory.
	 * @param Submission_Rate_Limiter|null         $rate_limiter             Anonymous completed-submission limiter.
	 * @param Submission_Attempt_Meta|null         $attempt_meta             WordPress-native attempt replay helper.
	 */
	public function __construct(
		private Form_Schema_Parser $schema_parser,
		private Email_Service $email_service,
		private ?Client_IP $client_ip = null,
		private ?Akismet_Service $akismet = null,
		private Settings_Repository|Settings_Page|null $settings = null,
		private ?Action_Runner $action_runner = null,
		private ?Action_Resolver $action_resolver = null,
		private ?Embed_Settings_Resolver $embed_resolver = null,
		private ?Field_Default_Resolver $default_resolver = null,
		private ?Visibility_Evaluator $visibility_evaluator = null,
		private ?Field_Validation $field_validation = null,
		private ?\Closure $validation_clock_factory = null,
		private ?Submission_Rate_Limiter $rate_limiter = null,
		private ?Submission_Attempt_Meta $attempt_meta = null
	) {
		$this->client_ip = $this->client_ip ?? new Client_IP();
		$this->akismet   = $this->akismet ?? new Akismet_Service( $this->client_ip );
		$this->settings  = $this->settings ?? new Settings_Repository();

		// Lazily build the action layer so the service stays trivially
		// constructable in isolation (mirrors the spam-dependency pattern).
		if ( null === $this->action_runner || null === $this->action_resolver ) {
			$default_registry      = Action_Type_Registry::default_frozen( $this->email_service );
			$this->action_runner   = $this->action_runner ?? new Action_Runner( $default_registry );
			$this->action_resolver = $this->action_resolver ?? new Action_Resolver( $default_registry );
		}

		// The embed resolver shares the SAME Action_Resolver so the action sanitize
		// gate is identical at form-default resolution and override resolution.
		$this->embed_resolver       = $this->embed_resolver ?? new Embed_Settings_Resolver( $this->action_resolver );
		$this->default_resolver     = $this->default_resolver ?? new Field_Default_Resolver();
		$this->visibility_evaluator = $this->visibility_evaluator ?? new Visibility_Evaluator( $this->schema_parser );
		$this->field_validation     = $this->field_validation ?? new Field_Validation();
		$this->rate_limiter         = $this->rate_limiter ?? new Submission_Rate_Limiter( $this->client_ip );
		$this->attempt_meta         = $this->attempt_meta ?? new Submission_Attempt_Meta();
	}

	/**
	 * Return a completed direct result before consulting mutable form state.
	 *
	 * Incomplete posts continue through submit(), which normalizes against the
	 * current verified generation before attempting bounded reconciliation.
	 *
	 * @param array<string, mixed> $values Raw ordinary request values.
	 * @param array<string, mixed> $sensitive Raw sensitive request values.
	 * @param array<int, string>   $touched_fields Calculated fields explicitly changed by the visitor.
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function replay_direct_request( string $attempt_id, int $form_id, int $source_id, string $embed_id, array $values, array $sensitive, array $touched_fields = array() ): array|\WP_Error|null {
		if ( '' === trim( $attempt_id ) ) {
			return null;
		}
		$validated = $this->attempt_meta->validate( $attempt_id );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}
		$post = $this->attempt_meta->find( $validated );
		if ( is_wp_error( $post ) || null === $post ) {
			return $post;
		}
		$snapshot = ( new Response_Schema_Snapshot( $this->schema_parser ) )->verify( get_post_meta( $post->ID, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, true ) );
		if ( is_wp_error( $snapshot ) ) {
			return $this->attempt_meta->inconsistent_error();
		}
		$values     = Sensitive_Values::safe_values( $values, $snapshot['schema'] );
		$visibility = $this->visibility_evaluator->evaluate_blocks( $snapshot['blocks'], $snapshot['schema'], $values, $touched_fields, array( $this, 'normalize_field_value' ), false );
		$secrets    = Sensitive_Values::from_request( $sensitive, $snapshot['schema'], $visibility->visible_field_keys() );
		if ( is_wp_error( $secrets ) ) {
			return $secrets;
		}
		try {
			$normalized = $this->normalize_values( $values, $snapshot['schema'], $touched_fields, $visibility, null, null, $secrets->values() );
			if ( is_wp_error( $normalized ) ) {
				return $normalized;
			}
			$payload_hash = $this->attempt_meta->payload_hash( $normalized['payload'], $secrets->values() );
		} finally {
			$secrets->close();
		}
		if ( ! $this->attempt_meta->matches( $post->ID, $payload_hash, $form_id, $source_id, $embed_id ) ) {
			return $this->attempt_meta->conflict_error();
		}
		$result = $this->attempt_meta->public_result( $post->ID );
		if ( null !== $result ) {
			$this->attempt_meta->scrub_terminal_settings( $post->ID );
			return $result;
		}
		return 'completed' === (string) get_post_meta( $post->ID, Meta_Keys::SUBMISSION_LIFECYCLE_STATE, true )
			? $this->attempt_meta->inconsistent_error()
			: null;
	}

	/**
	 * Store and email a form submission.
	 *
	 * Order of checks (W4 spam protection, questionnaire parity):
	 *   1. Resolve form (404 on invalid/unpublished).
	 *   2. Normalize + validate (W3), then preflight critical actions.
	 *   3. Akismet gate before persistence.
	 *   4. Check recent completed submissions, then store submission post + meta.
	 *   5. Fire pwforms_submission_stored for the accepted submission.
	 *   6. Run actions and return the success/confirmation response.
	 *
	 * @param int                  $form_id    Form ID.
	 * @param array<string, mixed> $values     Submitted values.
	 * @param string               $source_url Source URL.
	 * @param int                  $source_id  Host post ID the embed lives on (WX-3, non-secret). 0 = none.
	 * @param string               $embed_id   Persisted embed UUID on the host (WX-3). '' = none.
	 * @param array<int, string>   $touched_fields Calculated fields explicitly changed by the visitor.
	 * @param Sensitive_Values|null $sensitive_values Request-scoped sensitive values.
	 * @param Source_Provenance|null $provenance Controller-resolved source provenance.
	 * @param Verified_Render_Generation|null $render_generation Signed public-render authority.
	 * @return array<string, mixed>|Silent_Submission_Result|\WP_Error
	 */
	public function submit( int $form_id, array $values, string $source_url, int $source_id = 0, string $embed_id = '', array $touched_fields = array(), ?Sensitive_Values $sensitive_values = null, ?Source_Provenance $provenance = null, ?Verified_Render_Generation $render_generation = null, string $attempt_id = '' ): array|Silent_Submission_Result|\WP_Error {
		$form = get_post( $form_id );
		if ( ! $form instanceof \WP_Post || Form_Post_Type::POST_TYPE !== $form->post_type || 'publish' !== $form->post_status ) {
			return new \WP_Error(
				'pwforms_invalid_form',
				__( 'The requested form is not available.', 'presswow-forms' ),
				array( 'status' => 404 )
			);
		}
		$render_snapshot = $render_generation?->snapshot;
		$pages           = is_array( $render_snapshot ) ? $render_snapshot['pages'] : $this->schema_parser->parse_pages( $form_id );
		if ( count( $pages ) > 1 ) {
			return $this->direct_submission_route_error();
		}

		$schema  = is_array( $render_snapshot ) ? $render_snapshot['schema'] : $this->schema_parser->parse_form( $form_id );
		$values  = Sensitive_Values::safe_values( $values, $schema );
		$unknown = array_diff( array_keys( $values ), array_keys( $schema ) );
		if ( ! empty( $unknown ) ) {
			return new \WP_Error(
				'pwforms_unknown_fields',
				__( 'The submission contains unknown fields.', 'presswow-forms' ),
				array( 'status' => 400 )
			);
		}
		$visibility              = is_array( $render_snapshot )
			? $this->visibility_evaluator->evaluate_blocks( $render_snapshot['blocks'], $schema, $values, $touched_fields, array( $this, 'normalize_field_value' ), false )
			: $this->visibility_evaluator->evaluate_form(
				form_id: $form_id,
				values: $values,
				touched_fields: $touched_fields,
				normalizer: array( $this, 'normalize_field_value' ),
				use_authored_defaults: false
			);
		$authoritative_sensitive = $sensitive_values?->rescope( $schema, $visibility->visible_field_keys() );
		$result                  = $this->normalize_values( $values, $schema, $touched_fields, $visibility, null, null, $authoritative_sensitive?->values() ?? array() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$payload = $result['payload'];
		$labels  = $result['labels'];
		// The controller object is a typed transport seam, not authority. Re-resolve
		// here so direct service callers and forged DTOs cannot supply trusted fields.
		unset( $provenance );
		$placement  = null !== $render_generation ? $render_generation->placement : $this->embed_resolver->resolve_placement( $form_id, $source_id, $embed_id, $source_url );
		$provenance = $placement->provenance;
		$details    = $provenance->details( current_time( 'mysql' ), null !== $render_generation ? $render_generation->locale : '' );
		$effective  = $placement->effective_settings;
		$plan       = $this->action_runner->preflight(
			$effective['actions'],
			new Action_Context( $form_id, 0, $payload, $labels, $details->source_url, $details ),
			array_values( $schema ),
			$authoritative_sensitive?->preflight_labels() ?? array()
		);
		if ( $plan->blocking_error instanceof \WP_Error ) {
			return $plan->blocking_error;
		}
		$attempt_id   = trim( $attempt_id );
		$payload_hash = '';
		if ( '' !== $attempt_id ) {
			$validated_attempt = $this->attempt_meta->validate( $attempt_id );
			if ( is_wp_error( $validated_attempt ) ) {
				return $validated_attempt;
			}
			$attempt_id   = $validated_attempt;
			$payload_hash = $this->attempt_meta->payload_hash( $payload, $authoritative_sensitive?->values() ?? array() );
			$existing     = $this->attempt_meta->find( $attempt_id );
			if ( is_wp_error( $existing ) ) {
				return $existing;
			}
			if ( $existing instanceof \WP_Post ) {
				if ( ! $this->attempt_meta->matches( $existing->ID, $payload_hash, $form_id, $provenance->source_id, $provenance->embed_id ) ) {
					return $this->attempt_meta->conflict_error();
				}
				return $this->resume_direct_submission( $existing->ID, $attempt_id, $plan, $payload, $labels, $details, $effective, $authoritative_sensitive );
			}
		}
		$spam_values = $visibility->filter_visible_values( $values );
		if ( $this->is_payload_spam( $payload, $labels ) ) {
			$this->fire_spam_detected( $form_id, $spam_values );
			return $this->silent_result( (string) $effective['redirect_url'], $attempt_id );
		}

		$client_id = $this->rate_limiter->current_client_id();
		if ( null !== $client_id && $this->rate_limiter->is_limited( $client_id ) ) {
			return $this->silent_result( (string) $effective['redirect_url'], $attempt_id );
		}

		$title = sprintf(
				/* translators: 1: Form title, 2: Date/time. */
			__( 'Submission: %1$s - %2$s', 'presswow-forms' ),
			get_the_title( $form ),
			$details->submitted_at
		);
		$submission_id = wp_insert_post(
			array(
				'post_type'    => Submission_Post_Type::POST_TYPE,
				'post_status'  => 'draft',
				'post_title'   => wp_slash( $title ),
				// Human-readable mirror of the submitted fields so the admin shows the
				// RESULTS, not just the title. Source of truth stays the payload/labels
				// meta below; this is an escaped, admin-only "Label: value" summary.
				'post_content' => wp_slash( Submission_Summary::build( $payload, $labels, $details, array() ) ),
			),
			true
		);

		if ( is_wp_error( $submission_id ) ) {
			return $submission_id;
		}
		if ( '' !== $attempt_id ) {
			if ( ! $this->attempt_meta->attach( (int) $submission_id, $attempt_id, $payload_hash, 'draft' ) ) {
				$this->discard_failed_submission( (int) $submission_id );
				return $this->persistence_error();
			}
			$winner = $this->attempt_meta->find( $attempt_id );
			if ( is_wp_error( $winner ) || ! $winner instanceof \WP_Post || $winner->ID !== (int) $submission_id ) {
				$this->discard_failed_submission( (int) $submission_id );
				return is_wp_error( $winner ) ? $winner : $this->attempt_meta->inconsistent_error();
			}
		}

		try {
			if ( null !== $client_id && ! $this->rate_limiter->store_client_id( (int) $submission_id, $client_id ) ) {
				throw new \RuntimeException( esc_html__( 'The submission could not be saved.', 'presswow-forms' ) );
			}
			update_post_meta( $submission_id, Meta_Keys::SUBMISSION_FORM_ID, $form_id );
			update_post_meta( $submission_id, Meta_Keys::SUBMISSION_SOURCE_ID, $provenance->source_id );
			update_post_meta( $submission_id, Meta_Keys::SUBMISSION_EMBED_ID, wp_slash( $provenance->embed_id ) );
			update_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAGE_URL, wp_slash( $provenance->page_url ) );
			update_post_meta( $submission_id, Meta_Keys::SUBMISSION_SOURCE_URL, wp_slash( $provenance->reported_url ) );
			update_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAGE_TITLE, wp_slash( $details->page_title ) );
			update_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, wp_slash( $payload ) );
			update_post_meta( $submission_id, Meta_Keys::SUBMISSION_LABELS, wp_slash( $labels ) );
			update_post_meta( $submission_id, Meta_Keys::SUBMISSION_SUBMITTED_AT, wp_slash( $details->submitted_at ) );
			if ( '' !== $details->locale ) {
				update_post_meta( $submission_id, Meta_Keys::SUBMISSION_LOCALE, wp_slash( $details->locale ) );
			}
			if ( '' !== $attempt_id ) {
				update_post_meta( $submission_id, Meta_Keys::EFFECTIVE_SETTINGS, wp_slash( $effective ) );
				update_post_meta( $submission_id, Meta_Keys::EFFECTIVE_SETTINGS_VERSION, '1' );
				if ( is_array( $render_snapshot ) ) {
					update_post_meta( $submission_id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, wp_slash( $render_snapshot ) );
				}
			}
		} catch ( \Throwable $throwable ) {
			$this->discard_failed_submission( (int) $submission_id );
			throw $throwable;
		}
		if (
			(int) get_post_meta( (int) $submission_id, Meta_Keys::SUBMISSION_FORM_ID, true ) !== $form_id
			|| (int) get_post_meta( (int) $submission_id, Meta_Keys::SUBMISSION_SOURCE_ID, true ) !== $provenance->source_id
			|| (string) get_post_meta( (int) $submission_id, Meta_Keys::SUBMISSION_EMBED_ID, true ) !== $provenance->embed_id
			|| (string) get_post_meta( (int) $submission_id, Meta_Keys::SUBMISSION_PAGE_URL, true ) !== $provenance->page_url
			|| (string) get_post_meta( (int) $submission_id, Meta_Keys::SUBMISSION_SOURCE_URL, true ) !== $provenance->reported_url
			|| (string) get_post_meta( (int) $submission_id, Meta_Keys::SUBMISSION_PAGE_TITLE, true ) !== $details->page_title
			|| get_post_meta( (int) $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, true ) !== $payload
			|| get_post_meta( (int) $submission_id, Meta_Keys::SUBMISSION_LABELS, true ) !== $labels
			|| get_post_meta( (int) $submission_id, Meta_Keys::SUBMISSION_SUBMITTED_AT, true ) !== $details->submitted_at
			|| ( '' !== $details->locale && (string) get_post_meta( (int) $submission_id, Meta_Keys::SUBMISSION_LOCALE, true ) !== $details->locale )
			|| ( '' !== $attempt_id && get_post_meta( (int) $submission_id, Meta_Keys::EFFECTIVE_SETTINGS, true ) !== $effective )
			|| ( '' !== $attempt_id && '1' !== get_post_meta( (int) $submission_id, Meta_Keys::EFFECTIVE_SETTINGS_VERSION, true ) )
			|| ( null !== $client_id && get_post_meta( (int) $submission_id, Meta_Keys::SUBMISSION_CLIENT_ID, true ) !== $client_id )
		) {
			$this->discard_failed_submission( (int) $submission_id );
			return new \WP_Error(
				'pwforms_submission_persistence_failed',
				__( 'The submission could not be saved.', 'presswow-forms' ),
				array( 'status' => 500 )
			);
		}
		try {
			$published = wp_update_post(
				array(
					'ID'          => (int) $submission_id,
					'post_status' => 'publish',
				),
				true
			);
		} catch ( \Throwable $throwable ) {
			unset( $throwable );
			clean_post_cache( (int) $submission_id );
			$published = 'publish' === get_post_status( (int) $submission_id ) ? (int) $submission_id : new \WP_Error( 'pwforms_submission_persistence_failed' );
		}
		if ( is_wp_error( $published ) ) {
			$this->discard_failed_submission( (int) $submission_id );
			return $this->persistence_error();
		}
		$projection = new Terminal_Submission_Projection( (int) $submission_id, $form_id, $provenance, $payload, $labels, $details, '' !== $attempt_id ? $effective : null, $title, '' !== $attempt_id ? '1' : '' );
		if ( ! $projection->matches_before_actions() ) {
			$this->discard_failed_submission( (int) $submission_id );
			return $this->persistence_error();
		}
		if ( '' !== $attempt_id && ! $this->attempt_meta->set_state( (int) $submission_id, 'stored' ) ) {
			return $this->persistence_error();
		}

		/**
		 * Fires after an accepted PressWOW Forms submission has been stored.
		 *
		 * Spam-rejected posts never fire this action.
		 *
		 * @param int                  $submission_id Submission ID.
		 * @param int                  $form_id       Form ID.
		 * @param array<string, mixed> $payload       Submitted values.
		 */
		$this->fire_submission_stored( (int) $submission_id, $form_id, $payload );
		if ( ! $projection->matches_before_actions() ) {
			return $this->persistence_error();
		}
		if ( '' !== $attempt_id && ! $this->attempt_meta->set_state( (int) $submission_id, 'hooked' ) ) {
			return $this->persistence_error();
		}

		// Resolve the EFFECTIVE settings tamper-safely (WX-3). When the submission
		// carries a valid source_id/embed_id naming an embed of THIS form on a
		// public post, that embed's enabled overrides apply; otherwise this is the
		// form's own settings. Override values are read ONLY from trusted host-post
		// content, never from the request body, and structurally normalized before
		// runtime provider sanitization. See Embed_Settings_Resolver for the fail-safe matrix.
		// Run the effective actions (back-compat default = one admin email).
		// Ordinary failures remain recorded and non-blocking; a failed action that
		// implements the blocking contract suppresses confirmation and redirect.
		$action_results = $this->run_actions(
			$plan,
			new Action_Context( $form_id, (int) $submission_id, $payload, $labels, $details->source_url, $details ),
			$details,
			$authoritative_sensitive?->transient_bag(),
			array( $projection, 'matches_before_actions' )
		);
		if ( $action_results->blocking_error() instanceof \WP_Error ) {
			$error = $action_results->blocking_error();
			if ( '' !== $attempt_id && ( ! $this->attempt_meta->store_public_result( (int) $submission_id, $error ) || ! $this->attempt_meta->set_state( (int) $submission_id, 'completed' ) || ! $this->attempt_meta->scrub_terminal_settings( (int) $submission_id ) ) ) {
				return $this->persistence_error();
			}
			return $error;
		}
		if ( ! $projection->matches_after_actions( $action_results ) ) {
			return $this->persistence_error();
		}
		if ( '' !== $attempt_id && ! $this->attempt_meta->set_state( (int) $submission_id, 'actions_completed' ) ) {
			return $this->persistence_error();
		}

		$redirect_url = $effective['redirect_url'];

		$response = array(
			'success'      => true,
			'redirect_url' => $redirect_url, // Back-compat top-level field.
			'confirmation' => array(
				'redirect_url' => $redirect_url,
			),
		);

		/**
		 * Filter a successful submission response.
		 *
		 * @param array{success: bool, redirect_url: string, confirmation: array{redirect_url: string}} $response Response payload.
		 * @param int                                                                                    $submission_id Submission ID.
		 * @param int                                                                                    $form_id       Form ID.
		 */
		if ( '' !== $attempt_id ) {
			$response['attempt_id'] = $attempt_id;
		}
		$filtered = apply_filters( 'pwforms_submission_success_response', $response, (int) $submission_id, $form_id );
		if ( ! $projection->matches_after_actions( $action_results ) || ! is_array( $filtered ) ) {
			return $this->persistence_error();
		}
		if ( '' !== $attempt_id ) {
			if ( ! $this->attempt_meta->store_public_result( (int) $submission_id, $filtered ) || ! $this->attempt_meta->set_state( (int) $submission_id, 'completed' ) || ! $this->attempt_meta->scrub_terminal_settings( (int) $submission_id ) ) {
				return $this->persistence_error();
			}
		}
		return $filtered;
	}

	/**
	 * Build the protected canonical retry hash without exposing the site secret.
	 *
	 * @param array<string, mixed> $payload Canonical ordinary values.
	 * @param array<string, mixed> $sensitive Canonical sensitive values.
	 */
	public function submission_payload_hash( array $payload, array $sensitive = array() ): string {
		return $this->attempt_meta->payload_hash( $payload, $sensitive );
	}

	/**
	 * Extension observers cannot reverse a durable accepted lifecycle.
	 *
	 * @param array<string, mixed> $payload Accepted normalized values.
	 */
	public function fire_submission_stored( int $submission_id, int $form_id, array $payload ): void {
		try {
			do_action( 'pwforms_submission_stored', $submission_id, $form_id, $payload );
		} catch ( \Throwable $throwable ) {
			unset( $throwable );
			try {
				do_action( 'pwforms_submission_observer_failed', $submission_id, 'stored_hook_exception' );
			} catch ( \Throwable $observer_failure ) {
				unset( $observer_failure );
			}
		}
	}

	/** Build the canonical terminal persistence error. */
	private function persistence_error(): \WP_Error {
		return new \WP_Error(
			'pwforms_submission_persistence_failed',
			__( 'The submission could not be saved.', 'presswow-forms' ),
			array( 'status' => 500 )
		);
	}

	/** Delete a never-accepted direct post and reconcile observer failures against authoritative storage. */
	private function discard_failed_submission( int $submission_id ): bool {
		return ( new Draft_Retention() )->discard_failed_creation( $submission_id );
	}

	/**
	 * Resume one ordinary direct retry from the authoritative submission post.
	 *
	 * @param array<string, mixed>  $payload Canonical submitted values.
	 * @param array<string, string> $labels Canonical field labels.
	 * @param array<string, mixed>  $effective Frozen effective settings.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function resume_direct_submission( int $submission_id, string $attempt_id, Action_Plan $plan, array $payload, array $labels, Submission_Details $details, array $effective, ?Sensitive_Values $sensitive ): array|Silent_Submission_Result|\WP_Error {
		$stored_result = $this->attempt_meta->public_result( $submission_id );
		if ( null !== $stored_result ) {
			$this->attempt_meta->scrub_terminal_settings( $submission_id );
			return $stored_result;
		}
		$post = get_post( $submission_id );
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_status, array( 'draft', 'publish' ), true ) ) {
			return $this->attempt_meta->inconsistent_error();
		}
		$stored_payload   = get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, true );
		$stored_labels    = get_post_meta( $submission_id, Meta_Keys::SUBMISSION_LABELS, true );
		$stored_effective = get_post_meta( $submission_id, Meta_Keys::EFFECTIVE_SETTINGS, true );
		if ( $stored_payload !== $payload || $stored_labels !== $labels || $stored_effective !== $effective ) {
			return $this->attempt_meta->conflict_error();
		}
		$title      = $post->post_title;
		$provenance = new Source_Provenance(
			(int) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_FORM_ID, true ),
			(int) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_SOURCE_ID, true ),
			(string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_EMBED_ID, true ),
			(string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAGE_URL, true ),
			(string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAGE_TITLE, true ),
			(string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_SOURCE_URL, true )
		);
		$details    = new Submission_Details(
			$provenance->page_url,
			(string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_SUBMITTED_AT, true ),
			$provenance->page_title,
			$provenance->reported_url,
			(string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_LOCALE, true )
		);
		$projection = new Terminal_Submission_Projection( $submission_id, $provenance->form_id, $provenance, $payload, $labels, $details, $effective, $title, '1' );
		$state      = (string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_LIFECYCLE_STATE, true );

		if ( 'draft' === $post->post_status ) {
			$client_id = $this->rate_limiter->current_client_id();
			if ( null !== $client_id && $this->rate_limiter->is_limited( $client_id ) ) {
				$this->discard_failed_submission( $submission_id );
				return $this->silent_result( (string) $effective['redirect_url'], $attempt_id );
			}
			if ( ! $this->rate_limiter->store_current_client_id( $submission_id ) ) {
				return $this->persistence_error();
			}
			$published = wp_update_post(
				array(
					'ID'          => $submission_id,
					'post_status' => 'publish',
				),
				true
			);
			if ( is_wp_error( $published ) ) {
				return $this->persistence_error();
			}
			if ( ! $projection->matches_before_actions() || ! $this->attempt_meta->set_state( $submission_id, 'stored' ) ) {
				return $this->persistence_error();
			}
			$state = 'stored';
		} elseif ( 'draft' === $state ) {
			if ( ! $projection->matches_before_actions() || ! $this->attempt_meta->set_state( $submission_id, 'stored' ) ) {
				return $this->persistence_error();
			}
			$state = 'stored';
		}

		if ( 'stored' === $state ) {
			$this->fire_submission_stored( $submission_id, $provenance->form_id, $payload );
			if ( ! $projection->matches_before_actions() || ! $this->attempt_meta->set_state( $submission_id, 'hooked' ) ) {
				return $this->persistence_error();
			}
			$state = 'hooked';
		}

		if ( 'hooked' === $state && metadata_exists( 'post', $submission_id, Meta_Keys::SUBMISSION_ACTION_RESULTS ) ) {
			if ( ! $this->attempt_meta->set_state( $submission_id, 'actions_completed' ) ) {
				return $this->persistence_error();
			}
			$state = 'actions_completed';
		}
		if ( 'hooked' === $state ) {
			$results = $this->run_actions(
				$plan,
				new Action_Context( $provenance->form_id, $submission_id, $payload, $labels, $details->source_url, $details ),
				$details,
				$sensitive?->transient_bag(),
				array( $projection, 'matches_before_actions' )
			);
			if ( $results->blocking_error() instanceof \WP_Error ) {
				$error = $results->blocking_error();
				if ( ! $this->attempt_meta->store_public_result( $submission_id, $error ) || ! $this->attempt_meta->set_state( $submission_id, 'completed' ) || ! $this->attempt_meta->scrub_terminal_settings( $submission_id ) ) {
					return $this->persistence_error();
				}
				return $error;
			}
			if ( ! $projection->matches_after_actions( $results ) || ! $this->attempt_meta->set_state( $submission_id, 'actions_completed' ) ) {
				return $this->persistence_error();
			}
			$state = 'actions_completed';
		}

		if ( 'actions_completed' !== $state ) {
			return $this->attempt_meta->inconsistent_error();
		}
		$response = array(
			'success'      => true,
			'redirect_url' => (string) $effective['redirect_url'],
			'confirmation' => array( 'redirect_url' => (string) $effective['redirect_url'] ),
			'attempt_id'   => $attempt_id,
		);
		$filtered = apply_filters( 'pwforms_submission_success_response', $response, $submission_id, $provenance->form_id );
		if ( ! is_array( $filtered ) || ! $this->attempt_meta->store_public_result( $submission_id, $filtered ) || ! $this->attempt_meta->set_state( $submission_id, 'completed' ) || ! $this->attempt_meta->scrub_terminal_settings( $submission_id ) ) {
			return $this->persistence_error();
		}
		return $filtered;
	}

	/**
	 * Build the request-scoped Password channel from authoritative form state.
	 *
	 * @param array<string, mixed> $ordinary_values Ordinary request values.
	 * @param array<string, mixed> $raw_sensitive Sensitive request object.
	 * @param array<int, string>|null $allowed_keys Optional route-authoritative key list.
	 * @param array<string, array<string, mixed>>|null $schema Optional pinned response schema.
	 * @param array<int, array<string, mixed>>|null $blocks Optional pinned parsed blocks.
	 * @param array<int, array<string, mixed>>|null $pages Optional pinned page descriptors.
	 */
	public function sensitive_values_for_form( int $form_id, array $ordinary_values, array $raw_sensitive, ?array $allowed_keys = null, ?array $schema = null, ?array $blocks = null, ?array $pages = null ): Sensitive_Values|\WP_Error {
		$schema ??= $this->schema_parser->parse_form( $form_id );
		$safe     = Sensitive_Values::safe_values( $ordinary_values, $schema );
		if ( null === $allowed_keys ) {
			$pages ??= $this->schema_parser->parse_pages( $form_id );
			if ( count( $pages ) > 1 ) {
				return $this->direct_submission_route_error();
			}
			$visibility   = null !== $blocks
				? $this->visibility_evaluator->evaluate_blocks( $blocks, $schema, $safe, array(), array( $this, 'normalize_field_value' ), false )
				: $this->visibility_evaluator->evaluate_form(
					form_id: $form_id,
					values: $safe,
					touched_fields: array(),
					normalizer: array( $this, 'normalize_field_value' ),
					use_authored_defaults: false
				);
			$allowed_keys = $visibility->visible_field_keys();
		}

		return Sensitive_Values::from_request( $raw_sensitive, $schema, $allowed_keys );
	}

	private function direct_submission_route_error(): \WP_Error {
		return new \WP_Error(
			'pwforms_direct_submission_requires_single_page',
			__( 'Use the response workflow to submit a multi-page form.', 'presswow-forms' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Whether the accumulated payload is spam, without touching any post.
	 *
	 * Shared Akismet gate used by the unified completion flow
	 * (Response_Controller::complete_item) where the draft is deleted by the
	 * caller. Returns true only when Akismet is enabled, available, a contact
	 * email is present, and Akismet flags the contact. Logged-in users are
	 * exempt. No side effects beyond the Akismet network call.
	 *
	 * @param array<string, mixed>  $payload  Normalized payload.
	 * @param array<string, string> $labels   Field labels.
	 * @param array<string, string> $context  Optional spam-check context overrides.
	 * @return bool True if spam.
	 */
	public function is_payload_spam( array $payload, array $labels, array $context = array() ): bool {
		if ( is_user_logged_in() ) {
			return false;
		}

		if ( ! $this->settings->is_akismet_enabled() || ! $this->akismet->is_available() ) {
			return false;
		}

		$contact = $this->extract_contact_data( $payload, $labels );
		if ( empty( $contact ) ) {
			return false;
		}

		$context = array_merge(
			array(
				'ip_address' => $this->client_ip->get(),
				'user_agent' => isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
				'referrer'   => isset( $_SERVER['HTTP_REFERER'] ) && is_string( $_SERVER['HTTP_REFERER'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '',
				'permalink'  => get_home_url(),
			),
			array_filter( $context, static fn( $value ): bool => '' !== (string) $value )
		);

		return $this->akismet->is_spam( $contact, $context );
	}

	/**
	 * Fire the spam hook for a rejected payload before rate evaluation or persistence.
	 *
	 * @param array<string, mixed> $values Visible submitted values.
	 */
	private function fire_spam_detected( int $form_id, array $values ): void {
		$context = array(
			'ip_address' => $this->client_ip->get(),
			'user_agent' => isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
			'referrer'   => isset( $_SERVER['HTTP_REFERER'] ) && is_string( $_SERVER['HTTP_REFERER'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '',
			'permalink'  => get_home_url(),
		);

		/**
		 * Fires when a submission is detected as spam before it is persisted.
		 *
		 * @param int                   $form_id Form ID.
		 * @param array<string, mixed>  $values  Raw submitted values.
		 * @param array<string, string> $context Spam-check context.
		 */
		$this->fire_spam_detected_with_context( $form_id, $values, $context );
	}

	/**
	 * @param array<string, mixed> $values Submitted values.
	 * @param array<string, string> $context Spam context.
	 */
	public function fire_spam_detected_with_context( int $form_id, array $values, array $context ): void {
		try {
			do_action( 'pwforms_spam_detected', $form_id, $values, $context );
		} catch ( \Throwable $throwable ) {
			unset( $throwable );
			try {
				do_action( 'pwforms_submission_observer_failed', 0, 'spam_hook_exception' );
			} catch ( \Throwable $observer_failure ) {
				unset( $observer_failure );
			}
		}
	}

	/**
	 * Build a name/email/phone/company/message contact map from the payload.
	 *
	 * Matches submitted fields to Akismet-relevant keys by detecting an email
	 * value and by best-effort label matching. Returns an empty array when no
	 * email-ish value is present (nothing useful to check).
	 *
	 * @param array<string, mixed>  $payload Normalized payload.
	 * @param array<string, string> $labels  Field labels.
	 * @return array<string, string>
	 */
	public function extract_contact_data( array $payload, array $labels ): array {
		$contact = array();

		foreach ( $payload as $key => $value ) {
			if ( ! is_string( $value ) || '' === $value ) {
				continue;
			}

			$label = strtolower( $labels[ $key ] ?? $key );

			if ( '' === ( $contact['email'] ?? '' ) && is_email( $value ) ) {
				$contact['email'] = $value;
				continue;
			}

			if ( '' === ( $contact['name'] ?? '' ) && str_contains( $label, 'name' ) ) {
				$contact['name'] = $value;
				continue;
			}

			if ( str_contains( $label, 'phone' ) ) {
				$contact['phone'] = $value;
				continue;
			}

			if ( str_contains( $label, 'company' ) ) {
				$contact['company'] = $value;
				continue;
			}

			// First long free-text value becomes the message body.
			if ( '' === ( $contact['message'] ?? '' ) ) {
				$contact['message'] = $value;
			}
		}

		// Only run Akismet when there is an email to anchor the check on.
		return isset( $contact['email'] ) ? $contact : array();
	}

	/** Build an internal silent result with the ordinary confirmation data. */
	public function silent_result( string $redirect_url, string $attempt_id = '' ): Silent_Submission_Result {
		return new Silent_Submission_Result( $redirect_url, $attempt_id );
	}

	/**
	 * Preflight one exact actions/schema generation before lifecycle side effects.
	 *
	 * @param array<int, array<string, mixed>> $actions           Resolved effective actions.
	 * @param array<int, array<string, mixed>> $field_descriptors Authoritative generation descriptors.
	 * @param array<string, string>            $sensitive_labels  Present Password keys mapped to safe labels.
	 */
	public function preflight_actions( array $actions, Action_Context $context, array $field_descriptors, array $sensitive_labels = array() ): Action_Plan {
		return $this->action_runner->preflight( $actions, $context, $field_descriptors, $sensitive_labels );
	}

	/**
	 * Run the effective actions and persist their final submission state.
	 *
	 * The single execution seam shared by the single-page submit path and the
	 * multi-page completion path (Response_Service). Never throws; a failing
	 * action or persistence operation is not fatal, so the redirect always
	 * proceeds. Persistence failures return the unchanged action aggregate and
	 * suppress `pwforms_actions_completed`; successfully written portions remain
	 * available for diagnosis because WordPress has no cross-table transaction.
	 *
	 * @param array<int, array<string, mixed>>|Action_Plan $actions Resolved effective actions or an exact preflighted plan.
	 * @param Action_Context                   $context Submission context.
	 * @param Submission_Details|null          $details Captured server-owned details.
	 * @return Action_Results
	 */
	public function run_actions( array|Action_Plan $actions, Action_Context $context, ?Submission_Details $details = null, ?Transient_Field_Bag $sensitive_fields = null, ?callable $continuation_guard = null ): Action_Results {
		$results        = $actions instanceof Action_Plan
			? $this->action_runner->run_plan( $actions, $context, $sensitive_fields, $continuation_guard )
			: $this->action_runner->run_all(
				$actions,
				$context,
				$sensitive_fields,
				$this->schema_parser->describe_form( $context->form_id )
			);
		$final_fields   = $results->final_fields();
		$final_payload  = $final_fields->payload();
		$final_labels   = $final_fields->labels();
		$stored_results = $results->to_storage();

		$payload_persisted = $this->persist_meta_value(
			$context->submission_id,
			Meta_Keys::SUBMISSION_FINAL_PAYLOAD,
			$final_payload
		);
		$labels_persisted  = $this->persist_meta_value(
			$context->submission_id,
			Meta_Keys::SUBMISSION_FINAL_LABELS,
			$final_labels
		);
		$results_persisted = $this->persist_meta_value(
			$context->submission_id,
			Meta_Keys::SUBMISSION_ACTION_RESULTS,
			$stored_results
		);
		$details           = $details ?? new Submission_Details(
			$context->source_url,
			(string) get_post_meta( $context->submission_id, Meta_Keys::SUBMISSION_SUBMITTED_AT, true ),
			(string) get_post_meta( $context->submission_id, Meta_Keys::SUBMISSION_PAGE_TITLE, true ),
			(string) get_post_meta( $context->submission_id, Meta_Keys::SUBMISSION_SOURCE_URL, true ),
			(string) get_post_meta( $context->submission_id, Meta_Keys::SUBMISSION_LOCALE, true )
		);
		$summary_persisted = $this->persist_summary(
			$context->submission_id,
			Submission_Summary::build( $context->payload, $context->labels, $details, $stored_results )
		);
		$email_persisted   = $this->mirror_email_meta( $context->submission_id, $results );

		if ( ! $payload_persisted || ! $labels_persisted || ! $results_persisted || ! $summary_persisted || ! $email_persisted ) {
			return $results;
		}

		/**
		 * Fires after action outputs and results have been persisted.
		 *
		 * @param int                  $submission_id Submission ID.
		 * @param int                  $form_id       Form ID.
		 * @param array<string, mixed> $payload       Immutable submitted values.
		 * @param array<string, mixed> $final_payload Final accumulated values.
		 * @param Action_Results       $results       Ordered action results and final fields.
		 */
		try {
			do_action(
				'pwforms_actions_completed',
				$context->submission_id,
				$context->form_id,
				$context->payload,
				$final_payload,
				$results
			);
		} catch ( \Throwable ) {
			// Completion integrations cannot turn a stored submission into a visitor-facing failure.
			return $results;
		}

		return $results;
	}

	/**
	 * Mirror the first email action's outcome into the legacy email meta.
	 *
	 * Keeps `_pwforms_email_sent` / `_pwforms_email_error` populated so admin
	 * columns and existing tooling keep working. When no email action ran, the
	 * email meta is left untouched (the submission simply had no email step).
	 *
	 * @param int            $submission_id Submission post ID.
	 * @param Action_Results $results       Aggregate action results.
	 * @return bool Whether every applicable legacy metadata value is confirmed.
	 */
	private function mirror_email_meta( int $submission_id, Action_Results $results ): bool {
		$email = $results->first_of( 'email' );
		if ( null === $email ) {
			return true;
		}

		$sent         = $email->success;
		$error        = $email->success ? '' : sanitize_text_field( $email->message );
		$sent_stored  = $this->persist_meta_value(
			$submission_id,
			Meta_Keys::SUBMISSION_EMAIL_SENT,
			$sent,
			static fn( mixed $stored ): bool => (bool) $stored === $sent
		);
		$error_stored = $this->persist_meta_value(
			$submission_id,
			Meta_Keys::SUBMISSION_EMAIL_ERROR,
			$error
		);

		return $sent_stored && $error_stored;
	}

	/**
	 * Attempt and verify one required metadata value.
	 *
	 * WordPress returns false for both a failed write and an unchanged value. The
	 * stored state is therefore authoritative. Verification still runs after a
	 * write throwable so an already-correct value remains a confirmed success.
	 *
	 * @param int                          $submission_id Submission post ID.
	 * @param string                       $meta_key      Metadata key.
	 * @param mixed                        $value         Required value.
	 * @param (callable(mixed): bool)|null $matches       Optional stored-value comparator.
	 * @return bool Whether the required value is confirmed in storage.
	 */
	private function persist_meta_value( int $submission_id, string $meta_key, mixed $value, ?callable $matches = null ): bool {
		try {
			$slashed = is_string( $value ) || is_array( $value ) ? wp_slash( $value ) : $value;
			update_post_meta( $submission_id, $meta_key, $slashed );
		} catch ( \Throwable ) {
			// Verify the final state below; the requested value may already exist.
			wp_cache_delete( $submission_id, 'post_meta' );
		}

		try {
			if ( ! metadata_exists( 'post', $submission_id, $meta_key ) ) {
				return false;
			}

			$stored = get_post_meta( $submission_id, $meta_key, true );

			return null === $matches ? $stored === $value : (bool) $matches( $stored );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Attempt and verify the final human-readable submission summary.
	 *
	 * @param int    $submission_id Submission post ID.
	 * @param string $summary       Required final summary.
	 * @return bool Whether the exact raw content is confirmed in storage.
	 */
	private function persist_summary( int $submission_id, string $summary ): bool {
		try {
			wp_update_post(
				array(
					'ID'           => $submission_id,
					'post_content' => wp_slash( $summary ),
				),
				true
			);
		} catch ( \Throwable ) {
			// Verify the final state below; another write may already have stored it.
			clean_post_cache( $submission_id );
		}

		try {
			$post = get_post( $submission_id );

			return $post instanceof \WP_Post && $post->post_content === $summary;
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Resolve the form's effective actions (back-compat default included).
	 *
	 * Exposed so the multi-page completion path (Response_Service) resolves the
	 * SAME actions as the single-page path.
	 *
	 * @param int $form_id Form post ID.
	 * @return array<int, array<string, mixed>>
	 */
	public function resolve_actions( int $form_id ): array {
		return $this->action_resolver->resolve_form_actions( $form_id );
	}

	/**
	 * Resolve the tamper-safe EFFECTIVE settings for a placement (WX-3).
	 *
	 * The single seam shared by the single-page submit path and the multi-page
	 * draft-create freeze. Delegates to {@see Embed_Settings_Resolver::resolve()};
	 * override values are read only from trusted host-post content, never the
	 * request body, and any hostile/ambiguous input falls back to form defaults.
	 *
	 * @param int    $form_id   Form post ID.
	 * @param int    $source_id Host post ID (non-secret). 0 = none.
	 * @param string $embed_id Persisted embed UUID. '' = none.
	 * @return array{actions: array<int, array<string, mixed>>, redirect_url: string, label_position: string}
	 */
	public function resolve_effective_settings( int $form_id, int $source_id = 0, string $embed_id = '' ): array {
		return $this->embed_resolver->resolve( $form_id, $source_id, $embed_id );
	}

	/**
	 * Resolve the confirmation payload (always redirect) for a form.
	 *
	 * Confirmation is always a redirect (UX overhaul, decision #3). The single
	 * source of truth shared by the single-shot success response and the unified
	 * completion flow (Response_Controller::complete_item). The stored redirect
	 * URL may be empty; the frontend falls back to a same-page reload so the
	 * visitor is never stuck — there is no message mode.
	 *
	 * @param int $form_id Form ID.
	 * @return array{redirect_url: string}
	 */
	public function resolve_confirmation( int $form_id ): array {
		return array(
			'redirect_url' => esc_url_raw( (string) get_post_meta( $form_id, Meta_Keys::REDIRECT_URL, true ) ),
		);
	}

	/**
	 * Normalize only the fields belonging to one page, against the form schema.
	 *
	 * Shared sanitize core used by the per-page save flow. Only the page's field
	 * keys are normalized; unknown keys are ignored (the per-page validator
	 * already rejects values for fields outside the page). Returns the page's
	 * sanitized payload + labels.
	 *
	 * @param array<string, mixed>                 $values     Submitted values for this page.
	 * @param array<string, array<string, mixed>>  $schema     Full field schema.
	 * @param array<int, string>                   $field_keys Field keys on this page, document order.
	 * @return array{payload: array<string, mixed>, labels: array<string, string>}
	 */
	public function normalize_page_values( array $values, array $schema, array $field_keys ): array {
		$payload = array();
		$labels  = array();

		foreach ( $field_keys as $key ) {
			$field = $schema[ $key ] ?? null;
			if ( null === $field ) {
				continue;
			}

			$labels[ $key ]  = (string) ( $field['label'] ?? $key );
			$payload[ $key ] = $this->normalize_field_value( $values[ $key ] ?? null, $field );
		}

		return array(
			'payload' => $payload,
			'labels'  => $labels,
		);
	}

	/**
	 * Normalize and authoritatively recalculate one page in document order.
	 *
	 * Stored values are admitted to the formula context only when their schema
	 * position precedes the current field. This keeps the server-side authority
	 * aligned with the editor's prior-field-only dependency rule even when a
	 * back-navigation draft still contains forward-page values awaiting pruning.
	 *
	 * @param array<string, mixed>                 $values          Submitted current-page values.
	 * @param array<string, array<string, mixed>>  $schema          Full ordered schema.
	 * @param array<int, string>                   $field_keys      Current-page field keys.
	 * @param array<string, mixed>                 $stored_payload  Accumulated draft values.
	 * @param array<int, string>                   $touched_fields  Current-page touched calculated keys.
	 * @param array<string, string>                $sensitive_values Exact request Password values.
	 * @return array{payload: array<string, mixed>, labels: array<string, string>, touched: array<int, string>}|\WP_Error
	 */
	public function normalize_calculated_page_values(
		array $values,
		array $schema,
		array $field_keys,
		array $stored_payload,
		array $touched_fields = array(),
		?Visibility_Result $visibility = null,
		array $sensitive_values = array()
	): array|\WP_Error {
		$values  = Sensitive_Values::safe_values( $values, $schema );
		$unknown = array_diff( array_keys( $values ), $field_keys );
		if ( ! empty( $unknown ) ) {
			return new \WP_Error(
				'pwforms_unknown_fields',
				__( 'The submission contains unknown fields.', 'presswow-forms' ),
				array( 'status' => 400 )
			);
		}

		$page_key_map       = array_fill_keys( $field_keys, true );
		$normalized_sources = array();
		foreach ( $field_keys as $key ) {
			$field = $schema[ $key ] ?? null;
			if ( null === $field ) {
				continue;
			}
			$normalized_sources[ $key ] = Sensitive_Values::is_password_field( $field )
				? ( $sensitive_values[ $key ] ?? '' )
				: $this->normalize_field_value( $values[ $key ] ?? null, $field );
		}

		$valid_touched = $this->valid_touched_calculated_fields( $touched_fields, $schema, $visibility );
		$touched       = array_values( array_intersect( array_keys( $valid_touched ), $field_keys ) );
		$context       = array();
		$labels        = array();
		$page_payload  = array();
		$page_labels   = array();

		foreach ( $schema as $key => $field ) {
			if ( Sensitive_Values::is_password_field( $field ) ) {
				$context[ $key ] = '';
				$labels[ $key ]  = (string) ( $field['label'] ?? $key );
				continue;
			}
			if ( null !== $visibility ) {
				if ( isset( $page_key_map[ $key ] ) ) {
					if ( ! $visibility->is_field_visible( $key ) ) {
						$value = $this->normalize_field_value( null, $field );
					} elseif ( ! empty( $field['calculated'] ) ) {
						$value = $this->authoritative_calculated_value( $field, isset( $valid_touched[ $key ] ), $normalized_sources[ $key ] ?? '', $context, $labels );
					} else {
						$value = $normalized_sources[ $key ] ?? $this->normalize_field_value( null, $field );
					}
					if ( $visibility->is_field_visible( $key ) ) {
						$page_payload[ $key ] = $value;
						$page_labels[ $key ]  = (string) ( $field['label'] ?? $key );
					}
				} else {
					$value = $visibility->expression_values()[ $key ] ?? $this->normalize_field_value( null, $field );
				}
				$context[ $key ] = $value;
				$labels[ $key ]  = (string) ( $field['label'] ?? $key );
				continue;
			}

			if ( isset( $page_key_map[ $key ] ) ) {
				if ( ! empty( $field['calculated'] ) ) {
					$value = $this->authoritative_calculated_value( $field, isset( $valid_touched[ $key ] ), $normalized_sources[ $key ] ?? '', $context, $labels );
				} else {
					$value = $normalized_sources[ $key ] ?? $this->normalize_field_value( null, $field );
				}

				$page_payload[ $key ] = $value;
				$page_labels[ $key ]  = (string) ( $field['label'] ?? $key );
				$context[ $key ]      = $value;
				$labels[ $key ]       = $page_labels[ $key ];
				continue;
			}

			if ( array_key_exists( $key, $stored_payload ) ) {
				$context[ $key ] = $stored_payload[ $key ];
				$labels[ $key ]  = (string) ( $field['label'] ?? $key );
			}
		}

		return array(
			'payload' => $page_payload,
			'labels'  => $page_labels,
			'touched' => $touched,
		);
	}

	/**
	 * Recalculate and validate a complete accumulated payload.
	 *
	 * @param array<string, mixed>                $values         Accumulated submitted values.
	 * @param array<string, array<string, mixed>> $schema         Full ordered schema.
	 * @param array<int, string>                  $touched_fields Calculated visitor overrides.
	 * @param array<string, mixed>|null           $raw_values     Original request evidence when available.
	 * @param array<string, mixed>|null           $formula_clock  One frozen operation clock.
	 * @param array<string, string>               $sensitive_values Exact request Password values.
	 * @return array{payload: array<string, mixed>, labels: array<string, string>, touched: array<int, string>}|\WP_Error
	 */
	public function normalize_accumulated_values(
		array $values,
		array $schema,
		array $touched_fields = array(),
		?Visibility_Result $visibility = null,
		?array $raw_values = null,
		?array $formula_clock = null,
		array $sensitive_values = array()
	): array|\WP_Error {
		return $this->normalize_values( $values, $schema, $touched_fields, $visibility, $raw_values, $formula_clock, $sensitive_values );
	}

	/**
	 * Normalize a single field value by its schema type (shared sanitize core).
	 *
	 * @param mixed                $value Raw value.
	 * @param array<string, mixed> $field Field schema.
	 * @return mixed Sanitized value.
	 */
	public function normalize_field_value( mixed $value, array $field ): mixed {
		if ( $this->expects_scalar_value( $field ) && ! is_scalar( $value ) && null !== $value ) {
			return '';
		}
		return match ( $field['type'] ?? '' ) {
			'textarea'            => sanitize_textarea_field( (string) $value ),
			'textfield'           => $this->normalize_textfield( $value, $field ),
			'single-checkbox'     => $this->normalize_single_checkbox( $value, $field ),
			'multiple-checkboxes' => $this->normalize_multiple_checkboxes( $value, $field ),
			'radio-buttons',
			'dropdown'            => $this->normalize_scalar_choice( $value, $field ),
			default               => '',
		};
	}

	/**
	 * Create one authoritative formula clock for a Submit, Next, or Complete operation.
	 *
	 * @return array{timezone: string, serverTimestamp: string}
	 */
	public function validation_clock(): array {
		if ( null !== $this->validation_clock_factory ) {
			return ( $this->validation_clock_factory )();
		}
		$timezone = wp_timezone_string();
		$iana     = 'Factory' !== $timezone && in_array( $timezone, timezone_identifiers_list( \DateTimeZone::ALL_WITH_BC ), true );
		if ( ! $iana && 1 !== preg_match( '/^[+-](?:[01]\d|2[0-3]):[0-5]\d$/D', $timezone ) ) {
			$timezone = 'UTC';
		}
		return array(
			'timezone'        => $timezone,
			'serverTimestamp' => current_datetime()->format( DATE_RFC3339 ),
		);
	}

	/**
	 * Normalize one textfield, including structured text variations.
	 *
	 * @param array<string, mixed> $field Field schema.
	 */
	private function normalize_textfield( mixed $value, array $field ): string {
		$input_type = (string) ( $field['inputType'] ?? 'text' );
		if ( ! Structured_Text_Value::supports_parsing( $input_type ) ) {
			return sanitize_text_field( (string) $value );
		}
		$evidence  = Validation_Value::scalar_evidence( $value, $input_type );
		$sanitized = $evidence['value'];

		return Structured_Text_Value::normalize( $sanitized, $field );
	}

	/**
	 * Validate a single sanitized field value (shared validation core).
	 *
	 * The SAME rule set used by the single-shot validator and the per-page
	 * validator. Request-shape and choice-membership integrity runs first for
	 * this field, then the compiled rules run in authored order.
	 *
	 * @param array<string, mixed> $field Field schema.
	 * @param mixed                $value Sanitized value.
	 * @param array<string, mixed> $normalized_context Authoritative dependency values.
	 * @param array<string, mixed> $formula_context Shared formula clock.
	 * @return array<int, string> Ordered messages.
	 */
	public function validate_field( array $field, mixed $value, mixed $raw_value = null, array $normalized_context = array(), array $formula_context = array(), ?Field_Validation $field_validation = null ): array {
		$integrity = $this->validate_field_integrity( $field, $raw_value );
		if ( array() !== $integrity ) {
			return $integrity;
		}

		$validation_value = $this->validation_value( $raw_value, $value, $field );
		$records          = is_array( $field['compiledValidationRules'] ?? null ) ? $field['compiledValidationRules'] : array();

		$evaluator = $field_validation ?? $this->field_validation;
		return $evaluator->validate( $records, $validation_value, $normalized_context, $formula_context );
	}

	/**
	 * Normalize submitted values against the form schema.
	 *
	 * @param array<string, mixed>               $values Submitted values.
	 * @param array<string, array<string, mixed>> $schema Field schema.
	 * @param array<int, string>                  $touched_fields Calculated fields changed by the visitor.
	 * @param array<string, mixed>|null           $raw_values Original request evidence when available.
	 * @param array<string, mixed>|null           $formula_clock One frozen operation clock.
	 * @param array<string, string>               $sensitive_values Exact request Password values.
	 * @return array{payload: array<string, mixed>, labels: array<string, string>, touched: array<int, string>}|\WP_Error
	 */
	private function normalize_values(
		array $values,
		array $schema,
		array $touched_fields = array(),
		?Visibility_Result $visibility = null,
		?array $raw_values = null,
		?array $formula_clock = null,
		array $sensitive_values = array()
	): array|\WP_Error {
		$values  = Sensitive_Values::safe_values( $values, $schema );
		$unknown = array_diff( array_keys( $values ), array_keys( $schema ) );
		if ( ! empty( $unknown ) ) {
			return new \WP_Error(
				'pwforms_unknown_fields',
				__( 'The submission contains unknown fields.', 'presswow-forms' ),
				array( 'status' => 400 )
			);
		}
		$normalized_sources = array();
		$payload            = array();
		$labels             = array();
		$formula_context    = array();
		$formula_labels     = array();

		foreach ( $schema as $key => $field ) {
			$normalized_sources[ $key ] = Sensitive_Values::is_password_field( $field )
				? ( $sensitive_values[ $key ] ?? '' )
				: $this->normalize_field_value( $values[ $key ] ?? null, $field );
		}

		$touched = $this->valid_touched_calculated_fields( $touched_fields, $schema, $visibility );

		foreach ( $schema as $key => $field ) {
			if ( Sensitive_Values::is_password_field( $field ) ) {
				$formula_context[ $key ] = '';
				$formula_labels[ $key ]  = (string) ( $field['label'] ?? $key );
				continue;
			}
			if ( null !== $visibility && ! $visibility->is_field_visible( $key ) ) {
				$formula_context[ $key ] = 'multiple-checkboxes' === ( $field['type'] ?? '' ) ? array() : '';
				$formula_labels[ $key ]  = (string) ( $field['label'] ?? $key );
				continue;
			}

			if ( ! empty( $field['calculated'] ) ) {
				$payload[ $key ] = $this->authoritative_calculated_value( $field, isset( $touched[ $key ] ), $normalized_sources[ $key ], $formula_context, $formula_labels );
			} else {
				$payload[ $key ] = $normalized_sources[ $key ];
			}

			$labels[ $key ]          = (string) ( $field['label'] ?? $key );
			$formula_context[ $key ] = $payload[ $key ];
			$formula_labels[ $key ]  = $labels[ $key ];
		}

		$visible_schema     = null === $visibility
			? $schema
			: array_intersect_key( $schema, array_fill_keys( $visibility->visible_field_keys(), true ) );
		$validation_payload = array_merge( $payload, $sensitive_values );
		$validation_raw     = array_merge( $raw_values ?? $values, $sensitive_values );
		$context            = $this->validation_context( $validation_payload, $schema, $visibility );
		$validation         = $this->validate_fields( $validation_payload, $visible_schema, $validation_raw, $context, $formula_clock ?? $this->validation_clock() );
		if ( is_wp_error( $validation ) ) {
			return $validation;
		}

		return array(
			'payload' => $payload,
			'labels'  => $labels,
			'touched' => array_keys( $touched ),
		);
	}

	/**
	 * Keep only calculated, visible visitor overrides. A touched calculated
	 * value is normal field input; every other calculated value is recomputed.
	 *
	 * @param array<int, string>                  $touched_fields Claimed field keys.
	 * @param array<string, array<string, mixed>> $schema         Ordered schema.
	 * @return array<string, true>
	 */
	private function valid_touched_calculated_fields( array $touched_fields, array $schema, ?Visibility_Result $visibility = null ): array {
		$touched = array();
		foreach ( $touched_fields as $key ) {
			if ( ! isset( $schema[ $key ] ) || empty( $schema[ $key ]['calculated'] ) ) {
				continue;
			}
			if ( null !== $visibility && ! $visibility->is_field_visible( $key ) ) {
				continue;
			}
			$touched[ $key ] = true;
		}
		return $touched;
	}

	/**
	 * Select a normalized visitor override or calculate the untouched value.
	 *
	 * @param array<string, mixed> $field Calculated field schema.
	 * @param array<string, mixed> $context Prior authoritative values.
	 * @param array<string, string> $labels Prior authoritative labels.
	 */
	private function authoritative_calculated_value( array $field, bool $touched, mixed $submitted, array $context, array $labels ): mixed {
		if ( $touched ) {
			return $submitted;
		}
		return $this->normalize_field_value( $this->default_resolver->calculate_value( $field, $context, $labels ), $field );
	}

	/**
	 * Validate the sanitized payload against the schema. Authoritative.
	 *
	 * The server is the single source of truth. Validation runs after
	 * sanitization so the value the visitor would actually store is checked.
	 *
	 * @param array<string, mixed>                 $payload Sanitized values.
	 * @param array<string, array<string, mixed>>  $schema  Field schema.
	 * @param array<string, mixed>                 $raw_values Raw submitted evidence.
	 * @param array<string, mixed>                 $normalized_context Authoritative dependency values.
	 * @param array<string, mixed>|null            $formula_context Shared formula clock.
	 * @return true|\WP_Error
	 */
	public function validate_fields( array $payload, array $schema, array $raw_values = array(), array $normalized_context = array(), ?array $formula_context = null ): true|\WP_Error {
		$field_errors    = array();
		$formula_context = $formula_context ?? $this->validation_clock();

		foreach ( $schema as $key => $field ) {
			$raw    = ! empty( $field['calculated'] ) ? ( $payload[ $key ] ?? '' ) : ( $raw_values[ $key ] ?? null );
			$errors = $this->validate_field( $field, $payload[ $key ] ?? '', $raw, $normalized_context, $formula_context );
			if ( array() !== $errors ) {
				$field_errors[ $key ] = $errors;
			}
		}

		if ( ! empty( $field_errors ) ) {
			return new \WP_Error(
				'pwforms_validation_failed',
				__( 'Please correct the highlighted fields.', 'presswow-forms' ),
				array(
					'status'       => 400,
					'field_errors' => $field_errors,
				)
			);
		}

		return true;
	}

	/**
	 * @param array<string, mixed> $field Field schema.
	 * @return array<int, string>
	 */
	private function validate_field_integrity( array $field, mixed $raw ): array {
		$invalid = array( __( 'This field contains an invalid value.', 'presswow-forms' ) );
		$type    = (string) ( $field['type'] ?? '' );
		if ( 'multiple-checkboxes' === $type ) {
			if ( null === $raw ) {
				return array();
			}
			if ( ! is_array( $raw ) || ! array_is_list( $raw ) ) {
				return $invalid;
			}
			$allowed = $this->allowed_option_values( $field );
			$seen    = array();
			foreach ( $raw as $candidate ) {
				if ( ! is_scalar( $candidate ) || is_bool( $candidate ) ) {
					return $invalid;
				}
				$candidate = sanitize_text_field( (string) $candidate );
				if ( '' === $candidate || ! in_array( $candidate, $allowed, true ) || isset( $seen[ $candidate ] ) ) {
					return $invalid;
				}
				$seen[ $candidate ] = true;
			}
			return array();
		}
		if ( $this->expects_scalar_value( $field ) && ! is_scalar( $raw ) && null !== $raw ) {
			return $invalid;
		}
		if ( in_array( $type, array( 'single-checkbox', 'radio-buttons', 'dropdown' ), true ) && null !== $raw && '' !== (string) $raw ) {
			$allowed = 'single-checkbox' === $type ? array( (string) ( $field['value'] ?? 'yes' ) ) : $this->allowed_option_values( $field );
			if ( ! in_array( sanitize_text_field( (string) $raw ), $allowed, true ) ) {
				return $invalid;
			}
		}
		return array();
	}

	/** @param array<string, mixed> $field Field schema. */
	private function validation_value( mixed $raw, mixed $canonical, array $field ): Validation_Value {
		$input_type = (string) ( $field['inputType'] ?? $field['type'] ?? 'text' );
		if ( 'multiple-checkboxes' === ( $field['type'] ?? '' ) ) {
			return new Validation_Value( $raw, $canonical, true, 'multiple-checkboxes' );
		}
		if ( Structured_Text_Value::supports_parsing( $input_type ) ) {
			$evidence   = Structured_Text_Value::validation_value( $raw, $field );
			$normalized = in_array( $input_type, array( 'number', 'decimal', 'currency' ), true ) && $evidence->parse_valid && ! $evidence->empty
				? array(
					'type'  => 'numeric',
					'value' => (string) $canonical,
				)
				: $canonical;
			return new Validation_Value( $evidence->raw, $normalized, $evidence->parse_valid, $input_type );
		}
		$evidence = Validation_Value::scalar_evidence( $raw, $input_type );
		return new Validation_Value( $raw, $canonical, $evidence['valid_shape'], $input_type );
	}

	/**
	 * @param array<string, mixed>                $payload Canonical values.
	 * @param array<string, array<string, mixed>> $schema Field schema.
	 * @return array<string, mixed>
	 */
	public function validation_context( array $payload, array $schema, ?Visibility_Result $visibility = null ): array {
		$context = array();
		foreach ( $schema as $key => $field ) {
			$value           = null !== $visibility && ! $visibility->is_field_visible( $key )
				? ( 'multiple-checkboxes' === ( $field['type'] ?? '' ) ? array() : '' )
				: ( $payload[ $key ] ?? ( 'multiple-checkboxes' === ( $field['type'] ?? '' ) ? array() : '' ) );
			$input_type      = (string) ( $field['inputType'] ?? '' );
			$context[ $key ] = in_array( $input_type, array( 'number', 'decimal', 'currency' ), true ) && is_string( $value ) && '' !== $value
				? array(
					'type'  => 'numeric',
					'value' => $value,
				)
				: $value;
		}
		return $context;
	}

	/** @param array<string, mixed> $field Field schema. */
	private function expects_scalar_value( array $field ): bool {
		return in_array( (string) ( $field['type'] ?? '' ), array( 'textfield', 'textarea', 'single-checkbox', 'radio-buttons', 'dropdown' ), true );
	}

	/**
	 * Normalize a single checkbox.
	 *
	 * @param mixed                $value Raw value.
	 * @param array<string, mixed> $field Field schema.
	 * @return string
	 */
	private function normalize_single_checkbox( mixed $value, array $field ): string {
		$allowed = (string) ( $field['value'] ?? 'yes' );

		return $allowed === (string) $value ? $allowed : '';
	}

	/**
	 * Normalize multiple checkboxes.
	 *
	 * @param mixed                $value Raw value.
	 * @param array<string, mixed> $field Field schema.
	 * @return array<int, string>
	 */
	private function normalize_multiple_checkboxes( mixed $value, array $field ): array {
		$raw_values = is_array( $value ) && array_is_list( $value ) ? $value : array();
		$allowed    = $this->allowed_option_values( $field );

		$clean = array();
		foreach ( $raw_values as $raw_value ) {
			if ( ! is_scalar( $raw_value ) || is_bool( $raw_value ) ) {
				continue;
			}
			$raw_value = sanitize_text_field( (string) $raw_value );
			if ( in_array( $raw_value, $allowed, true ) ) {
				$clean[] = $raw_value;
			}
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * Normalize a scalar choice field.
	 *
	 * @param mixed                $value Raw value.
	 * @param array<string, mixed> $field Field schema.
	 * @return string
	 */
	private function normalize_scalar_choice( mixed $value, array $field ): string {
		$value = sanitize_text_field( (string) $value );

		return in_array( $value, $this->allowed_option_values( $field ), true ) ? $value : '';
	}

	/**
	 * Get allowed values from a choice field schema.
	 *
	 * @param array<string, mixed> $field Field schema.
	 * @return array<int, string>
	 */
	private function allowed_option_values( array $field ): array {
		$options = is_array( $field['options'] ?? null ) ? $field['options'] : array();
		$allowed = array();

		foreach ( $options as $option ) {
			if ( is_array( $option ) ) {
				$allowed[] = (string) ( $option['value'] ?? '' );
			}
		}

		return array_values( array_filter( array_unique( $allowed ), static fn( string $value ): bool => '' !== $value ) );
	}
}

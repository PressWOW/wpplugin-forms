<?php
/**
 * Unified submission and multi-page response lifecycle service.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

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
use PressWOW\Forms\Services\Formulas\Field_Default_Resolver;
use PressWOW\Forms\Services\Formulas\Formula_Source_Validator;
use PressWOW\Forms\Services\Validation\Field_Validation;
use PressWOW\Forms\Services\Visibility\Visibility_Evaluator;
use PressWOW\Forms\Services\Visibility\Visibility_Result;

/**
 * Owns single-page submissions, multi-page draft responses, and terminal completion.
 */
final class Submission_Service {

	private const EFFECTIVE_SETTINGS_VERSION = '1';
	private const ABANDONMENT_RECEIPT_TTL    = 300;

	private Client_IP $client_ip;
	private Akismet_Service $akismet;
	private Settings_Repository $settings;
	private Action_Runner $action_runner;
	private Action_Resolver $action_resolver;
	private Embed_Settings_Resolver $embed_resolver;
	private Visibility_Evaluator $visibility_evaluator;
	private Submission_Rate_Limiter $rate_limiter;
	private Submission_Attempt_Meta $attempt_meta;
	private Draft_Retention $draft_retention;
	private Response_Schema_Snapshot $schema_snapshot;
	private Submission_Validator $validator;
	private ?Formula_Source_Validator $formula_validator = null;

	/**
	 * Single-slot pure cache avoiding redundant sha256/serialize snapshot re-verification within a request.
	 *
	 * @var array{raw: array<string, mixed>, verified: array{version:int,digest:string,size:int,schema:array<string,array<string,mixed>>,pages:array<int,array<string,mixed>>,blocks:array<int,array<string,mixed>>}}|null
	 */
	private ?array $verified_snapshot_cache = null;

	public function __construct(
		private Form_Schema_Parser $schema_parser,
		?Email_Service $email_service = null,
		?Client_IP $client_ip = null,
		?Akismet_Service $akismet = null,
		?Settings_Repository $settings = null,
		?Action_Runner $action_runner = null,
		?Action_Resolver $action_resolver = null,
		?Embed_Settings_Resolver $embed_resolver = null,
		?Field_Default_Resolver $default_resolver = null,
		?Visibility_Evaluator $visibility_evaluator = null,
		?Field_Validation $field_validation = null,
		?\Closure $validation_clock_factory = null,
		?Submission_Rate_Limiter $rate_limiter = null,
		?Submission_Attempt_Meta $attempt_meta = null,
		?Draft_Retention $draft_retention = null,
		?Response_Schema_Snapshot $schema_snapshot = null,
		?Submission_Validator $validator = null
	) {
		$this->client_ip = $client_ip ?? new Client_IP();
		$this->akismet   = $akismet ?? new Akismet_Service( $this->client_ip );
		$this->settings  = $settings ?? new Settings_Repository();

		if ( null === $action_runner || null === $action_resolver ) {
			$default_registry = Action_Type_Registry::default_frozen( $email_service ?? new Email_Service(), $this->settings );
			$action_runner    = $action_runner ?? new Action_Runner( $default_registry );
			$action_resolver  = $action_resolver ?? new Action_Resolver( $default_registry );
		}

		$this->action_runner        = $action_runner;
		$this->action_resolver      = $action_resolver;
		$this->embed_resolver       = $embed_resolver ?? new Embed_Settings_Resolver( $this->action_resolver );
		$this->visibility_evaluator = $visibility_evaluator ?? new Visibility_Evaluator( $this->schema_parser );
		$this->rate_limiter         = $rate_limiter ?? new Submission_Rate_Limiter( $this->client_ip );
		$this->attempt_meta         = $attempt_meta ?? new Submission_Attempt_Meta();
		$this->draft_retention      = $draft_retention ?? new Draft_Retention();
		$this->schema_snapshot      = $schema_snapshot ?? new Response_Schema_Snapshot( $this->schema_parser );
		$this->validator            = $validator ?? new Submission_Validator( $default_resolver, $field_validation, $validation_clock_factory );
	}

	public function validator(): Submission_Validator {
		return $this->validator;
	}

	/**
	 * @param array<int, array<string, mixed>>    $blocks
	 * @param array<string, array<string, mixed>> $schema
	 * @param array<string, mixed>                $values
	 * @param array<int, string>                  $touched_fields
	 */
	public function evaluate_visibility(
		array $blocks,
		array $schema,
		array $values = array(),
		array $touched_fields = array(),
		bool $use_authored_defaults = true
	): Visibility_Result {
		return $this->visibility_evaluator->evaluate_blocks( $blocks, $schema, $values, $touched_fields, array( $this->validator, 'normalize_field_value' ), $use_authored_defaults );
	}

	/**
	 * Return a completed direct result before consulting mutable form state.
	 *
	 * @param array<string, mixed> $values
	 * @param array<string, mixed> $sensitive
	 * @param array<int, string>   $touched_fields
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function replay_direct_request(
		string $attempt_id,
		int $form_id,
		int $source_id,
		string $embed_id,
		array $values,
		array $sensitive,
		array $touched_fields = array()
	): array|\WP_Error|null {
		$resolved = $this->resolve_attempt( $attempt_id );
		if ( null === $resolved || is_wp_error( $resolved ) || null === $resolved['post'] ) {
			return is_wp_error( $resolved ) ? $resolved : null;
		}

		$post     = $resolved['post'];
		$snapshot = $this->get_schema_snapshot( $post->ID );
		if ( is_wp_error( $snapshot ) ) {
			return $this->attempt_meta->inconsistent_error();
		}

		$allow_in_progress = 'completed' !== (string) get_post_meta( $post->ID, Meta_Keys::SUBMISSION_LIFECYCLE_STATE, true );

		return $this->replay_terminal_attempt( $post->ID, $snapshot, $values, $sensitive, $touched_fields, $form_id, $source_id, $embed_id, $allow_in_progress );
	}

	/**
	 * Store and finalize a single-page form submission.
	 *
	 * @param array<string, mixed>  $values
	 * @param array<int, string>    $touched_fields
	 * @param array<string, string> $spam_context
	 * @return array<string, mixed>|Silent_Submission_Result|\WP_Error
	 */
	public function submit(
		int $form_id,
		array $values,
		string $source_url,
		int $source_id = 0,
		string $embed_id = '',
		array $touched_fields = array(),
		?Sensitive_Values $sensitive_values = null,
		?Source_Provenance $provenance = null,
		?Verified_Render_Generation $render_generation = null,
		string $attempt_id = '',
		?Visibility_Result $visibility = null,
		array $spam_context = array()
	): array|Silent_Submission_Result|\WP_Error {
		unset( $provenance );

		$form = $this->get_published_form( $form_id );
		if ( is_wp_error( $form ) ) {
			return $form;
		}

		$render_snapshot = $render_generation?->snapshot;
		$blocks          = is_array( $render_snapshot ) ? $render_snapshot['blocks'] : $this->schema_parser->parse_form_blocks( $form_id );
		$pages           = is_array( $render_snapshot ) ? $render_snapshot['pages'] : $this->schema_parser->parse_pages_blocks( $blocks );
		if ( 1 < count( $pages ) ) {
			return $this->error( 'pwforms_direct_submission_requires_single_page', __( 'Use the response workflow to submit a multi-page form.', 'presswow-forms' ), 409 );
		}

		$schema = is_array( $render_snapshot ) ? $render_snapshot['schema'] : $this->schema_parser->parse_blocks( $blocks );
		$values = Sensitive_Values::safe_values( $values, $schema );
		if ( array() !== array_diff_key( $values, $schema ) ) {
			return $this->error( 'pwforms_unknown_fields', __( 'The submission contains unknown fields.', 'presswow-forms' ), 400 );
		}

		$visibility            ??= $this->evaluate_visibility( $blocks, $schema, $values, $touched_fields, false );
		$authoritative_sensitive = $sensitive_values?->rescope( $schema, $visibility->visible_field_keys() );
		$result                  = $this->validator->normalize_values( $values, $schema, $touched_fields, $visibility, null, null, $authoritative_sensitive?->values() ?? array() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$payload    = $result['payload'];
		$labels     = $result['labels'];
		$placement  = null !== $render_generation ? $render_generation->placement : $this->embed_resolver->resolve_placement( $form_id, $source_id, $embed_id, $source_url );
		$provenance = $placement->provenance;
		$details    = $provenance->details( current_time( 'mysql' ), null !== $render_generation ? $render_generation->locale : '' );
		$effective  = $placement->effective_settings;
		$plan       = $this->preflight_plan( $form_id, 0, $effective['actions'], $payload, $labels, $details, array_values( $schema ), $authoritative_sensitive?->preflight_labels() ?? array() );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		$resolved_attempt = $this->resolve_attempt( $attempt_id );
		if ( is_wp_error( $resolved_attempt ) ) {
			return $resolved_attempt;
		}
		$attempt_id   = null !== $resolved_attempt ? $resolved_attempt['id'] : '';
		$payload_hash = '';
		if ( null !== $resolved_attempt ) {
			$payload_hash = $this->attempt_meta->payload_hash( $payload, $authoritative_sensitive?->values() ?? array() );
			if ( $resolved_attempt['post'] instanceof \WP_Post ) {
				if ( ! $this->attempt_meta->matches( $resolved_attempt['post']->ID, $payload_hash, $form_id, $provenance->source_id, $provenance->embed_id ) ) {
					return $this->attempt_meta->conflict_error();
				}

				return $this->resume_direct_submission( $resolved_attempt['post'], $attempt_id, $plan, $payload, $labels, $effective, $authoritative_sensitive );
			}
		}

		$client_id = null;
		$blocked   = $this->guard_spam_and_rate_limit( $form_id, $payload, $labels, $spam_context, $visibility->filter_visible_values( $values ), (string) $effective['redirect_url'], $attempt_id, null, $client_id );
		if ( null !== $blocked ) {
			return $blocked;
		}

		$title = $this->submission_title( $form_id, $details->submitted_at );
		$meta  = $this->provenance_meta( $form_id, $provenance, $details->locale ) + array(
			Meta_Keys::SUBMISSION_PAYLOAD      => $payload,
			Meta_Keys::SUBMISSION_LABELS       => $labels,
			Meta_Keys::SUBMISSION_SUBMITTED_AT => $details->submitted_at,
		);
		if ( '' !== $attempt_id ) {
			$meta[ Meta_Keys::EFFECTIVE_SETTINGS ]         = $effective;
			$meta[ Meta_Keys::EFFECTIVE_SETTINGS_VERSION ] = self::EFFECTIVE_SETTINGS_VERSION;
			if ( is_array( $render_snapshot ) ) {
				$meta[ Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT ] = $render_snapshot;
			}
		}

		$submission_id = $this->create_submission_post(
			array(
				'post_title'   => wp_slash( $title ),
				'post_content' => wp_slash( Submission_Summary::build( $payload, $labels, $details, array() ) ),
			),
			$meta,
			$attempt_id,
			$payload_hash,
			$client_id,
			false
		);
		if ( is_wp_error( $submission_id ) ) {
			return $submission_id;
		}

		return $this->finalize_terminal( $submission_id, $provenance, $payload, $labels, $details, $effective, $plan, $authoritative_sensitive, $attempt_id, $title, true );
	}

	/**
	 * Replay a lost draft-create or terminal response from submission post meta.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function replay_initial_request( string $attempt_id, int $form_id, int $source_id, string $embed_id, ?string $payload_hash = null ): array|\WP_Error|null {
		$resolved = $this->resolve_attempt( $attempt_id );
		if ( null === $resolved || is_wp_error( $resolved ) || null === $resolved['post'] ) {
			return is_wp_error( $resolved ) ? $resolved : null;
		}

		return $this->replay_initial_post( $resolved['post'], $resolved['id'], $form_id, $source_id, $embed_id, $payload_hash );
	}

	/**
	 * Replay a completed multi-page response after the original HTTP result was lost.
	 *
	 * @param array<string, mixed> $raw_sensitive
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function replay_completion( int $response_id, string $token, array $raw_sensitive = array() ): array|\WP_Error|null {
		if ( '' === (string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_ATTEMPT_ID, true ) || 'publish' !== get_post_status( $response_id ) ) {
			return null;
		}
		$stored_token = (string) get_post_meta( $response_id, Meta_Keys::TOKEN, true );
		if ( '' === $token || '' === $stored_token || ! hash_equals( $stored_token, wp_hash( $token ) ) ) {
			return $this->error( 'pwforms_invalid_token', __( 'Invalid submission token.', 'presswow-forms' ), 403 );
		}

		$snapshot = $this->get_schema_snapshot( $response_id );
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}

		return $this->replay_terminal_attempt(
			$response_id,
			$snapshot,
			$this->get_payload( $response_id ),
			$raw_sensitive,
			$this->get_touched_fields( $response_id ),
			(int) get_post_meta( $response_id, Meta_Keys::SUBMISSION_FORM_ID, true ),
			(int) get_post_meta( $response_id, Meta_Keys::SUBMISSION_SOURCE_ID, true ),
			(string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_EMBED_ID, true ),
			false
		);
	}

	/**
	 * Create a new draft response with frozen schema snapshot and effective settings.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function create_draft(
		int $form_id,
		string $source_url,
		string $user_agent = '',
		string $ip_address = '',
		int $source_id = 0,
		string $embed_id = '',
		?Source_Provenance $provenance = null,
		?Verified_Render_Generation $render_generation = null,
		string $attempt_id = '',
		?string $payload_hash = null
	): array|\WP_Error {
		unset( $provenance );

		$resolved_attempt = $this->resolve_attempt( $attempt_id );
		if ( is_wp_error( $resolved_attempt ) ) {
			return $resolved_attempt;
		}
		if ( null !== $resolved_attempt && $resolved_attempt['post'] instanceof \WP_Post ) {
			return $this->replay_initial_post( $resolved_attempt['post'], $resolved_attempt['id'], $form_id, $source_id, $embed_id, $payload_hash );
		}
		$attempt_id = null !== $resolved_attempt ? $resolved_attempt['id'] : '';

		$form = $this->get_published_form( $form_id );
		if ( is_wp_error( $form ) ) {
			return $form;
		}

		$schema_snapshot    = null !== $render_generation ? $render_generation->snapshot : $this->schema_snapshot->capture( $form_id );
		$token              = '' !== $attempt_id ? $this->attempt_meta->token( $attempt_id ) : wp_generate_password( 32, false );
		$started_at         = current_time( 'mysql' );
		$placement          = null !== $render_generation ? $render_generation->placement : $this->embed_resolver->resolve_placement( $form_id, $source_id, $embed_id, $source_url );
		$provenance         = $placement->provenance;
		$effective_settings = $placement->effective_settings;
		if ( ! $this->is_valid_effective_settings( $effective_settings ) ) {
			return $this->persistence_error();
		}

		$preflight_payload   = array();
		$preflight_labels    = array();
		$preflight_sensitive = array();
		foreach ( $schema_snapshot['schema'] as $key => $field ) {
			$preflight_labels[ $key ] = (string) ( $field['label'] ?? $key );
			if ( Sensitive_Values::is_password_field( $field ) ) {
				$preflight_sensitive[ $key ] = $preflight_labels[ $key ];
			} else {
				$preflight_payload[ $key ] = true;
			}
		}
		$locale  = null !== $render_generation ? $render_generation->locale : '';
		$details = $provenance->details( $started_at, $locale );
		$plan    = $this->preflight_plan( $form_id, 0, $effective_settings['actions'], $preflight_payload, $preflight_labels, $details, array_values( $schema_snapshot['schema'] ), $preflight_sensitive );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		$meta        = $this->provenance_meta( $form_id, $provenance, $locale ) + array(
			Meta_Keys::TOKEN                      => wp_hash( $token ),
			Meta_Keys::STARTED_AT                 => $started_at,
			Meta_Keys::EXPIRES_AT                 => $this->draft_retention->new_expiry(),
			Meta_Keys::SUBMISSION_PAYLOAD         => array(),
			Meta_Keys::SUBMISSION_LABELS          => array(),
			Meta_Keys::TOUCHED_FIELDS             => array(),
			Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT   => $schema_snapshot,
			Meta_Keys::EFFECTIVE_SETTINGS         => $effective_settings,
			Meta_Keys::EFFECTIVE_SETTINGS_VERSION => self::EFFECTIVE_SETTINGS_VERSION,
		);
		$response_id = $this->create_submission_post(
			array( 'post_title' => wp_slash( $this->submission_title( $form_id, $started_at, true ) ) ),
			$meta,
			$attempt_id,
			'' !== $attempt_id ? $this->attempt_meta->payload_hash( array() ) : '',
			null,
			true
		);
		if ( is_wp_error( $response_id ) ) {
			return $response_id;
		}

		try {
			if ( '' !== $user_agent ) {
				update_post_meta( $response_id, Meta_Keys::USER_AGENT, wp_slash( sanitize_text_field( $user_agent ) ) );
			}
			if ( '' !== $ip_address ) {
				update_post_meta( $response_id, Meta_Keys::IP_HASH, wp_slash( wp_hash( $ip_address ) ) );
			}
		} catch ( \Throwable $throwable ) {
			$this->draft_retention->discard_failed_creation( $response_id );
			throw $throwable;
		}

		$result = array(
			'response_id' => $response_id,
			'token'       => $token,
		);
		if ( '' !== $attempt_id ) {
			$result['attempt_id'] = $attempt_id;
		}

		return $result;
	}

	/**
	 * Merge a page's sanitized values into a draft response.
	 *
	 * @param array<string, mixed>             $payload
	 * @param array<string, string>            $labels
	 * @param array<int, array<string, mixed>> $all_pages
	 * @param array<int, string>               $touched_fields
	 * @return array{payload: array<string, mixed>, labels: array<string, string>, touched: array<string, mixed>, history: array<int, int>, visibility: Visibility_Result, effective: array{actions: array<int, array<string, mixed>>, redirect_url: string, label_position: string}}|\WP_Error
	 */
	public function save_page(
		int $response_id,
		int $page_index,
		array $payload,
		array $labels,
		array $all_pages = array(),
		array $touched_fields = array(),
		?Visibility_Result $visibility = null
	): array|\WP_Error {
		unset( $all_pages );

		$loaded = $this->load_editable_draft( $response_id );
		if ( is_wp_error( $loaded ) ) {
			return $loaded;
		}

		$effective        = $loaded['effective'];
		$snapshot         = $loaded['snapshot'];
		$schema           = $snapshot['schema'];
		$pages            = $snapshot['pages'];
		$payload          = Sensitive_Values::safe_values( $payload, $schema );
		$labels           = array_intersect_key( $labels, $payload );
		$existing_payload = $loaded['payload'];

		$history       = $this->get_page_history( $response_id );
		$position      = array_search( $page_index, $history, true );
		$removed_pages = false !== $position ? array_slice( $history, $position + 1 ) : array();
		$history       = false !== $position ? array_slice( $history, 0, $position + 1 ) : array_merge( $history, array( $page_index ) );
		$removed_keys  = $this->field_keys_for_pages( $removed_pages, $pages );
		$page_keys     = $this->field_keys_for_pages( array( $page_index ), $pages );
		$page_keys     = array() !== $page_keys ? $page_keys : array_keys( $payload );
		$touched       = array_diff_key( $this->read_object_meta( $response_id, Meta_Keys::TOUCHED_FIELDS ), array_fill_keys( array_merge( $removed_keys, $page_keys ), true ) )
			+ array_fill_keys( array_intersect( $touched_fields, $page_keys ), true );

		$merged_payload = array_merge( Sensitive_Values::safe_values( $existing_payload, $schema ), $payload );
		$merged_labels  = array_merge( $this->get_labels( $response_id ), $labels );
		$touched_keys   = array_keys( $touched );
		if ( null === $visibility || array() !== $removed_pages ) {
			$visibility = $this->evaluate_visibility( $snapshot['blocks'], $schema, $merged_payload, $touched_keys, false );
		}

		if ( array() !== $removed_pages ) {
			$recalculated = $this->validator->normalize_values( $merged_payload, $schema, $touched_keys, $visibility );
			if ( is_wp_error( $recalculated ) ) {
				return $recalculated;
			}
			$changed = false;
			foreach ( $removed_keys as $key ) {
				if ( isset( $merged_payload[ $key ] ) && ! empty( $schema[ $key ]['calculated'] ) ) {
					$changed                = $changed || $merged_payload[ $key ] !== $recalculated['payload'][ $key ];
					$merged_payload[ $key ] = $recalculated['payload'][ $key ];
					$merged_labels[ $key ]  = $recalculated['labels'][ $key ];
				}
			}
			if ( $changed ) {
				$visibility = $this->evaluate_visibility( $snapshot['blocks'], $schema, $merged_payload, $touched_keys, false );
			}
		}

		$visible_fields = array_fill_keys( $visibility->visible_field_keys(), true );
		$visible_pages  = array_fill_keys( $visibility->visible_page_indexes(), true );
		$merged_payload = array_intersect_key( $merged_payload, $visible_fields );
		$merged_labels  = array_intersect_key( $merged_labels, $visible_fields );
		$touched        = array_intersect_key( $touched, $visible_fields );
		$history        = array_values( array_filter( $history, static fn( int $index ): bool => isset( $visible_pages[ $index ] ) ) );

		$persisted = $this->persist_meta_map(
			$response_id,
			array(
				Meta_Keys::SUBMISSION_PAYLOAD => $merged_payload,
				Meta_Keys::SUBMISSION_LABELS  => $merged_labels,
				Meta_Keys::TOUCHED_FIELDS     => $touched,
				Meta_Keys::PAGE_HISTORY       => $history,
				Meta_Keys::CURRENT_PAGE       => $page_index,
			)
		);
		$details   = $this->read_stored_provenance( $response_id, 0 )->details( (string) get_post_meta( $response_id, Meta_Keys::STARTED_AT, true ) );
		if ( ! $persisted || ! $this->rate_limiter->store_current_client_id( $response_id ) || ! $this->persist_summary( $response_id, Submission_Summary::build( $merged_payload, $merged_labels, $details, array() ) ) ) {
			return $this->persistence_error();
		}

		return array(
			'payload'    => $merged_payload,
			'labels'     => $merged_labels,
			'touched'    => $touched,
			'history'    => $history,
			'visibility' => $visibility,
			'effective'  => $effective,
		);
	}

	/**
	 * Validate, spam-check, and publish one multi-page draft response.
	 *
	 * @param array<string, string>     $spam_context
	 * @param array<string, mixed>|null $raw_values
	 * @return array<string, mixed>|Silent_Submission_Result|\WP_Error
	 */
	public function complete_response(
		int $response_id,
		array $spam_context = array(),
		?array $raw_values = null,
		?Sensitive_Values $sensitive_values = null,
		?Visibility_Result $visibility = null
	): array|Silent_Submission_Result|\WP_Error {
		$authoritative_sensitive = null;
		try {
			$loaded = $this->load_editable_draft( $response_id, true );
			if ( is_wp_error( $loaded ) ) {
				return $loaded;
			}

			$form_id        = $loaded['form_id'];
			$effective      = $loaded['effective'];
			$snapshot       = $loaded['snapshot'];
			$schema         = $snapshot['schema'];
			$history        = $this->get_page_history( $response_id );
			$payload        = Sensitive_Values::safe_values( $loaded['payload'], $schema );
			$stored_touched = $this->get_touched_fields( $response_id );
			$visibility   ??= $this->evaluate_visibility( $snapshot['blocks'], $schema, $payload, $stored_touched, false );
			if ( $history !== $visibility->visible_page_indexes() ) {
				return $this->error( 'pwforms_incomplete_response', __( 'Complete every form page before submitting.', 'presswow-forms' ), 409 );
			}

			$visible_keys            = $visibility->visible_field_keys();
			$payload                 = array_intersect_key( $payload, array_fill_keys( $visible_keys, true ) );
			$visible_touched         = array_values( array_intersect( $stored_touched, $visible_keys ) );
			$authoritative_sensitive = $sensitive_values?->rescope( $schema, $visible_keys );
			$normalized              = $this->validator->normalize_values( $payload, $schema, $visible_touched, $visibility, $raw_values, $this->validator->validation_clock(), $authoritative_sensitive?->values() ?? array() );
			if ( is_wp_error( $normalized ) ) {
				return $normalized;
			}

			$payload    = $normalized['payload'];
			$labels     = $normalized['labels'];
			$attempt_id = (string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_ATTEMPT_ID, true );
			if ( '' !== $attempt_id && ! $this->attempt_meta->finalize_payload_hash( $response_id, $this->attempt_meta->payload_hash( $payload, $authoritative_sensitive?->values() ?? array() ) ) ) {
				return $this->attempt_meta->conflict_error();
			}

			$provenance = $this->read_stored_provenance( $response_id, $form_id );
			$details    = $provenance->details( current_time( 'mysql' ), (string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_LOCALE, true ) );
			$plan       = $this->preflight_plan( $form_id, $response_id, $effective['actions'], $payload, $labels, $details, array_values( $schema ), $authoritative_sensitive?->preflight_labels() ?? array() );
			if ( is_wp_error( $plan ) ) {
				return $plan;
			}

			$blocked = $this->guard_spam_and_rate_limit( $form_id, $payload, $labels, $spam_context, $payload, (string) $effective['redirect_url'], $attempt_id, $response_id );
			if ( null !== $blocked ) {
				return $blocked;
			}

			$persisted = $this->persist_meta_map(
				$response_id,
				array(
					Meta_Keys::SUBMISSION_PAYLOAD      => $payload,
					Meta_Keys::SUBMISSION_LABELS       => $labels,
					Meta_Keys::TOUCHED_FIELDS          => array_fill_keys( $normalized['touched'], true ),
					Meta_Keys::PAGE_HISTORY            => $history,
					Meta_Keys::SUBMISSION_SUBMITTED_AT => $details->submitted_at,
				)
			);
			if ( ! $persisted ) {
				return $this->persistence_error();
			}

			return $this->finalize_terminal( $response_id, $provenance, $payload, $labels, $details, $effective, $plan, $authoritative_sensitive, $attempt_id, $this->submission_title( $form_id, $details->submitted_at ), false, true );
		} finally {
			$authoritative_sensitive?->close();
		}
	}

	/** Permanently erase an abandoned draft and record a best-effort replay receipt. */
	public function abandon_response( int $response_id, string $token ): true|\WP_Error {
		if ( $this->abandonment_receipt( $response_id, $token, false ) ) {
			return true;
		}
		$authorization = $this->authorize_token( $response_id, $token );
		if ( is_wp_error( $authorization ) ) {
			return $authorization;
		}

		clean_post_cache( $response_id );
		$post = $this->get_response( $response_id );
		if ( null === $post || 'draft' !== $post->post_status ) {
			return $this->error( 'pwforms_response_not_editable', __( 'This submission can no longer be changed.', 'presswow-forms' ), 409 );
		}
		if ( $this->erase_draft_verified( $response_id ) ) {
			$this->abandonment_receipt( $response_id, $token, true );
			return true;
		}

		return $this->error( 'pwforms_abandonment_failed', __( 'The saved draft could not be erased. Your form has not been reset.', 'presswow-forms' ), 500 );
	}

	public function get_response( int $response_id ): ?\WP_Post {
		$post = get_post( $response_id );

		return $post instanceof \WP_Post && Submission_Post_Type::POST_TYPE === $post->post_type ? $post : null;
	}

	public function authorize_token( int $response_id, string $token ): true|\WP_Error {
		$stored = (string) get_post_meta( $response_id, Meta_Keys::TOKEN, true );
		if ( '' === $stored || '' === $token || ! hash_equals( $stored, wp_hash( $token ) ) ) {
			return $this->error( 'pwforms_invalid_token', __( 'Invalid submission token.', 'presswow-forms' ), 403 );
		}

		return $this->draft_retention->expiry_error( $response_id ) ?? true;
	}

	/** @return array{version:int,digest:string,size:int,schema:array<string,array<string,mixed>>,pages:array<int,array<string,mixed>>,blocks:array<int,array<string,mixed>>}|\WP_Error */
	public function get_schema_snapshot( int $response_id ): array|\WP_Error {
		$stored = get_post_meta( $response_id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, true );
		if ( ! is_array( $stored ) ) {
			return $this->schema_snapshot->unavailable_error();
		}
		if ( null !== $this->verified_snapshot_cache && $stored === $this->verified_snapshot_cache['raw'] ) {
			return $this->verified_snapshot_cache['verified'];
		}

		$verified = $this->schema_snapshot->verify( $stored );
		if ( ! is_wp_error( $verified ) ) {
			$this->verified_snapshot_cache = array(
				'raw'      => $stored,
				'verified' => $verified,
			);
		}

		return $verified;
	}

	/** @return array{actions: array<int, array<string, mixed>>, redirect_url: string, label_position: string}|\WP_Error */
	public function get_effective_settings( int $response_id ): array|\WP_Error {
		$frozen = self::EFFECTIVE_SETTINGS_VERSION === get_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS_VERSION, true )
			? get_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS, true )
			: null;

		return $this->is_valid_effective_settings( $frozen )
			? $frozen
			: $this->error( 'pwforms_response_settings_unavailable', __( 'The saved form settings are unavailable. Reload the page and start again.', 'presswow-forms' ), 409, array( 'restart_required' => true ) );
	}

	/** @return array<string, mixed> */
	public function get_payload( int $response_id ): array {
		return $this->read_object_meta( $response_id, Meta_Keys::SUBMISSION_PAYLOAD );
	}

	/** @return array<string, string> */
	public function get_labels( int $response_id ): array {
		return $this->read_object_meta( $response_id, Meta_Keys::SUBMISSION_LABELS );
	}

	/** @return array<int, string> */
	public function get_touched_fields( int $response_id ): array {
		return array_keys( array_filter( $this->read_object_meta( $response_id, Meta_Keys::TOUCHED_FIELDS ), static fn( mixed $value ): bool => true === $value || 1 === $value || '1' === $value ) );
	}

	/** @return array<int, int> */
	public function get_page_history( int $response_id ): array {
		return array_values( array_map( 'intval', $this->read_object_meta( $response_id, Meta_Keys::PAGE_HISTORY ) ) );
	}

	/**
	 * Build the request-scoped Password channel from authoritative form state.
	 *
	 * @param array<string, mixed>                     $ordinary_values
	 * @param array<string, mixed>                     $raw_sensitive
	 * @param array<int, string>|null                  $allowed_keys
	 * @param array<string, array<string, mixed>>|null $schema
	 * @param array<int, array<string, mixed>>|null    $blocks
	 * @param array<int, array<string, mixed>>|null    $pages
	 */
	public function sensitive_values_for_form(
		int $form_id,
		array $ordinary_values,
		array $raw_sensitive,
		?array $allowed_keys = null,
		?array $schema = null,
		?array $blocks = null,
		?array $pages = null
	): Sensitive_Values|\WP_Error {
		if ( null === $blocks && ( null === $schema || ( null === $allowed_keys && null === $pages ) ) ) {
			$blocks = get_post( $form_id ) instanceof \WP_Post ? $this->schema_parser->parse_form_blocks( $form_id ) : array();
		}
		$schema ??= $this->schema_parser->parse_blocks( $blocks ?? array() );
		$safe     = Sensitive_Values::safe_values( $ordinary_values, $schema );
		if ( null === $allowed_keys ) {
			$pages ??= $this->schema_parser->parse_pages_blocks( $blocks ?? array() );
			if ( 1 < count( $pages ) ) {
				return $this->error( 'pwforms_direct_submission_requires_single_page', __( 'Use the response workflow to submit a multi-page form.', 'presswow-forms' ), 409 );
			}
			$allowed_keys = $this->evaluate_visibility( $blocks ?? array(), $schema, $safe, array(), false )->visible_field_keys();
		}

		return Sensitive_Values::from_request( $raw_sensitive, $schema, $allowed_keys );
	}

	/**
	 * @param array<string, mixed>  $payload
	 * @param array<string, string> $labels
	 * @param array<string, string> $context
	 */
	public function is_payload_spam( array $payload, array $labels, array $context = array() ): bool {
		if ( is_user_logged_in() || ! $this->settings->is_akismet_enabled() || ! $this->akismet->is_available() ) {
			return false;
		}
		$contact = $this->extract_contact_data( $payload, $labels );

		return array() !== $contact && $this->akismet->is_spam( $contact, $this->resolve_spam_context( $context ) );
	}

	/**
	 * @param array<string, mixed>  $payload
	 * @param array<string, string> $labels
	 * @return array<string, string>
	 */
	public function extract_contact_data( array $payload, array $labels ): array {
		$contact = array();
		foreach ( $payload as $key => $value ) {
			if ( ! is_string( $value ) || '' === $value ) {
				continue;
			}
			$label = strtolower( $labels[ $key ] ?? $key );
			if ( ! isset( $contact['email'] ) && is_email( $value ) ) {
				$contact['email'] = $value;
			} elseif ( ! isset( $contact['name'] ) && str_contains( $label, 'name' ) ) {
				$contact['name'] = $value;
			} elseif ( str_contains( $label, 'phone' ) ) {
				$contact['phone'] = $value;
			} elseif ( str_contains( $label, 'company' ) ) {
				$contact['company'] = $value;
			} elseif ( ! isset( $contact['message'] ) ) {
				$contact['message'] = $value;
			}
		}

		return isset( $contact['email'] ) ? $contact : array();
	}

	/**
	 * Run effective actions and persist their final submission state.
	 *
	 * @param array<int, array<string, mixed>>|Action_Plan $actions
	 */
	public function run_actions(
		array|Action_Plan $actions,
		Action_Context $context,
		?Submission_Details $details = null,
		?Sensitive_Values $sensitive_fields = null,
		?callable $continuation_guard = null
	): Action_Results {
		$results        = $actions instanceof Action_Plan
			? $this->action_runner->run_plan( $actions, $context, $sensitive_fields, $continuation_guard )
			: $this->action_runner->run_all( $actions, $context, $sensitive_fields, $this->schema_parser->describe_form( $context->form_id ) );
		$final_fields   = $results->final_fields();
		$final_payload  = $final_fields->payload();
		$stored_results = $results->to_storage();

		$meta_persisted    = $this->persist_meta_map(
			$context->submission_id,
			array(
				Meta_Keys::SUBMISSION_FINAL_PAYLOAD  => $final_payload,
				Meta_Keys::SUBMISSION_FINAL_LABELS   => $final_fields->labels(),
				Meta_Keys::SUBMISSION_ACTION_RESULTS => $stored_results,
			)
		);
		$details         ??= new Submission_Details(
			$context->source_url,
			(string) get_post_meta( $context->submission_id, Meta_Keys::SUBMISSION_SUBMITTED_AT, true ),
			(string) get_post_meta( $context->submission_id, Meta_Keys::SUBMISSION_PAGE_TITLE, true ),
			(string) get_post_meta( $context->submission_id, Meta_Keys::SUBMISSION_SOURCE_URL, true ),
			(string) get_post_meta( $context->submission_id, Meta_Keys::SUBMISSION_LOCALE, true )
		);
		$summary_persisted = $this->persist_summary( $context->submission_id, Submission_Summary::build( $context->payload, $context->labels, $details, $stored_results ) );
		if ( ! $meta_persisted || ! $summary_persisted ) {
			return $results;
		}

		try {
			/**
			 * Fires after action outputs and results have been persisted.
			 *
			 * @param int                  $submission_id Submission ID.
			 * @param int                  $form_id       Form ID.
			 * @param array<string, mixed> $payload       Immutable submitted values.
			 * @param array<string, mixed> $final_payload Final accumulated values.
			 * @param Action_Results       $results       Ordered action results and final fields.
			 */
			do_action( 'pwforms_actions_completed', $context->submission_id, $context->form_id, $context->payload, $final_payload, $results );
		} catch ( \Throwable ) {
			return $results;
		}

		return $results;
	}

	/** @param array<string, mixed> $field */
	public function normalize_field_value( mixed $value, array $field ): mixed {
		return $this->validator->normalize_field_value( $value, $field );
	}

	/**
	 * @param array<int, array<string, mixed>> $actions
	 * @param array<string, mixed>             $payload
	 * @param array<string, string>            $labels
	 * @param array<int, array<string, mixed>> $descriptors
	 * @param array<string, string>            $sensitive_labels
	 */
	private function preflight_plan( int $form_id, int $submission_id, array $actions, array $payload, array $labels, Submission_Details $details, array $descriptors, array $sensitive_labels ): Action_Plan|\WP_Error {
		$plan = $this->action_runner->preflight( $actions, new Action_Context( $form_id, $submission_id, $payload, $labels, $details->source_url, $details ), $descriptors, $sensitive_labels );

		return $plan->blocking_error instanceof \WP_Error ? $plan->blocking_error : $plan;
	}

	/**
	 * @param array<string, mixed>  $payload
	 * @param array<string, string> $labels
	 * @param array<string, string> $spam_context
	 * @param array<string, mixed>  $spam_hook_values
	 */
	private function guard_spam_and_rate_limit(
		int $form_id,
		array $payload,
		array $labels,
		array $spam_context,
		array $spam_hook_values,
		string $redirect_url,
		string $attempt_id,
		?int $existing_draft_id = null,
		?string &$client_id = null
	): Silent_Submission_Result|\WP_Error|null {
		if ( $this->is_payload_spam( $payload, $labels, $spam_context ) ) {
			if ( null !== $existing_draft_id && ! $this->erase_draft_verified( $existing_draft_id ) ) {
				return $this->persistence_error();
			}
			$this->fire_safe_observer( 'pwforms_spam_detected', 0, 'spam_hook_exception', $form_id, $spam_hook_values, $this->resolve_spam_context( $spam_context ) );
			return new Silent_Submission_Result( $redirect_url, $attempt_id );
		}

		$client_id = $this->rate_limiter->current_client_id();
		if ( null !== $existing_draft_id && ! $this->rate_limiter->store_current_client_id( $existing_draft_id ) ) {
			return $this->persistence_error();
		}
		if ( null !== $client_id && $this->rate_limiter->is_limited( $client_id ) ) {
			return null !== $existing_draft_id && ! $this->erase_draft_verified( $existing_draft_id )
				? $this->persistence_error()
				: new Silent_Submission_Result( $redirect_url, $attempt_id );
		}

		return null;
	}

	/** @return array{id: string, post: \WP_Post|null}|\WP_Error|null */
	private function resolve_attempt( string $attempt_id ): array|\WP_Error|null {
		$attempt_id = trim( $attempt_id );
		if ( '' === $attempt_id ) {
			return null;
		}
		$validated = $this->attempt_meta->validate( $attempt_id );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}
		$post = $this->attempt_meta->find( $validated );

		return is_wp_error( $post ) ? $post : array(
			'id'   => $validated,
			'post' => $post,
		);
	}

	/** @return array<string, mixed>|\WP_Error|null */
	private function stored_public_result( int $post_id ): array|\WP_Error|null {
		$result = $this->attempt_meta->public_result( $post_id );
		if ( null !== $result ) {
			$this->attempt_meta->scrub_terminal_settings( $post_id );
		}

		return $result;
	}

	/** @return array<string, mixed>|\WP_Error */
	private function replay_initial_post( \WP_Post $post, string $attempt_id, int $form_id, int $source_id, string $embed_id, ?string $payload_hash ): array|\WP_Error {
		$matched = null !== $payload_hash
			? $this->attempt_meta->matches( $post->ID, $payload_hash, $form_id, $source_id, $embed_id )
			: (
				$form_id === (int) get_post_meta( $post->ID, Meta_Keys::SUBMISSION_FORM_ID, true ) // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Request context is the authoritative expected value.
				&& $source_id === (int) get_post_meta( $post->ID, Meta_Keys::SUBMISSION_SOURCE_ID, true ) // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Request context is the authoritative expected value.
				&& hash_equals( $embed_id, (string) get_post_meta( $post->ID, Meta_Keys::SUBMISSION_EMBED_ID, true ) )
			);
		if ( ! $matched ) {
			return $this->attempt_meta->conflict_error();
		}

		$terminal = $this->stored_public_result( $post->ID );
		if ( null !== $terminal ) {
			return $terminal;
		}

		return 'draft' === $post->post_status
			? array(
				'response_id' => $post->ID,
				'token'       => $this->attempt_meta->token( $attempt_id ),
				'attempt_id'  => $attempt_id,
			)
			: $this->attempt_meta->inconsistent_error();
	}

	/**
	 * @param array{version:int,digest:string,size:int,schema:array<string,array<string,mixed>>,pages:array<int,array<string,mixed>>,blocks:array<int,array<string,mixed>>} $snapshot
	 * @param array<string, mixed> $values
	 * @param array<string, mixed> $raw_sensitive
	 * @param array<int, string>   $touched_fields
	 * @return array<string, mixed>|\WP_Error|null
	 */
	private function replay_terminal_attempt(
		int $post_id,
		array $snapshot,
		array $values,
		array $raw_sensitive,
		array $touched_fields,
		int $form_id,
		int $source_id,
		string $embed_id,
		bool $allow_in_progress
	): array|\WP_Error|null {
		$safe_values = Sensitive_Values::safe_values( $values, $snapshot['schema'] );
		$visibility  = $this->evaluate_visibility( $snapshot['blocks'], $snapshot['schema'], $safe_values, $touched_fields, false );
		$secrets     = Sensitive_Values::from_request( $raw_sensitive, $snapshot['schema'], $visibility->visible_field_keys() );
		if ( is_wp_error( $secrets ) ) {
			return $secrets;
		}

		try {
			$normalized = $this->validator->normalize_values( $safe_values, $snapshot['schema'], $touched_fields, $visibility, null, null, $secrets->values() );
			if ( is_wp_error( $normalized ) ) {
				return $normalized;
			}
			$payload_hash = $this->attempt_meta->payload_hash( $normalized['payload'], $secrets->values() );
		} finally {
			$secrets->close();
		}

		if ( ! $this->attempt_meta->matches( $post_id, $payload_hash, $form_id, $source_id, $embed_id ) ) {
			return $this->attempt_meta->conflict_error();
		}
		$result = $this->stored_public_result( $post_id );

		return null !== $result ? $result : ( $allow_in_progress ? null : $this->attempt_meta->inconsistent_error() );
	}

	/**
	 * Resume an interrupted direct submission through the canonical finalizer.
	 *
	 * @param array<string, mixed>                                                                         $payload
	 * @param array<string, string>                                                                        $labels
	 * @param array{actions: array<int, array<string, mixed>>, redirect_url: string, label_position: string} $effective
	 * @return array<string, mixed>|Silent_Submission_Result|\WP_Error
	 */
	private function resume_direct_submission(
		\WP_Post $post,
		string $attempt_id,
		Action_Plan $plan,
		array $payload,
		array $labels,
		array $effective,
		?Sensitive_Values $sensitive
	): array|Silent_Submission_Result|\WP_Error {
		$submission_id = $post->ID;
		$stored_result = $this->stored_public_result( $submission_id );
		if ( null !== $stored_result ) {
			return $stored_result;
		}
		if ( Submission_Post_Type::POST_TYPE !== $post->post_type || ! in_array( $post->post_status, array( 'draft', 'publish' ), true ) ) {
			return $this->attempt_meta->inconsistent_error();
		}
		if (
			get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, true ) !== $payload
			|| get_post_meta( $submission_id, Meta_Keys::SUBMISSION_LABELS, true ) !== $labels
			|| get_post_meta( $submission_id, Meta_Keys::EFFECTIVE_SETTINGS, true ) !== $effective
		) {
			return $this->attempt_meta->conflict_error();
		}

		if ( 'draft' === $post->post_status ) {
			$client_id = $this->rate_limiter->current_client_id();
			if ( null !== $client_id && $this->rate_limiter->is_limited( $client_id ) ) {
				$this->draft_retention->discard_failed_creation( $submission_id );
				return new Silent_Submission_Result( (string) $effective['redirect_url'], $attempt_id );
			}
			if ( ! $this->rate_limiter->store_current_client_id( $submission_id ) ) {
				return $this->persistence_error();
			}
		}

		$provenance = $this->read_stored_provenance( $submission_id, (int) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_FORM_ID, true ) );
		$details    = $provenance->details( (string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_SUBMITTED_AT, true ), (string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_LOCALE, true ) );

		return $this->finalize_terminal( $submission_id, $provenance, $payload, $labels, $details, $effective, $plan, $sensitive, $attempt_id, $post->post_title, false );
	}

	/**
	 * Execute the single canonical terminal completion state machine.
	 *
	 * @param array<string, mixed>                                                                         $payload
	 * @param array<string, string>                                                                        $labels
	 * @param array{actions: array<int, array<string, mixed>>, redirect_url: string, label_position: string} $effective
	 * @return array<string, mixed>|\WP_Error
	 */
	private function finalize_terminal(
		int $submission_id,
		Source_Provenance $provenance,
		array $payload,
		array $labels,
		Submission_Details $details,
		array $effective,
		Action_Plan $plan,
		?Sensitive_Values $sensitive,
		string $attempt_id,
		string $title,
		bool $discard_on_pre_publish_failure,
		bool $is_draft_response = false
	): array|\WP_Error {
		$form_id                 = $provenance->form_id;
		$has_frozen_settings     = $is_draft_response || '' !== $attempt_id;
		$projection              = new Terminal_Submission_Projection( $submission_id, $form_id, $provenance, $payload, $labels, $details, $has_frozen_settings ? $effective : null, $title, $has_frozen_settings ? self::EFFECTIVE_SETTINGS_VERSION : null );
		$post_status             = (string) get_post_status( $submission_id );
		$state                   = '' !== $attempt_id ? (string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_LIFECYCLE_STATE, true ) : 'draft';
		$verified_before_actions = false;

		if ( 'draft' === $post_status || ( 'publish' === $post_status && 'draft' === $state ) ) {
			$was_draft = 'draft' === $post_status;
			if ( $was_draft ) {
				$post_data = array(
					'ID'          => $submission_id,
					'post_status' => 'publish',
				);
				if ( $is_draft_response ) {
					$post_data['post_title']   = wp_slash( $title );
					$post_data['post_content'] = wp_slash( Submission_Summary::build( $payload, $labels, $details, array() ) );
				}
				if ( ! $this->update_post_verified( $submission_id, $post_data, static fn( \WP_Post $post ): bool => 'publish' === $post->post_status, true ) ) {
					if ( $discard_on_pre_publish_failure ) {
						$this->draft_retention->discard_failed_creation( $submission_id );
					}
					return $this->persistence_error();
				}
				if ( $is_draft_response && '' === $attempt_id ) {
					delete_post_meta( $submission_id, Meta_Keys::TOKEN );
					if ( metadata_exists( 'post', $submission_id, Meta_Keys::TOKEN ) ) {
						return $this->persistence_error();
					}
				}
			}

			if ( ! $projection->matches_before_actions() ) {
				if ( $was_draft && $discard_on_pre_publish_failure ) {
					$this->draft_retention->discard_failed_creation( $submission_id );
				}
				return $this->persistence_error();
			}
			if ( ! $this->transition_state( $submission_id, $attempt_id, 'stored' ) ) {
				return $this->persistence_error();
			}
			$verified_before_actions = true;
			$state                   = 'stored';
		}

		if ( 'stored' === $state ) {
			$has_observer = false !== has_action( 'pwforms_submission_stored' ) || false !== has_action( 'all' );
			$this->fire_safe_observer( 'pwforms_submission_stored', $submission_id, 'stored_hook_exception', $submission_id, $form_id, $payload );
			if ( ( ( $has_observer || ! $verified_before_actions ) && ! $projection->matches_before_actions() ) || ! $this->transition_state( $submission_id, $attempt_id, 'hooked' ) ) {
				return $this->persistence_error();
			}
			$state = 'hooked';
		}

		$action_results = null;
		if ( 'hooked' === $state && '' !== $attempt_id && metadata_exists( 'post', $submission_id, Meta_Keys::SUBMISSION_ACTION_RESULTS ) ) {
			if ( ! $this->transition_state( $submission_id, $attempt_id, 'actions_completed' ) ) {
				return $this->persistence_error();
			}
			$state = 'actions_completed';
		}
		if ( 'hooked' === $state ) {
			try {
				$action_results = $this->run_actions( $plan, new Action_Context( $form_id, $submission_id, $payload, $labels, $details->source_url, $details ), $details, $sensitive, array( $projection, 'matches_before_actions' ) );
			} catch ( \RuntimeException ) {
				return $this->persistence_error();
			}
			if ( $action_results->blocking_error() instanceof \WP_Error ) {
				$error = $action_results->blocking_error();
				return ( '' !== $attempt_id && ! $this->complete_attempt_result( $submission_id, $error ) ) ? $this->persistence_error() : $error;
			}
			if ( ! $projection->matches_after_actions( $action_results ) || ! $this->transition_state( $submission_id, $attempt_id, 'actions_completed' ) ) {
				return $this->persistence_error();
			}
			$state = 'actions_completed';
		}

		if ( 'actions_completed' !== $state ) {
			return $this->attempt_meta->inconsistent_error();
		}

		$response = array(
			'success'      => true,
			'confirmation' => array( 'redirect_url' => (string) $effective['redirect_url'] ),
		);
		if ( '' !== $attempt_id ) {
			$response['attempt_id'] = $attempt_id;
		}

		$has_response_filter = false !== has_filter( 'pwforms_submission_success_response' ) || false !== has_action( 'all' );
		/**
		 * Filter a successful submission response.
		 *
		 * @param array<string, mixed> $response      Response payload.
		 * @param int                  $submission_id Submission ID.
		 * @param int                  $form_id       Form ID.
		 */
		$filtered = apply_filters( 'pwforms_submission_success_response', $response, $submission_id, $form_id );
		if ( ! is_array( $filtered ) || ( $has_response_filter && $action_results instanceof Action_Results && ! $projection->matches_after_actions( $action_results ) ) ) {
			return $this->persistence_error();
		}

		return ( '' !== $attempt_id && ! $this->complete_attempt_result( $submission_id, $filtered ) ) ? $this->persistence_error() : $filtered;
	}

	/**
	 * Insert a draft submission post, attach attempt identity, and persist all required meta atomically.
	 *
	 * @param array<string, mixed> $post_data
	 * @param array<string, mixed> $meta
	 */
	private function create_submission_post(
		array $post_data,
		array $meta,
		string $attempt_id,
		string $payload_hash,
		?string $client_id,
		bool $is_draft
	): int|\WP_Error {
		$post_id = 0;
		try {
			$inserted = wp_insert_post(
				$post_data + array(
					'post_type'   => Submission_Post_Type::POST_TYPE,
					'post_status' => 'draft',
				),
				true
			);
			if ( is_wp_error( $inserted ) ) {
				return $inserted;
			}
			$post_id = (int) $inserted;

			if ( '' !== $attempt_id ) {
				if ( ! $this->attempt_meta->attach( $post_id, $attempt_id, $payload_hash, 'draft' ) ) {
					$this->draft_retention->discard_failed_creation( $post_id );
					return $this->persistence_error();
				}
				$winner = $this->attempt_meta->find( $attempt_id );
				if ( is_wp_error( $winner ) || ! $winner instanceof \WP_Post || $winner->ID !== $post_id ) {
					$this->draft_retention->discard_failed_creation( $post_id );
					return is_wp_error( $winner ) ? $winner : $this->attempt_meta->inconsistent_error();
				}
			}

			$client_ok = $is_draft
				? $this->rate_limiter->store_current_client_id( $post_id )
				: ( null === $client_id || $this->rate_limiter->store_client_id( $post_id, $client_id ) );
			if ( ! $client_ok || ! $this->persist_meta_map( $post_id, $meta ) || ( $is_draft && is_wp_error( $this->get_schema_snapshot( $post_id ) ) ) ) {
				$this->draft_retention->discard_failed_creation( $post_id );
				return $this->persistence_error();
			}

			return $post_id;
		} catch ( \Throwable $throwable ) {
			if ( 0 < $post_id ) {
				$this->draft_retention->discard_failed_creation( $post_id );
			}
			throw $throwable;
		}
	}

	/**
	 * Load and validate an editable draft's settings, snapshot, and stored payload.
	 *
	 * @return array{form_id: int, effective: array{actions: array<int, array<string, mixed>>, redirect_url: string, label_position: string}, snapshot: array{version:int,digest:string,size:int,schema:array<string,array<string,mixed>>,pages:array<int,array<string,mixed>>,blocks:array<int,array<string,mixed>>}, payload: array<string, mixed>}|\WP_Error
	 */
	private function load_editable_draft( int $response_id, bool $require_published_form = false ): array|\WP_Error {
		clean_post_cache( $response_id );
		$expiry_error = $this->draft_retention->expiry_error( $response_id );
		if ( $expiry_error instanceof \WP_Error ) {
			return $expiry_error;
		}
		if ( 'draft' !== get_post_status( $response_id ) ) {
			return $this->error( 'pwforms_response_not_editable', __( 'This submission can no longer be changed.', 'presswow-forms' ), 409 );
		}

		$effective = $this->get_effective_settings( $response_id );
		if ( is_wp_error( $effective ) ) {
			return $effective;
		}

		$form_id = $require_published_form ? (int) get_post_meta( $response_id, Meta_Keys::SUBMISSION_FORM_ID, true ) : 0;
		if ( $require_published_form ) {
			$form = $this->get_published_form( $form_id );
			if ( is_wp_error( $form ) ) {
				return $form;
			}
		}

		$snapshot = $this->get_schema_snapshot( $response_id );
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}

		$payload = $this->get_payload( $response_id );
		if ( array() !== array_diff_key( $payload, $snapshot['schema'] ) ) {
			return $this->error( 'pwforms_response_schema_mismatch', __( 'This saved response does not match its form version. Your answers are preserved; please restart the form.', 'presswow-forms' ), 409 );
		}

		return array(
			'form_id'   => $form_id,
			'effective' => $effective,
			'snapshot'  => $snapshot,
			'payload'   => $payload,
		);
	}

	private function transition_state( int $submission_id, string $attempt_id, string $state ): bool {
		return '' === $attempt_id || $this->attempt_meta->set_state( $submission_id, $state );
	}

	/** @param array<string, mixed>|\WP_Error $result */
	private function complete_attempt_result( int $submission_id, array|\WP_Error $result ): bool {
		return $this->attempt_meta->store_public_result( $submission_id, $result )
			&& $this->attempt_meta->set_state( $submission_id, 'completed' )
			&& $this->attempt_meta->scrub_terminal_settings( $submission_id );
	}

	/**
	 * Persist a batch of post meta keys and verify them in a single cached read pass.
	 *
	 * @param array<string, mixed> $meta
	 */
	private function persist_meta_map( int $post_id, array $meta ): bool {
		foreach ( $meta as $meta_key => $value ) {
			try {
				update_post_meta( $post_id, $meta_key, is_string( $value ) || is_array( $value ) ? wp_slash( $value ) : $value );
			} catch ( \Throwable ) {
				wp_cache_delete( $post_id, 'post_meta' );
			}
		}

		try {
			foreach ( $meta as $meta_key => $value ) {
				if ( ! metadata_exists( 'post', $post_id, $meta_key ) ) {
					return false;
				}
				$stored = get_post_meta( $post_id, $meta_key, true );
				if ( is_array( $value ) ? $stored !== $value : (string) $stored !== (string) $value ) {
					return false;
				}
			}
		} catch ( \Throwable ) {
			return false;
		}

		return true;
	}

	private function persist_summary( int $submission_id, string $summary ): bool {
		return $this->update_post_verified(
			$submission_id,
			array(
				'ID'           => $submission_id,
				'post_content' => wp_slash( $summary ),
			),
			static fn( \WP_Post $post ): bool => $post->post_content === $summary
		);
	}

	/**
	 * @param array<string, mixed>     $post_data
	 * @param callable(\WP_Post): bool $check
	 */
	private function update_post_verified( int $post_id, array $post_data, callable $check, bool $fail_on_wp_error = false ): bool {
		try {
			$updated = wp_update_post( $post_data, true );
			if ( $fail_on_wp_error && is_wp_error( $updated ) ) {
				return false;
			}
		} catch ( \Throwable ) {
			clean_post_cache( $post_id );
		}

		try {
			clean_post_cache( $post_id );
			$post = get_post( $post_id );

			return $post instanceof \WP_Post && $check( $post );
		} catch ( \Throwable ) {
			return false;
		}
	}

	private function fire_safe_observer( string $hook, int $submission_id, string $failure_reason, mixed ...$args ): void {
		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Callers pass literal `pwforms_*` hook names.
			do_action( $hook, ...array_values( $args ) );
		} catch ( \Throwable ) {
			try {
				do_action( 'pwforms_submission_observer_failed', $submission_id, $failure_reason );
			} catch ( \Throwable ) {
				return;
			}
		}
	}

	private function erase_draft_verified( int $response_id ): bool {
		if ( ! $this->draft_retention->erase_unaccepted_draft( $response_id ) ) {
			return false;
		}
		clean_post_cache( $response_id );

		return null === get_post( $response_id );
	}

	private function get_published_form( int $form_id ): \WP_Post|\WP_Error {
		$form = get_post( $form_id );

		return $form instanceof \WP_Post && Form_Post_Type::POST_TYPE === $form->post_type && 'publish' === $form->post_status
			? $form
			: $this->error( 'pwforms_invalid_form', __( 'The requested form is not available.', 'presswow-forms' ), 404 );
	}

	/** @return array<string, mixed> */
	private function provenance_meta( int $form_id, Source_Provenance $provenance, string $locale ): array {
		$meta = array(
			Meta_Keys::SUBMISSION_FORM_ID    => $form_id,
			Meta_Keys::SUBMISSION_SOURCE_ID  => $provenance->source_id,
			Meta_Keys::SUBMISSION_EMBED_ID   => $provenance->embed_id,
			Meta_Keys::SUBMISSION_PAGE_URL   => $provenance->page_url,
			Meta_Keys::SUBMISSION_PAGE_TITLE => $provenance->page_title,
			Meta_Keys::SUBMISSION_SOURCE_URL => $provenance->reported_url,
		);
		if ( '' !== $locale ) {
			$meta[ Meta_Keys::SUBMISSION_LOCALE ] = $locale;
		}

		return $meta;
	}

	private function read_stored_provenance( int $submission_id, int $form_id ): Source_Provenance {
		return new Source_Provenance(
			$form_id,
			(int) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_SOURCE_ID, true ),
			(string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_EMBED_ID, true ),
			(string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAGE_URL, true ),
			(string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAGE_TITLE, true ),
			(string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_SOURCE_URL, true )
		);
	}

	private function submission_title( int $form_id, string $timestamp, bool $draft = false ): string {
		$format = $draft
			/* translators: 1: Form title, 2: Date/time. */
			? __( 'Draft submission: %1$s - %2$s', 'presswow-forms' )
			/* translators: 1: Form title, 2: Date/time. */
			: __( 'Submission: %1$s - %2$s', 'presswow-forms' );

		return sprintf( $format, get_the_title( $form_id ), $timestamp );
	}

	/**
	 * @param array<string, string> $overrides
	 * @return array<string, string>
	 */
	private function resolve_spam_context( array $overrides = array() ): array {
		return array_merge(
			array(
				'ip_address' => $this->client_ip->get(),
				'user_agent' => isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
				'referrer'   => isset( $_SERVER['HTTP_REFERER'] ) && is_string( $_SERVER['HTTP_REFERER'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '',
				'permalink'  => get_home_url(),
			),
			array_filter( $overrides, static fn( string $value ): bool => '' !== $value )
		);
	}

	/**
	 * @param array<int, int>                  $page_indices
	 * @param array<int, array<string, mixed>> $pages
	 * @return array<int, string>
	 */
	private function field_keys_for_pages( array $page_indices, array $pages ): array {
		if ( array() === $page_indices ) {
			return array();
		}
		$wanted = array_fill_keys( $page_indices, true );
		$keys   = array();
		foreach ( $pages as $page ) {
			if ( isset( $wanted[ (int) ( $page['index'] ?? -1 ) ] ) ) {
				foreach ( (array) ( $page['field_keys'] ?? array() ) as $key ) {
					$keys[] = (string) $key;
				}
			}
		}

		return $keys;
	}

	private function is_valid_effective_settings( mixed $settings ): bool {
		if (
			! is_array( $settings ) || 3 !== count( $settings )
			|| ! isset( $settings['actions'], $settings['redirect_url'], $settings['label_position'] )
			|| ! is_array( $settings['actions'] ) || ! array_is_list( $settings['actions'] )
			|| count( $settings['actions'] ) > Action_Resolver::MAX_ACTIONS
			|| ! is_string( $settings['redirect_url'] ) || ! is_string( $settings['label_position'] )
			|| ! in_array( $settings['label_position'], array( 'left', 'top', 'inside' ), true )
		) {
			return false;
		}

		$ids = array();
		foreach ( $settings['actions'] as $action ) {
			if (
				! is_array( $action ) || 4 !== count( $action )
				|| ! isset( $action['id'], $action['type'], $action['requirement'], $action['settings'] )
				|| ! is_string( $action['id'] ) || ! is_string( $action['type'] ) || ! is_string( $action['requirement'] )
				|| ! Action_Resolver::is_exact_settings( $action['settings'] )
				|| 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]*$/', $action['type'] )
			) {
				return false;
			}
			$id       = $action['id'];
			$lower_id = strtolower( $id );
			if ( ! hash_equals( $id, trim( $id ) ) || ! wp_is_uuid( $lower_id ) || isset( $ids[ $lower_id ] ) ) {
				return false;
			}
			if ( '' !== $action['requirement'] ) {
				$this->formula_validator ??= new Formula_Source_Validator();
				$requirement               = $this->formula_validator->validate_expression( $action['requirement'] );
				if ( ! $requirement->success || ! is_string( $requirement->value ) || ! hash_equals( $requirement->value, $action['requirement'] ) ) {
					return false;
				}
			}
			$ids[ $lower_id ] = true;
		}

		return true;
	}

	private function abandonment_receipt( int $response_id, string $token, bool $store ): bool {
		if ( '' === $token ) {
			return false;
		}
		$key = 'pwforms_abandoned_' . hash_hmac( 'sha256', $response_id . "\0" . $token, wp_salt( 'auth' ) );
		try {
			if ( ! $store ) {
				return false !== get_transient( $key );
			}
			if ( (bool) apply_filters( 'pwforms_store_abandonment_receipt', true, $response_id ) ) {
				set_transient( $key, 1, self::ABANDONMENT_RECEIPT_TTL );
			}

			return true;
		} catch ( \Throwable ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Best-effort cache failure must not escape after PII erasure.
			error_log( sprintf( 'PressWOW Forms could not use an abandonment replay receipt for response %d.', $response_id ) );
			return false;
		}
	}

	/** @return array<string, mixed> */
	private function read_object_meta( int $response_id, string $meta_key ): array {
		$value = get_post_meta( $response_id, $meta_key, true );

		return is_array( $value ) ? $value : array();
	}

	private function persistence_error(): \WP_Error {
		return $this->error( 'pwforms_submission_persistence_failed', __( 'The submission could not be saved.', 'presswow-forms' ), 500 );
	}

	/** @param array<string, mixed> $extra */
	private function error( string $code, string $message, int $status = 400, array $extra = array() ): \WP_Error {
		return new \WP_Error( $code, $message, array( 'status' => $status ) + $extra );
	}
}

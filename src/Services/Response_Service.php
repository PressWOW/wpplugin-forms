<?php
/**
 * Response (draft submission) service.
 *
 * Owns the unified lazy-draft lifecycle for PressWOW Forms: create a draft,
 * persist each page's values, and complete (publish + email). Mirrors
 * questionnaire's Response_Service, adapted to the Forms submission CPT and its
 * payload/labels meta shape.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Formulas\Formula_Source_Validator;
use PressWOW\Forms\Services\Visibility\Visibility_Evaluator;
use PressWOW\Forms\Services\Visibility\Visibility_Result;

/**
 * Handles draft creation, per-page persistence, and completion.
 */
final class Response_Service {
	/** Current frozen effective-settings persistence contract. */
	private const EFFECTIVE_SETTINGS_VERSION = '1';

	/** Short replay window for an already completed abandonment request. */
	private const ABANDONMENT_RECEIPT_TTL = 300;

	private Response_Schema_Snapshot $schema_snapshot;

	/**
	 * Constructor.
	 *
	 * The `$email` parameter is retained only for back-compat wiring (named
	 * `email:` arg in Plugin.php); emails now run through the action layer via
	 * `$submission`, so the service no longer holds an Email_Service reference.
	 *
	 * @param Email_Service                $email          Unused; kept for back-compat constructor shape.
	 * @param Submission_Service           $submission     Confirmation/spam + action-execution helpers shared with the single-shot path.
	 * @param Form_Schema_Parser           $parser         Form schema and page parser.
	 * @param Field_Page_Validator         $validator      Shared field validation rules.
	 * @param Embed_Settings_Resolver|null $embed_resolver Tamper-safe per-embed override resolver (WX-3). Lazily built when omitted.
	 */
	public function __construct(
		Email_Service $email,
		private Submission_Service $submission,
		private Form_Schema_Parser $parser,
		Field_Page_Validator $validator,
		private ?Embed_Settings_Resolver $embed_resolver = null,
		private ?Visibility_Evaluator $visibility_evaluator = null,
		private ?Draft_Retention $draft_retention = null,
		?Response_Schema_Snapshot $schema_snapshot = null,
		private ?Submission_Attempt_Meta $attempt_meta = null,
		private ?Submission_Rate_Limiter $rate_limiter = null
	) {
		unset( $email, $validator );

		$this->embed_resolver       = $this->embed_resolver ?? new Embed_Settings_Resolver();
		$this->visibility_evaluator = $this->visibility_evaluator ?? new Visibility_Evaluator( $this->parser );
		$this->draft_retention      = $this->draft_retention ?? new Draft_Retention();
		$this->schema_snapshot      = $schema_snapshot ?? new Response_Schema_Snapshot( $this->parser );
		$this->attempt_meta         = $this->attempt_meta ?? new Submission_Attempt_Meta();
		$this->rate_limiter         = $this->rate_limiter ?? new Submission_Rate_Limiter();
	}

	/**
	 * Replay a lost draft-create or terminal response from submission post meta.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function replay_initial_request( string $attempt_id, int $form_id, int $source_id, string $embed_id, ?string $payload_hash = null ): array|\WP_Error|null {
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
		if (
			$form_id !== (int) get_post_meta( $post->ID, Meta_Keys::SUBMISSION_FORM_ID, true ) // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Request context is the authoritative expected value.
			|| $source_id !== (int) get_post_meta( $post->ID, Meta_Keys::SUBMISSION_SOURCE_ID, true ) // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Request context is the authoritative expected value.
			|| ! hash_equals( $embed_id, (string) get_post_meta( $post->ID, Meta_Keys::SUBMISSION_EMBED_ID, true ) )
		) {
			return $this->attempt_meta->conflict_error();
		}
		if ( null !== $payload_hash && ! $this->attempt_meta->matches( $post->ID, $payload_hash, $form_id, $source_id, $embed_id ) ) {
			return $this->attempt_meta->conflict_error();
		}
		$terminal = $this->attempt_meta->public_result( $post->ID );
		if ( null !== $terminal ) {
			$this->attempt_meta->scrub_terminal_settings( $post->ID );
			return $terminal;
		}
		if ( 'draft' !== $post->post_status ) {
			return $this->attempt_meta->inconsistent_error();
		}
		return array(
			'response_id' => $post->ID,
			'token'       => $this->attempt_meta->token( $validated ),
			'attempt_id'  => $validated,
		);
	}

	/**
	 * Validate a terminal attempt token before the controller reads frozen data.
	 */
	public function authorize_completion_replay( int $response_id, string $token ): ?\WP_Error {
		$attempt_id = (string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_ATTEMPT_ID, true );
		if ( '' === $attempt_id || 'publish' !== get_post_status( $response_id ) ) {
			return null;
		}
		$stored_token = (string) get_post_meta( $response_id, Meta_Keys::TOKEN, true );
		return '' === $token || '' === $stored_token || ! hash_equals( $stored_token, wp_hash( $token ) )
			? $this->invalid_token_error()
			: null;
	}

	/**
	 * Replay a completed response after the original HTTP result was lost.
	 *
	 * @param array<string, mixed> $raw_sensitive Resubmitted Password values.
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function replay_completion( int $response_id, string $token, array $raw_sensitive = array() ): array|\WP_Error|null {
		$attempt_id = (string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_ATTEMPT_ID, true );
		if ( '' === $attempt_id || 'publish' !== get_post_status( $response_id ) ) {
			return null;
		}
		$authorization = $this->authorize_completion_replay( $response_id, $token );
		if ( $authorization instanceof \WP_Error ) {
			return $authorization;
		}
		$snapshot = $this->get_schema_snapshot( $response_id );
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}
		$payload    = Sensitive_Values::safe_values( $this->get_payload( $response_id ), $snapshot['schema'] );
		$visibility = $this->visibility_evaluator->evaluate_blocks( $snapshot['blocks'], $snapshot['schema'], $payload, $this->get_touched_fields( $response_id ), array( $this->submission, 'normalize_field_value' ), false );
		$sensitive  = Sensitive_Values::from_request( $raw_sensitive, $snapshot['schema'], $visibility->visible_field_keys() );
		if ( is_wp_error( $sensitive ) ) {
			return $sensitive;
		}
		try {
			$normalized = $this->submission->normalize_accumulated_values(
				$payload,
				$snapshot['schema'],
				$this->get_touched_fields( $response_id ),
				$visibility,
				null,
				null,
				$sensitive->values()
			);
			if ( is_wp_error( $normalized ) ) {
				return $normalized;
			}
			$payload = $normalized['payload'];
			$matches = $this->attempt_meta->matches(
				$response_id,
				$this->attempt_meta->payload_hash( $payload, $sensitive->values() ),
				(int) get_post_meta( $response_id, Meta_Keys::SUBMISSION_FORM_ID, true ),
				(int) get_post_meta( $response_id, Meta_Keys::SUBMISSION_SOURCE_ID, true ),
				(string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_EMBED_ID, true )
			);
		} finally {
			$sensitive->close();
		}
		if ( ! $matches ) {
			return $this->attempt_meta->conflict_error();
		}
		$result = $this->attempt_meta->public_result( $response_id );
		if ( null !== $result ) {
			$this->attempt_meta->scrub_terminal_settings( $response_id );
			return $result;
		}
		return $this->attempt_meta->inconsistent_error();
	}

	/**
	 * Create a new draft submission and return its id + plaintext token.
	 *
	 * The plaintext token is returned to the caller once; only its `wp_hash` is
	 * stored, validated later with hash_equals (mirrors questionnaire).
	 *
	 * The tamper-safe EFFECTIVE settings (actions + redirect + label position) are
	 * resolved HERE, once, from trusted host-post content via the embed resolver,
	 * and FROZEN onto the draft as private (non-REST) meta. The later token-guarded
	 * `complete()` reads only that frozen meta — it carries no source_id/embed_id,
	 * so a replayed completion can never swap in different settings (WX-3 §7.6).
	 *
	 * @param int    $form_id    Form post ID.
	 * @param string $source_url Source URL.
	 * @param string $user_agent Request user agent.
	 * @param string $ip_address Client IP (hashed for storage).
	 * @param int    $source_id  Host post ID the embed lives on (WX-3, non-secret). 0 = none.
	 * @param string $embed_id   Persisted embed UUID on the host (WX-3). '' = none.
	 * @param Source_Provenance|null $provenance Controller-resolved source provenance.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function create_draft( int $form_id, string $source_url, string $user_agent = '', string $ip_address = '', int $source_id = 0, string $embed_id = '', ?Source_Provenance $provenance = null, ?Verified_Render_Generation $render_generation = null, string $attempt_id = '', ?string $payload_hash = null ): array|\WP_Error {
		$attempt_id = trim( $attempt_id );
		if ( '' !== $attempt_id ) {
			$validated_attempt = $this->attempt_meta->validate( $attempt_id );
			if ( is_wp_error( $validated_attempt ) ) {
				return $validated_attempt;
			}
			$attempt_id = $validated_attempt;
			$existing   = $this->replay_initial_request( $attempt_id, $form_id, $source_id, $embed_id, $payload_hash );
			if ( null !== $existing ) {
				return $existing;
			}
		}
		$form = get_post( $form_id );
		if ( ! $form instanceof \WP_Post || Form_Post_Type::POST_TYPE !== $form->post_type || 'publish' !== $form->post_status ) {
			throw new \InvalidArgumentException( esc_html__( 'The requested form is not available.', 'presswow-forms' ) );
		}
		$schema_snapshot = null !== $render_generation ? $render_generation->snapshot : $this->schema_snapshot->capture( $form_id );
		$token           = '' !== $attempt_id ? $this->attempt_meta->token( $attempt_id ) : wp_generate_password( 32, false );
		$started_at      = current_time( 'mysql' );

		// Resolve every immutable draft authority before creating the draft.
		unset( $provenance );
		$placement          = null !== $render_generation ? $render_generation->placement : $this->embed_resolver->resolve_placement( $form_id, $source_id, $embed_id, $source_url );
		$provenance         = $placement->provenance;
		$effective_settings = $placement->effective_settings;
		if ( ! $this->is_valid_effective_settings( $effective_settings, true ) ) {
			throw new \RuntimeException( esc_html__( 'The saved form response could not be created.', 'presswow-forms' ) );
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
		$plan    = $this->submission->preflight_actions(
			$effective_settings['actions'],
			new Action_Context( $form_id, 0, $preflight_payload, $preflight_labels, $details->source_url, $details ),
			array_values( $schema_snapshot['schema'] ),
			$preflight_sensitive
		);
		if ( $plan->blocking_error instanceof \WP_Error ) {
			throw new \RuntimeException( esc_html( $plan->blocking_error->get_error_message() ) );
		}

		try {

			$response_id = wp_insert_post(
				array(
					'post_type'   => Submission_Post_Type::POST_TYPE,
					'post_status' => 'draft',
					'post_title'  => wp_slash(
						sprintf(
							/* translators: 1: Form title, 2: Date/time. */
							__( 'Draft submission: %1$s - %2$s', 'presswow-forms' ),
							get_the_title( $form_id ),
							$started_at
						)
					),
				),
				true
			);

			if ( is_wp_error( $response_id ) ) {
				throw new \RuntimeException( esc_html( $response_id->get_error_message() ) );
			}

			$response_id = (int) $response_id;
			if ( '' !== $attempt_id && ! $this->attempt_meta->attach( $response_id, $attempt_id, $this->attempt_meta->payload_hash( array() ), 'draft' ) ) {
				throw new \RuntimeException( esc_html__( 'The saved form response could not be created.', 'presswow-forms' ) );
			}
			if ( ! $this->rate_limiter->store_current_client_id( $response_id ) ) {
				throw new \RuntimeException( esc_html__( 'The saved form response could not be created.', 'presswow-forms' ) );
			}

			update_post_meta( $response_id, Meta_Keys::SUBMISSION_FORM_ID, $form_id );
			update_post_meta( $response_id, Meta_Keys::SUBMISSION_SOURCE_ID, $provenance->source_id );
			update_post_meta( $response_id, Meta_Keys::SUBMISSION_EMBED_ID, wp_slash( $provenance->embed_id ) );
			update_post_meta( $response_id, Meta_Keys::SUBMISSION_PAGE_URL, wp_slash( $provenance->page_url ) );
			update_post_meta( $response_id, Meta_Keys::SUBMISSION_PAGE_TITLE, wp_slash( $provenance->page_title ) );
			$token_hash = wp_hash( $token );
			update_post_meta( $response_id, Meta_Keys::TOKEN, wp_slash( $token_hash ) );
			update_post_meta( $response_id, Meta_Keys::STARTED_AT, wp_slash( $started_at ) );
			if ( '' !== $locale ) {
				update_post_meta( $response_id, Meta_Keys::SUBMISSION_LOCALE, wp_slash( $locale ) );
			}
			if (
				(int) get_post_meta( $response_id, Meta_Keys::SUBMISSION_FORM_ID, true ) !== $form_id
				|| (int) get_post_meta( $response_id, Meta_Keys::SUBMISSION_SOURCE_ID, true ) !== $provenance->source_id
				|| (string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_EMBED_ID, true ) !== $provenance->embed_id
				|| (string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAGE_URL, true ) !== $provenance->page_url
				|| (string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAGE_TITLE, true ) !== $provenance->page_title
				|| (string) get_post_meta( $response_id, Meta_Keys::TOKEN, true ) !== $token_hash
				|| (string) get_post_meta( $response_id, Meta_Keys::STARTED_AT, true ) !== $started_at
				|| ( '' !== $locale && (string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_LOCALE, true ) !== $locale )
			) {
				throw new \RuntimeException( esc_html__( 'The saved form response could not be created.', 'presswow-forms' ) );
			}
			if ( '' !== $attempt_id ) {
				$winner = $this->attempt_meta->find( $attempt_id );
				if ( is_wp_error( $winner ) || ! $winner instanceof \WP_Post || $winner->ID !== $response_id ) {
					throw new \RuntimeException( esc_html__( 'The saved form response could not be resumed safely.', 'presswow-forms' ) );
				}
			}
			$expires_at = $this->draft_retention->new_expiry();
			update_post_meta( $response_id, Meta_Keys::EXPIRES_AT, $expires_at );
			if ( (int) get_post_meta( $response_id, Meta_Keys::EXPIRES_AT, true ) !== $expires_at ) {
				throw new \RuntimeException( esc_html__( 'The saved form response could not be created.', 'presswow-forms' ) );
			}
			update_post_meta( $response_id, Meta_Keys::SUBMISSION_SOURCE_URL, wp_slash( $provenance->reported_url ) );
			update_post_meta( $response_id, Meta_Keys::SUBMISSION_PAYLOAD, array() );
			update_post_meta( $response_id, Meta_Keys::SUBMISSION_LABELS, array() );
			update_post_meta( $response_id, Meta_Keys::TOUCHED_FIELDS, array() );
			if (
				(string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_SOURCE_URL, true ) !== $provenance->reported_url
				|| get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAYLOAD, true ) !== array()
				|| get_post_meta( $response_id, Meta_Keys::SUBMISSION_LABELS, true ) !== array()
				|| get_post_meta( $response_id, Meta_Keys::TOUCHED_FIELDS, true ) !== array()
			) {
				throw new \RuntimeException( esc_html__( 'The saved form response could not be created.', 'presswow-forms' ) );
			}
			update_post_meta( $response_id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, wp_slash( $schema_snapshot ) );
			if ( $this->get_schema_snapshot( $response_id ) instanceof \WP_Error ) {
				throw new \RuntimeException( esc_html__( 'The saved form response could not be created.', 'presswow-forms' ) );
			}

			// Freeze the tamper-safe effective settings on the draft (WX-3 §7.6). This
			// is the ONLY point source_id/embed_id influence the multi-page flow; the
			// frozen blob is private (NOT show_in_rest) and read back at complete().
			update_post_meta(
				$response_id,
				Meta_Keys::EFFECTIVE_SETTINGS,
				wp_slash( $effective_settings )
			);
			if (
			! metadata_exists( 'post', $response_id, Meta_Keys::EFFECTIVE_SETTINGS )
			|| get_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS, true ) !== $effective_settings
			) {
				throw new \RuntimeException( esc_html__( 'The saved form response could not be created.', 'presswow-forms' ) );
			}
			update_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS_VERSION, self::EFFECTIVE_SETTINGS_VERSION );
			if (
			! metadata_exists( 'post', $response_id, Meta_Keys::EFFECTIVE_SETTINGS_VERSION )
			|| self::EFFECTIVE_SETTINGS_VERSION !== get_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS_VERSION, true )
			) {
				throw new \RuntimeException( esc_html__( 'The saved form response could not be created.', 'presswow-forms' ) );
			}

			if ( '' !== $user_agent ) {
				update_post_meta( $response_id, Meta_Keys::USER_AGENT, wp_slash( sanitize_text_field( $user_agent ) ) );
			}
			if ( '' !== $ip_address ) {
				update_post_meta( $response_id, Meta_Keys::IP_HASH, wp_slash( wp_hash( $ip_address ) ) );
			}

			$result = array(
				'response_id' => $response_id,
				'token'       => $token,
			);
			if ( '' !== $attempt_id ) {
				$result['attempt_id'] = $attempt_id;
			}
			return $result;
		} catch ( \Throwable $throwable ) {
			if ( isset( $response_id ) && is_int( $response_id ) ) {
				$this->draft_retention->discard_failed_creation( $response_id );
			}
			throw $throwable;
		}
	}

	/**
	 * Validate a response token against the stored hash.
	 *
	 * @param int    $response_id Response post ID.
	 * @param string $token       Plaintext token from the request header.
	 * @return bool
	 */
	public function validate_token( int $response_id, string $token ): bool {
		return true === $this->authorize_token( $response_id, $token );
	}

	/**
	 * Read and integrity-check the private generation pinned to a response.
	 *
	 * @return array{version:int,digest:string,size:int,schema:array<string,array<string,mixed>>,pages:array<int,array<string,mixed>>,blocks:array<int,array<string,mixed>>}|\WP_Error
	 */
	public function get_schema_snapshot( int $response_id ): array|\WP_Error {
		if ( metadata_exists( 'post', $response_id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT ) ) {
			$stored = get_post_meta( $response_id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, true );

			return is_array( $stored )
				? $this->schema_snapshot->verify( $stored )
				: $this->schema_snapshot->unavailable_error();
		}
		return $this->migrate_legacy_schema_snapshot( $response_id );
	}

	/**
	 * Establish authority for a pre-snapshot draft exactly once.
	 *
	 * Migration is safe only while the live form is demonstrably unchanged since
	 * the draft began and all accepted projections fit that generation without
	 * intersection or relabelling. Ambiguity leaves every draft value untouched.
	 *
	 * @return array{version:int,digest:string,size:int,schema:array<string,array<string,mixed>>,pages:array<int,array<string,mixed>>,blocks:array<int,array<string,mixed>>}|\WP_Error
	 */
	private function migrate_legacy_schema_snapshot( int $response_id ): array|\WP_Error {
		if ( metadata_exists( 'post', $response_id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT ) ) {
			$stored = get_post_meta( $response_id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, true );

			return is_array( $stored )
				? $this->schema_snapshot->verify( $stored )
				: $this->schema_snapshot->unavailable_error();
		}

		$response        = get_post( $response_id );
		$form_id         = (int) get_post_meta( $response_id, Meta_Keys::SUBMISSION_FORM_ID, true );
		$form_generation = $this->read_form_generation( $form_id );
		if (
			! $response instanceof \WP_Post
			|| Submission_Post_Type::POST_TYPE !== $response->post_type
			|| ! in_array( $response->post_status, array( 'draft', 'pending' ), true )
			|| null === $form_generation
			|| Form_Post_Type::POST_TYPE !== $form_generation['post_type']
			|| 'publish' !== $form_generation['post_status']
		) {
			return $this->schema_snapshot->unavailable_error();
		}

		$started_at = (string) get_post_meta( $response_id, Meta_Keys::STARTED_AT, true );
		$started    = strtotime( $started_at );
		$modified   = strtotime( $form_generation['post_modified'] );
		if ( false === $started || false === $modified || $modified >= $started ) {
			return $this->schema_snapshot->unavailable_error();
		}

		try {
			$projected_content  = $this->parser->get_form_content( $form_id );
			$snapshot           = $this->schema_snapshot->capture_content( $projected_content );
			$current_projection = $this->parser->get_form_content( $form_id );
		} catch ( \RuntimeException ) {
			return $this->schema_snapshot->unavailable_error();
		}
		$current_generation = $this->read_form_generation( $form_id );
		if (
			$form_generation !== $current_generation
			|| $projected_content !== $current_projection
		) {
			return $this->schema_snapshot->unavailable_error();
		}
		$schema  = $snapshot['schema'];
		$payload = $this->read_object_meta( $response_id, Meta_Keys::SUBMISSION_PAYLOAD );
		$labels  = $this->read_object_meta( $response_id, Meta_Keys::SUBMISSION_LABELS );
		$touched = $this->read_object_meta( $response_id, Meta_Keys::TOUCHED_FIELDS );
		$history = $this->get_page_history( $response_id );
		if (
			array() !== array_diff( array_keys( $payload ), array_keys( $schema ) )
			|| array() !== array_diff( array_keys( $labels ), array_keys( $schema ) )
			|| array() !== array_diff( array_keys( $touched ), array_keys( $schema ) )
		) {
			return $this->schema_snapshot->unavailable_error();
		}
		foreach ( $labels as $key => $label ) {
			if ( (string) ( $schema[ $key ]['label'] ?? '' ) !== (string) $label ) {
				return $this->schema_snapshot->unavailable_error();
			}
		}
		$page_indexes = array_map( static fn( array $page ): int => (int) ( $page['index'] ?? -1 ), $snapshot['pages'] );
		if ( array() !== array_diff( $history, $page_indexes ) ) {
			return $this->schema_snapshot->unavailable_error();
		}

		if ( ! add_post_meta( $response_id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, wp_slash( $snapshot ), true ) ) {
			$winner = get_post_meta( $response_id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, true );
			if ( ! is_array( $winner ) ) {
				return $this->schema_snapshot->unavailable_error();
			}

			return $this->schema_snapshot->verify( $winner );
		}

		return $this->schema_snapshot->verify( get_post_meta( $response_id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, true ) );
	}

	/**
	 * Read the exact persisted form authority for legacy migration.
	 *
	 * @return array{ID:string,post_type:string,post_status:string,post_modified:string,post_modified_gmt:string,post_content:string}|null
	 */
	private function read_form_generation( int $form_id ): ?array {
		clean_post_cache( $form_id );
		$post = get_post( $form_id );
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}

		return array(
			'ID'                => (string) $post->ID,
			'post_type'         => $post->post_type,
			'post_status'       => $post->post_status,
			'post_modified'     => $post->post_modified,
			'post_modified_gmt' => $post->post_modified_gmt,
			'post_content'      => $post->post_content,
		);
	}

	/** Validate the bearer hash and the authoritative draft lifetime. */
	public function authorize_token( int $response_id, string $token ): true|\WP_Error {
		$stored = (string) get_post_meta( $response_id, Meta_Keys::TOKEN, true );
		if ( '' === $stored || '' === $token || ! hash_equals( $stored, wp_hash( $token ) ) ) {
			return $this->invalid_token_error();
		}

		return $this->draft_retention->expiry_error( $response_id ) ?? true;
	}

	/**
	 * Permanently erase an abandoned draft and retain only a short-lived,
	 * one-way-keyed replay receipt.
	 *
	 * WordPress post deletion and transient/object-cache writes are not one atomic
	 * storage operation, so successful erasure is authoritative and receipt
	 * persistence is deliberately best-effort. A receipt failure must never turn
	 * confirmed erasure into a misleading failure response.
	 */
	public function abandon( int $response_id, string $token ): true|\WP_Error {
		if ( $this->has_abandonment_receipt( $response_id, $token ) ) {
			return true;
		}

		$authorization = $this->authorize_token( $response_id, $token );
		if ( is_wp_error( $authorization ) ) {
			return $authorization;
		}

		clean_post_cache( $response_id );
		$post = get_post( $response_id );
		if ( ! $post instanceof \WP_Post || Submission_Post_Type::POST_TYPE !== $post->post_type || 'draft' !== $post->post_status ) {
			return $this->not_editable_error();
		}

		if ( $this->draft_retention->erase_unaccepted_draft( $response_id ) ) {
			clean_post_cache( $response_id );
			if ( null !== get_post( $response_id ) ) {
				return new \WP_Error(
					'pwforms_abandonment_failed',
					__( 'The saved draft could not be erased. Your form has not been reset.', 'presswow-forms' ),
					array( 'status' => 500 )
				);
			}
			$this->remember_abandonment( $response_id, $token );
			return true;
		}

		return new \WP_Error(
			'pwforms_abandonment_failed',
			__( 'The saved draft could not be erased. Your form has not been reset.', 'presswow-forms' ),
			array( 'status' => 500 )
		);
	}

	/** Invalid bearer-token response shared by token checks. */
	private function invalid_token_error(): \WP_Error {
		return new \WP_Error(
			'pwforms_invalid_token',
			__( 'Invalid submission token.', 'presswow-forms' ),
			array( 'status' => 403 )
		);
	}

	/** Build a non-enumerable option key without storing the bearer token. */
	private function abandonment_receipt_key( int $response_id, string $token ): string {
		$digest = hash_hmac( 'sha256', $response_id . "\0" . $token, wp_salt( 'auth' ) );

		return 'pwforms_abandoned_' . $digest;
	}

	/** Check a WordPress-expiring abandonment-only replay receipt. */
	private function has_abandonment_receipt( int $response_id, string $token ): bool {
		if ( '' === $token ) {
			return false;
		}

		try {
			return false !== get_transient( $this->abandonment_receipt_key( $response_id, $token ) );
		} catch ( \Throwable $throwable ) {
			$this->log_abandonment_receipt_failure( $response_id, $throwable );
			return false;
		}
	}

	/**
	 * Persist a replay receipt without changing the already-confirmed deletion
	 * outcome. The filter is a narrow fault-injection seam for cache-mode tests.
	 */
	private function remember_abandonment( int $response_id, string $token ): void {
		try {
			/**
			 * Filter whether the best-effort abandonment receipt should be stored.
			 *
			 * @param bool $store       Whether to attempt receipt storage.
			 * @param int  $response_id Erased response ID.
			 */
			$store = (bool) apply_filters( 'pwforms_store_abandonment_receipt', true, $response_id );
			if ( ! $store ) {
				return;
			}

			set_transient(
				$this->abandonment_receipt_key( $response_id, $token ),
				1,
				self::ABANDONMENT_RECEIPT_TTL
			);
		} catch ( \Throwable $throwable ) {
			$this->log_abandonment_receipt_failure( $response_id, $throwable );
		}
	}

	/** Log only bounded context; cache exceptions may contain sensitive details. */
	private function log_abandonment_receipt_failure( int $response_id, \Throwable $throwable ): void {
		unset( $throwable );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Best-effort cache failure must not escape after PII erasure.
		error_log( sprintf( 'PressWOW Forms could not use an abandonment replay receipt for response %d.', $response_id ) );
	}

	/**
	 * Merge a page's sanitized values into the draft payload/labels.
	 *
	 * Values merge by field key, so a completed multi-page submission's
	 * `_pwforms_payload` is indistinguishable from a single-shot one. Tracks the
	 * current page and updates visited history. Rewinding history does not itself
	 * invalidate forward answers; the authoritative visibility pass below prunes
	 * only fields whose pages actually leave the recalculated route.
	 *
	 * @param int                   $response_id Response post ID.
	 * @param int                   $page_index  Page index just saved.
	 * @param array<string, mixed>  $payload     Sanitized page values keyed by field key.
	 * @param array<string, string> $labels      Field labels for the page.
	 * @param array<int, array<string, mixed>> $all_pages All pages (for history pruning).
	 * @param array<int, string>               $touched_fields Calculated fields touched on this page.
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
		unset( $visibility );
		clean_post_cache( $response_id );
		$expiry_error = $this->draft_retention->expiry_error( $response_id );
		if ( $expiry_error instanceof \WP_Error ) {
			return $expiry_error;
		}
		if ( 'draft' !== get_post_status( $response_id ) ) {
			return $this->not_editable_error();
		}
		$form_id   = (int) get_post_meta( $response_id, Meta_Keys::SUBMISSION_FORM_ID, true );
		$effective = $this->get_effective_settings( $response_id, $form_id );
		if ( is_wp_error( $effective ) ) {
			return $effective;
		}

		$snapshot = $this->save_page_values( $response_id, $page_index, $payload, $labels, $all_pages, $touched_fields );
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}
		return array_merge( $snapshot, array( 'effective' => $effective ) );
	}

	/**
	 * Persist one page.
	 *
	 * @param array<string, mixed>                $payload Page values.
	 * @param array<string, string>               $labels Page labels.
	 * @param array<int, array<string, mixed>>    $all_pages Parsed pages.
	 * @param array<int, string>                  $touched_fields Touched keys.
	 * @return array{payload: array<string, mixed>, labels: array<string, string>, touched: array<string, mixed>, history: array<int, int>, visibility: Visibility_Result}|\WP_Error
	 */
	private function save_page_values(
		int $response_id,
		int $page_index,
		array $payload,
		array $labels,
		array $all_pages,
		array $touched_fields
	): array|\WP_Error {
		$snapshot = $this->get_schema_snapshot( $response_id );
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}
		$schema           = $snapshot['schema'];
		$all_pages        = $snapshot['pages'];
		$payload          = Sensitive_Values::safe_values( $payload, $schema );
		$labels           = array_intersect_key( $labels, $payload );
		$existing_payload = $this->read_object_meta( $response_id, Meta_Keys::SUBMISSION_PAYLOAD );
		if ( array() !== array_diff( array_keys( $existing_payload ), array_keys( $schema ) ) ) {
			return $this->schema_mismatch_error();
		}
		$existing_payload = Sensitive_Values::safe_values( $existing_payload, $schema );
		$existing_labels  = $this->read_object_meta( $response_id, Meta_Keys::SUBMISSION_LABELS );
		$touched          = $this->read_object_meta( $response_id, Meta_Keys::TOUCHED_FIELDS );
		$history          = $this->get_page_history( $response_id );
		$position         = array_search( $page_index, $history, true );
		$removed_pages    = array();
		if ( false !== $position ) {
			$removed_pages = array_slice( $history, $position + 1 );
			$history       = array_slice( $history, 0, $position + 1 );
		} else {
			$history[] = $page_index;
		}
		foreach ( $this->field_keys_for_pages( $removed_pages, $all_pages ) as $key ) {
			unset( $touched[ $key ] );
		}

		$merged_payload = array_merge( $existing_payload, $payload );
		$merged_labels  = array_merge( $existing_labels, $labels );
		$page_keys      = array_keys( $payload );
		foreach ( $all_pages as $page ) {
			if ( (int) ( $page['index'] ?? -1 ) === $page_index ) {
				$page_keys = array_values( (array) ( $page['field_keys'] ?? array() ) );
				break;
			}
		}
		foreach ( $page_keys as $key ) {
			unset( $touched[ $key ] );
		}
		foreach ( array_intersect( $touched_fields, $page_keys ) as $key ) {
			$touched[ $key ] = true;
		}

		$visibility = $this->visibility_evaluator->evaluate_blocks(
			$snapshot['blocks'],
			$schema,
			$merged_payload,
			array_keys( $touched ),
			array( $this->submission, 'normalize_field_value' ),
			false
		);
		if ( ! empty( $removed_pages ) ) {
			$recalculated = $this->submission->normalize_accumulated_values(
				$merged_payload,
				$schema,
				array_keys( $touched ),
				$visibility
			);
			if ( is_wp_error( $recalculated ) ) {
				return $recalculated;
			}
			foreach ( $this->field_keys_for_pages( $removed_pages, $all_pages ) as $key ) {
				if ( isset( $merged_payload[ $key ] ) && ! empty( $schema[ $key ]['calculated'] ) ) {
					$merged_payload[ $key ] = $recalculated['payload'][ $key ];
					$merged_labels[ $key ]  = $recalculated['labels'][ $key ];
				}
			}
			$visibility = $this->visibility_evaluator->evaluate_blocks(
				$snapshot['blocks'],
				$schema,
				$merged_payload,
				array_keys( $touched ),
				array( $this->submission, 'normalize_field_value' ),
				false
			);
		}
		$visible_fields = array_fill_keys( $visibility->visible_field_keys(), true );
		$visible_pages  = array_fill_keys( $visibility->visible_page_indexes(), true );
		$merged_payload = array_intersect_key( $merged_payload, $visible_fields );
		$merged_labels  = array_intersect_key( $merged_labels, $visible_fields );
		$touched        = array_intersect_key( $touched, $visible_fields );
		$history        = array_values(
			array_filter(
				$history,
				static fn( int $index ): bool => isset( $visible_pages[ $index ] )
			)
		);

		$this->persist_meta_value( $response_id, Meta_Keys::SUBMISSION_PAYLOAD, $merged_payload );
		$this->persist_meta_value( $response_id, Meta_Keys::SUBMISSION_LABELS, $merged_labels );
		$this->persist_meta_value( $response_id, Meta_Keys::TOUCHED_FIELDS, $touched );
		$this->persist_meta_value( $response_id, Meta_Keys::PAGE_HISTORY, $history );
		$this->persist_meta_value( $response_id, Meta_Keys::CURRENT_PAGE, $page_index );
		if ( ! $this->rate_limiter->store_current_client_id( $response_id ) ) {
			throw new \RuntimeException( esc_html__( 'The saved form response could not be updated.', 'presswow-forms' ) );
		}

		// Mirror the accumulated answers into post_content so an in-progress draft
		// shows what has been filled so far in the admin.
		$this->sync_summary( $response_id );

		return array(
			'payload'    => $merged_payload,
			'labels'     => $merged_labels,
			'touched'    => $touched,
			'history'    => $history,
			'visibility' => $visibility,
		);
	}

	/**
	 * Update page history; prune answers for pages invalidated by a back-then-edit.
	 *
	 * If the page is already in history, truncate everything after it and remove
	 * the values that belonged to those forward pages. Otherwise append it.
	 *
	 * @param int                              $response_id Response post ID.
	 * @param int                              $page_index  Page index being saved.
	 * @param array<int, array<string, mixed>> $all_pages   All pages (for key lookup).
	 * @return array<int, int> Page indices removed from history.
	 */
	public function update_page_history( int $response_id, int $page_index, array $all_pages ): array {
		$history = $this->read_object_meta( $response_id, Meta_Keys::PAGE_HISTORY );
		$history = array_values( array_map( 'intval', $history ) );

		$position      = array_search( $page_index, $history, true );
		$removed_pages = array();

		if ( false !== $position ) {
			$removed_pages = array_slice( $history, $position + 1 );
			$history       = array_slice( $history, 0, $position + 1 );
		} else {
			$history[] = $page_index;
		}

		update_post_meta( $response_id, Meta_Keys::PAGE_HISTORY, wp_slash( $history ) );

		if ( ! empty( $removed_pages ) ) {
			$this->remove_values_for_pages( $response_id, $removed_pages, $all_pages );
		}

		return $removed_pages;
	}

	/**
	 * Remove stored values belonging to specific pages.
	 *
	 * @param int                              $response_id  Response post ID.
	 * @param array<int, int>                  $page_indices Page indices whose values to drop.
	 * @param array<int, array<string, mixed>> $all_pages    All pages (for field-key lookup).
	 * @return void
	 */
	private function remove_values_for_pages( int $response_id, array $page_indices, array $all_pages ): void {
		$keys_to_remove = $this->field_keys_for_pages( $page_indices, $all_pages );

		if ( empty( $keys_to_remove ) ) {
			return;
		}

		$payload = $this->read_object_meta( $response_id, Meta_Keys::SUBMISSION_PAYLOAD );
		$labels  = $this->read_object_meta( $response_id, Meta_Keys::SUBMISSION_LABELS );
		$touched = $this->read_object_meta( $response_id, Meta_Keys::TOUCHED_FIELDS );

		foreach ( $keys_to_remove as $key ) {
			unset( $payload[ $key ], $labels[ $key ], $touched[ $key ] );
		}

		update_post_meta( $response_id, Meta_Keys::SUBMISSION_PAYLOAD, wp_slash( $payload ) );
		update_post_meta( $response_id, Meta_Keys::SUBMISSION_LABELS, wp_slash( $labels ) );
		update_post_meta( $response_id, Meta_Keys::TOUCHED_FIELDS, wp_slash( $touched ) );
	}

	/**
	 * Resolve all field keys owned by the supplied page indexes.
	 *
	 * @param array<int, int>                  $page_indices Page indexes.
	 * @param array<int, array<string, mixed>> $all_pages Parsed pages.
	 * @return array<int, string>
	 */
	private function field_keys_for_pages( array $page_indices, array $all_pages ): array {
		$keys = array();
		foreach ( $page_indices as $index ) {
			foreach ( $all_pages as $page ) {
				if ( (int) ( $page['index'] ?? -1 ) === (int) $index ) {
					$keys = array_merge( $keys, array_values( (array) ( $page['field_keys'] ?? array() ) ) );
				}
			}
		}

		return $keys;
	}

	/**
	 * Read accumulated payload for a response.
	 *
	 * @param int $response_id Response post ID.
	 * @return array<string, mixed>
	 */
	public function get_payload( int $response_id ): array {
		return $this->read_object_meta( $response_id, Meta_Keys::SUBMISSION_PAYLOAD );
	}

	/**
	 * Read accumulated labels for a response.
	 *
	 * @param int $response_id Response post ID.
	 * @return array<string, string>
	 */
	public function get_labels( int $response_id ): array {
		return $this->read_object_meta( $response_id, Meta_Keys::SUBMISSION_LABELS );
	}

	/**
	 * Read calculated fields explicitly changed by the visitor.
	 *
	 * @param int $response_id Response post ID.
	 * @return array<int, string>
	 */
	public function get_touched_fields( int $response_id ): array {
		return array_keys(
			array_filter(
				$this->read_object_meta( $response_id, Meta_Keys::TOUCHED_FIELDS ),
				static fn( mixed $value ): bool => true === $value || 1 === $value || '1' === $value
			)
		);
	}

	/** @return array<int, int> */
	public function get_page_history( int $response_id ): array {
		return array_values( array_map( 'intval', $this->read_object_meta( $response_id, Meta_Keys::PAGE_HISTORY ) ) );
	}

	/**
	 * Remove fields and route entries that are no longer effectively visible.
	 *
	 * @param array<int, array<string, mixed>> $all_pages Parsed pages.
	 */
	public function prune_to_visibility( int $response_id, Visibility_Result $visibility, array $all_pages ): void {
		$visible_fields = array_fill_keys( $visibility->visible_field_keys(), true );
		$visible_pages  = array_fill_keys( $visibility->visible_page_indexes(), true );
		$payload        = array_intersect_key( $this->get_payload( $response_id ), $visible_fields );
		$labels         = array_intersect_key( $this->get_labels( $response_id ), $visible_fields );
		$touched        = array_intersect_key( $this->read_object_meta( $response_id, Meta_Keys::TOUCHED_FIELDS ), $visible_fields );
		$history        = array_values(
			array_filter(
				$this->get_page_history( $response_id ),
				static fn( int $index ): bool => isset( $visible_pages[ $index ] )
			)
		);

		unset( $all_pages );
		update_post_meta( $response_id, Meta_Keys::SUBMISSION_PAYLOAD, wp_slash( $payload ) );
		update_post_meta( $response_id, Meta_Keys::SUBMISSION_LABELS, wp_slash( $labels ) );
		update_post_meta( $response_id, Meta_Keys::TOUCHED_FIELDS, wp_slash( $touched ) );
		update_post_meta( $response_id, Meta_Keys::PAGE_HISTORY, wp_slash( $history ) );
	}

	/**
	 * Prove that a draft has saved and validated the complete linear form route.
	 *
	 * The page-history comparison blocks immediate, skipped, and back-pruned
	 * completion. Revalidating the accumulated payload prevents stale or externally
	 * changed draft meta from bypassing required-field and type rules.
	 *
	 * @param int $response_id Response post ID.
	 * @param array<string, mixed>|null $raw_values Original single-page request evidence.
	 * @return array{form_id: int, payload: array<string, mixed>, labels: array<string, string>, touched: array<string, mixed>, history: array<int, int>, sensitive: Sensitive_Values|null, descriptors: array<int, array<string, mixed>>}|\WP_Error
	 */
	private function completion_snapshot( int $response_id, ?array $raw_values = null, ?Sensitive_Values $sensitive_values = null ): array|\WP_Error {
		$form_id = (int) get_post_meta( $response_id, Meta_Keys::SUBMISSION_FORM_ID, true );
		$form    = get_post( $form_id );
		if ( ! $form instanceof \WP_Post || Form_Post_Type::POST_TYPE !== $form->post_type || 'publish' !== $form->post_status ) {
			return new \WP_Error(
				'pwforms_invalid_form',
				__( 'The requested form is not available.', 'presswow-forms' ),
				array( 'status' => 404 )
			);
		}

		$snapshot = $this->get_schema_snapshot( $response_id );
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}
		$schema         = $snapshot['schema'];
		$history        = $this->get_page_history( $response_id );
		$stored_payload = $this->get_payload( $response_id );
		if ( array() !== array_diff( array_keys( $stored_payload ), array_keys( $schema ) ) ) {
			return $this->schema_mismatch_error();
		}
		$payload          = Sensitive_Values::safe_values( $stored_payload, $schema );
		$stored_touched   = $this->get_touched_fields( $response_id );
		$visibility       = $this->visibility_evaluator->evaluate_blocks(
			$snapshot['blocks'],
			$schema,
			$payload,
			$stored_touched,
			array( $this->submission, 'normalize_field_value' ),
			false
		);
		$expected_history = $visibility->visible_page_indexes();

		if ( $history !== $expected_history ) {
			return new \WP_Error(
				'pwforms_incomplete_response',
				__( 'Complete every form page before submitting.', 'presswow-forms' ),
				array( 'status' => 409 )
			);
		}

		$unknown = array_diff( array_keys( $payload ), array_keys( $schema ) );
		if ( ! empty( $unknown ) ) {
			return new \WP_Error(
				'pwforms_unknown_fields',
				__( 'The submission contains unknown fields.', 'presswow-forms' ),
				array( 'status' => 400 )
			);
		}

		$visible_fields          = array_fill_keys( $visibility->visible_field_keys(), true );
		$visible_pages           = array_fill_keys( $visibility->visible_page_indexes(), true );
		$payload                 = array_intersect_key( $payload, $visible_fields );
		$labels                  = array_intersect_key( $this->get_labels( $response_id ), $visible_fields );
		$touched                 = array_intersect_key( $this->read_object_meta( $response_id, Meta_Keys::TOUCHED_FIELDS ), $visible_fields );
		$history                 = array_values(
			array_filter(
				$history,
				static fn( int $index ): bool => isset( $visible_pages[ $index ] )
			)
		);
		$authoritative_sensitive = $sensitive_values?->rescope( $schema, array_keys( $visible_fields ) );
		$clock                   = $this->submission->validation_clock();

		$normalized = $this->submission->normalize_accumulated_values(
			$payload,
			$schema,
			array_keys( $touched ),
			$visibility,
			$raw_values,
			$clock,
			$authoritative_sensitive?->values() ?? array()
		);
		if ( is_wp_error( $normalized ) ) {
			$authoritative_sensitive?->close();
			return $normalized;
		}

		return array(
			'form_id'     => $form_id,
			'payload'     => $normalized['payload'],
			'labels'      => $normalized['labels'],
			'touched'     => array_fill_keys( $normalized['touched'], true ),
			'history'     => $history,
			'sensitive'   => $authoritative_sensitive,
			'descriptors' => array_values( $schema ),
		);
	}

	/**
	 * Validate, spam-check, and publish one immutable response snapshot.
	 *
	 * @param int                       $response_id Response post ID.
	 * @param array<string, string>     $spam_context Akismet request context.
	 * @param array<string, mixed>|null $raw_values Original single-page evidence.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function complete( int $response_id, array $spam_context = array(), ?array $raw_values = null, ?Sensitive_Values $sensitive_values = null ): array|Silent_Submission_Result|\WP_Error {
		$authoritative_sensitive = null;

		try {
			clean_post_cache( $response_id );
			$expiry_error = $this->draft_retention->expiry_error( $response_id );
			if ( $expiry_error instanceof \WP_Error ) {
				return $expiry_error;
			}
			if ( 'draft' !== get_post_status( $response_id ) ) {
				return $this->not_editable_error();
			}
			$form_id   = (int) get_post_meta( $response_id, Meta_Keys::SUBMISSION_FORM_ID, true );
			$effective = $this->get_effective_settings( $response_id, $form_id );
			if ( is_wp_error( $effective ) ) {
				return $effective;
			}
			$effective_version = metadata_exists( 'post', $response_id, Meta_Keys::EFFECTIVE_SETTINGS_VERSION )
				? (string) get_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS_VERSION, true )
				: null;
			$snapshot          = $this->completion_snapshot( $response_id, $raw_values, $sensitive_values );
			if ( is_wp_error( $snapshot ) ) {
				return $snapshot;
			}

			$form_id                 = $snapshot['form_id'];
			$payload                 = $snapshot['payload'];
			$labels                  = $snapshot['labels'];
			$authoritative_sensitive = $snapshot['sensitive'];
			$attempt_id              = (string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_ATTEMPT_ID, true );
			if ( '' !== $attempt_id && ! $this->attempt_meta->finalize_payload_hash( $response_id, $this->attempt_meta->payload_hash( $payload, $authoritative_sensitive?->values() ?? array() ) ) ) {
				return $this->attempt_meta->conflict_error();
			}
			$source_url   = (string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAGE_URL, true );
			$reported_url = (string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_SOURCE_URL, true );
			$page_title   = (string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAGE_TITLE, true );
			$source_id    = (int) get_post_meta( $response_id, Meta_Keys::SUBMISSION_SOURCE_ID, true );
			$embed_id     = (string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_EMBED_ID, true );
			$locale       = (string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_LOCALE, true );
			$details      = new Submission_Details( $source_url, current_time( 'mysql' ), $page_title, $reported_url, $locale );
			$plan         = $this->submission->preflight_actions(
				$effective['actions'],
				new Action_Context( $form_id, $response_id, $payload, $labels, $source_url, $details ),
				$snapshot['descriptors'],
				$authoritative_sensitive?->preflight_labels() ?? array()
			);
			if ( $plan->blocking_error instanceof \WP_Error ) {
				return $plan->blocking_error;
			}

			if ( $this->submission->is_payload_spam( $payload, $labels, $spam_context ) ) {
				if ( ! $this->draft_retention->erase_unaccepted_draft( $response_id ) ) {
					throw new \RuntimeException( esc_html__( 'The submission could not be saved.', 'presswow-forms' ) );
				}
				clean_post_cache( $response_id );
				if ( null !== get_post( $response_id ) ) {
					throw new \RuntimeException( esc_html__( 'The submission could not be saved.', 'presswow-forms' ) );
				}
				$this->submission->fire_spam_detected_with_context( $form_id, $payload, $spam_context );
				return $this->submission->silent_result( (string) $effective['redirect_url'], $attempt_id );
			}

			$client_id = $this->rate_limiter->current_client_id();
			if ( ! $this->rate_limiter->store_current_client_id( $response_id ) ) {
				throw new \RuntimeException( esc_html__( 'The submission could not be saved.', 'presswow-forms' ) );
			}
			if ( null !== $client_id && $this->rate_limiter->is_limited( $client_id ) ) {
				if ( ! $this->draft_retention->erase_unaccepted_draft( $response_id ) ) {
					throw new \RuntimeException( esc_html__( 'The submission could not be saved.', 'presswow-forms' ) );
				}
				clean_post_cache( $response_id );
				if ( null !== get_post( $response_id ) ) {
					throw new \RuntimeException( esc_html__( 'The submission could not be saved.', 'presswow-forms' ) );
				}
				return $this->submission->silent_result( (string) $effective['redirect_url'], $attempt_id );
			}

			$this->persist_meta_value( $response_id, Meta_Keys::SUBMISSION_PAYLOAD, $payload );
			$this->persist_meta_value( $response_id, Meta_Keys::SUBMISSION_LABELS, $labels );
			$this->persist_meta_value( $response_id, Meta_Keys::TOUCHED_FIELDS, $snapshot['touched'] );
			$this->persist_meta_value( $response_id, Meta_Keys::PAGE_HISTORY, $snapshot['history'] );
			$this->persist_meta_value( $response_id, Meta_Keys::SUBMISSION_SUBMITTED_AT, $details->submitted_at );

			try {
				$published = wp_update_post(
					array(
						'ID'           => $response_id,
						'post_status'  => 'publish',
						'post_title'   => wp_slash(
							sprintf(
								/* translators: 1: Form title, 2: Date/time. */
								__( 'Submission: %1$s - %2$s', 'presswow-forms' ),
								get_the_title( $form_id ),
								$details->submitted_at
							)
						),
						'post_content' => wp_slash( Submission_Summary::build( $payload, $labels, $details, array() ) ),
					),
					true
				);
			} catch ( \Throwable $throwable ) {
				clean_post_cache( $response_id );
				$reconciled_post = get_post( $response_id );
				if ( ! $reconciled_post instanceof \WP_Post || 'publish' !== $reconciled_post->post_status ) {
					throw $throwable;
				}
				$published = $response_id;
			}

			if ( is_wp_error( $published ) ) {
				throw new \RuntimeException( esc_html( $published->get_error_message() ) );
			}
			clean_post_cache( $response_id );
			$published_post = get_post( $response_id );
			if ( ! $published_post instanceof \WP_Post || 'publish' !== $published_post->post_status ) {
				throw new \RuntimeException( esc_html__( 'The submission could not be saved.', 'presswow-forms' ) );
			}
			if ( '' === $attempt_id && ! delete_post_meta( $response_id, Meta_Keys::TOKEN ) && '' !== (string) get_post_meta( $response_id, Meta_Keys::TOKEN, true ) ) {
				throw new \RuntimeException( esc_html__( 'The submission could not be saved.', 'presswow-forms' ) );
			}
			$provenance = new Source_Provenance(
				$form_id,
				$source_id,
				$embed_id,
				$source_url,
				$page_title,
				$reported_url
			);
			$title      = sprintf(
				/* translators: 1: Form title, 2: Date/time. */
				__( 'Submission: %1$s - %2$s', 'presswow-forms' ),
				get_the_title( $form_id ),
				$details->submitted_at
			);
			$projection = new Terminal_Submission_Projection( $response_id, $form_id, $provenance, $payload, $labels, $details, $effective, $title, $effective_version );
			if ( ! $projection->matches_before_actions() ) {
				throw new \RuntimeException( esc_html__( 'The submission could not be saved.', 'presswow-forms' ) );
			}
			if ( '' !== $attempt_id && ! $this->attempt_meta->set_state( $response_id, 'stored' ) ) {
				throw new \RuntimeException( esc_html__( 'The submission could not be saved.', 'presswow-forms' ) );
			}
			$this->submission->fire_submission_stored( $response_id, $form_id, $payload );
			if ( ! $projection->matches_before_actions() ) {
				throw new \RuntimeException( esc_html__( 'The submission could not be saved.', 'presswow-forms' ) );
			}
			if ( '' !== $attempt_id && ! $this->attempt_meta->set_state( $response_id, 'hooked' ) ) {
				throw new \RuntimeException( esc_html__( 'The submission could not be saved.', 'presswow-forms' ) );
			}

			$action_results = $this->submission->run_actions(
				$plan,
				new Action_Context( $form_id, $response_id, $payload, $labels, $source_url, $details ),
				$details,
				$authoritative_sensitive?->transient_bag(),
				array( $projection, 'matches_before_actions' )
			);
			if ( $action_results->blocking_error() instanceof \WP_Error ) {
				$error = $action_results->blocking_error();
				if ( '' !== $attempt_id && ( ! $this->attempt_meta->store_public_result( $response_id, $error ) || ! $this->attempt_meta->set_state( $response_id, 'completed' ) || ! $this->attempt_meta->scrub_terminal_settings( $response_id ) ) ) {
					throw new \RuntimeException( esc_html__( 'The submission could not be saved.', 'presswow-forms' ) );
				}
				return $error;
			}
			if ( ! $projection->matches_after_actions( $action_results ) ) {
				throw new \RuntimeException( esc_html__( 'The submission could not be saved.', 'presswow-forms' ) );
			}

			$result = array(
				'submission_id' => $response_id,
				'confirmation'  => array(
					'redirect_url' => $effective['redirect_url'],
				),
			);
			if ( '' !== $attempt_id ) {
				$result['attempt_id'] = $attempt_id;
				if ( ! $this->attempt_meta->set_state( $response_id, 'actions_completed' ) || ! $this->attempt_meta->store_public_result( $response_id, $result ) || ! $this->attempt_meta->set_state( $response_id, 'completed' ) || ! $this->attempt_meta->scrub_terminal_settings( $response_id ) ) {
					throw new \RuntimeException( esc_html__( 'The submission could not be saved.', 'presswow-forms' ) );
				}
			}
			return $result;
		} finally {
			$authoritative_sensitive?->close();
		}
	}

	/** Erase a combined-flow draft that never reached acceptance. */
	public function discard_unaccepted_creation( int $response_id ): void {
		clean_post_cache( $response_id );
		if ( ! in_array( get_post_status( $response_id ), array( 'draft', 'pending' ), true ) ) {
			return;
		}
		if ( ! $this->draft_retention->erase_unaccepted_draft( $response_id ) ) {
			throw new \RuntimeException( esc_html__( 'The saved form response could not be discarded.', 'presswow-forms' ) );
		}
	}

	private function not_editable_error(): \WP_Error {
		return new \WP_Error(
			'pwforms_response_not_editable',
			__( 'This submission can no longer be changed.', 'presswow-forms' ),
			array( 'status' => 409 )
		);
	}

	/** Preserve a response whose stored projection cannot fit its pinned schema. */
	private function schema_mismatch_error(): \WP_Error {
		return new \WP_Error(
			'pwforms_response_schema_mismatch',
			__( 'This saved response does not match its form version. Your answers are preserved; please restart the form.', 'presswow-forms' ),
			array( 'status' => 409 )
		);
	}

	/** Persist one required meta value and distinguish no-op from write failure. */
	private function persist_meta_value( int $response_id, string $meta_key, mixed $value ): void {
		$slashed = is_string( $value ) || is_array( $value ) ? wp_slash( $value ) : $value;
		$updated = update_post_meta( $response_id, $meta_key, $slashed );
		$stored  = get_post_meta( $response_id, $meta_key, true );
		$matches = is_array( $value ) || is_object( $value )
			? $stored === $value
			: (string) $stored === (string) $value;
		if ( false === $updated && ! $matches ) {
			throw new \RuntimeException( esc_html__( 'The submission could not be saved.', 'presswow-forms' ) );
		}
	}

	/**
	 * Read the frozen effective settings for a draft.
	 *
	 * The frozen blob is the tamper-safe settings captured at draft create. A
	 * A genuine pre-contract draft has neither the frozen row nor its version
	 * marker, so it falls back to form defaults with no embed context. A present
	 * but malformed row, or a marker whose row is missing or malformed, fails
	 * closed instead of silently adopting mutable current settings.
	 *
	 * @param int $response_id Draft post ID.
	 * @param int $form_id     Form post ID.
	 * @return array{actions: array<int, array<string, mixed>>, redirect_url: string, label_position: string}|\WP_Error
	 */
	public function get_effective_settings( int $response_id, int $form_id ): array|\WP_Error {
		$has_settings = metadata_exists( 'post', $response_id, Meta_Keys::EFFECTIVE_SETTINGS );
		$has_version  = metadata_exists( 'post', $response_id, Meta_Keys::EFFECTIVE_SETTINGS_VERSION );
		if ( ! $has_settings && ! $has_version ) {
			return $this->embed_resolver->resolve( $form_id );
		}

		$frozen          = $has_settings ? get_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS, true ) : null;
		$version         = $has_version ? get_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS_VERSION, true ) : null;
		$current_version = $has_version && self::EFFECTIVE_SETTINGS_VERSION === $version;
		if ( ( $has_version && ! $current_version ) || ! $this->is_valid_effective_settings( $frozen, $current_version ) ) {
			return new \WP_Error(
				'pwforms_response_settings_unavailable',
				__( 'The saved form settings are unavailable. Reload the page and start again.', 'presswow-forms' ),
				array(
					'status'           => 409,
					'restart_required' => true,
				)
			);
		}

		return $frozen;
	}

	/** Whether a persisted effective-settings value has the complete contract shape. */
	private function is_valid_effective_settings( mixed $settings, bool $current_version ): bool {
		return is_array( $settings )
			&& 3 === count( $settings )
			&& array_key_exists( 'actions', $settings )
			&& array_key_exists( 'redirect_url', $settings )
			&& array_key_exists( 'label_position', $settings )
			&& $this->is_valid_effective_actions( $settings['actions'], $current_version )
			&& is_string( $settings['redirect_url'] )
			&& is_string( $settings['label_position'] )
			&& in_array( $settings['label_position'], array( 'left', 'top', 'inside' ), true );
	}

	/** Whether frozen actions satisfy the applicable persisted contract. */
	private function is_valid_effective_actions( mixed $actions, bool $current_version ): bool {
		if ( ! is_array( $actions ) || ! array_is_list( $actions ) ) {
			return false;
		}
		if ( ! $current_version ) {
			// Pre-marker rows retain the historical runtime normalization path.
			return true;
		}
		if ( count( $actions ) > Action_Resolver::MAX_ACTIONS ) {
			return false;
		}

		$ids = array();
		foreach ( $actions as $action ) {
			if ( ! $this->is_valid_effective_action( $action ) ) {
				return false;
			}

			$id = strtolower( $action['id'] );
			if ( isset( $ids[ $id ] ) ) {
				return false;
			}
			$ids[ $id ] = true;
		}

		return true;
	}

	/** Whether one frozen action is an unchanged canonical resolver envelope. */
	private function is_valid_effective_action( mixed $action ): bool {
		if (
			! is_array( $action )
			|| 4 !== count( $action )
			|| ! array_key_exists( 'id', $action )
			|| ! array_key_exists( 'type', $action )
			|| ! array_key_exists( 'requirement', $action )
			|| ! array_key_exists( 'settings', $action )
			|| ! is_string( $action['id'] )
			|| ! is_string( $action['type'] )
			|| ! is_string( $action['requirement'] )
			|| ! Action_Resolver::is_exact_settings( $action['settings'] )
		) {
			return false;
		}

		$id                = $action['id'];
		$compatibility_id  = 1 === preg_match( '/^(?:legacy-[0-9a-f]{32}|default-email:[0-9]+)$/', $id );
		$canonical_uuid    = hash_equals( $id, trim( $id ) ) && wp_is_uuid( strtolower( $id ) );
		$canonical_type    = 1 === preg_match( '/^[a-z0-9][a-z0-9_-]*$/', $action['type'] );
		$requirement       = ( new Formula_Source_Validator() )->validate_expression( $action['requirement'] );
		$exact_requirement = $requirement->success
			&& is_string( $requirement->value )
			&& hash_equals( $requirement->value, $action['requirement'] );

		return ( $canonical_uuid || $compatibility_id ) && $canonical_type && $exact_requirement;
	}

	/**
	 * Write the human-readable summary mirror into the draft's post_content.
	 *
	 * Reads the current accumulated payload/labels (so back-then-edit pruning is
	 * reflected) and stores an escaped "Label: value" summary through the
	 * WordPress post API.
	 *
	 * @param int $response_id Draft post ID.
	 * @return void
	 */
	private function sync_summary( int $response_id ): void {
		$details = new Submission_Details(
			(string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAGE_URL, true ),
			(string) get_post_meta( $response_id, Meta_Keys::STARTED_AT, true ),
			(string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAGE_TITLE, true ),
			(string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_SOURCE_URL, true )
		);
		$summary = Submission_Summary::build(
			$this->get_payload( $response_id ),
			$this->get_labels( $response_id ),
			$details,
			array()
		);

		$updated = wp_update_post(
			array(
				'ID'           => $response_id,
				'post_content' => wp_slash( $summary ),
			),
			true
		);
		if ( is_wp_error( $updated ) ) {
			throw new \RuntimeException( esc_html( $updated->get_error_message() ) );
		}
		clean_post_cache( $response_id );
		if ( (string) get_post_field( 'post_content', $response_id ) !== $summary ) {
			throw new \RuntimeException( esc_html__( 'The submission could not be saved.', 'presswow-forms' ) );
		}
	}

	/**
	 * Read an object meta value as an array, tolerating absent/scalar storage.
	 *
	 * @param int    $response_id Response post ID.
	 * @param string $meta_key    Meta key.
	 * @return array<string, mixed>
	 */
	private function read_object_meta( int $response_id, string $meta_key ): array {
		$value = get_post_meta( $response_id, $meta_key, true );

		return is_array( $value ) ? $value : array();
	}
}

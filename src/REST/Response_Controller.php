<?php
/**
 * Response (draft submission) REST controller.
 *
 * Implements the unified lazy-draft flow under `pwforms/v1`:
 *  - POST   /responses            lazy CREATE (rate-limit gate) + single-page combined fast path
 *  - PATCH  /responses/{id}       per-page validate + persist + next-page decision (no Akismet)
 *  - DELETE /responses/{id}       token-bound destructive draft abandonment
 *  - POST   /responses/{id}/complete  Akismet gate + publish + email (only here)
 *
 * @package PressWOW\Forms\REST
 */

declare( strict_types=1 );

namespace PressWOW\Forms\REST;

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Branching_Service;
use PressWOW\Forms\Services\Client_IP;
use PressWOW\Forms\Services\Field_Page_Validator;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Response_Service;
use PressWOW\Forms\Services\Render_Generation_Token;
use PressWOW\Forms\Services\Response_Schema_Snapshot;
use PressWOW\Forms\Services\Embed_Settings_Resolver;
use PressWOW\Forms\Services\Sensitive_Values;
use PressWOW\Forms\Services\Silent_Submission_Result;
use PressWOW\Forms\Services\Source_Provenance;
use PressWOW\Forms\Services\Submission_Service;
use PressWOW\Forms\Services\Visibility\Visibility_Evaluator;
use PressWOW\Forms\Services\Visibility\Visibility_Result;

/**
 * Handles the multi-page draft/response lifecycle.
 */
final class Response_Controller {

	use REST_Controller_Trait;

	/**
	 * Constructor.
	 *
	 * @param Response_Service          $response             Draft lifecycle service.
	 * @param Submission_Service        $submission           Rate-limit / Akismet / sanitize core.
	 * @param Form_Schema_Parser        $parser               Schema + page parser.
	 * @param Form_Renderer             $renderer             Server page renderer.
	 * @param Field_Page_Validator      $validator            Per-page validator.
	 * @param Branching_Service         $branching            Next-page decision.
	 * @param Client_IP                 $client_ip            Client IP resolver.
	 * @param Visibility_Evaluator|null $visibility_evaluator Visibility evaluator.
	 * @param Render_Generation_Token|null $render_generation Signed render token service.
	 */
	public function __construct(
		private Response_Service $response,
		private Submission_Service $submission,
		private Form_Schema_Parser $parser,
		private Form_Renderer $renderer,
		private Field_Page_Validator $validator,
		private Branching_Service $branching,
		private Client_IP $client_ip,
		private ?Visibility_Evaluator $visibility_evaluator = null,
		private ?Render_Generation_Token $render_generation = null
	) {
		$this->visibility_evaluator = $this->visibility_evaluator ?? new Visibility_Evaluator( $this->parser );
		$this->render_generation    = $this->render_generation ?? new Render_Generation_Token(
			new Response_Schema_Snapshot( $this->parser ),
			new Embed_Settings_Resolver()
		);
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register REST routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			'pwforms/v1',
			'/responses',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_item' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'form_id'          => array(
						'type'              => 'integer',
						'required'          => true,
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
					),
					'generation_token' => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'attempt_id'       => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'source_url'       => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'esc_url_raw',
					),
					// WX-3 trusted-context identifiers (non-secret) — carried only on
					// CREATE, where the effective settings are resolved + frozen onto
					// the draft. PATCH and complete are token-bound to the frozen
					// draft and never re-read them, so a replayed completion cannot
					// change the actions/redirect.
					'source_id'        => array(
						'type'              => 'integer',
						'required'          => false,
						'minimum'           => 0,
						'sanitize_callback' => 'absint',
					),
					'embed_id'         => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
					// Legacy positional transport is accepted but deliberately ignored.
					'embed_key'        => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'complete'         => array(
						'type'     => 'boolean',
						'required' => false,
					),
					'page_index'       => array(
						'type'     => 'integer',
						'required' => false,
						'minimum'  => 0,
					),
					'values'           => array(
						'type'                 => 'object',
						'required'             => false,
						'additionalProperties' => true,
					),
					'sensitive_values' => array(
						'type'                 => 'object',
						'required'             => false,
						'additionalProperties' => true,
					),
					'touched_fields'   => array(
						'type'     => 'array',
						'required' => false,
						'default'  => array(),
						'items'    => array( 'type' => 'string' ),
					),
				),
			)
		);

		register_rest_route(
			'pwforms/v1',
			'/responses/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'token_permissions_check' ),
					'args'                => array(
						'id'               => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'page_index'       => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 0,
						),
						'values'           => array(
							'type'                 => 'object',
							'required'             => true,
							'additionalProperties' => true,
						),
						'sensitive_values' => array(
							'type'                 => 'object',
							'required'             => false,
							'additionalProperties' => true,
						),
						'touched_fields'   => array(
							'type'     => 'array',
							'required' => false,
							'default'  => array(),
							'items'    => array( 'type' => 'string' ),
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'abandon_item' ),
					'permission_callback' => array( $this, 'abandon_permissions_check' ),
					'args'                => array(
						'id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		register_rest_route(
			'pwforms/v1',
			'/responses/(?P<id>[\d]+)/complete',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'complete_item' ),
				'permission_callback' => array( $this, 'token_permissions_check' ),
				'args'                => array(
					'id'               => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'sensitive_values' => array(
						'type'                 => 'object',
						'required'             => false,
						'additionalProperties' => true,
					),
				),
			)
		);
	}

	/**
	 * Permission check for token-protected endpoints (PATCH, complete).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return true|\WP_Error 401 when missing, 403 when invalid.
	 */
	public function token_permissions_check( \WP_REST_Request $request ): true|\WP_Error {
		$response_id = (int) $request->get_param( 'id' );
		$token       = (string) $request->get_header( 'X-PWForms-Token' );

		if ( '' === $token ) {
			return $this->error( 'pwforms_missing_token', __( 'A submission token is required.', 'presswow-forms' ), 401 );
		}

		$authorization = $this->response->authorize_token( $response_id, $token );
		if ( is_wp_error( $authorization ) ) {
			return $authorization;
		}

		return true;
	}

	/** Require the bearer header for abandonment. */
	public function abandon_permissions_check( \WP_REST_Request $request ): true|\WP_Error {
		$token = (string) $request->get_header( 'X-PWForms-Token' );

		if ( '' === $token ) {
			return $this->error( 'pwforms_missing_token', __( 'A submission token is required.', 'presswow-forms' ), 401 );
		}

		return true;
	}

	/** DELETE /responses/{id} - permanently abandon a draft. */
	public function abandon_item( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$result = $this->response->abandon(
				(int) $request->get_param( 'id' ),
				(string) $request->get_header( 'X-PWForms-Token' )
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			return new \WP_REST_Response( null, 204 );
		} catch ( \Throwable $throwable ) {
			return $this->handle_exception( $throwable );
		}
	}

	/**
	 * POST /responses — lazy create, or single-page combined create+complete.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$form_id    = absint( $request->get_param( 'form_id' ) );
			$source_id  = absint( $request->get_param( 'source_id' ) );
			$embed_id   = sanitize_text_field( (string) $request->get_param( 'embed_id' ) );
			$attempt_id = sanitize_text_field( (string) $request->get_param( 'attempt_id' ) );
			if ( true === $request->get_param( 'complete' ) ) {
				$values        = $request->get_param( 'values' );
				$raw_sensitive = $request->get_param( 'sensitive_values' );
				if ( ! is_array( $values ) ) {
					return $this->error( 'pwforms_invalid_values', __( 'Submitted values must be an object.', 'presswow-forms' ), 400 );
				}
				if ( null !== $raw_sensitive && ! is_array( $raw_sensitive ) ) {
					return $this->error( 'pwforms_invalid_sensitive_values', __( 'The sensitive field data is invalid.', 'presswow-forms' ), 400 );
				}
				$terminal = $this->submission->replay_direct_request(
					$attempt_id,
					$form_id,
					$source_id,
					$embed_id,
					$values,
					$raw_sensitive ?? array(),
					array_values( array_filter( (array) $request->get_param( 'touched_fields' ), 'is_string' ) )
				);
				if ( is_wp_error( $terminal ) ) {
					return $terminal;
				}
				if ( is_array( $terminal ) ) {
					return new \WP_REST_Response(
						array(
							'success'      => true,
							'confirmation' => $terminal['confirmation'],
							...( isset( $terminal['attempt_id'] ) ? array( 'attempt_id' => $terminal['attempt_id'] ) : array() ),
						),
						200
					);
				}
			}
			$replay = true === $request->get_param( 'complete' ) ? null : $this->response->replay_initial_request( $attempt_id, $form_id, $source_id, $embed_id );
			if ( is_wp_error( $replay ) ) {
				return $replay;
			}
			if ( is_array( $replay ) && isset( $replay['submission_id'] ) ) {
				return new \WP_REST_Response(
					array(
						'success'      => true,
						'confirmation' => $replay['confirmation'],
						'attempt_id'   => $attempt_id,
					),
					200
				);
			}
			if ( is_array( $replay ) ) {
				$snapshot = $this->response->get_schema_snapshot( (int) $replay['response_id'] );
				if ( is_wp_error( $snapshot ) ) {
					return $snapshot;
				}
				$visibility = $this->visibility_evaluator->evaluate_blocks( $snapshot['blocks'], $snapshot['schema'] );
				return new \WP_REST_Response(
					array_merge(
						$replay,
						array(
							'page_count'           => count( $snapshot['pages'] ),
							'visible_page_indexes' => $visibility->visible_page_indexes(),
						)
					),
					201
				);
			}
			$form = get_post( $form_id );

			if ( ! $form instanceof \WP_Post || Form_Post_Type::POST_TYPE !== $form->post_type || 'publish' !== $form->post_status ) {
				return $this->error( 'pwforms_invalid_form', __( 'The requested form is not available.', 'presswow-forms' ), 404 );
			}

			$source_url = esc_url_raw( (string) $request->get_param( 'source_url' ) );
			$generation = $this->render_generation->verify(
				sanitize_text_field( (string) $request->get_param( 'generation_token' ) ),
				$form_id,
				$source_id,
				$embed_id,
				$source_url
			);
			if ( is_wp_error( $generation ) ) {
				return $generation;
			}

			$provenance = $generation->placement->provenance;

			// Single-page combined fast path (§9.4): create + complete in one go.
			if ( true === $request->get_param( 'complete' ) ) {
				$pages = $generation->snapshot['pages'];
				if ( 1 !== count( $pages ) || 0 !== (int) $request->get_param( 'page_index' ) ) {
					return $this->error(
						'pwforms_invalid_completion',
						__( 'Use the page-by-page response flow for multi-page forms.', 'presswow-forms' ),
						400
					);
				}

				return $this->create_and_complete( $form_id, $source_url, $request, $source_id, $embed_id, $provenance, $generation );
			}

			$created = $this->response->create_draft(
				$form_id,
				$source_url,
				(string) $request->get_header( 'User-Agent' ),
				$this->client_ip->get(),
				$source_id,
				$embed_id,
				$provenance,
				$generation,
				$attempt_id
			);
			if ( is_wp_error( $created ) ) {
				return $created;
			}
			$snapshot = $this->response->get_schema_snapshot( (int) $created['response_id'] );
			if ( is_wp_error( $snapshot ) ) {
				$this->response->discard_unaccepted_creation( (int) $created['response_id'] );
				return $snapshot;
			}
			$visibility = $this->visibility_evaluator->evaluate_blocks( $snapshot['blocks'], $snapshot['schema'] );

			return new \WP_REST_Response(
				array(
					'response_id'          => $created['response_id'],
					'token'                => $created['token'],
					...( isset( $created['attempt_id'] ) ? array( 'attempt_id' => $created['attempt_id'] ) : array() ),
					'page_count'           => count( $snapshot['pages'] ),
					'visible_page_indexes' => $visibility->visible_page_indexes(),
				),
				201
			);
		} catch ( \Throwable $throwable ) {
			return $this->handle_exception( $throwable );
		}
	}

	/**
	 * Single-page combined create+complete in one request (no lingering draft).
	 *
	 * @param int                                    $form_id    Form ID.
	 * @param string                                 $source_url Source URL.
	 * @param \WP_REST_Request<array<string, mixed>> $request    Request.
	 * @param int                                    $source_id  Host post ID the embed lives on (WX-3). 0 = none.
	 * @param string                                 $embed_id   Persisted embed UUID (WX-3). '' = none.
	 * @param Source_Provenance|null                 $provenance Validated source provenance.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function create_and_complete( int $form_id, string $source_url, \WP_REST_Request $request, int $source_id = 0, string $embed_id = '', ?Source_Provenance $provenance = null, ?\PressWOW\Forms\Services\Verified_Render_Generation $generation = null ): \WP_REST_Response|\WP_Error {
		$response_id = 0;
		$sensitive   = null;
		$values      = (array) $request->get_param( 'values' );
		$page_index  = (int) $request->get_param( 'page_index' );
		try {
			$snapshot = $generation?->snapshot;
			if ( ! is_array( $snapshot ) ) {
				return $this->error( 'pwforms_response_schema_unavailable', __( 'The saved form response is no longer available.', 'presswow-forms' ), 409 );
			}
			$schema = $snapshot['schema'];
			$pages  = $snapshot['pages'];
			$page   = $pages[ $page_index ] ?? null;
			if ( null === $page ) {
				return $this->error( 'pwforms_invalid_page', __( 'Unknown form page.', 'presswow-forms' ), 400 );
			}

			$unknown = array_diff( array_keys( $values ), array_keys( $schema ) );
			if ( ! empty( $unknown ) ) {
				return $this->error( 'pwforms_unknown_fields', __( 'The submission contains unknown fields.', 'presswow-forms' ), 400 );
			}
			$values        = Sensitive_Values::safe_values( $values, $schema );
			$raw_sensitive = $request->get_param( 'sensitive_values' );
			if ( null !== $raw_sensitive && ! is_array( $raw_sensitive ) ) {
				return $this->error( 'pwforms_invalid_sensitive_values', __( 'The sensitive field data is invalid.', 'presswow-forms' ), 400 );
			}
			$visibility = $this->visibility_evaluator->evaluate_blocks(
				$snapshot['blocks'],
				$schema,
				$values,
				array_values( array_intersect( (array) $request->get_param( 'touched_fields' ), (array) $page['field_keys'] ) ),
				array( $this->submission, 'normalize_field_value' ),
				false
			);
			$sensitive  = $this->submission->sensitive_values_for_form(
				$form_id,
				$values,
				$raw_sensitive ?? array(),
				$this->route_field_keys( $pages, array( $page_index ), $visibility ),
				$schema
			);
			if ( is_wp_error( $sensitive ) ) {
				return $sensitive;
			}

			$normalized = $this->submission->normalize_calculated_page_values(
				$values,
				$schema,
				(array) $page['field_keys'],
				array(),
				(array) $request->get_param( 'touched_fields' ),
				$visibility,
				$sensitive->values()
			);
			if ( is_wp_error( $normalized ) ) {
				return $normalized;
			}
			$attempt_id   = sanitize_text_field( (string) $request->get_param( 'attempt_id' ) );
			$payload_hash = '' !== $attempt_id
				? $this->submission->submission_payload_hash( $normalized['payload'], $sensitive->values() )
				: null;
			$replay       = $this->response->replay_initial_request( $attempt_id, $form_id, $source_id, $embed_id, $payload_hash );
			if ( is_wp_error( $replay ) ) {
				return $replay;
			}
			if ( is_array( $replay ) && isset( $replay['submission_id'] ) ) {
				return new \WP_REST_Response(
					array(
						'success'      => true,
						'confirmation' => $replay['confirmation'],
						'attempt_id'   => $replay['attempt_id'] ?? $attempt_id,
					),
					200
				);
			}

			$created = $this->response->create_draft( $form_id, $source_url, (string) $request->get_header( 'User-Agent' ), $this->client_ip->get(), $source_id, $embed_id, $provenance, $generation, $attempt_id, $payload_hash );
			if ( is_wp_error( $created ) ) {
				return $created;
			}
			$response_id = $created['response_id'];

			$saved = $this->response->save_page( $response_id, $page_index, $normalized['payload'], $normalized['labels'], $pages, $normalized['touched'], $visibility );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			$completed = $this->response->complete( $response_id, $this->spam_context( $request ), $values, $sensitive );
			if ( is_wp_error( $completed ) ) {
				return $completed;
			}
			if ( $completed instanceof Silent_Submission_Result ) {
				return new \WP_REST_Response( $completed->public_response(), 200 );
			}

			return new \WP_REST_Response(
				array(
					'success'      => true,
					'confirmation' => $completed['confirmation'],
					...( isset( $completed['attempt_id'] ) ? array( 'attempt_id' => $completed['attempt_id'] ) : array() ),
				),
				200
			);
		} finally {
			if ( $sensitive instanceof Sensitive_Values ) {
				$sensitive->close();
			}
			if ( 0 < $response_id ) {
				$this->response->discard_unaccepted_creation( $response_id );
			}
		}
	}

	/**
	 * PATCH /responses/{id} — validate + persist a page, return the next page.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$sensitive = null;
		try {
			$response_id = (int) $request->get_param( 'id' );

			$draft = $this->validate_draft_response( $response_id );
			if ( is_wp_error( $draft ) ) {
				return $draft;
			}

			$form_id        = (int) get_post_meta( $response_id, Meta_Keys::SUBMISSION_FORM_ID, true );
			$page_index     = (int) $request->get_param( 'page_index' );
			$values         = (array) $request->get_param( 'values' );
			$touched_fields = (array) $request->get_param( 'touched_fields' );

			$snapshot = $this->response->get_schema_snapshot( $response_id );
			if ( is_wp_error( $snapshot ) ) {
				return $snapshot;
			}
			$schema = $snapshot['schema'];
			$pages  = $snapshot['pages'];
			$page   = $pages[ $page_index ] ?? null;
			$clock  = $this->submission->validation_clock();

			if ( null === $page ) {
				return $this->error( 'pwforms_invalid_page', __( 'Unknown form page.', 'presswow-forms' ), 400 );
			}

			$unknown = array_diff( array_keys( $values ), array_keys( $schema ) );
			if ( ! empty( $unknown ) ) {
				return $this->error( 'pwforms_unknown_fields', __( 'The submission contains unknown fields.', 'presswow-forms' ), 400 );
			}
			$values    = Sensitive_Values::safe_values( $values, $schema );
			$page_keys = array_values( (array) ( $page['field_keys'] ?? array() ) );
			$unknown   = array_diff( array_keys( $values ), $page_keys );
			if ( ! empty( $unknown ) ) {
				return $this->error( 'pwforms_unknown_fields', __( 'The submission contains unknown fields.', 'presswow-forms' ), 400 );
			}

			$stored_payload    = $this->response->get_payload( $response_id );
			$candidate         = array_merge( array_diff_key( $stored_payload, array_fill_keys( $page_keys, true ) ), $values );
			$stored_touched    = $this->response->get_touched_fields( $response_id );
			$candidate_touched = array_values(
				array_unique(
					array_merge(
						array_values( array_diff( $stored_touched, $page_keys ) ),
						array_values( array_intersect( array_filter( $touched_fields, 'is_string' ), $page_keys ) )
					)
				)
			);
			$visibility        = $this->visibility_evaluator->evaluate_blocks(
				$snapshot['blocks'],
				$schema,
				$candidate,
				$candidate_touched,
				array( $this->submission, 'normalize_field_value' ),
				false
			);

			if ( ! $visibility->is_page_visible( $page_index ) || ! $this->is_authoritative_page( $page_index, $pages, $visibility, $this->response->get_page_history( $response_id ) ) ) {
				return $this->error( 'pwforms_invalid_page_route', __( 'This form page is not currently available.', 'presswow-forms' ), 409 );
			}
			$raw_sensitive = $request->get_param( 'sensitive_values' );
			if ( null !== $raw_sensitive && ! is_array( $raw_sensitive ) ) {
				return $this->error( 'pwforms_invalid_sensitive_values', __( 'The sensitive field data is invalid.', 'presswow-forms' ), 400 );
			}
			$route_indexes = array_values( array_unique( array_merge( $this->response->get_page_history( $response_id ), array( $page_index ) ) ) );
			$sensitive     = $this->submission->sensitive_values_for_form(
				$form_id,
				$candidate,
				$raw_sensitive ?? array(),
				$this->route_field_keys( $pages, $route_indexes, $visibility ),
				$schema
			);
			if ( is_wp_error( $sensitive ) ) {
				return $sensitive;
			}

			$normalized = $this->submission->normalize_calculated_page_values(
				$values,
				$schema,
				$page_keys,
				$stored_payload,
				$candidate_touched,
				$visibility,
				$sensitive->values()
			);
			if ( is_wp_error( $normalized ) ) {
				return $normalized;
			}
			$authoritative = array_merge( $stored_payload, $normalized['payload'] );
			$valid         = $this->validator->validate_page( $values, $schema, $page, $visibility, $authoritative, $clock, $sensitive->values() );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}

			$saved = $this->response->save_page( $response_id, $page_index, $normalized['payload'], $normalized['labels'], $pages, $normalized['touched'], $visibility );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}

			$accumulated = $saved['payload'];
			$visibility  = $saved['visibility'];
			$next        = $this->branching->evaluate_next_page( $page, $pages, $accumulated, $visibility );
			$is_last     = Branching_Service::TARGET_END === $next;
			$effective   = $saved['effective'];
			$next_html   = $is_last ? '' : $this->renderer->render_snapshot_page( $form_id, (int) $next, $snapshot, $accumulated, $effective['label_position'] );

			return new \WP_REST_Response(
				array(
					'success'              => true,
					'page_index'           => $page_index,
					'next_page_index'      => $is_last ? null : (int) $next,
					'next_page_html'       => $next_html,
					'is_last_page'         => $is_last,
					'page_count'           => count( $pages ),
					'visible_page_indexes' => $visibility->visible_page_indexes(),
					'visible_page_count'   => count( $visibility->visible_page_indexes() ),
					'page_history'         => $saved['history'],
				),
				200
			);
		} catch ( \Throwable $throwable ) {
			return $this->handle_exception( $throwable );
		} finally {
			if ( $sensitive instanceof Sensitive_Values ) {
				$sensitive->close();
			}
		}
	}

	/**
	 * Whether a requested page is the first route page, a visited page, or the
	 * authoritative next visible page after the saved route.
	 *
	 * @param array<int, array<string, mixed>> $pages Parsed pages.
	 * @param array<int, int>                  $history Saved visible route.
	 */
	private function is_authoritative_page( int $page_index, array $pages, Visibility_Result $visibility, array $history ): bool {
		if ( in_array( $page_index, $history, true ) ) {
			return true;
		}

		$visible = $visibility->visible_page_indexes();
		if ( array() === $history ) {
			return ( $visible[0] ?? null ) === $page_index;
		}

		$current_index = (int) end( $history );
		$current       = null;
		foreach ( $pages as $candidate ) {
			if ( (int) ( $candidate['index'] ?? -1 ) === $current_index ) {
				$current = $candidate;
				break;
			}
		}

		return null !== $current && $this->branching->evaluate_next_page( $current, $pages, array(), $visibility ) === $page_index;
	}

	/**
	 * POST /responses/{id}/complete — Akismet gate, publish, email.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function complete_item( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$sensitive = null;
		try {
			$response_id   = (int) $request->get_param( 'id' );
			$raw_sensitive = $request->get_param( 'sensitive_values' );
			if ( null !== $raw_sensitive && ! is_array( $raw_sensitive ) ) {
				return $this->error( 'pwforms_invalid_sensitive_values', __( 'The sensitive field data is invalid.', 'presswow-forms' ), 400 );
			}
			$replay = $this->response->replay_completion( $response_id, (string) $request->get_header( 'X-PWForms-Token' ), $raw_sensitive ?? array() );
			if ( is_wp_error( $replay ) ) {
				return $replay;
			}
			if ( is_array( $replay ) ) {
				return new \WP_REST_Response(
					array(
						'success'      => true,
						'confirmation' => $replay['confirmation'],
						'attempt_id'   => $replay['attempt_id'] ?? (string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_ATTEMPT_ID, true ),
					),
					200
				);
			}

			$draft = $this->validate_draft_response( $response_id );
			if ( is_wp_error( $draft ) ) {
				return $draft;
			}
			$form_id  = (int) get_post_meta( $response_id, Meta_Keys::SUBMISSION_FORM_ID, true );
			$snapshot = $this->response->get_schema_snapshot( $response_id );
			if ( is_wp_error( $snapshot ) ) {
				return $snapshot;
			}
			$schema     = $snapshot['schema'];
			$pages      = $snapshot['pages'];
			$payload    = Sensitive_Values::safe_values( $this->response->get_payload( $response_id ), $schema );
			$visibility = $this->visibility_evaluator->evaluate_blocks(
				$snapshot['blocks'],
				$schema,
				$payload,
				$this->response->get_touched_fields( $response_id ),
				array( $this->submission, 'normalize_field_value' ),
				false
			);
			$sensitive  = $this->submission->sensitive_values_for_form(
				$form_id,
				$payload,
				$raw_sensitive ?? array(),
				$this->route_field_keys( $pages, $this->response->get_page_history( $response_id ), $visibility ),
				$schema
			);
			if ( is_wp_error( $sensitive ) ) {
				return $sensitive;
			}
			$context = $this->spam_context( $request );

			$result = $this->response->complete( $response_id, $context, null, $sensitive );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( $result instanceof Silent_Submission_Result ) {
				return new \WP_REST_Response( $result->public_response(), 200 );
			}

			return new \WP_REST_Response(
				array(
					'success'      => true,
					'confirmation' => $result['confirmation'],
					...( isset( $result['attempt_id'] ) ? array( 'attempt_id' => $result['attempt_id'] ) : array() ),
				),
				200
			);
		} catch ( \Throwable $throwable ) {
			return $this->handle_exception( $throwable );
		} finally {
			if ( $sensitive instanceof Sensitive_Values ) {
				$sensitive->close();
			}
		}
	}

	/**
	 * @param array<int, array<string, mixed>> $pages Parsed pages.
	 * @param array<int, int> $route_indexes Authoritative page indexes.
	 * @return array<int, string> Field keys on the authoritative visible route.
	 */
	private function route_field_keys( array $pages, array $route_indexes, Visibility_Result $visibility ): array {
		$route = array_fill_keys( array_map( 'intval', $route_indexes ), true );
		$keys  = array();
		foreach ( $pages as $page ) {
			if ( isset( $route[ (int) ( $page['index'] ?? -1 ) ] ) ) {
				$keys = array_merge( $keys, (array) ( $page['field_keys'] ?? array() ) );
			}
		}
		return array_values( array_intersect( $keys, $visibility->visible_field_keys() ) );
	}

	/**
	 * Build the Akismet context from the request.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return array<string, string>
	 */
	private function spam_context( \WP_REST_Request $request ): array {
		return array(
			'ip_address' => $this->client_ip->get(),
			'user_agent' => (string) $request->get_header( 'User-Agent' ),
			'referrer'   => (string) $request->get_header( 'Referer' ),
			'permalink'  => get_home_url(),
		);
	}
}

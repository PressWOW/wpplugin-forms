<?php
/**
 * Response (draft submission) REST controller.
 *
 * @package PressWOW\Forms\REST
 */

declare( strict_types=1 );

namespace PressWOW\Forms\REST;

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Services\Client_IP;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Render_Generation_Token;
use PressWOW\Forms\Services\Sensitive_Values;
use PressWOW\Forms\Services\Submission_Service;
use PressWOW\Forms\Services\Visibility\Visibility_Result;

/**
 * Handles the multi-page draft/response lifecycle under `pwforms/v1`.
 */
final class Response_Controller {

	use REST_Controller_Trait;

	private Client_IP $client_ip;
	private Render_Generation_Token $render_generation;

	public function __construct(
		private Submission_Service $submission,
		private Form_Renderer $renderer,
		?Client_IP $client_ip = null,
		?Render_Generation_Token $render_generation = null
	) {
		$this->client_ip         = $client_ip ?? new Client_IP();
		$this->render_generation = $render_generation ?? $this->default_render_generation();
	}

	public function register_routes(): void {
		$id_arg = $this->int_arg( true, null );

		register_rest_route(
			'pwforms/v1',
			'/responses',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_item' ),
				'permission_callback' => '__return_true',
				'args'                => $this->shared_submission_args( false ) + array(
					'complete'   => array(
						'type'     => 'boolean',
						'required' => false,
					),
					'page_index' => $this->int_arg( false, 0, false ),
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
						'id'               => $id_arg,
						'page_index'       => $this->int_arg( true, 0, false ),
						'values'           => $this->object_arg( true ),
						'sensitive_values' => $this->sensitive_values_arg(),
						'touched_fields'   => $this->touched_fields_arg(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'abandon_item' ),
					'permission_callback' => array( $this, 'abandon_permissions_check' ),
					'args'                => array( 'id' => $id_arg ),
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
					'id'               => $id_arg,
					'sensitive_values' => $this->sensitive_values_arg(),
				),
			)
		);
	}

	/** @param \WP_REST_Request<array<string, mixed>> $request */
	public function token_permissions_check( \WP_REST_Request $request ): true|\WP_Error {
		$token = (string) $request->get_header( 'X-PWForms-Token' );

		return '' === $token
			? $this->error( 'pwforms_missing_token', __( 'A submission token is required.', 'presswow-forms' ), 401 )
			: $this->submission->authorize_token( (int) $request->get_param( 'id' ), $token );
	}

	/** @param \WP_REST_Request<array<string, mixed>> $request */
	public function abandon_permissions_check( \WP_REST_Request $request ): true|\WP_Error {
		return '' === (string) $request->get_header( 'X-PWForms-Token' )
			? $this->error( 'pwforms_missing_token', __( 'A submission token is required.', 'presswow-forms' ), 401 )
			: true;
	}

	/** @param \WP_REST_Request<array<string, mixed>> $request */
	public function abandon_item( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		return $this->run_guarded(
			function () use ( $request ): \WP_REST_Response|\WP_Error {
				$result = $this->submission->abandon_response( (int) $request->get_param( 'id' ), (string) $request->get_header( 'X-PWForms-Token' ) );

				return is_wp_error( $result ) ? $result : new \WP_REST_Response( null, 204 );
			}
		);
	}

	/** @param \WP_REST_Request<array<string, mixed>> $request */
	public function create_item( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( true === $request->get_param( 'complete' ) ) {
			return $this->execute_direct_submission( $this->submission, $this->render_generation, $this->client_ip, $request, true, true );
		}

		return $this->run_guarded(
			function () use ( $request ): \WP_REST_Response|\WP_Error {
				$context = $this->extract_submission_context( $request );
				$replay  = $this->submission->replay_initial_request( $context['attempt_id'], $context['form_id'], $context['source_id'], $context['embed_id'] );
				if ( is_wp_error( $replay ) ) {
					return $replay;
				}
				if ( is_array( $replay ) ) {
					if ( isset( $replay['confirmation'] ) ) {
						return new \WP_REST_Response( $replay, 200 );
					}
					$snapshot = $this->submission->get_schema_snapshot( (int) $replay['response_id'] );

					return is_wp_error( $snapshot ) ? $snapshot : $this->draft_created_response( $replay, $snapshot );
				}

				$form_error = $this->require_published_form( $context['form_id'] );
				if ( null !== $form_error ) {
					return $form_error;
				}
				$generation = $this->verify_render_generation( $this->render_generation, $request, $context );
				if ( is_wp_error( $generation ) ) {
					return $generation;
				}

				$created = $this->submission->create_draft( $context['form_id'], $context['source_url'], (string) $request->get_header( 'User-Agent' ), $this->client_ip->get(), $context['source_id'], $context['embed_id'], null, $generation, $context['attempt_id'] );

				return is_wp_error( $created ) ? $created : $this->draft_created_response( $created, $generation->snapshot );
			}
		);
	}

	/** @param \WP_REST_Request<array<string, mixed>> $request */
	public function update_item( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$sensitive = null;
		try {
			$response_id = (int) $request->get_param( 'id' );
			$draft       = $this->validate_draft_response( $response_id );
			if ( is_wp_error( $draft ) ) {
				return $draft;
			}

			$values = $this->extract_values_param( $request );
			if ( is_wp_error( $values ) ) {
				return $values;
			}
			$raw_sensitive = $this->extract_sensitive_param( $request );
			if ( is_wp_error( $raw_sensitive ) ) {
				return $raw_sensitive;
			}
			$snapshot = $this->submission->get_schema_snapshot( $response_id );
			if ( is_wp_error( $snapshot ) ) {
				return $snapshot;
			}

			$page_index = (int) $request->get_param( 'page_index' );
			$schema     = $snapshot['schema'];
			$pages      = $snapshot['pages'];
			$page       = $pages[ $page_index ] ?? null;
			if ( null === $page ) {
				return $this->error( 'pwforms_invalid_page', __( 'Unknown form page.', 'presswow-forms' ), 400 );
			}

			$page_keys    = array_values( (array) ( $page['field_keys'] ?? array() ) );
			$page_key_map = array_fill_keys( $page_keys, true );
			$safe_values  = array() === array_diff_key( $values, $schema ) ? Sensitive_Values::safe_values( $values, $schema ) : null;
			if ( null === $safe_values || array() !== array_diff_key( $safe_values, $page_key_map ) ) {
				return $this->error( 'pwforms_unknown_fields', __( 'The submission contains unknown fields.', 'presswow-forms' ), 400 );
			}

			$stored_payload    = $this->submission->get_payload( $response_id );
			$history           = $this->submission->get_page_history( $response_id );
			$touched_input     = array_filter( (array) $request->get_param( 'touched_fields' ), 'is_string' );
			$candidate         = array_merge( array_diff_key( $stored_payload, $page_key_map ), $safe_values );
			$candidate_touched = array_values( array_unique( array_merge( array_diff( $this->submission->get_touched_fields( $response_id ), $page_keys ), array_intersect( $touched_input, $page_keys ) ) ) );
			$visibility        = $this->submission->evaluate_visibility( $snapshot['blocks'], $schema, $candidate, $candidate_touched, false );
			if ( ! $visibility->is_page_visible( $page_index ) || ! $this->is_authoritative_page( $page_index, $visibility, $history ) ) {
				return $this->error( 'pwforms_invalid_page_route', __( 'This form page is not currently available.', 'presswow-forms' ), 409 );
			}

			$sensitive = Sensitive_Values::from_request( $raw_sensitive, $schema, $this->route_field_keys( $pages, array_merge( $history, array( $page_index ) ), $visibility ) );
			if ( is_wp_error( $sensitive ) ) {
				return $sensitive;
			}

			$validator  = $this->submission->validator();
			$clock      = $validator->validation_clock();
			$normalized = $validator->normalize_page_values( $safe_values, $schema, $page_keys, $stored_payload, $candidate_touched, $visibility, $sensitive->values() );
			if ( is_wp_error( $normalized ) ) {
				return $normalized;
			}
			$valid = $validator->validate_page( $safe_values, $schema, $page, $visibility, array_merge( $stored_payload, $normalized['payload'] ), $clock, $sensitive->values() );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
			$saved = $this->submission->save_page( $response_id, $page_index, $normalized['payload'], $normalized['labels'], $pages, $normalized['touched'], $visibility );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}

			$next_page_index = $saved['visibility']->next_visible_page( $page_index );
			$visible_pages   = $saved['visibility']->visible_page_indexes();
			$form_id         = (int) get_post_meta( $response_id, Meta_Keys::SUBMISSION_FORM_ID, true );

			return new \WP_REST_Response(
				array(
					'success'              => true,
					'page_index'           => $page_index,
					'next_page_index'      => $next_page_index,
					'next_page_html'       => null === $next_page_index ? '' : $this->renderer->render_snapshot_page( $form_id, $next_page_index, $snapshot, $saved['payload'], $saved['effective']['label_position'] ),
					'is_last_page'         => null === $next_page_index,
					'page_count'           => count( $pages ),
					'visible_page_indexes' => $visible_pages,
					'visible_page_count'   => count( $visible_pages ),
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

	/** @param \WP_REST_Request<array<string, mixed>> $request */
	public function complete_item( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$sensitive = null;
		try {
			$response_id   = (int) $request->get_param( 'id' );
			$raw_sensitive = $this->extract_sensitive_param( $request );
			if ( is_wp_error( $raw_sensitive ) ) {
				return $raw_sensitive;
			}

			$replay = $this->submission->replay_completion( $response_id, (string) $request->get_header( 'X-PWForms-Token' ), $raw_sensitive );
			if ( null !== $replay ) {
				return $this->public_submission_response( $replay );
			}

			$draft    = $this->validate_draft_response( $response_id );
			$snapshot = is_wp_error( $draft ) ? $draft : $this->submission->get_schema_snapshot( $response_id );
			if ( is_wp_error( $snapshot ) ) {
				return $snapshot;
			}

			$schema     = $snapshot['schema'];
			$payload    = Sensitive_Values::safe_values( $this->submission->get_payload( $response_id ), $schema );
			$visibility = $this->submission->evaluate_visibility( $snapshot['blocks'], $schema, $payload, $this->submission->get_touched_fields( $response_id ), false );
			$sensitive  = Sensitive_Values::from_request( $raw_sensitive, $schema, $this->route_field_keys( $snapshot['pages'], $this->submission->get_page_history( $response_id ), $visibility ) );
			if ( is_wp_error( $sensitive ) ) {
				return $sensitive;
			}

			return $this->public_submission_response( $this->submission->complete_response( $response_id, $this->spam_context( $request, $this->client_ip ), null, $sensitive, $visibility ) );
		} catch ( \Throwable $throwable ) {
			return $this->handle_exception( $throwable );
		} finally {
			if ( $sensitive instanceof Sensitive_Values ) {
				$sensitive->close();
			}
		}
	}

	/**
	 * @param array<string, mixed> $draft
	 * @param array{version:int,digest:string,size:int,schema:array<string,array<string,mixed>>,pages:array<int,array<string,mixed>>,blocks:array<int,array<string,mixed>>} $snapshot
	 */
	private function draft_created_response( array $draft, array $snapshot ): \WP_REST_Response {
		return new \WP_REST_Response(
			$draft + array(
				'page_count'           => count( $snapshot['pages'] ),
				'visible_page_indexes' => $this->submission->evaluate_visibility( $snapshot['blocks'], $snapshot['schema'] )->visible_page_indexes(),
			),
			201
		);
	}

	/** @param array<int, int> $history */
	private function is_authoritative_page( int $page_index, Visibility_Result $visibility, array $history ): bool {
		return in_array( $page_index, $history, true )
			|| ( array() === $history ? ( $visibility->visible_page_indexes()[0] ?? null ) === $page_index : $visibility->next_visible_page( (int) end( $history ) ) === $page_index );
	}

	/**
	 * @param array<int, array<string, mixed>> $pages
	 * @param array<int, int>                  $route_indexes
	 * @return array<int, string>
	 */
	private function route_field_keys( array $pages, array $route_indexes, Visibility_Result $visibility ): array {
		$route   = array_fill_keys( $route_indexes, true );
		$visible = array_fill_keys( $visibility->visible_field_keys(), true );
		$keys    = array();
		foreach ( $pages as $page ) {
			if ( isset( $route[ (int) ( $page['index'] ?? -1 ) ] ) ) {
				foreach ( (array) ( $page['field_keys'] ?? array() ) as $key ) {
					if ( is_string( $key ) && isset( $visible[ $key ] ) ) {
						$keys[] = $key;
					}
				}
			}
		}

		return $keys;
	}
}

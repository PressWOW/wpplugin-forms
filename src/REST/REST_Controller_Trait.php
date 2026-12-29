<?php
/**
 * Shared REST controller helpers.
 *
 * @package PressWOW\Forms\REST
 */

declare( strict_types=1 );

namespace PressWOW\Forms\REST;

use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Client_IP;
use PressWOW\Forms\Services\Embed_Settings_Resolver;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Render_Generation_Token;
use PressWOW\Forms\Services\Response_Schema_Snapshot;
use PressWOW\Forms\Services\Sensitive_Values;
use PressWOW\Forms\Services\Silent_Submission_Result;
use PressWOW\Forms\Services\Submission_Service;
use PressWOW\Forms\Services\Verified_Render_Generation;

/**
 * Shared route registration, request parsing, error formatting, generation verification, and direct submission helpers.
 */
trait REST_Controller_Trait {

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	protected function default_render_generation(): Render_Generation_Token {
		return new Render_Generation_Token( new Response_Schema_Snapshot( new Form_Schema_Parser() ), new Embed_Settings_Resolver() );
	}

	/** @param callable(): (\WP_REST_Response|\WP_Error) $callback */
	protected function run_guarded( callable $callback ): \WP_REST_Response|\WP_Error {
		try {
			return $callback();
		} catch ( \Throwable $throwable ) {
			return $this->handle_exception( $throwable );
		}
	}

	protected function handle_exception( \Throwable $throwable ): \WP_Error {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional server-side debug logging when WP_DEBUG is enabled.
			error_log( sprintf( '[PressWOW Forms] %s: %s in %s:%d', $throwable::class, $throwable->getMessage(), $throwable->getFile(), $throwable->getLine() ) );
		}

		return $this->error( 'pwforms_server_error', __( 'The request could not be completed.', 'presswow-forms' ), 500 );
	}

	protected function error( string $code, string $message, int $status = 400 ): \WP_Error {
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}

	protected function require_published_form( int $form_id ): ?\WP_Error {
		$form = get_post( $form_id );

		return $form instanceof \WP_Post && Form_Post_Type::POST_TYPE === $form->post_type && 'publish' === $form->post_status
			? null
			: $this->error( 'pwforms_invalid_form', __( 'The requested form is not available.', 'presswow-forms' ), 404 );
	}

	protected function validate_draft_response( int $response_id ): \WP_Post|\WP_Error {
		$response = get_post( $response_id );
		if ( ! $response instanceof \WP_Post || Submission_Post_Type::POST_TYPE !== $response->post_type ) {
			return $this->error( 'pwforms_response_not_found', __( 'Submission not found.', 'presswow-forms' ), 404 );
		}

		return 'draft' === $response->post_status
			? $response
			: $this->error( 'pwforms_response_not_editable', __( 'This submission is no longer open for editing.', 'presswow-forms' ), 400 );
	}

	/** @return array<string, mixed> */
	protected function int_arg( bool $required = false, ?int $minimum = 0, bool $sanitize = true ): array {
		return array_filter(
			array(
				'type'              => 'integer',
				'required'          => $required,
				'minimum'           => $minimum,
				'sanitize_callback' => $sanitize ? 'absint' : null,
			),
			static fn( mixed $value ): bool => null !== $value
		);
	}

	/** @return array<string, mixed> */
	protected function string_arg( string $sanitize = 'sanitize_text_field' ): array {
		return array(
			'type'              => 'string',
			'required'          => false,
			'sanitize_callback' => $sanitize,
		);
	}

	/** @return array<string, mixed> */
	protected function object_arg( bool $required = false ): array {
		return array(
			'type'                 => 'object',
			'required'             => $required,
			'additionalProperties' => true,
		);
	}

	/** @return array<string, mixed> */
	protected function touched_fields_arg(): array {
		return array(
			'type'     => 'array',
			'required' => false,
			'default'  => array(),
			'items'    => array( 'type' => 'string' ),
		);
	}

	/** @return array<string, mixed> */
	protected function sensitive_values_arg(): array {
		return $this->object_arg( false );
	}

	/** @return array<string, array<string, mixed>> */
	protected function shared_submission_args( bool $values_required ): array {
		return array(
			'form_id'          => $this->int_arg( true, 1 ),
			'generation_token' => $this->string_arg(),
			'attempt_id'       => $this->string_arg(),
			'values'           => $this->object_arg( $values_required ),
			'sensitive_values' => $this->sensitive_values_arg(),
			'touched_fields'   => $this->touched_fields_arg(),
			'source_url'       => $this->string_arg( 'esc_url_raw' ),
			'source_id'        => $this->int_arg( false, 0 ),
			'embed_id'         => $this->string_arg(),
		);
	}

	/**
	 * @param \WP_REST_Request<array<string, mixed>> $request
	 * @return array{form_id: int, source_id: int, embed_id: string, source_url: string, attempt_id: string, touched_fields: array<int, string>}
	 */
	protected function extract_submission_context( \WP_REST_Request $request ): array {
		return array(
			'form_id'        => absint( $request->get_param( 'form_id' ) ),
			'source_id'      => absint( $request->get_param( 'source_id' ) ),
			'embed_id'       => sanitize_text_field( (string) $request->get_param( 'embed_id' ) ),
			'source_url'     => esc_url_raw( (string) $request->get_param( 'source_url' ) ),
			'attempt_id'     => sanitize_text_field( (string) $request->get_param( 'attempt_id' ) ),
			'touched_fields' => array_values( array_filter( (array) $request->get_param( 'touched_fields' ), 'is_string' ) ),
		);
	}

	/**
	 * @param \WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>|\WP_Error
	 */
	protected function extract_object_param( \WP_REST_Request $request, string $param, bool $required, string $error_code, string $error_message ): array|\WP_Error {
		$value = $request->get_param( $param );

		return ( null === $value && ! $required )
			? array()
			: ( is_array( $value ) ? $value : $this->error( $error_code, $error_message, 400 ) );
	}

	/**
	 * @param \WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>|\WP_Error
	 */
	protected function extract_values_param( \WP_REST_Request $request ): array|\WP_Error {
		return $this->extract_object_param( $request, 'values', true, 'pwforms_invalid_values', __( 'Submitted values must be an object.', 'presswow-forms' ) );
	}

	/**
	 * @param \WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>|\WP_Error
	 */
	protected function extract_sensitive_param( \WP_REST_Request $request ): array|\WP_Error {
		return $this->extract_object_param( $request, 'sensitive_values', false, 'pwforms_invalid_sensitive_values', __( 'The sensitive field data is invalid.', 'presswow-forms' ) );
	}

	/**
	 * @param \WP_REST_Request<array<string, mixed>>                                                                                           $request
	 * @param array{form_id: int, source_id: int, embed_id: string, source_url: string, attempt_id: string, touched_fields: array<int, string>} $context
	 */
	protected function verify_render_generation( Render_Generation_Token $render_generation, \WP_REST_Request $request, array $context ): Verified_Render_Generation|\WP_Error {
		return $render_generation->verify(
			sanitize_text_field( (string) $request->get_param( 'generation_token' ) ),
			$context['form_id'],
			$context['source_id'],
			$context['embed_id'],
			$context['source_url']
		);
	}

	/** @param array<string, mixed>|Silent_Submission_Result|\WP_Error $result */
	protected function public_submission_response( array|Silent_Submission_Result|\WP_Error $result ): \WP_REST_Response|\WP_Error {
		return is_wp_error( $result )
			? $result
			: new \WP_REST_Response( $result instanceof Silent_Submission_Result ? $result->public_response() : $result, 200 );
	}

	/**
	 * @param \WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, string>
	 */
	protected function spam_context( \WP_REST_Request $request, Client_IP $client_ip ): array {
		return array(
			'ip_address' => $client_ip->get(),
			'user_agent' => (string) $request->get_header( 'User-Agent' ),
			'referrer'   => (string) $request->get_header( 'Referer' ),
			'permalink'  => get_home_url(),
		);
	}

	/**
	 * Execute a direct single-page submission (shared by POST /submissions and POST /responses { complete: true }).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request
	 */
	protected function execute_direct_submission(
		Submission_Service $submission,
		Render_Generation_Token $render_generation,
		Client_IP $client_ip,
		\WP_REST_Request $request,
		bool $check_published_form = false,
		bool $require_single_page_response_route = false
	): \WP_REST_Response|\WP_Error {
		$sensitive = null;
		try {
			$values = $this->extract_values_param( $request );
			if ( is_wp_error( $values ) ) {
				return $values;
			}
			$raw_sensitive = $this->extract_sensitive_param( $request );
			if ( is_wp_error( $raw_sensitive ) ) {
				return $raw_sensitive;
			}

			$context = $this->extract_submission_context( $request );
			$replay  = $submission->replay_direct_request( $context['attempt_id'], $context['form_id'], $context['source_id'], $context['embed_id'], $values, $raw_sensitive, $context['touched_fields'] );
			if ( null !== $replay ) {
				return $this->public_submission_response( $replay );
			}

			$form_error = $check_published_form ? $this->require_published_form( $context['form_id'] ) : null;
			if ( null !== $form_error ) {
				return $form_error;
			}

			$generation = $this->verify_render_generation( $render_generation, $request, $context );
			if ( is_wp_error( $generation ) ) {
				return $generation;
			}

			$pages = $generation->snapshot['pages'];
			if ( $require_single_page_response_route && ( 1 !== count( $pages ) || 0 !== (int) $request->get_param( 'page_index' ) ) ) {
				return $this->error( 'pwforms_invalid_completion', __( 'Use the page-by-page response flow for multi-page forms.', 'presswow-forms' ), 400 );
			}

			$visibility = null;
			if ( 1 >= count( $pages ) ) {
				$schema     = $generation->snapshot['schema'];
				$visibility = $submission->evaluate_visibility( $generation->snapshot['blocks'], $schema, Sensitive_Values::safe_values( $values, $schema ), $context['touched_fields'], false );
				$sensitive  = Sensitive_Values::from_request( $raw_sensitive, $schema, $visibility->visible_field_keys() );
				if ( is_wp_error( $sensitive ) ) {
					return $sensitive;
				}
			}

			return $this->public_submission_response(
				$submission->submit( $context['form_id'], $values, $context['source_url'], $context['source_id'], $context['embed_id'], $context['touched_fields'], $sensitive, null, $generation, $context['attempt_id'], $visibility, $this->spam_context( $request, $client_ip ) )
			);
		} catch ( \Throwable $throwable ) {
			return $this->handle_exception( $throwable );
		} finally {
			if ( $sensitive instanceof Sensitive_Values ) {
				$sensitive->close();
			}
		}
	}
}

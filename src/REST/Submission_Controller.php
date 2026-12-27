<?php
/**
 * Submission REST controller.
 *
 * @package PressWOW\Forms\REST
 */

declare( strict_types=1 );

namespace PressWOW\Forms\REST;

use PressWOW\Forms\Services\Sensitive_Values;
use PressWOW\Forms\Services\Silent_Submission_Result;
use PressWOW\Forms\Services\Render_Generation_Token;
use PressWOW\Forms\Services\Response_Schema_Snapshot;
use PressWOW\Forms\Services\Embed_Settings_Resolver;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Submission_Service;

/**
 * Handles public form submissions.
 */
final class Submission_Controller {
	use REST_Controller_Trait;

	/**
	 * Constructor.
	 *
	 * @param Submission_Service           $submission_service Submission service.
	 * @param Render_Generation_Token|null $render_generation  Signed render token service.
	 */
	public function __construct(
		private Submission_Service $submission_service,
		private ?Render_Generation_Token $render_generation = null
	) {
		$this->render_generation = $this->render_generation ?? new Render_Generation_Token(
			new Response_Schema_Snapshot( new Form_Schema_Parser() ),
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
			'/submissions',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_submission' ),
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
						'items'    => array(
							'type' => 'string',
						),
					),
					'source_url'       => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'esc_url_raw',
					),
					// WX-3 trusted-context identifiers (non-secret). They only NAME
					// the embed placement; the server re-reads the trusted overrides
					// from post content. A tampered/absent pair falls back to the
					// form's own settings (fail-safe). They are NEVER a recipient/URL.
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
					// Accepted only so legacy clients receive a normal base-form
					// submission. Positional keys are never used for placement lookup.
					'embed_key'        => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * Create a submission.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_submission( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$sensitive = null;
		try {
			$values = $request->get_param( 'values' );
			if ( ! is_array( $values ) ) {
				return new \WP_Error(
					'pwforms_invalid_values',
					__( 'Submitted values must be an object.', 'presswow-forms' ),
					array( 'status' => 400 )
				);
			}

			$form_id       = absint( $request->get_param( 'form_id' ) );
			$source_id     = absint( $request->get_param( 'source_id' ) );
			$embed_id      = sanitize_text_field( (string) $request->get_param( 'embed_id' ) );
			$source_url    = esc_url_raw( (string) $request->get_param( 'source_url' ) );
			$attempt_id    = sanitize_text_field( (string) $request->get_param( 'attempt_id' ) );
			$raw_sensitive = $request->get_param( 'sensitive_values' );
			if ( null !== $raw_sensitive && ! is_array( $raw_sensitive ) ) {
				return new \WP_Error( 'pwforms_invalid_sensitive_values', __( 'The sensitive field data is invalid.', 'presswow-forms' ), array( 'status' => 400 ) );
			}
			$touched_fields = array_values( array_filter( (array) $request->get_param( 'touched_fields' ), 'is_string' ) );
			$replay         = $this->submission_service->replay_direct_request( $attempt_id, $form_id, $source_id, $embed_id, $values, $raw_sensitive ?? array(), $touched_fields );
			if ( null !== $replay ) {
				return is_wp_error( $replay ) ? $replay : new \WP_REST_Response( $replay, 200 );
			}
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
			$sensitive = $this->submission_service->sensitive_values_for_form(
				$form_id,
				$values,
				$raw_sensitive ?? array(),
				null,
				$generation->snapshot['schema'],
				$generation->snapshot['blocks'],
				$generation->snapshot['pages']
			);
			if ( is_wp_error( $sensitive ) ) {
				return $sensitive;
			}

			$provenance = $generation->placement->provenance;
			$result     = $this->submission_service->submit(
				$form_id,
				$values,
				$source_url,
				$source_id,
				$embed_id,
				$touched_fields,
				$sensitive,
				$provenance,
				$generation,
				$attempt_id
			);

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			return new \WP_REST_Response(
				$result instanceof Silent_Submission_Result ? $result->public_response() : $result,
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
}

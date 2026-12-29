<?php
/**
 * Submission REST controller.
 *
 * @package PressWOW\Forms\REST
 */

declare( strict_types=1 );

namespace PressWOW\Forms\REST;

use PressWOW\Forms\Services\Client_IP;
use PressWOW\Forms\Services\Render_Generation_Token;
use PressWOW\Forms\Services\Submission_Service;

/**
 * Handles public single-page form submissions.
 */
final class Submission_Controller {
	use REST_Controller_Trait;

	private Render_Generation_Token $render_generation;
	private Client_IP $client_ip;

	public function __construct(
		private Submission_Service $submission_service,
		?Render_Generation_Token $render_generation = null,
		?Client_IP $client_ip = null
	) {
		$this->render_generation = $render_generation ?? $this->default_render_generation();
		$this->client_ip         = $client_ip ?? new Client_IP();
	}

	/** Register REST routes. */
	public function register_routes(): void {
		register_rest_route(
			'pwforms/v1',
			'/submissions',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_submission' ),
				'permission_callback' => '__return_true',
				'args'                => $this->shared_submission_args( true ),
			)
		);
	}

	/**
	 * POST /submissions — single-page direct submission.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function create_submission( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		return $this->execute_direct_submission( $this->submission_service, $this->render_generation, $this->client_ip, $request );
	}
}

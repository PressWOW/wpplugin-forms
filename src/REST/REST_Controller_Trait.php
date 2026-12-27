<?php
/**
 * REST helpers.
 *
 * @package PressWOW\Forms\REST
 */

declare( strict_types=1 );

namespace PressWOW\Forms\REST;

use PressWOW\Forms\PostTypes\Submission_Post_Type;

/**
 * Shared REST helpers.
 */
trait REST_Controller_Trait {

	/**
	 * Convert exceptions to REST errors.
	 *
	 * @param \Throwable $throwable Throwable.
	 * @return \WP_Error
	 */
	protected function handle_exception( \Throwable $throwable ): \WP_Error {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional server-side debug logging when WP_DEBUG is enabled.
			error_log(
				sprintf(
					'[PressWOW Forms] %s: %s in %s:%d',
					$throwable::class,
					$throwable->getMessage(),
					$throwable->getFile(),
					$throwable->getLine()
				)
			);
		}

		return new \WP_Error(
			'pwforms_server_error',
			__( 'The request could not be completed.', 'presswow-forms' ),
			array( 'status' => 500 )
		);
	}

	/**
	 * Build a REST error with an HTTP status.
	 *
	 * @param string $code    Error code.
	 * @param string $message Error message.
	 * @param int    $status  HTTP status code.
	 * @return \WP_Error
	 */
	protected function error( string $code, string $message, int $status = 400 ): \WP_Error {
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/**
	 * Validate that a response (draft submission) exists and is still a draft.
	 *
	 * @param int $response_id Response post ID.
	 * @return \WP_Post|\WP_Error
	 */
	protected function validate_draft_response( int $response_id ): \WP_Post|\WP_Error {
		$response = get_post( $response_id );

		if ( ! $response instanceof \WP_Post || Submission_Post_Type::POST_TYPE !== $response->post_type ) {
			return $this->error(
				'pwforms_response_not_found',
				__( 'Submission not found.', 'presswow-forms' ),
				404
			);
		}

		if ( 'draft' !== $response->post_status ) {
			return $this->error(
				'pwforms_response_not_editable',
				__( 'This submission is no longer open for editing.', 'presswow-forms' ),
				400
			);
		}

		return $response;
	}
}

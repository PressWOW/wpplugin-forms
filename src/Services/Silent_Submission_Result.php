<?php
/**
 * Internal terminal result for a silently discarded submission.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/** Keeps rejection state out of the public REST payload. */
final readonly class Silent_Submission_Result {
	public function __construct(
		public string $redirect_url,
		public string $attempt_id = ''
	) {}

	/** @return array<string, mixed> */
	public function public_response(): array {
		$response = array(
			'success'      => true,
			'confirmation' => array( 'redirect_url' => $this->redirect_url ),
		);
		if ( '' !== $this->attempt_id ) {
			$response['attempt_id'] = $this->attempt_id;
		}

		return $response;
	}
}

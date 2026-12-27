<?php
/**
 * Single action result DTO.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

/**
 * The outcome of running one action: success flag, message, and audit meta.
 */
final class Action_Result {

	/**
	 * Whether Forms validated and accepted the stored output records.
	 */
	private bool $outputs_accepted = false;

	/**
	 * Accepted output records, isolated from mutable public provider outputs.
	 *
	 * @var array<int, mixed>
	 */
	private array $accepted_outputs = array();

	/**
	 * Constructor.
	 *
	 * @param bool                 $success Whether the action succeeded.
	 * @param string               $code    Machine error code ('' on success).
	 * @param string               $message Human-readable message (error text or '').
	 * @param array<string, mixed>    $meta    Audit metadata (e.g. resolved url/recipients).
	 * @param array<int|string, mixed> $outputs Raw provider outputs or accepted output records.
	 * @param string                  $status  Public status; normalized from success.
	 */
	public function __construct(
		public bool $success,
		public string $code = '',
		public string $message = '',
		public array $meta = array(),
		public array $outputs = array(),
		public string $status = ''
	) {
		$this->normalize_state();
	}

	/**
	 * Normalize mutable public state from the legacy success boolean.
	 *
	 * @return void
	 */
	private function normalize_state(): void {
		$this->status = $this->success
			? 'success'
			: ( 'skipped' === $this->status ? 'skipped' : 'failed' );

		if ( ! $this->success ) {
			$this->outputs = array();
		}
	}

	/**
	 * Build a success result.
	 *
	 * @param array<string, mixed>     $meta    Audit metadata.
	 * @param array<int|string, mixed> $outputs Raw provider outputs.
	 * @return self
	 */
	public static function ok( array $meta = array(), array $outputs = array() ): self {
		return new self( true, '', '', $meta, $outputs, 'success' );
	}

	/**
	 * Build a failure result.
	 *
	 * @param string               $code    Machine error code.
	 * @param string               $message Human-readable message.
	 * @param array<string, mixed> $meta    Audit metadata.
	 * @return self
	 */
	public static function fail( string $code, string $message = '', array $meta = array() ): self {
		return new self( false, $code, $message, $meta, array(), 'failed' );
	}

	/**
	 * Build a skipped result.
	 *
	 * @param string               $code    Machine status code.
	 * @param string               $message Human-readable message.
	 * @param array<string, mixed> $meta    Audit metadata.
	 * @return self
	 */
	public static function skip( string $code, string $message = '', array $meta = array() ): self {
		return new self( false, $code, $message, $meta, array(), 'skipped' );
	}

	/**
	 * Return a result carrying the accepted output records.
	 *
	 * Failed and skipped results can never retain outputs.
	 *
	 * @param array<int, mixed> $outputs Accepted output records.
	 * @return self
	 */
	public function with_outputs( array $outputs ): self {
		$result = new self(
			$this->success,
			$this->code,
			$this->message,
			$this->meta,
			$outputs,
			$this->status
		);

		if ( $result->success ) {
			$result->outputs_accepted = true;
			$result->accepted_outputs = $outputs;
		}

		return $result;
	}

	/** Remove exact request secrets from provider-controlled result state. */
	/** @param array<string, string> $sensitive_values Exact scoped values. */
	public function without_sensitive_data( array $sensitive_values ): self {
		$secrets = array_values( array_filter( $sensitive_values, static fn( string $value ): bool => '' !== $value ) );
		$message = $this->contains_secret( $this->message, $secrets )
			? __( 'The action could not be completed.', 'presswow-forms' )
			: $this->message;
		$code    = $this->contains_secret( $this->code, $secrets )
			? 'action_result_redacted'
			: sanitize_key( $this->code );
		$meta    = $this->redact_value( $this->meta, $secrets );
		$outputs = $this->redact_value( $this->outputs, $secrets );

		return new self(
			$this->success,
			$code,
			$message,
			is_array( $meta ) ? $meta : array(),
			is_array( $outputs ) ? $outputs : array(),
			$this->status
		);
	}

	/** @param array<int, string> $secrets Exact values. */
	private function redact_value( mixed $value, array $secrets ): mixed {
		if ( is_array( $value ) ) {
			$clean = array();
			foreach ( $value as $key => $item ) {
				$clean_key = $key;
				if ( is_string( $key ) && $this->contains_secret( $key, $secrets ) ) {
					$clean_key = 'redacted';
					$suffix    = 1;
					while ( array_key_exists( $clean_key, $clean ) ) {
						$clean_key = 'redacted_' . $suffix;
						++$suffix;
					}
				}
				$clean[ $clean_key ] = $this->redact_value( $item, $secrets );
			}
			return $clean;
		}
		if ( is_string( $value ) && $this->contains_secret( $value, $secrets ) ) {
			return '[redacted]';
		}
		return is_scalar( $value ) || null === $value ? $value : null;
	}

	/** @param array<int, string> $secrets Exact values. */
	private function contains_secret( string $value, array $secrets ): bool {
		foreach ( $secrets as $secret ) {
			if ( str_contains( $value, $secret ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Serialize for storage in submission meta.
	 *
	 * @return array{success: bool, code: string, message: string, meta: array<string, mixed>, status: string, outputs: array<int|string, mixed>}
	 */
	public function to_storage(): array {
		$this->normalize_state();

		return array(
			'success' => $this->success,
			'code'    => $this->code,
			'message' => $this->message,
			'meta'    => $this->meta,
			'status'  => $this->status,
			'outputs' => $this->success && $this->outputs_accepted ? $this->accepted_outputs : array(),
		);
	}
}

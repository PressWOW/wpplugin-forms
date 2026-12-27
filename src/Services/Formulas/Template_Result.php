<?php
/**
 * Immutable formula-template result.
 *
 * @package PressWOW\Forms\Services\Formulas
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Formulas;

/**
 * Carries resolved inert text or a stable template error.
 */
final readonly class Template_Result {

	/**
	 * @param bool               $success      Whether resolution succeeded.
	 * @param string|null        $value        Resolved inert text.
	 * @param string|null        $code         Stable error code.
	 * @param string             $message      Safe human-readable message.
	 * @param array<int, string> $dependencies Canonical dependencies.
	 */
	private function __construct(
		public bool $success,
		public ?string $value,
		public ?string $code,
		public string $message,
		public array $dependencies
	) {}

	/** @param array<int, string> $dependencies Canonical dependencies. */
	public static function success( string $value, array $dependencies = array() ): self {
		return new self( true, $value, null, '', array_values( $dependencies ) );
	}

	/** @param array<int, string> $dependencies Known dependencies. */
	public static function error( string $code, array $dependencies = array() ): self {
		return new self(
			false,
			null,
			$code,
			__( 'The formula template could not be resolved.', 'presswow-forms' ),
			array_values( $dependencies )
		);
	}
}

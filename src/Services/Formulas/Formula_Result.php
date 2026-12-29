<?php
/**
 * Immutable formula evaluation result.
 *
 * @package PressWOW\Forms\Services\Formulas
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Formulas;

/** Carries either one inert scalar value or a stable formula error code. */
final readonly class Formula_Result {

	/** @param array<int, string> $dependencies Canonical dependencies in encounter order. */
	private function __construct(
		public bool $success,
		public string|float|int|bool|null $value,
		public ?string $type,
		public ?string $error,
		public array $dependencies
	) {}

	/** @param array<int, string> $dependencies Canonical dependencies. */
	public static function success( string|float|int|bool $value, string $type, array $dependencies = array() ): self {
		return new self( true, $value, $type, null, array_values( $dependencies ) );
	}

	/** @param array<int, string> $dependencies Known dependencies. */
	public static function error( string $error, array $dependencies = array() ): self {
		return new self( false, null, null, $error, array_values( $dependencies ) );
	}

	/** @return array{success: bool, value: string|float|int|bool|null, type: string|null, error: string|null, dependencies: array<int, string>} */
	public function to_array(): array {
		return array(
			'success'      => $this->success,
			'value'        => $this->value,
			'type'         => $this->type,
			'error'        => $this->error,
			'dependencies' => $this->dependencies,
		);
	}
}

<?php
/**
 * Immutable formula evaluation result.
 *
 * @package PressWOW\Forms\Services\Formulas
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Formulas;

/**
 * Carries either one inert scalar value or a stable formula error code.
 */
final readonly class Formula_Result {

	/**
	 * @param bool                      $success      Whether evaluation succeeded.
	 * @param string|float|int|bool|null $value        Scalar result value.
	 * @param string|null               $type         Formula scalar type.
	 * @param string|null               $error        Stable error code.
	 * @param array<int, string>         $dependencies Canonical dependencies in encounter order.
	 */
	private function __construct(
		public bool $success,
		public string|float|int|bool|null $value,
		public ?string $type,
		public ?string $error,
		public array $dependencies
	) {}

	/**
	 * Create a successful result.
	 *
	 * @param string|float|int|bool $value        Scalar result.
	 * @param string                $type         Formula scalar type.
	 * @param array<int, string>    $dependencies Canonical dependencies.
	 * @return self
	 */
	public static function success( string|float|int|bool $value, string $type, array $dependencies = array() ): self {
		return new self( true, $value, $type, null, array_values( $dependencies ) );
	}

	/**
	 * Create a failed result.
	 *
	 * @param string             $error        Stable error code.
	 * @param array<int, string> $dependencies Known dependencies.
	 * @return self
	 */
	public static function error( string $error, array $dependencies = array() ): self {
		return new self( false, null, null, $error, array_values( $dependencies ) );
	}

	/**
	 * Return the shared JavaScript/PHP result shape.
	 *
	 * @return array{success: bool, value: string|float|int|bool|null, type: string|null, error: string|null, dependencies: array<int, string>}
	 */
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

<?php
/**
 * Request-scoped sensitive field bag.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

/**
 * Holds exact Password strings outside every persistable field collection.
 */
final class Transient_Field_Bag {

	/** @var array<string, string> */
	private array $values;

	/** @var array<string, string> */
	private array $labels;

	private bool $closed = false;

	/** A Closure makes accidental native serialization fail closed. */
	private \Closure $serialization_guard;

	/**
	 * @param array<string, string> $values Exact values.
	 * @param array<string, string> $labels Safe schema labels.
	 */
	public function __construct( array $values, array $labels = array() ) {
		$this->values              = $values;
		$this->labels              = $labels;
		$this->serialization_guard = static fn(): null => null;
	}

	public function get( string $key ): ?string {
		( $this->serialization_guard )();
		return $this->closed ? null : ( $this->values[ $key ] ?? null );
	}

	/** @return array<string, string> */
	public function values(): array {
		( $this->serialization_guard )();
		return $this->closed ? array() : $this->values;
	}

	/**
	 * Return value-free authoritative Password keys mapped to safe labels for preflight.
	 *
	 * @return array<string, string>
	 */
	public function preflight_labels(): array {
		( $this->serialization_guard )();
		if ( $this->closed ) {
			return array();
		}

		$present = array();
		foreach ( array_keys( $this->values ) as $key ) {
			if ( '' !== trim( (string) $key ) ) {
				$present[ $key ] = $this->labels[ $key ] ?? '';
			}
		}

		return $present;
	}

	/** Return a least-privilege resolver containing only explicitly selected fields. */
	/** @param array<int, string> $references Explicit stable keys or unique authored labels. */
	public function scope( array $references ): Sensitive_Action_Context {
		( $this->serialization_guard )();
		if ( $this->closed ) {
			return new Sensitive_Action_Context( array(), array() );
		}

		$allowed = array();
		foreach ( $references as $reference ) {
			$key = $this->reference_key( $reference );
			if ( null !== $key ) {
				$allowed[ $key ] = true;
			}
		}
		return new Sensitive_Action_Context(
			array_intersect_key( $this->values, $allowed ),
			array_intersect_key( $this->labels, $allowed )
		);
	}

	/** Resolve the editor placeholder contract without granting ambiguous labels. */
	private function reference_key( string $reference ): ?string {
		$needle = mb_convert_case( trim( $reference ), MB_CASE_FOLD, 'UTF-8' );
		foreach ( array_keys( $this->labels + $this->values ) as $key ) {
			if ( mb_convert_case( trim( $key ), MB_CASE_FOLD, 'UTF-8' ) === $needle ) {
				return $key;
			}
		}

		$matches = array();
		foreach ( $this->labels as $key => $label ) {
			if ( mb_convert_case( trim( $label ), MB_CASE_FOLD, 'UTF-8' ) === $needle ) {
				$matches[] = $key;
			}
		}

		return 1 === count( $matches ) ? $matches[0] : null;
	}

	/** Clear references at the end of the owning request. */
	public function close(): void {
		$this->values = array();
		$this->labels = array();
		$this->closed = true;
	}
}

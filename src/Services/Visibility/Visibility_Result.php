<?php
/**
 * Immutable server visibility result.
 *
 * @package PressWOW\Forms\Services\Visibility
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Visibility;

/** Carries the effective state produced by one ordered visibility pass. */
final readonly class Visibility_Result {

	/**
	 * @param array<string, bool>        $conditions        Condition results by runtime ID.
	 * @param array<string, string|null> $errors            Stable condition errors by runtime ID.
	 * @param array<string, bool>        $fields            Effective field visibility by key.
	 * @param array<int, bool>           $pages             Effective page visibility by authored index.
	 * @param array<string, mixed>       $expression_values Ordered effective formula values.
	 */
	public function __construct(
		private array $conditions,
		private array $errors,
		private array $fields,
		private array $pages,
		private array $expression_values
	) {}

	/** @return array<string, bool> */
	public function conditions(): array {
		return $this->conditions;
	}

	/** @return array<string, string|null> */
	public function errors(): array {
		return $this->errors;
	}

	/** @return array<string, bool> */
	public function fields(): array {
		return $this->fields;
	}

	/** @return array<int, bool> */
	public function pages(): array {
		return $this->pages;
	}

	/** @return array<string, mixed> */
	public function expression_values(): array {
		return $this->expression_values;
	}

	public function is_field_visible( string $key ): bool {
		return $this->fields[ $key ] ?? false;
	}

	public function is_page_visible( int $index ): bool {
		return $this->pages[ $index ] ?? false;
	}

	/** @return array<int, string> */
	public function visible_field_keys(): array {
		return array_keys( array_filter( $this->fields ) );
	}

	/** @return array<int, int> */
	public function visible_page_indexes(): array {
		return array_map( 'intval', array_keys( array_filter( $this->pages ) ) );
	}

	public function next_visible_page( int $after_index ): ?int {
		foreach ( $this->pages as $index => $visible ) {
			if ( $visible && (int) $index > $after_index ) {
				return (int) $index;
			}
		}
		return null;
	}

	/**
	 * @param array<string, mixed> $values Values.
	 * @return array<string, mixed>
	 */
	public function filter_visible_values( array $values ): array {
		return array_intersect_key( $values, array_filter( $this->fields ) );
	}
}

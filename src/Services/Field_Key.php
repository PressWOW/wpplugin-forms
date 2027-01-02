<?php
/**
 * Field key derivation.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/** Derives stable, unique field keys from labels in document order. */
final class Field_Key {

	public const EMPTY_LABEL_KEY = 'field';

	/**
	 * Assign a unique key to every field in document order.
	 *
	 * @param array<int, array{label?: string, fieldKey?: string}> $fields Ordered field descriptors.
	 * @return array<int, string>
	 */
	public static function assign( array $fields ): array {
		$taken       = array();
		$stored_keys = array();

		// Pass 1: reserve every stored key so derived keys can never collide with one.
		foreach ( $fields as $index => $field ) {
			$stored                = self::sanitize_reference( (string) ( $field['fieldKey'] ?? '' ) );
			$stored_keys[ $index ] = $stored;
			if ( '' !== $stored ) {
				$taken[ $stored ] = true;
			}
		}

		// Pass 2: emit unique keys; stored keys pass through once, collisions get `-n`.
		$keys    = array();
		$emitted = array();
		foreach ( $fields as $index => $field ) {
			$stored = $stored_keys[ $index ];
			if ( '' !== $stored && ! isset( $emitted[ $stored ] ) ) {
				$keys[ $index ]     = $stored;
				$emitted[ $stored ] = true;
				continue;
			}

			$base   = '' !== $stored ? $stored : self::base_from_label( (string) ( $field['label'] ?? '' ) );
			$key    = $base;
			$suffix = 2;
			while ( isset( $taken[ $key ] ) ) {
				$key = $base . '-' . ( $suffix++ );
			}

			$taken[ $key ]   = true;
			$emitted[ $key ] = true;
			$keys[ $index ]  = $key;
		}

		return $keys;
	}

	/** Derive the base key for a label before uniqueness resolution. */
	public static function base_from_label( string $label ): string {
		$derived = sanitize_title( $label );
		return '' !== $derived ? $derived : self::EMPTY_LABEL_KEY;
	}

	/** Sanitize a field-key reference while preserving percent-encoded UTF-8 slugs. */
	public static function sanitize_reference( string $key ): string {
		$normalized = strtolower( $key );
		if ( str_contains( $normalized, '%' ) && 1 === preg_match( '/^(?:[a-z0-9_-]|%[a-f0-9]{2})+$/', $normalized ) ) {
			return $normalized;
		}

		return sanitize_key( $key );
	}
}

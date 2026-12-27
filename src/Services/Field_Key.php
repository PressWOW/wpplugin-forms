<?php
/**
 * Field key derivation.
 *
 * Editors never enter a field key. The key that becomes the input `name` and
 * the submission-schema key is derived from the field LABEL, identically by the
 * renderer and the schema parser (both walk the same block tree server-side).
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/**
 * Derives stable, unique field keys from labels.
 *
 * Stateless static helper so the renderer and the parser can share the exact
 * derivation without dependency-injection churn. The algorithm is:
 *
 *   1. A non-empty, stored `fieldKey` attribute is honoured verbatim
 *      (back-compat: old saved forms and in-flight integrations keep their
 *      keys). Only an empty/absent `fieldKey` is derived.
 *   2. A derived base is `sanitize_title( label )`; a blank label yields
 *      `field`.
 *   3. Uniqueness within a single form is enforced in document order by
 *      appending `-2`, `-3`, … to collisions. Stored legacy keys are reserved
 *      in a first pass so a derived key can never collide with a stored one.
 *
 * Determinism note: because every stored key is reserved up front and derived
 * keys are then assigned in document order, the renderer and the parser produce
 * identical keys as long as they feed fields in the same document order.
 */
final class Field_Key {

	/**
	 * Fallback base used when a label sanitizes to an empty string.
	 */
	public const EMPTY_LABEL_KEY = 'field';

	/**
	 * Assign a unique key to every field, in document order.
	 *
	 * Two passes: reserve all stored (legacy) keys first, then derive keys for
	 * the remaining fields from their labels. The input order IS the document
	 * order; both the renderer and the parser must pass fields in that order.
	 *
	 * @param array<int, array{label?: string, fieldKey?: string}> $fields Ordered field descriptors.
	 * @return array<int, string> Keys aligned by index with the input.
	 */
	public static function assign( array $fields ): array {
		$taken = array();

		// Pass 1: reserve every stored (legacy) key verbatim so derived keys
		// can never collide with one, regardless of document order.
		foreach ( $fields as $field ) {
			$stored = sanitize_key( (string) ( $field['fieldKey'] ?? '' ) );
			if ( '' !== $stored ) {
				$taken[ $stored ] = true;
			}
		}

		// Pass 2: emit a key per field. Stored keys pass through; derived keys
		// get a deterministic `-n` suffix on collision.
		$keys    = array();
		$emitted = array();
		foreach ( $fields as $index => $field ) {
			$stored = sanitize_key( (string) ( $field['fieldKey'] ?? '' ) );
			if ( '' !== $stored && ! isset( $emitted[ $stored ] ) ) {
				$keys[ $index ]     = $stored;
				$emitted[ $stored ] = true;
				continue;
			}

			$base   = '' !== $stored ? $stored : self::base_from_label( (string) ( $field['label'] ?? '' ) );
			$key    = $base;
			$suffix = 2;
			while ( isset( $taken[ $key ] ) ) {
				$key = $base . '-' . $suffix;
				++$suffix;
			}

			$taken[ $key ]   = true;
			$emitted[ $key ] = true;
			$keys[ $index ]  = $key;
		}

		return $keys;
	}

	/**
	 * Derive the base key for a label, before uniqueness resolution.
	 *
	 * @param string $label Raw field label.
	 * @return string Non-empty base key.
	 */
	public static function base_from_label( string $label ): string {
		$derived = sanitize_title( $label );

		return '' !== $derived ? $derived : self::EMPTY_LABEL_KEY;
	}

	/**
	 * Sanitize a field-key reference without destroying encoded UTF-8 slugs.
	 *
	 * `sanitize_title()` represents non-Latin labels with percent-encoded UTF-8
	 * bytes. Passing that derived key through `sanitize_key()` removes the
	 * percent signs and changes its identity. Preserve only the canonical slug
	 * alphabet plus complete percent-encoded byte triplets; retain the legacy
	 * `sanitize_key()` contract for ordinary stored keys.
	 *
	 * @param string $key Field-key reference.
	 * @return string Canonical field-key reference.
	 */
	public static function sanitize_reference( string $key ): string {
		$normalized = strtolower( $key );
		if (
			str_contains( $normalized, '%' )
			&& 1 === preg_match( '/^(?:[a-z0-9_-]|%[a-f0-9]{2})+$/', $normalized )
		) {
			return $normalized;
		}

		return sanitize_key( $key );
	}
}

<?php
/**
 * Accessible names for form action buttons.
 *
 * @package PressWOW\Forms\Blocks
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Blocks;

/**
 * Preserves empty visible labels while naming their actions for assistive tech.
 */
final class Button_Accessibility {

	private const ACTIONS = array( 'submit', 'reset', 'next', 'previous' );

	/**
	 * Normalize a saved button action.
	 *
	 * @param string $action Raw action.
	 * @return string Supported action.
	 */
	public static function normalize_action( string $action ): string {
		return in_array( $action, self::ACTIONS, true ) ? $action : 'submit';
	}

	/**
	 * Get the localized fallback name for an action.
	 *
	 * @param string $action Raw action.
	 * @return string Localized action name.
	 */
	public static function fallback_name( string $action ): string {
		return match ( self::normalize_action( $action ) ) {
			'reset'    => __( 'Reset', 'presswow-forms' ),
			'next'     => __( 'Next', 'presswow-forms' ),
			'previous' => __( 'Previous', 'presswow-forms' ),
			default    => __( 'Submit', 'presswow-forms' ),
		};
	}

	/**
	 * Allocate collision-free fallback names for one button group.
	 *
	 * Non-empty entries correspond to buttons whose visible text is empty.
	 *
	 * @param array<int, array<string, mixed>> $buttons Ordered button attributes.
	 * @return array<int, string> Accessible fallback names by button index.
	 */
	public static function group_fallback_names( array $buttons ): array {
		$normalized          = array();
		$empty_action_counts = array_fill_keys( self::ACTIONS, 0 );
		$used                = array();

		foreach ( $buttons as $index => $attributes ) {
			$text   = sanitize_text_field( (string) ( $attributes['text'] ?? __( 'Submit', 'presswow-forms' ) ) );
			$action = self::normalize_action( (string) ( $attributes['action'] ?? 'submit' ) );

			$normalized[ $index ] = array(
				'text'   => $text,
				'action' => $action,
			);
			if ( '' !== $text ) {
				$used[ self::fold_name( $text ) ] = true;
			} else {
				++$empty_action_counts[ $action ];
			}
		}

		$names = array_fill( 0, count( $buttons ), '' );

		foreach ( $normalized as $index => $button ) {
			if ( '' !== $button['text'] ) {
				continue;
			}

			$action    = $button['action'];
			$base      = self::fallback_name( $action );
			$candidate = $base;

			if ( 1 < $empty_action_counts[ $action ] || isset( $used[ self::fold_name( $candidate ) ] ) ) {
				$suffix = 1;
				do {
					$candidate = sprintf( '%1$s %2$d', $base, $suffix++ );
				} while ( isset( $used[ self::fold_name( $candidate ) ] ) );
			}

			$names[ $index ]                       = $candidate;
			$used[ self::fold_name( $candidate ) ] = true;
		}

		return $names;
	}

	/**
	 * Fold a name for case-insensitive collision checks.
	 *
	 * @param string $name Accessible name.
	 * @return string Folded name.
	 */
	private static function fold_name( string $name ): string {
		if ( function_exists( 'mb_strtolower' ) ) {
			return mb_strtolower( $name, 'UTF-8' );
		}

		return strtolower( $name );
	}
}

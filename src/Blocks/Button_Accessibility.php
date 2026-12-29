<?php
/**
 * Accessible names for form action buttons.
 *
 * @package PressWOW\Forms\Blocks
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Blocks;

/** Preserves empty visible labels while naming their actions for assistive tech. */
final class Button_Accessibility {

	private const ACTIONS = array( 'submit', 'reset', 'next', 'previous' );

	public static function normalize_action( string $action ): string {
		return in_array( $action, self::ACTIONS, true ) ? $action : 'submit';
	}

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
	 * @param array<int, array<string, mixed>> $buttons Ordered button attributes.
	 * @return array<int, string>
	 */
	public static function group_fallback_names( array $buttons ): array {
		$normalized   = array();
		$empty_counts = array_fill_keys( self::ACTIONS, 0 );
		$used         = array();

		foreach ( $buttons as $index => $attributes ) {
			$text                 = sanitize_text_field( (string) ( $attributes['text'] ?? __( 'Submit', 'presswow-forms' ) ) );
			$action               = self::normalize_action( (string) ( $attributes['action'] ?? 'submit' ) );
			$normalized[ $index ] = array(
				'text'   => $text,
				'action' => $action,
			);
			if ( '' !== $text ) {
				$used[ mb_strtolower( $text, 'UTF-8' ) ] = true;
			} else {
				++$empty_counts[ $action ];
			}
		}

		$names = array_fill( 0, count( $buttons ), '' );
		foreach ( $normalized as $index => $button ) {
			if ( '' !== $button['text'] ) {
				continue;
			}

			$base      = self::fallback_name( $button['action'] );
			$candidate = $base;
			if ( 1 < $empty_counts[ $button['action'] ] || isset( $used[ mb_strtolower( $candidate, 'UTF-8' ) ] ) ) {
				$suffix = 1;
				do {
					$candidate = $base . ' ' . ( $suffix++ );
				} while ( isset( $used[ mb_strtolower( $candidate, 'UTF-8' ) ] ) );
			}

			$names[ $index ]                              = $candidate;
			$used[ mb_strtolower( $candidate, 'UTF-8' ) ] = true;
		}

		return $names;
	}
}

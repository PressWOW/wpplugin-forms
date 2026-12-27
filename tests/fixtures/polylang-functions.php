<?php
/** Polylang function stubs for integration tests. */

declare( strict_types=1 );

if ( ! function_exists( 'pll_get_post' ) ) {
	function pll_get_post( int $post_id, string $language = '' ): int {
		return absint( $GLOBALS['pwforms_pll_translations'][ $post_id ][ $language ] ?? 0 );
	}
}

if ( ! function_exists( 'pll_get_post_language' ) ) {
	function pll_get_post_language( int $post_id, string $field = 'slug' ): string {
		unset( $field );
		return (string) ( $GLOBALS['pwforms_pll_languages'][ $post_id ] ?? '' );
	}
}

if ( ! function_exists( 'pll_current_language' ) ) {
	function pll_current_language( string $field = 'slug' ): string {
		unset( $field );
		return (string) ( $GLOBALS['pwforms_pll_current'] ?? '' );
	}
}

if ( ! function_exists( 'pll_get_post_translations' ) ) {
	/** @return array<string, int> */
	function pll_get_post_translations( int $post_id ): array {
		return (array) ( $GLOBALS['pwforms_pll_translations'][ $post_id ] ?? array() );
	}
}

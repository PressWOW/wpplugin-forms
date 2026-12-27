<?php
/** PressWOW Multi-Language function stubs for integration tests. */

declare( strict_types=1 );

if ( ! function_exists( 'pwmlang_get_current_language' ) ) {
	function pwmlang_get_current_language(): string {
		return (string) ( $GLOBALS['pwforms_pwmlang_current'] ?? '' );
	}
}

if ( ! function_exists( 'pwmlang_get_post_language' ) ) {
	function pwmlang_get_post_language( int $post_id ): string {
		return (string) ( $GLOBALS['pwforms_pwmlang_languages'][ $post_id ] ?? '' );
	}
}

if ( ! function_exists( 'pwmlang_get_post_translations' ) ) {
	/** @return array<string, int> */
	function pwmlang_get_post_translations( int $post_id ): array {
		return (array) ( $GLOBALS['pwforms_pwmlang_translations'][ $post_id ] ?? array() );
	}
}

if ( ! function_exists( 'pwmlang_get_authoritative_post_translations' ) ) {
	/** @return array<string, int> */
	function pwmlang_get_authoritative_post_translations( int $post_id ): array {
		if ( ! current_user_can( 'manage_options' ) ) {
			return array();
		}
		$translations = (array) ( $GLOBALS['pwforms_pwmlang_authoritative_translations'][ $post_id ] ?? array() );
		foreach ( $translations as $translated_id ) {
			if ( ! current_user_can( 'edit_post', absint( $translated_id ) ) ) {
				return array();
			}
		}
		return $translations;
	}
}

if ( ! function_exists( 'pwmlang_get_post_translation' ) ) {
	function pwmlang_get_post_translation( int $post_id, string $language ): int {
		return absint( $GLOBALS['pwforms_pwmlang_translations'][ $post_id ][ $language ] ?? 0 );
	}
}

if ( ! function_exists( 'pwmlang_get_post_type_mode' ) ) {
	function pwmlang_get_post_type_mode( string $post_type ): string {
		return (string) ( $GLOBALS['pwforms_pwmlang_modes'][ $post_type ] ?? 'off' );
	}
}

if ( ! function_exists( 'pwmlang_get_projected_post_content' ) ) {
	function pwmlang_get_projected_post_content( int $post_id, ?string $language = null ): string {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return '';
		}
		$language ??= pwmlang_get_current_language();
		$allowed = current_user_can( 'edit_post', $post_id ) || is_post_publicly_viewable( $post );
		if ( true !== apply_filters( 'pwmlang_can_read_projected_post_content', $allowed, $post, $post_id, $language ) ) {
			return '';
		}
		$content = (string) get_post_field( 'post_content', $post_id, 'raw' );
		if ( 'integrated' !== pwmlang_get_post_type_mode( $post->post_type ) ) {
			return $content;
		}
		$projected = preg_replace_callback(
			'/\[([a-z][a-z0-9_-]*)\](.*?)\[\/\1\]/s',
			static fn( array $match ): string => $language === $match[1] ? (string) $match[2] : '',
			$content
		);
		return is_string( $projected ) ? $projected : '';
	}
}

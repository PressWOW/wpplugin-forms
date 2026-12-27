<?php
/**
 * PHPUnit bootstrap for pure PHP unit tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

$autoload = dirname( __DIR__, 2 ) . '/vendor/autoload.php';

if ( ! is_readable( $autoload ) ) {
	throw new RuntimeException( 'Composer autoload file not found. Run composer install before PHPUnit.' );
}

require_once $autoload;

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private string $code;
		private string $message;
		private mixed $data;

		public function __construct( string $code = '', string $message = '', mixed $data = null ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		public function get_error_data(): mixed {
			return $this->data;
		}
	}
}

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		if ( isset( $GLOBALS['pwforms_unit_translation_calls'] ) && is_array( $GLOBALS['pwforms_unit_translation_calls'] ) ) {
			$GLOBALS['pwforms_unit_translation_calls'][] = array( $text, $domain );
		}
		return $text;
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( mixed $key ): string {
		$key = strtolower( (string) $key );
		return preg_replace( '/[^a-z0-9_\\-]/', '', $key ) ?? '';
	}
}

if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( mixed $title, string $fallback = '', string $context = 'save' ): string {
		unset( $fallback, $context );
		$title = strtolower( strip_tags( (string) $title ) );
		$title = preg_replace( '/[^a-z0-9\\s\\-_]/', '', $title ) ?? '';
		$title = preg_replace( '/[\\s_]+/', '-', $title ) ?? '';
		$title = preg_replace( '/-+/', '-', $title ) ?? '';
		return trim( $title, '-' );
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( mixed $text ): string {
		return strip_tags( (string) $text );
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( mixed $value ): string {
		$value = wp_strip_all_tags( $value );
		$value = preg_replace( '/[\r\n\t ]+/', ' ', $value ) ?? '';
		return trim( $value );
	}
}

if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( mixed $value ): string {
		$value = wp_strip_all_tags( $value );
		$value = preg_replace( "/[ \t]+/", ' ', $value ) ?? '';
		return trim( $value );
	}
}

if ( ! function_exists( 'wp_check_invalid_utf8' ) ) {
	function wp_check_invalid_utf8( string $text, bool $strip = false ): string {
		if ( '' === $text || 1 === preg_match( '//u', $text ) ) {
			return $text;
		}

		if ( $strip && function_exists( 'iconv' ) ) {
			$clean = iconv( 'UTF-8', 'UTF-8//IGNORE', $text );
			return false === $clean ? '' : $clean;
		}

		return '';
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false {
		return json_encode( $value, $flags, $depth );
	}
}

if ( ! function_exists( 'sanitize_email' ) ) {
	function sanitize_email( mixed $value ): string {
		$value = trim( (string) $value );
		return preg_replace( '/[^a-zA-Z0-9.@_+\\-]/', '', $value ) ?? '';
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	/**
	 * Minimal pass-through apply_filters for pure-unit action tests.
	 *
	 * No filters are registered in the unit context, so the value is returned
	 * unchanged. Mirrors the real signature loosely.
	 */
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
		unset( $hook, $args );
		return $value;
	}
}

// Stateful stubs for get_post_meta / get_option, configurable per-test via the
// $GLOBALS arrays below. Pure-unit tests of Action_Resolver's legacy seed drive
// these instead of standing up WordPress.
$GLOBALS['pwforms_unit_post_meta'] = $GLOBALS['pwforms_unit_post_meta'] ?? array();
$GLOBALS['pwforms_unit_options']   = $GLOBALS['pwforms_unit_options'] ?? array();

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( int $post_id, string $key = '', bool $single = false ) {
		$store = $GLOBALS['pwforms_unit_post_meta'][ $post_id ] ?? array();
		if ( '' === $key ) {
			return $store;
		}
		$value = $store[ $key ] ?? '';
		return $single ? $value : array( $value );
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $name, mixed $default_value = false ): mixed {
		return $GLOBALS['pwforms_unit_options'][ $name ] ?? $default_value;
	}
}

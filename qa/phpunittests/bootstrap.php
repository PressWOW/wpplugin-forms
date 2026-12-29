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

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( mixed $thing ): bool {
		return $thing instanceof WP_Error;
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

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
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
	function wp_strip_all_tags( mixed $text, bool $remove_breaks = false ): string {
		$text = strip_tags( (string) $text );
		if ( $remove_breaks ) {
			$text = preg_replace( '/[\r\n\t ]+/', ' ', $text ) ?? '';
		}
		return trim( $text );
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

if ( ! function_exists( 'wp_kses_normalize_entities' ) ) {
	function wp_kses_normalize_entities( string $content, string $context = 'html' ): string {
		unset( $context );
		$content = str_replace( '&', '&amp;', $content );
		$content = preg_replace_callback(
			'/&amp;([A-Za-z]{2,8}[0-9]{0,2});/',
			static function ( array $matches ): string {
				$name = $matches[1];
				if ( 'apos' === $name || html_entity_decode( '&' . $name . ';', ENT_QUOTES | ENT_HTML401, 'UTF-8' ) !== '&' . $name . ';' ) {
					return '&' . $name . ';';
				}
				return '&amp;' . $name . ';';
			},
			$content
		) ?? $content;

		$valid_unicode = static fn( int $cp ): bool =>
			0x9 === $cp || 0xA === $cp || 0xD === $cp
			|| ( $cp >= 0x20 && $cp <= 0xD7FF )
			|| ( $cp >= 0xE000 && $cp <= 0xFFFD )
			|| ( $cp >= 0x10000 && $cp <= 0x10FFFF );

		$content = preg_replace_callback(
			'/&amp;#(0*[0-9]{1,7});/',
			static function ( array $matches ) use ( $valid_unicode ): string {
				$cp = (int) $matches[1];
				return $valid_unicode( $cp ) ? '&#' . str_pad( (string) $cp, 3, '0', STR_PAD_LEFT ) . ';' : '&amp;#' . $matches[1] . ';';
			},
			$content
		) ?? $content;

		return preg_replace_callback(
			'/&amp;#[Xx](0*[0-9A-Fa-f]{1,6});/',
			static function ( array $matches ) use ( $valid_unicode ): string {
				$cp = (int) hexdec( $matches[1] );
				return $valid_unicode( $cp ) ? '&#x' . ltrim( $matches[1], '0' ) . ';' : '&amp;#x' . $matches[1] . ';';
			},
			$content
		) ?? $content;
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false {
		return json_encode( $value, $flags, $depth );
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( string $url, int $component = -1 ): mixed {
		return parse_url( $url, $component );
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( mixed $value ): mixed {
		if ( is_string( $value ) ) {
			return stripslashes( $value );
		}
		if ( is_array( $value ) ) {
			return array_map( 'wp_unslash', $value );
		}
		return $value;
	}
}

if ( ! function_exists( 'wp_is_uuid' ) ) {
	function wp_is_uuid( mixed $uuid, ?int $version = null ): bool {
		if ( ! is_string( $uuid ) ) {
			return false;
		}
		if ( 4 === $version ) {
			return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $uuid );
		}
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $uuid );
	}
}

if ( ! function_exists( 'wp_generate_uuid4' ) ) {
	function wp_generate_uuid4(): string {
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $bytes ), 4 ) );
	}
}

if ( ! function_exists( 'sanitize_email' ) ) {
	function sanitize_email( mixed $value ): string {
		$value = trim( (string) $value );
		return preg_replace( '/[^a-zA-Z0-9.@_+\\-]/', '', $value ) ?? '';
	}
}

if ( ! function_exists( 'is_email' ) ) {
	function is_email( string $email ): string|false {
		return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false;
	}
}

if ( ! function_exists( 'mysql2date' ) ) {
	function mysql2date( string $format, string $date, bool $translate = true ): string|int|false {
		unset( $translate );
		if ( '' === $date ) {
			return false;
		}
		$dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $date, new DateTimeZone( 'UTC' ) );
		if ( false === $dt ) {
			return false;
		}
		return 'U' === $format || 'G' === $format ? (int) $dt->format( $format ) : $dt->format( $format );
	}
}

if ( ! function_exists( 'current_time' ) ) {
	function current_time( string $type, int|bool $gmt = 0 ): string|int {
		unset( $gmt );
		if ( 'timestamp' === $type || 'U' === $type ) {
			return time();
		}
		return gmdate( 'mysql' === $type ? 'Y-m-d H:i:s' : $type );
	}
}

$GLOBALS['pwforms_unit_filters'] = $GLOBALS['pwforms_unit_filters'] ?? array();

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): true {
		$GLOBALS['pwforms_unit_filters'][ $hook ][ $priority ][] = array( $callback, $accepted_args );
		return true;
	}
}

if ( ! function_exists( 'remove_filter' ) ) {
	function remove_filter( string $hook, callable $callback, int $priority = 10 ): bool {
		$entries = $GLOBALS['pwforms_unit_filters'][ $hook ][ $priority ] ?? array();
		$removed = false;
		foreach ( $entries as $index => $entry ) {
			if ( $entry[0] === $callback ) {
				unset( $GLOBALS['pwforms_unit_filters'][ $hook ][ $priority ][ $index ] );
				$removed = true;
			}
		}
		return $removed;
	}
}

if ( ! function_exists( 'remove_all_filters' ) ) {
	function remove_all_filters( string $hook, int|false $priority = false ): true {
		if ( false === $priority ) {
			unset( $GLOBALS['pwforms_unit_filters'][ $hook ] );
		} else {
			unset( $GLOBALS['pwforms_unit_filters'][ $hook ][ $priority ] );
		}
		return true;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
		$priorities = $GLOBALS['pwforms_unit_filters'][ $hook ] ?? array();
		if ( array() === $priorities ) {
			return $value;
		}
		ksort( $priorities, SORT_NUMERIC );
		foreach ( $priorities as $entries ) {
			foreach ( $entries as [ $callback, $accepted_args ] ) {
				$call_args = array_merge( array( $value ), $args );
				$value     = $callback( ...array_slice( $call_args, 0, max( 0, (int) $accepted_args ) ) );
			}
		}
		return $value;
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): true {
		return add_filter( $hook, $callback, $priority, $accepted_args );
	}
}

if ( ! function_exists( 'remove_action' ) ) {
	function remove_action( string $hook, callable $callback, int $priority = 10 ): bool {
		return remove_filter( $hook, $callback, $priority );
	}
}

if ( ! function_exists( 'remove_all_actions' ) ) {
	function remove_all_actions( string $hook, int|false $priority = false ): true {
		return remove_all_filters( $hook, $priority );
	}
}

if ( ! function_exists( 'has_action' ) ) {
	function has_action( string $hook, callable|string|array|false $callback = false ): int|bool {
		$priorities = $GLOBALS['pwforms_unit_filters'][ $hook ] ?? array();
		if ( false === $callback ) {
			foreach ( $priorities as $entries ) {
				if ( array() !== $entries ) {
					return true;
				}
			}
			return false;
		}
		ksort( $priorities, SORT_NUMERIC );
		foreach ( $priorities as $priority => $entries ) {
			foreach ( $entries as $entry ) {
				if ( $entry[0] === $callback ) {
					return (int) $priority;
				}
			}
		}
		return false;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( string $hook, mixed ...$args ): void {
		$priorities = $GLOBALS['pwforms_unit_filters'][ $hook ] ?? array();
		if ( array() === $priorities ) {
			return;
		}
		ksort( $priorities, SORT_NUMERIC );
		foreach ( $priorities as $entries ) {
			foreach ( $entries as [ $callback, $accepted_args ] ) {
				$callback( ...array_slice( $args, 0, max( 0, (int) $accepted_args ) ) );
			}
		}
	}
}

if ( ! function_exists( 'username_exists' ) ) {
	function username_exists( string $username ): int|false {
		unset( $username );
		return false;
	}
}

if ( ! function_exists( 'email_exists' ) ) {
	function email_exists( string $email ): int|false {
		unset( $email );
		return false;
	}
}

// Stateful stubs for get_post_meta / update_post_meta / delete_post_meta / get_option.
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

if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( int $post_id, string $key, mixed $value, mixed $prev_value = '' ): int|bool {
		unset( $prev_value );
		$GLOBALS['pwforms_unit_post_meta'][ $post_id ][ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_post_meta' ) ) {
	function delete_post_meta( int $post_id, string $key, mixed $meta_value = '' ): bool {
		unset( $meta_value );
		unset( $GLOBALS['pwforms_unit_post_meta'][ $post_id ][ $key ] );
		return true;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $name, mixed $default_value = false ): mixed {
		return $GLOBALS['pwforms_unit_options'][ $name ] ?? $default_value;
	}
}

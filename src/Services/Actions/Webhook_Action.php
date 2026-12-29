<?php
/**
 * Webhook submission action.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

use PressWOW\Forms\Services\Formulas\Template_Result;
use PressWOW\Forms\Services\Placeholder_Resolver;

/**
 * Fires one SSRF-safe HTTP request to a placeholder-substituted URL.
 */
final class Webhook_Action extends Action_Type implements Sensitive_Action_Type {

	private const METHODS    = array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' );
	private const BODY_MODES = array( 'none', 'json', 'raw' );

	private const RESERVED_CIDRS = '0.0.0.0/8 10.0.0.0/8 100.64.0.0/10 127.0.0.0/8 169.254.0.0/16 172.16.0.0/12 '
		. '192.0.0.0/24 192.0.2.0/24 192.31.196.0/24 192.52.193.0/24 192.88.99.0/24 192.168.0.0/16 192.175.48.0/24 '
		. '198.18.0.0/15 198.51.100.0/24 203.0.113.0/24 224.0.0.0/4 240.0.0.0/4 '
		. '::/128 ::1/128 ::ffff:0:0/96 64:ff9b::/96 64:ff9b:1::/48 100::/64 2001::/23 2001:db8::/32 2002::/16 '
		. '3fff::/20 5f00::/16 fc00::/7 fe80::/10 fec0::/10 ff00::/8';

	/** @var array<int, array<int, array{0: string, 1: int, 2: int}>>|null */
	private static ?array $compiled_cidrs = null;

	/** @var \Closure(string): mixed */
	private \Closure $dns_resolver;

	/** @param callable|null $dns_resolver DNS seam for deterministic tests. */
	public function __construct( ?callable $dns_resolver = null ) {
		$this->dns_resolver = null === $dns_resolver
			? static fn( string $host ): ?array => self::resolve_dns_addresses( $host )
			: \Closure::fromCallable( $dns_resolver );
	}

	/** {@inheritDoc} */
	public function type(): string {
		return 'webhook';
	}

	/** {@inheritDoc} */
	public function definition(): array {
		return array(
			'label'       => __( 'Webhook', 'presswow-forms' ),
			'description' => __( 'Sends the current form fields to an HTTP endpoint.', 'presswow-forms' ),
			'icon'        => 'rest-api',
			'defaults'    => array(
				'method'   => 'GET',
				'url'      => '',
				'headers'  => array(),
				'bodyMode' => 'none',
				'body'     => '',
			),
			'controls'    => array(
				array(
					'key'     => 'method',
					'type'    => 'select',
					'label'   => __( 'Method', 'presswow-forms' ),
					'options' => self::select_options( array_combine( self::METHODS, self::METHODS ) ),
				),
				array(
					'key'          => 'url',
					'type'         => 'text',
					'label'        => __( 'URL', 'presswow-forms' ),
					'placeholders' => true,
					'formulas'     => true,
				),
				array(
					'key'               => 'headers',
					'type'              => 'key_value',
					'label'             => __( 'Headers', 'presswow-forms' ),
					'keyPlaceholders'   => false,
					'valuePlaceholders' => true,
					'formulas'          => true,
					'reorderable'       => true,
				),
				array(
					'key'     => 'bodyMode',
					'type'    => 'select',
					'label'   => __( 'Body', 'presswow-forms' ),
					'options' => self::select_options(
						array(
							'none' => __( 'None', 'presswow-forms' ),
							'json' => __( 'JSON fields', 'presswow-forms' ),
							'raw'  => __( 'Raw body', 'presswow-forms' ),
						)
					),
				),
				array(
					'key'                   => 'body',
					'type'                  => 'textarea',
					'label'                 => __( 'Raw body', 'presswow-forms' ),
					'placeholders'          => true,
					'formulas'              => true,
					'sensitivePlaceholders' => true,
					'visibleWhen'           => array(
						'key'      => 'bodyMode',
						'operator' => '=',
						'value'    => 'raw',
					),
				),
			),
			'outputs'     => array(),
		);
	}

	/** {@inheritDoc} */
	public function sanitize( array $config ): array {
		$method    = self::normalize_method( (string) ( $config['method'] ?? 'GET' ), true );
		$body_mode = sanitize_key( (string) ( $config['bodyMode'] ?? 'none' ) );
		$headers   = array();

		foreach ( is_array( $config['headers'] ?? null ) ? $config['headers'] : array() as $header ) {
			if ( ! is_array( $header ) ) {
				continue;
			}
			$val       = (string) ( $header['value'] ?? '' );
			$headers[] = array(
				'key'   => self::sanitize_header_line( (string) ( $header['key'] ?? '' ) ),
				'value' => str_contains( $val, '(=' ) ? $val : Placeholder_Resolver::sanitize_template( str_replace( array( "\r", "\n" ), '', $val ) ),
			);
		}

		$url  = (string) ( $config['url'] ?? '' );
		$body = (string) ( $config['body'] ?? '' );

		return array(
			'type'     => 'webhook',
			'method'   => $method,
			'url'      => str_contains( $url, '(=' ) ? $url : trim( Placeholder_Resolver::sanitize_template( $url ) ),
			'headers'  => $headers,
			'bodyMode' => in_array( $body_mode, self::BODY_MODES, true ) ? $body_mode : 'none',
			'body'     => str_contains( $body, '(=' ) ? $body : mb_substr( Placeholder_Resolver::sanitize_raw_template( $body ), 0, 20_000, 'UTF-8' ),
		);
	}

	/** {@inheritDoc} */
	public function run( array $config, Action_Context $context ): Action_Result {
		return $this->run_with_sensitive( $config, $context, null );
	}

	/** {@inheritDoc} */
	public function sensitive_field_references( array $config ): array {
		if ( 'raw' !== (string) ( $config['bodyMode'] ?? '' ) ) {
			return array();
		}
		preg_match_all( '/%([^%]+)%/u', (string) ( $config['body'] ?? '' ), $matches );
		return array_values( array_unique( array_map( 'trim', $matches[1] ) ) );
	}

	/** {@inheritDoc} */
	public function run_sensitive( array $config, Action_Context $safe_context, Sensitive_Action_Context $scoped_context ): Action_Result {
		return $this->run_with_sensitive( $config, $safe_context, $scoped_context );
	}

	/** @param array<string, mixed> $config Sanitized configuration. */
	private function run_with_sensitive( array $config, Action_Context $context, ?Sensitive_Action_Context $sensitive_context ): Action_Result {
		$method       = self::normalize_method( (string) ( $config['method'] ?? 'GET' ) );
		$url_template = (string) ( $config['url'] ?? '' );
		if ( self::dynamic_value_changes_url_authority( $url_template, $context ) ) {
			return self::fail( 'webhook_invalid_url', __( 'Dynamic values may only be used in the webhook path, query, or fragment.', 'presswow-forms' ), $method );
		}

		$url_result = $context->resolve_template( $url_template, true, true );
		if ( ! $url_result->success ) {
			return self::fail( (string) $url_result->code, $url_result->message, $method );
		}

		$url = esc_url_raw( (string) $url_result->value );
		if ( '' === $url || 1 !== preg_match( '#^https?://#i', $url ) ) {
			return self::fail( 'webhook_invalid_url', __( 'The resolved webhook URL is not a valid http(s) URL.', 'presswow-forms' ), $method );
		}
		if ( ! $this->has_only_public_destination_addresses( $url ) ) {
			return self::fail( 'webhook_invalid_url', __( 'The resolved webhook URL does not use a public destination.', 'presswow-forms' ), $method, $url );
		}

		$remaining = $context->remaining_time();
		if ( $remaining <= 0.0 ) {
			return Action_Result::skip(
				'action_deadline_exceeded',
				__( 'The webhook was skipped because the action deadline was exhausted.', 'presswow-forms' ),
				array(
					'method' => $method,
					'url'    => $url,
				)
			);
		}

		$headers = self::resolve_headers( $config['headers'] ?? array(), $context );
		if ( $headers instanceof Template_Result ) {
			return self::fail( (string) $headers->code, $headers->message, $method, $url );
		}

		$args      = array(
			'method'      => $method,
			'timeout'     => min( 5.0, $remaining ),
			'redirection' => 0,
			'blocking'    => true,
			'headers'     => $headers,
		);
		$body_mode = (string) ( $config['bodyMode'] ?? 'none' );

		if ( 'GET' !== $method && 'json' === $body_mode ) {
			$body = wp_json_encode( $context->payload );
			if ( false === $body ) {
				return self::fail( 'webhook_json_encode_failed', __( 'The webhook JSON body could not be encoded.', 'presswow-forms' ), $method, $url );
			}
			$args['body'] = $body;
			if ( ! self::has_content_type( $headers ) ) {
				$args['headers']['Content-Type'] = 'application/json';
			}
		} elseif ( 'GET' !== $method && 'raw' === $body_mode ) {
			$tpl  = (string) ( $config['body'] ?? '' );
			$body = null === $sensitive_context
				? $context->resolve_template( $tpl )
				: $sensitive_context->resolve_opaque_template( $tpl, static fn( string $s ): Template_Result => $context->resolve_template( $s ) );
			if ( ! $body->success ) {
				return self::fail( (string) $body->code, $body->message, $method, $url );
			}
			$args['body'] = (string) $body->value;
		}

		$response = wp_safe_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return self::fail( 'webhook_request_failed', __( 'The webhook request failed.', 'presswow-forms' ), $method, $url );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 400 ) {
			/* translators: %d: HTTP status code. */
			return self::fail( 'webhook_http_error', sprintf( __( 'Webhook responded with HTTP %d.', 'presswow-forms' ), $code ), $method, $url, $code );
		}

		return Action_Result::ok(
			array(
				'method' => $method,
				'url'    => $url,
				'status' => $code,
			)
		);
	}

	/**
	 * @param array<string, string> $pairs Value => label pairs.
	 * @return array<int, array{value: string, label: string}>
	 */
	private static function select_options( array $pairs ): array {
		return array_map(
			static fn( string $val, string $lbl ): array => array(
				'value' => $val,
				'label' => $lbl,
			),
			array_keys( $pairs ),
			$pairs
		);
	}

	private static function normalize_method( string $raw, bool $sanitize = false ): string {
		$method = strtoupper( $sanitize ? sanitize_text_field( $raw ) : $raw );
		return in_array( $method, self::METHODS, true ) ? $method : 'GET';
	}

	private static function fail( string $code, string $message, string $method, ?string $url = null, ?int $status = null ): Action_Result {
		$meta = array( 'method' => $method );
		if ( null !== $url ) {
			$meta['url'] = $url;
		}
		if ( null !== $status ) {
			$meta['status'] = $status;
		}
		return Action_Result::fail( $code, $message, $meta );
	}

	/** @return array<string, string>|Template_Result */
	private static function resolve_headers( mixed $raw, Action_Context $context ): array|Template_Result {
		$headers = array();
		if ( ! is_array( $raw ) ) {
			return $headers;
		}
		foreach ( $raw as $header ) {
			if ( ! is_array( $header ) ) {
				continue;
			}
			$raw_key = (string) ( $header['key'] ?? '' );
			if ( ! self::valid_header_line( $raw_key ) ) {
				return Template_Result::error( 'webhook_invalid_header_name' );
			}
			$key = self::sanitize_header_line( $raw_key );
			if ( '' === $key ) {
				continue;
			}
			$value = $context->resolve_template( (string) ( $header['value'] ?? '' ) );
			if ( ! $value->success ) {
				return $value;
			}
			if ( ! self::valid_header_line( (string) $value->value ) ) {
				return Template_Result::error( 'webhook_invalid_header_value' );
			}
			$headers[ $key ] = self::sanitize_header_line( (string) $value->value );
		}
		return $headers;
	}

	/** @param array<string, string> $headers Resolved headers. */
	private static function has_content_type( array $headers ): bool {
		foreach ( array_keys( $headers ) as $key ) {
			if ( 0 === strcasecmp( $key, 'Content-Type' ) ) {
				return true;
			}
		}
		return false;
	}

	private static function sanitize_header_line( string $value ): string {
		return Placeholder_Resolver::sanitize_template( str_replace( array( "\r", "\n", '%0a', '%0d', '%0A', '%0D' ), '', $value ) );
	}

	private static function valid_header_line( string $value ): bool {
		return 1 === preg_match( '//u', $value ) && 0 === preg_match( '/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', $value );
	}

	private static function dynamic_value_changes_url_authority( string $template, Action_Context $context ): bool {
		$scheme = strpos( $template, '://' );
		if ( false === $scheme ) {
			return str_starts_with( $template, '=' ) || str_contains( $template, '(=' ) || array() !== $context->inspect_plain_dependency_offsets( $template );
		}
		$authority_end = strcspn( $template, '/?#', $scheme + 3 ) + $scheme + 3;
		$authority     = substr( $template, 0, $authority_end );
		if ( str_starts_with( $authority, '=' ) || str_contains( $authority, '(=' ) ) {
			return true;
		}
		$offsets = $context->inspect_plain_dependency_offsets( $template );
		return array() !== $offsets && $offsets[0] < $authority_end;
	}

	/** Resolve and validate every destination before WordPress HTTP hooks run. */
	private function has_only_public_destination_addresses( string $url ): bool {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || null !== wp_parse_url( $url, PHP_URL_USER ) || null !== wp_parse_url( $url, PHP_URL_PASS ) ) {
			return false;
		}
		$host = trim( $host, ". \t\n\r\0\x0B" );
		if ( str_starts_with( $host, '[' ) && str_ends_with( $host, ']' ) ) {
			$host = substr( $host, 1, -1 );
		}
		$normalized_host = strtolower( $host );
		if ( '' === $normalized_host || 'localhost' === $normalized_host || str_ends_with( $normalized_host, '.localhost' ) ) {
			return false;
		}

		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$addresses = array( $host );
		} else {
			if ( false === filter_var( $host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) ) {
				return false;
			}
			try {
				$addresses = ( $this->dns_resolver )( $normalized_host );
			} catch ( \Throwable ) {
				return false;
			}
			if ( ! is_array( $addresses ) || array() === $addresses ) {
				return false;
			}
		}

		foreach ( $addresses as $address ) {
			if ( ! is_string( $address ) || ! self::is_public_ip( $address ) ) {
				return false;
			}
		}

		/**
		 * Filters whether a validated public webhook destination is approved.
		 *
		 * @param bool               $allowed   Whether the destination is approved.
		 * @param string             $host      Normalized destination host.
		 * @param string             $url       Resolved webhook URL.
		 * @param array<int, string> $addresses Validated public IP addresses.
		 */
		try {
			return (bool) apply_filters( 'pwforms_webhook_destination_allowed', true, $normalized_host, $url, $addresses );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/** @return array<int, string>|null */
	private static function resolve_dns_addresses( string $host ): ?array {
		if ( ! function_exists( 'dns_get_record' ) ) {
			return null;
		}
		try {
			$records = dns_get_record( $host, DNS_A | DNS_AAAA );
		} catch ( \Throwable ) {
			return null;
		}
		if ( ! is_array( $records ) ) {
			return null;
		}
		$addresses = array();
		foreach ( $records as $record ) {
			foreach ( array( 'ip', 'ipv6' ) as $field ) {
				if ( is_string( $record[ $field ] ?? null ) ) {
					$addresses[] = $record[ $field ];
				}
			}
		}
		return array_values( array_unique( $addresses ) );
	}

	private static function is_public_ip( string $ip ): bool {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}
		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return false;
		}
		if ( null === self::$compiled_cidrs ) {
			self::$compiled_cidrs = array(
				4  => array(),
				16 => array(),
			);
			foreach ( explode( ' ', self::RESERVED_CIDRS ) as $cidr ) {
				[ $network, $prefix_text ] = explode( '/', $cidr, 2 );
				$packed_net                = inet_pton( $network );
				if ( false !== $packed_net ) {
					$prefix = (int) $prefix_text;
					$bits   = $prefix % 8;
					self::$compiled_cidrs[ strlen( $packed_net ) ][] = array( $packed_net, intdiv( $prefix, 8 ), 0 === $bits ? 0 : ( ( 0xFF << ( 8 - $bits ) ) & 0xFF ) );
				}
			}
		}
		foreach ( self::$compiled_cidrs[ strlen( $packed ) ] ?? array() as [ $network, $bytes, $mask ] ) {
			if ( substr( $packed, 0, $bytes ) === substr( $network, 0, $bytes )
				&& ( 0 === $mask || ( ord( $packed[ $bytes ] ) & $mask ) === ( ord( $network[ $bytes ] ) & $mask ) )
			) {
				return false;
			}
		}
		return true;
	}
}

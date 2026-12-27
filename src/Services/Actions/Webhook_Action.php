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
 * Fires one SSRF-safe request to a placeholder-substituted URL.
 *
 * Config key: `url` (a single URL string that may contain `%Identifier%`
 * placeholders; the editor textarea is treated as one URL). Placeholder values
 * are URL-encoded before substitution. URL validity is enforced AFTER
 * resolution (not at storage time) because the stored template legitimately
 * contains `%Label%` tokens and spaces inside tokens.
 */
final class Webhook_Action extends Action_Type implements Sensitive_Action_Type {

	private const METHODS    = array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' );
	private const BODY_MODES = array( 'none', 'json', 'raw' );

	/** @var \Closure(string): mixed */
	private \Closure $dns_resolver;

	/**
	 * @param callable|null $dns_resolver DNS seam for deterministic tests. Runtime output is validated fail-closed.
	 */
	public function __construct( ?callable $dns_resolver = null ) {
		$this->dns_resolver = null === $dns_resolver
			? static fn( string $host ): ?array => self::resolve_dns_addresses( $host )
			: \Closure::fromCallable( $dns_resolver );
	}

	/**
	 * {@inheritDoc}
	 */
	public function type(): string {
		return 'webhook';
	}

	/**
	 * {@inheritDoc}
	 */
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
					'options' => array(
						array(
							'value' => 'GET',
							'label' => 'GET',
						),
						array(
							'value' => 'POST',
							'label' => 'POST',
						),
						array(
							'value' => 'PUT',
							'label' => 'PUT',
						),
						array(
							'value' => 'PATCH',
							'label' => 'PATCH',
						),
						array(
							'value' => 'DELETE',
							'label' => 'DELETE',
						),
					),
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
					'options' => array(
						array(
							'value' => 'none',
							'label' => __( 'None', 'presswow-forms' ),
						),
						array(
							'value' => 'json',
							'label' => __( 'JSON fields', 'presswow-forms' ),
						),
						array(
							'value' => 'raw',
							'label' => __( 'Raw body', 'presswow-forms' ),
						),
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

	/**
	 * Allow-list + sanitize the webhook config.
	 *
	 * The URL is `sanitize_textarea_field`'d then trimmed (NOT `esc_url_raw`,
	 * which would strip `%Label%` tokens/spaces). Validity is checked at run
	 * time after placeholder resolution.
	 *
	 * @param array<string, mixed> $config Raw config.
	 * @return array<string, mixed>
	 */
	public function sanitize( array $config ): array {
		$method = strtoupper( sanitize_text_field( (string) ( $config['method'] ?? 'GET' ) ) );
		if ( ! in_array( $method, self::METHODS, true ) ) {
			$method = 'GET';
		}

		$body_mode = sanitize_key( (string) ( $config['bodyMode'] ?? 'none' ) );
		if ( ! in_array( $body_mode, self::BODY_MODES, true ) ) {
			$body_mode = 'none';
		}

		$headers = array();
		$raw     = $config['headers'] ?? array();
		if ( is_array( $raw ) ) {
			foreach ( $raw as $header ) {
				if ( ! is_array( $header ) ) {
					continue;
				}

				$header_value = (string) ( $header['value'] ?? '' );
				$headers[]    = array(
					'key'   => $this->sanitize_resolved_header_line( (string) ( $header['key'] ?? '' ) ),
					'value' => $this->has_formula_syntax( $header_value )
						? $header_value
						: $this->sanitize_header_template( $header_value ),
				);
			}
		}

		$url  = (string) ( $config['url'] ?? '' );
		$body = (string) ( $config['body'] ?? '' );
		return array(
			'type'     => 'webhook',
			'method'   => $method,
			'url'      => $this->has_formula_syntax( $url )
				? $url
				: trim( Placeholder_Resolver::sanitize_template( $url ) ),
			'headers'  => $headers,
			'bodyMode' => $body_mode,
			'body'     => $this->has_formula_syntax( $body )
				? $body
				: mb_substr( Placeholder_Resolver::sanitize_raw_template( $body ), 0, 20_000, 'UTF-8' ),
		);
	}

	/**
	 * Resolve placeholders and fire one SSRF-safe GET request.
	 *
	 * @param array<string, mixed> $config  Sanitized config.
	 * @param Action_Context       $context Submission context.
	 * @return Action_Result
	 */
	public function run( array $config, Action_Context $context ): Action_Result {
		return $this->run_with_sensitive( $config, $context, null );
	}

	/** {@inheritDoc} */
	/** @param array<string, mixed> $config Sanitized configuration. */
	public function sensitive_field_references( array $config ): array {
		if ( 'raw' !== (string) ( $config['bodyMode'] ?? '' ) ) {
			return array();
		}
		preg_match_all( '/%([^%]+)%/u', (string) ( $config['body'] ?? '' ), $matches );
		return array_values( array_unique( array_map( 'trim', $matches[1] ) ) );
	}

	/** {@inheritDoc} */
	/** @param array<string, mixed> $config Sanitized configuration. */
	public function run_sensitive( array $config, Action_Context $safe_context, Sensitive_Action_Context $scoped_context ): Action_Result {
		return $this->run_with_sensitive( $config, $safe_context, $scoped_context );
	}

	/** @param array<string, mixed> $config Sanitized configuration. */
	private function run_with_sensitive( array $config, Action_Context $context, ?Sensitive_Action_Context $sensitive_context ): Action_Result {
		$method       = strtoupper( (string) ( $config['method'] ?? 'GET' ) );
		$method       = in_array( $method, self::METHODS, true ) ? $method : 'GET';
		$url_template = (string) ( $config['url'] ?? '' );
		if ( $this->dynamic_value_changes_url_authority( $url_template, $context ) ) {
			return Action_Result::fail(
				'webhook_invalid_url',
				__( 'Dynamic values may only be used in the webhook path, query, or fragment.', 'presswow-forms' ),
				array( 'method' => $method )
			);
		}
		$url_result = $context->resolve_template( $url_template, true, true );
		if ( ! $url_result->success ) {
			return Action_Result::fail( (string) $url_result->code, $url_result->message, array( 'method' => $method ) );
		}
		$url = esc_url_raw( (string) $url_result->value );

		if ( '' === $url || 1 !== preg_match( '#^https?://#i', $url ) ) {
			return Action_Result::fail(
				'webhook_invalid_url',
				__( 'The resolved webhook URL is not a valid http(s) URL.', 'presswow-forms' ),
				array( 'method' => $method )
			);
		}
		if ( ! $this->has_only_public_destination_addresses( $url ) ) {
			return Action_Result::fail(
				'webhook_invalid_url',
				__( 'The resolved webhook URL does not use a public destination.', 'presswow-forms' ),
				array(
					'method' => $method,
					'url'    => $url,
				)
			);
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

		$headers = $this->resolve_headers( $config['headers'] ?? array(), $context );
		if ( $headers instanceof Template_Result ) {
			return Action_Result::fail(
				(string) $headers->code,
				$headers->message,
				array(
					'method' => $method,
					'url'    => $url,
				)
			);
		}
		$args = array(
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
				return Action_Result::fail(
					'webhook_json_encode_failed',
					__( 'The webhook JSON body could not be encoded.', 'presswow-forms' ),
					array(
						'method' => $method,
						'url'    => $url,
					)
				);
			}

			$args['body'] = $body;
			if ( ! $this->has_content_type( $headers ) ) {
				$args['headers']['Content-Type'] = 'application/json';
			}
		} elseif ( 'GET' !== $method && 'raw' === $body_mode ) {
			$body_template = (string) ( $config['body'] ?? '' );
			$body          = null === $sensitive_context
				? $context->resolve_template( $body_template )
				: $sensitive_context->resolve_opaque_template(
					$body_template,
					static fn( string $safe_template ): Template_Result => $context->resolve_template( $safe_template )
				);
			if ( ! $body->success ) {
				return Action_Result::fail(
					(string) $body->code,
					$body->message,
					array(
						'method' => $method,
						'url'    => $url,
					)
				);
			}
			$args['body'] = (string) $body->value;
		}

		// Requests that reach transport receive WordPress's URL validation too.
		// Redirects stay disabled so no unvalidated Location target is connected.
		$response = wp_safe_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			return Action_Result::fail(
				'webhook_request_failed',
				__( 'The webhook request failed.', 'presswow-forms' ),
				array(
					'method' => $method,
					'url'    => $url,
				)
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 400 ) {
			return Action_Result::fail(
				'webhook_http_error',
				sprintf(
					/* translators: %d: HTTP status code. */
					__( 'Webhook responded with HTTP %d.', 'presswow-forms' ),
					$code
				),
				array(
					'method' => $method,
					'url'    => $url,
					'status' => $code,
				)
			);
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
	 * Resolve configured header values while preserving row order.
	 *
	 * @param mixed          $raw     Raw sanitized header rows.
	 * @param Action_Context $context Current field snapshot.
	 * @return array<string, string>|Template_Result
	 */
	private function resolve_headers( mixed $raw, Action_Context $context ): array|Template_Result {
		$headers = array();
		if ( ! is_array( $raw ) ) {
			return $headers;
		}

		foreach ( $raw as $header ) {
			if ( ! is_array( $header ) ) {
				continue;
			}

			$raw_key = (string) ( $header['key'] ?? '' );
			if ( ! $this->valid_resolved_header_line( $raw_key ) ) {
				return Template_Result::error( 'webhook_invalid_header_name' );
			}
			$key = $this->sanitize_resolved_header_line( $raw_key );
			if ( '' === $key ) {
				continue;
			}

			$value = $context->resolve_template( (string) ( $header['value'] ?? '' ) );
			if ( ! $value->success ) {
				return $value;
			}
			if ( ! $this->valid_resolved_header_line( (string) $value->value ) ) {
				return Template_Result::error( 'webhook_invalid_header_value' );
			}
			$headers[ $key ] = $this->sanitize_resolved_header_line( (string) $value->value );
		}

		return $headers;
	}

	/**
	 * Determine whether a header map already supplies Content-Type.
	 *
	 * @param array<string, string> $headers Resolved headers.
	 */
	private function has_content_type( array $headers ): bool {
		foreach ( array_keys( $headers ) as $key ) {
			if ( 0 === strcasecmp( $key, 'Content-Type' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Sanitize a stored header-value template while preserving placeholders.
	 *
	 * Only actual line breaks are removed at storage time. Percent-looking
	 * sequences may be complete placeholder tokens such as `%0a%` and must
	 * remain intact until resolution.
	 */
	private function sanitize_header_template( string $value ): string {
		$value = str_replace( array( "\r", "\n" ), '', $value );

		return Placeholder_Resolver::sanitize_template( $value );
	}

	/**
	 * Sanitize a resolved value immediately before it becomes an HTTP header.
	 */
	private function sanitize_resolved_header_line( string $value ): string {
		$value = str_replace( array( "\r", "\n", '%0a', '%0d', '%0A', '%0D' ), '', $value );

		return Placeholder_Resolver::sanitize_template( $value );
	}

	private function has_formula_syntax( string $value ): bool {
		return str_contains( $value, '(=' );
	}

	private function valid_resolved_header_line( string $value ): bool {
		return 1 === preg_match( '//u', $value )
			&& 0 === preg_match( '/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', $value );
	}

	private function dynamic_value_changes_url_authority( string $template, Action_Context $context ): bool {
		$scheme = strpos( $template, '://' );
		if ( false === $scheme ) {
			return str_starts_with( $template, '=' )
				|| str_contains( $template, '(=' )
				|| array() !== $context->inspect_plain_dependency_offsets( $template );
		}
		$authority_end = strcspn( $template, '/?#', $scheme + 3 ) + $scheme + 3;
		$authority     = substr( $template, 0, $authority_end );
		if ( str_starts_with( $authority, '=' ) || str_contains( $authority, '(=' ) ) {
			return true;
		}

		$offsets = $context->inspect_plain_dependency_offsets( $template );
		return array() !== $offsets && $offsets[0] < $authority_end;
	}

	/**
	 * Resolve and validate every destination before WordPress HTTP hooks run.
	 *
	 * Webhook configuration comes from server-side settings controlled by an
	 * authorized editor, not from the public submission request. Even so,
	 * `pre_http_request` can short-circuit before `wp_safe_remote_request()` runs
	 * its own URL validation, so this independent preflight must happen first.
	 * For requests that are not short-circuited, WordPress provides a second
	 * validation layer. Automatic redirects are disabled. DNS answers cannot be
	 * pinned portably across every WordPress HTTP transport, leaving a
	 * lookup-to-connect window. Production sites should enforce outbound network
	 * rules or a proxy allowlist. They can also use
	 * `pwforms_webhook_destination_allowed` as a host policy.
	 */
	private function has_only_public_destination_addresses( string $url ): bool {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) ) {
			return false;
		}
		if ( null !== wp_parse_url( $url, PHP_URL_USER ) || null !== wp_parse_url( $url, PHP_URL_PASS ) ) {
			return false;
		}

		$host = trim( $host, ". \t\n\r\0\x0B" );
		if ( str_starts_with( $host, '[' ) && str_ends_with( $host, ']' ) ) {
			$host = substr( $host, 1, -1 );
		}
		if ( '' === $host ) {
			return false;
		}
		$normalized_host = strtolower( $host );
		if ( 'localhost' === $normalized_host || str_ends_with( $normalized_host, '.localhost' ) ) {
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
		 * Returning false lets a site enforce its own destination policy. It cannot
		 * permit a destination rejected by the public-address checks above.
		 *
		 * @param bool              $allowed   Whether the destination is approved.
		 * @param string            $host      Normalized destination host.
		 * @param string            $url       Resolved webhook URL.
		 * @param array<int,string> $addresses Validated public IP addresses.
		 */
		try {
			return (bool) apply_filters(
				'pwforms_webhook_destination_allowed',
				true,
				$normalized_host,
				$url,
				$addresses
			);
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Resolve all A and AAAA answers. Empty or failed resolution is unsafe.
	 *
	 * @return array<int, string>|null
	 */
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
			if ( isset( $record['ip'] ) && is_string( $record['ip'] ) ) {
				$addresses[] = $record['ip'];
			}
			if ( isset( $record['ipv6'] ) && is_string( $record['ipv6'] ) ) {
				$addresses[] = $record['ipv6'];
			}
		}
		return array_values( array_unique( $addresses ) );
	}

	private static function is_public_ip( string $ip ): bool {
		if (
			false === filter_var(
				$ip,
				FILTER_VALIDATE_IP,
				FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
			)
		) {
			return false;
		}

		$reserved = array(
			'0.0.0.0/8',
			'10.0.0.0/8',
			'100.64.0.0/10',
			'127.0.0.0/8',
			'169.254.0.0/16',
			'172.16.0.0/12',
			'192.0.0.0/24',
			'192.0.2.0/24',
			'192.31.196.0/24',
			'192.52.193.0/24',
			'192.88.99.0/24',
			'192.168.0.0/16',
			'192.175.48.0/24',
			'198.18.0.0/15',
			'198.51.100.0/24',
			'203.0.113.0/24',
			'224.0.0.0/4',
			'240.0.0.0/4',
			'::/128',
			'::1/128',
			'::ffff:0:0/96',
			'64:ff9b::/96',
			'64:ff9b:1::/48',
			'100::/64',
			'2001::/23',
			'2001:db8::/32',
			'2002::/16',
			'3fff::/20',
			'5f00::/16',
			'fc00::/7',
			'fe80::/10',
			'fec0::/10',
			'ff00::/8',
		);
		foreach ( $reserved as $range ) {
			if ( self::ip_in_cidr( $ip, $range ) ) {
				return false;
			}
		}
		return true;
	}

	private static function ip_in_cidr( string $ip, string $cidr ): bool {
		list( $network, $prefix_text ) = explode( '/', $cidr, 2 );
		$packed_ip                     = inet_pton( $ip );
		$packed_network                = inet_pton( $network );
		if ( false === $packed_ip || false === $packed_network || strlen( $packed_ip ) !== strlen( $packed_network ) ) {
			return false;
		}

		$prefix = (int) $prefix_text;
		if ( $prefix < 0 || $prefix > 8 * strlen( $packed_ip ) ) {
			return false;
		}
		$bytes = intdiv( $prefix, 8 );
		if ( substr( $packed_ip, 0, $bytes ) !== substr( $packed_network, 0, $bytes ) ) {
			return false;
		}
		$bits = $prefix % 8;
		if ( 0 === $bits ) {
			return true;
		}
		$mask = ( 0xFF << ( 8 - $bits ) ) & 0xFF;
		return ( ord( $packed_ip[ $bytes ] ) & $mask ) === ( ord( $packed_network[ $bytes ] ) & $mask );
	}
}

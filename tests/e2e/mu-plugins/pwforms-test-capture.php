<?php
/**
 * Test-only capture shim for PressWOW Forms submission actions.
 *
 * Short-circuits outbound emails (`pre_wp_mail`) and outbound `example.com`
 * webhooks (`pre_http_request`) and exposes captured records via authenticated
 * REST routes under `/pwforms-test/v1/`.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

const PWFORMS_TEST_MAIL_OPTION    = 'pwforms_test_captured_mail';
const PWFORMS_TEST_WEBHOOK_OPTION = 'pwforms_test_captured_webhooks';
const PWFORMS_TEST_PROBE_OPTION   = 'pwforms_test_capture_probe';
const PWFORMS_TEST_WEBHOOK_HOST   = 'example.com';

// Capture (and swallow) every notification email.
add_filter(
	'pre_wp_mail',
	static function ( $short_circuit, array $atts ) {
		unset( $short_circuit );
		$captured = get_option( PWFORMS_TEST_MAIL_OPTION, array() );
		$captured = is_array( $captured ) ? $captured : array();
		$message  = (string) ( $atts['message'] ?? '' );
		$plain    = html_entity_decode(
			wp_strip_all_tags( preg_replace( '/<[^>]+>/u', "\n", $message ) ?? $message ),
			ENT_QUOTES | ENT_HTML5,
			'UTF-8'
		);

		$fragments = array_values(
			array_unique(
				array_map(
					static fn( string $fragment ): string => hash( 'sha256', $fragment ),
					array_filter(
						array_map( 'trim', preg_split( '/[\r\n]+/u', $plain ) ?: array() ),
						static fn( string $fragment ): bool => '' !== $fragment
					)
				)
			)
		);
		$tokens    = array_values(
			array_unique(
				array_map(
					static fn( string $token ): string => hash( 'sha256', $token ),
					array_filter(
						preg_split( '/\s+/u', trim( $plain ) ) ?: array(),
						static fn( string $token ): bool => '' !== $token
					)
				)
			)
		);

		$probe       = get_option( PWFORMS_TEST_PROBE_OPTION, array() );
		$probe_hash  = is_array( $probe ) ? (string) ( $probe['sha256'] ?? '' ) : '';
		$probe_size  = is_array( $probe ) ? absint( $probe['bytes'] ?? 0 ) : 0;
		$probe_match = false;
		if ( 1 === preg_match( '/^[a-f0-9]{64}$/', $probe_hash ) && 0 < $probe_size && $probe_size <= strlen( $message ) ) {
			$limit = strlen( $message ) - $probe_size;
			for ( $offset = 0; $offset <= $limit; $offset++ ) {
				if ( hash_equals( $probe_hash, hash( 'sha256', substr( $message, $offset, $probe_size ) ) ) ) {
					$probe_match = true;
					break;
				}
			}
		}

		$captured[] = array(
			'to'                   => $atts['to'],
			'subject'              => (string) ( $atts['subject'] ?? '' ),
			'message_sha256'       => hash( 'sha256', $message ),
			'message_bytes'        => strlen( $message ),
			'text_fragment_sha256' => $fragments,
			'text_token_sha256'    => $tokens,
			'probe_match'          => $probe_match,
		);
		update_option( PWFORMS_TEST_MAIL_OPTION, $captured, false );

		return true;
	},
	10,
	2
);

// Capture (and short-circuit) outbound webhooks scoped strictly to `example.com`.
add_filter(
	'pre_http_request',
	static function ( $preempt, array $args, string $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( PWFORMS_TEST_WEBHOOK_HOST !== $host ) {
			return $preempt;
		}

		$captured   = get_option( PWFORMS_TEST_WEBHOOK_OPTION, array() );
		$captured   = is_array( $captured ) ? $captured : array();
		$body       = is_string( $args['body'] ?? null ) ? $args['body'] : '';
		$captured[] = array(
			'url'         => $url,
			'method'      => strtoupper( (string) ( $args['method'] ?? 'GET' ) ),
			'body_sha256' => hash( 'sha256', $body ),
			'body_bytes'  => strlen( $body ),
		);
		update_option( PWFORMS_TEST_WEBHOOK_OPTION, $captured, false );

		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);

add_action(
	'rest_api_init',
	static function (): void {
		register_rest_route(
			'pwforms-test/v1',
			'/raw-actions/(?P<id>\d+)',
			array(
				'methods'             => 'POST',
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'callback'            => static function ( WP_REST_Request $request ) {
					$form_id = absint( $request['id'] );
					$actions = $request->get_param( 'actions' );
					if ( 'pwforms_form' !== get_post_type( $form_id ) || ! is_array( $actions ) ) {
						return new WP_Error( 'pwforms_test_invalid_actions', 'Invalid raw actions fixture.', array( 'status' => 400 ) );
					}
					global $wpdb;
					$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						$wpdb->postmeta,
						array( 'meta_value' => maybe_serialize( $actions ) ),
						array(
							'post_id'  => $form_id,
							'meta_key' => '_pwforms_actions',
						),
						array( '%s' ),
						array( '%d', '%s' )
					);
					wp_cache_delete( $form_id, 'post_meta' );

					return array( 'updated' => true );
				},
			)
		);

		register_rest_route(
			'pwforms-test/v1',
			'/captures/probe',
			array(
				'methods'             => 'POST',
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'callback'            => static function ( WP_REST_Request $request ) {
					$sha256 = strtolower( sanitize_text_field( (string) $request->get_param( 'sha256' ) ) );
					$bytes  = absint( $request->get_param( 'bytes' ) );
					if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $sha256 ) || 0 >= $bytes || 4096 < $bytes ) {
						return new WP_Error( 'pwforms_test_invalid_probe', 'Invalid hash probe.', array( 'status' => 400 ) );
					}
					update_option(
						PWFORMS_TEST_PROBE_OPTION,
						array(
							'sha256' => $sha256,
							'bytes'  => $bytes,
						),
						false
					);

					return array( 'configured' => true );
				},
			)
		);

		register_rest_route(
			'pwforms-test/v1',
			'/captures',
			array(
				'methods'             => 'GET',
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'callback'            => static function (): array {
					return array(
						'mail'     => array_values( (array) get_option( PWFORMS_TEST_MAIL_OPTION, array() ) ),
						'webhooks' => array_values( (array) get_option( PWFORMS_TEST_WEBHOOK_OPTION, array() ) ),
					);
				},
			)
		);

		register_rest_route(
			'pwforms-test/v1',
			'/captures',
			array(
				'methods'             => 'DELETE',
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'callback'            => static function (): array {
					delete_option( PWFORMS_TEST_MAIL_OPTION );
					delete_option( PWFORMS_TEST_WEBHOOK_OPTION );
					delete_option( PWFORMS_TEST_PROBE_OPTION );

					return array( 'reset' => true );
				},
			)
		);
	}
);

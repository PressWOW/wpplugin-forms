<?php
/**
 * Test-only capture shim for PressWOW Forms submission actions (WX-2 e2e).
 *
 * Records the side effects of the action runner so a Playwright spec can prove
 * the UI-configured actions actually RUN end to end:
 *
 *   - Emails: `pre_wp_mail` short-circuits sending and records each message's
 *     `to` + `subject` into an option. (Replaces the plain pwforms-test-mail.php
 *     short-circuit with a capturing one — both live here.)
 *   - Webhooks: `pre_http_request` short-circuits the outbound GET that
 *     Webhook_Action fires and records the resolved URL, returning a fake 200 so
 *     the action is reported as successful. This also keeps the test hermetic —
 *     no real network call leaves wp-env.
 *
 * Captured data is exposed (and reset) through an authenticated REST route so the
 * spec reads it deterministically.
 *
 * @package PressWOW\Forms\Tests
 */

const PWFORMS_TEST_MAIL_OPTION    = 'pwforms_test_captured_mail';
const PWFORMS_TEST_WEBHOOK_OPTION = 'pwforms_test_captured_webhooks';
const PWFORMS_TEST_PROBE_OPTION   = 'pwforms_test_capture_probe';
const PWFORMS_TEST_ACTION_EVENTS  = 'pwforms_test_action_events';

add_filter(
	'pwforms_action_types',
	static function ( array $types ): array {
		$types['pwforms-test-producer'] = new class() extends \PressWOW\Forms\Services\Actions\Action_Type {
			public function type(): string { return 'pwforms-test-producer'; }
			public function definition(): array { return array( 'label' => 'Test Producer', 'defaults' => array( 'outputName' => 'Gate Token' ), 'controls' => array( array( 'key' => 'outputName', 'type' => 'output_name', 'label' => 'Output' ) ), 'outputs' => array( 'token' => array( 'nameSetting' => 'outputName', 'type' => 'string' ) ) ); }
			public function sanitize( array $config ): array { return array( 'type' => $this->type(), 'outputName' => sanitize_text_field( (string) ( $config['outputName'] ?? '' ) ) ); }
			public function run( array $config, \PressWOW\Forms\Services\Actions\Action_Context $context ): \PressWOW\Forms\Services\Actions\Action_Result { $events = (array) get_option( PWFORMS_TEST_ACTION_EVENTS, array() ); $events[] = 'producer'; update_option( PWFORMS_TEST_ACTION_EVENTS, $events, false ); return \PressWOW\Forms\Services\Actions\Action_Result::ok( array(), array( 'token' => 'ready' ) ); }
		};
		$types['pwforms-test-ordinary'] = new class() extends \PressWOW\Forms\Services\Actions\Action_Type {
			public function type(): string { return 'pwforms-test-ordinary'; }
			public function definition(): array { return array( 'label' => 'Test Ordinary', 'defaults' => array( 'template' => '' ), 'controls' => array( array( 'key' => 'template', 'type' => 'text', 'label' => 'Template', 'placeholders' => true ) ), 'outputs' => array() ); }
			public function sanitize( array $config ): array { return array( 'type' => $this->type(), 'template' => sanitize_text_field( (string) ( $config['template'] ?? '' ) ) ); }
			public function run( array $config, \PressWOW\Forms\Services\Actions\Action_Context $context ): \PressWOW\Forms\Services\Actions\Action_Result { $events = (array) get_option( PWFORMS_TEST_ACTION_EVENTS, array() ); $events[] = 'ordinary'; update_option( PWFORMS_TEST_ACTION_EVENTS, $events, false ); return \PressWOW\Forms\Services\Actions\Action_Result::ok(); }
		};
		$types['pwforms-test-chain'] = new class() extends \PressWOW\Forms\Services\Actions\Action_Type {
			public function type(): string { return 'pwforms-test-chain'; }
			public function definition(): array { return array( 'label' => 'Test Chain', 'defaults' => array( 'outputName' => 'Chain Output', 'template' => '' ), 'controls' => array( array( 'key' => 'outputName', 'type' => 'output_name', 'label' => 'Output' ), array( 'key' => 'template', 'type' => 'text', 'label' => 'Template', 'placeholders' => true ) ), 'outputs' => array( 'value' => array( 'nameSetting' => 'outputName', 'type' => 'string' ) ) ); }
			public function sanitize( array $config ): array { return array( 'type' => $this->type(), 'outputName' => sanitize_text_field( (string) ( $config['outputName'] ?? '' ) ), 'template' => sanitize_text_field( (string) ( $config['template'] ?? '' ) ) ); }
			public function run( array $config, \PressWOW\Forms\Services\Actions\Action_Context $context ): \PressWOW\Forms\Services\Actions\Action_Result { $events = (array) get_option( PWFORMS_TEST_ACTION_EVENTS, array() ); $events[] = 'chain:' . $config['outputName']; update_option( PWFORMS_TEST_ACTION_EVENTS, $events, false ); return \PressWOW\Forms\Services\Actions\Action_Result::ok( array(), array( 'value' => 'ready' ) ); }
		};
		$types['pwforms-test-blocker'] = new class() extends \PressWOW\Forms\Services\Actions\Action_Type {
			public function type(): string { return 'pwforms-test-blocker'; }
			public function is_blocking(): bool { return true; }
			public function definition(): array { return array( 'label' => 'Test Blocker', 'defaults' => array(), 'controls' => array(), 'outputs' => array() ); }
			public function sanitize( array $config ): array { return array( 'type' => $this->type() ); }
			public function run( array $config, \PressWOW\Forms\Services\Actions\Action_Context $context ): \PressWOW\Forms\Services\Actions\Action_Result { $events = (array) get_option( PWFORMS_TEST_ACTION_EVENTS, array() ); $events[] = 'blocker'; update_option( PWFORMS_TEST_ACTION_EVENTS, $events, false ); return \PressWOW\Forms\Services\Actions\Action_Result::fail( 'pwforms_test_blocked', 'Blocked by the test extension.' ); }
			public function blocking_error( \PressWOW\Forms\Services\Actions\Action_Result $result ): WP_Error { return new WP_Error( 'pwforms_validation_failed', 'Blocked by the test extension.', array( 'status' => 400 ) ); }
		};
		return $types;
	}
);

// Capture (and swallow) every notification email.
add_filter(
	'pre_wp_mail',
	static function ( $short_circuit, array $atts ) {
		$captured   = get_option( PWFORMS_TEST_MAIL_OPTION, array() );
		$captured   = is_array( $captured ) ? $captured : array();
		$message    = (string) ( $atts['message'] ?? '' );
		$plain      = html_entity_decode( wp_strip_all_tags( preg_replace( '/<[^>]+>/u', "\n", $message ) ?? $message ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$fragments  = array_values(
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
		$tokens     = array_values(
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
		$probe      = get_option( PWFORMS_TEST_PROBE_OPTION, array() );
		$probe_hash = is_array( $probe ) ? (string) ( $probe['sha256'] ?? '' ) : '';
		$probe_size = is_array( $probe ) ? absint( $probe['bytes'] ?? 0 ) : 0;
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
			'to'                      => $atts['to'],
			'subject'                 => (string) ( $atts['subject'] ?? '' ),
			'message_sha256'          => hash( 'sha256', $message ),
			'message_bytes'           => strlen( $message ),
			'text_fragment_sha256'    => $fragments,
			'text_token_sha256'       => $tokens,
			'probe_match'              => $probe_match,
		);
		update_option( PWFORMS_TEST_MAIL_OPTION, $captured, false );

		return true; // Short-circuit: do not actually send.
	},
	10,
	2
);

// Capture (and short-circuit) outbound webhook GETs to the e2e webhook host,
// returning a fake 200. Scoped to `example.com` ONLY so this shared mu-plugin
// (mounted in BOTH the e2e and the phpunit integration environments) never
// intercepts other requests — notably the WX-1 SSRF integration test, which
// relies on the REAL wp_safe_remote_get guard rejecting a loopback host.
const PWFORMS_TEST_WEBHOOK_HOST = 'example.com';

add_filter(
	'pre_http_request',
	static function ( $preempt, array $args, string $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( PWFORMS_TEST_WEBHOOK_HOST !== $host ) {
			return $preempt; // Leave every other request to the real transport.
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
				'permission_callback' => static function (): bool {
					return current_user_can( 'manage_options' );
				},
				'callback'            => static function ( WP_REST_Request $request ) {
					$form_id = absint( $request['id'] );
					$actions = $request->get_param( 'actions' );
					if ( 'pwforms_form' !== get_post_type( $form_id ) || ! is_array( $actions ) ) {
						return new WP_Error( 'pwforms_test_invalid_actions', 'Invalid raw actions fixture.', array( 'status' => 400 ) );
					}
					global $wpdb;
					$wpdb->update(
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
				'permission_callback' => static function (): bool {
					return current_user_can( 'manage_options' );
				},
				'callback'            => static function ( WP_REST_Request $request ) {
					$sha256 = strtolower( sanitize_text_field( (string) $request->get_param( 'sha256' ) ) );
					$bytes  = absint( $request->get_param( 'bytes' ) );
					if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $sha256 ) || 0 >= $bytes || 4096 < $bytes ) {
						return new WP_Error( 'pwforms_test_invalid_probe', 'Invalid hash probe.', array( 'status' => 400 ) );
					}
					update_option( PWFORMS_TEST_PROBE_OPTION, array( 'sha256' => $sha256, 'bytes' => $bytes ), false );
					return array( 'configured' => true );
				},
			)
		);

		register_rest_route(
			'pwforms-test/v1',
			'/captures',
			array(
				'methods'             => 'GET',
				'permission_callback' => static function (): bool {
					return current_user_can( 'manage_options' );
				},
				'callback'            => static function () {
					return array(
						'mail'     => array_values( (array) get_option( PWFORMS_TEST_MAIL_OPTION, array() ) ),
						'webhooks' => array_values( (array) get_option( PWFORMS_TEST_WEBHOOK_OPTION, array() ) ),
						'action_events' => array_values( (array) get_option( PWFORMS_TEST_ACTION_EVENTS, array() ) ),
					);
				},
			)
		);

		register_rest_route(
			'pwforms-test/v1',
			'/captures',
			array(
				'methods'             => 'DELETE',
				'permission_callback' => static function (): bool {
					return current_user_can( 'manage_options' );
				},
				'callback'            => static function () {
					delete_option( PWFORMS_TEST_MAIL_OPTION );
					delete_option( PWFORMS_TEST_WEBHOOK_OPTION );
					delete_option( PWFORMS_TEST_PROBE_OPTION );
					delete_option( PWFORMS_TEST_ACTION_EVENTS );

					return array( 'reset' => true );
				},
			)
		);
	}
);

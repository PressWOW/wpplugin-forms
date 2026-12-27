<?php
/**
 * Native Console update client behavior tests.
 */

declare( strict_types=1 );

namespace {
	if ( ! class_exists( 'WP_Error' ) ) {
		final class WP_Error {
			public function __construct( private string $code, private string $message ) {}
			public function get_error_code(): string { return $this->code; }
			public function get_error_message(): string { return $this->message; }
		}
	}
}

namespace PressWOW\Forms\Generated {
	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
		$GLOBALS['pwforms_console_filters'][ $hook ] = array( $callback, $priority, $accepted_args );
	}

	function plugin_basename( string $file ): string {
		return 'presswow-forms/' . basename( $file );
	}

	function is_wp_error( mixed $value ): bool {
		return $value instanceof \WP_Error;
	}

	function wp_safe_remote_get( string $url, array $args = array() ): array|\WP_Error {
		$GLOBALS['pwforms_console_requests'][] = array( 'url' => $url, 'args' => $args );
		$response = array_shift( $GLOBALS['pwforms_console_responses'] );
		if ( $response instanceof \WP_Error ) {
			return $response;
		}
		if ( true === ( $args['stream'] ?? false ) && isset( $response['body_bytes'] ) ) {
			file_put_contents( $args['filename'], $response['body_bytes'] );
		}

		return array(
			'response' => array( 'code' => $response['code'] ?? 200 ),
			'body'     => $response['body'] ?? '',
		);
	}

	function wp_remote_retrieve_response_code( array $response ): int {
		return (int) ( $response['response']['code'] ?? 0 );
	}

	function wp_remote_retrieve_body( array $response ): string {
		return (string) ( $response['body'] ?? '' );
	}

	function wp_parse_url( string $url ): array|false {
		return parse_url( $url );
	}

	function wp_tempnam( string $filename = '', string $dir = '' ): string|false {
		$file = tempnam( sys_get_temp_dir(), 'pwforms-console-' );
		if ( false !== $file ) {
			$GLOBALS['pwforms_console_temporary_files'][] = $file;
		}
		return $file;
	}

	function wp_delete_file( string $file ): void {
		if ( is_file( $file ) ) {
			unlink( $file );
		}
	}

	function get_site_transient( string $name ): mixed {
		return 'update_plugins' === $name ? $GLOBALS['pwforms_console_update_plugins'] : false;
	}
}

namespace PressWOW\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use PressWOW\Forms\Generated\Console_Update_Client;
	use WP_Error;

	final class Console_Update_Client_Test extends TestCase {

		/**
		 * @dataProvider single_console_credential_provider
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_generated_client_fails_safely_when_one_console_credential_is_missing( string $present_credential ): void {
			$plugin_dir = dirname( __DIR__, 3 );
			$client     = $plugin_dir . '/src/Generated/Console_Update_Client.php';

			$GLOBALS['pwforms_console_filters']         = array();
			$GLOBALS['pwforms_console_requests']        = array();
			$GLOBALS['pwforms_console_responses']       = array();
			$GLOBALS['pwforms_console_temporary_files'] = array();
			$GLOBALS['pwforms_console_update_plugins']  = false;
			$GLOBALS['pwforms_console_wp_http_requests'] = 0;

			require_once $client;
			$client_state = new \ReflectionClass( Console_Update_Client::class );
			foreach ( array( 'plugin_file', 'plugin_slug', 'update_uri', 'console_url' ) as $property_name ) {
				$client_state->getProperty( $property_name )->setValue( null, '' );
			}
			if ( 'user' === $present_credential ) {
				define( 'PW_CONSOLE_USER', 'forms-user' );
			} else {
				define( 'PW_CONSOLE_LICENSE', 'forms-license' );
			}

			Console_Update_Client::register(
				$plugin_dir . '/presswow-forms.php',
				'presswow-forms',
				'https://console.presswow.com/plugins/presswow-forms',
				'https://console.presswow.com'
			);
			$update_callback = $GLOBALS['pwforms_console_filters']['update_plugins_console.presswow.com'][0] ?? null;
			if ( function_exists( 'wp' ) && ! is_callable( $update_callback ) ) {
				\add_filter(
					'pre_http_request',
					static function (): WP_Error {
						++$GLOBALS['pwforms_console_wp_http_requests'];
						return new WP_Error( 'unexpected_request', 'Unexpected updater request.' );
					},
					10,
					3
				);
				$update_callback = array( Console_Update_Client::class, 'filter_update' );
			}

			self::assertIsCallable( $update_callback );
			self::assertFalse(
				$update_callback(
					false,
					array( 'UpdateURI' => 'https://console.presswow.com/plugins/presswow-forms' ),
					'presswow-forms/presswow-forms.php',
					array()
				)
			);
			self::assertSame( array(), $GLOBALS['pwforms_console_requests'] );
			self::assertSame( 0, $GLOBALS['pwforms_console_wp_http_requests'] );
		}

		/**
		 * @return array<string, array{string}>
		 */
		public function single_console_credential_provider(): array {
			return array(
				'user only'    => array( 'user' ),
				'license only' => array( 'license' ),
			);
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_generated_client_uses_native_console_contract(): void {
			$plugin_dir = dirname( __DIR__, 3 );
			$client     = $plugin_dir . '/src/Generated/Console_Update_Client.php';
			self::assertFileExists( $client );

			$GLOBALS['pwforms_console_filters']         = array();
			$GLOBALS['pwforms_console_requests']        = array();
			$GLOBALS['pwforms_console_responses']       = array();
			$GLOBALS['pwforms_console_temporary_files'] = array();
			$GLOBALS['pwforms_console_update_plugins']  = false;

			require_once $client;
			$client_state = new \ReflectionClass( Console_Update_Client::class );
			foreach ( array( 'plugin_file', 'plugin_slug', 'update_uri', 'console_url' ) as $property_name ) {
				$client_state->getProperty( $property_name )->setValue( null, '' );
			}

			$plugin_file = $plugin_dir . '/presswow-forms.php';
			$plugin_key  = 'presswow-forms/presswow-forms.php';
			$slug        = 'presswow-forms';
			$update_uri  = 'https://console.presswow.com/plugins/presswow-forms';
			$digest      = hash( 'sha256', 'valid forms package' );
			$package     = 'https://console.presswow.com/wp-json/presswow-console/v1/plugins/presswow-forms/versions/2.0.0%2Bbuild.1/package?sha256=' . $digest;
			$update      = array(
				'slug'         => $slug,
				'version'      => '2.0.0+build.1',
				'url'          => 'https://presswow.com/forms',
				'package'      => $package,
				'requires'     => '7.0',
				'requires_php' => '8.2',
				'tested'       => '7.0',
				'sha256'       => $digest,
			);
			$details = array(
				'name'              => 'PressWOW Forms',
				'slug'              => $slug,
				'version'           => '2.0.0+build.1',
				'homepage'          => 'https://presswow.com/forms',
				'requires'          => '7.0',
				'requires_php'      => '8.2',
				'tested'            => '7.0',
				'short_description' => 'Gutenberg-native reusable forms for WordPress.',
				'sections'          => array( 'description' => 'Reusable forms, stored submissions, and delivery actions.', 'changelog' => 'Console update support.' ),
				'download_link'     => $package,
			);

			Console_Update_Client::register( $plugin_file, $slug, $update_uri, 'https://console.presswow.com' );
			self::assertSame( $plugin_key, $client_state->getProperty( 'plugin_file' )->getValue() );
			$update_callback   = $GLOBALS['pwforms_console_filters']['update_plugins_console.presswow.com'][0] ?? null;
			$details_callback  = $GLOBALS['pwforms_console_filters']['plugins_api'][0] ?? null;
			$download_callback = $GLOBALS['pwforms_console_filters']['upgrader_pre_download'][0] ?? null;
			if ( function_exists( 'wp' ) && ! is_callable( $update_callback ) ) {
				$client_state->getProperty( 'plugin_file' )->setValue( null, $plugin_key );
				$client_state->getProperty( 'plugin_slug' )->setValue( null, $slug );
				$client_state->getProperty( 'update_uri' )->setValue( null, $update_uri );
				$client_state->getProperty( 'console_url' )->setValue( null, 'https://console.presswow.com' );
				$update_callback   = array( Console_Update_Client::class, 'filter_update' );
				$details_callback  = array( Console_Update_Client::class, 'filter_plugin_information' );
				$download_callback = array( Console_Update_Client::class, 'filter_pre_download' );
			}
			self::assertIsCallable( $update_callback );
			self::assertIsCallable( $details_callback );
			self::assertIsCallable( $download_callback );

			$request_count = count( $GLOBALS['pwforms_console_requests'] );
			self::assertFalse( $update_callback( false, array( 'UpdateURI' => $update_uri ), $plugin_key, array() ) );
			self::assertCount( $request_count, $GLOBALS['pwforms_console_requests'], 'Missing request-time constants must prevent HTTP.' );

			define( 'PW_CONSOLE_USER', 'forms-user' );
			define( 'PW_CONSOLE_LICENSE', 'forms-license' );
			$sentinel_update  = (object) array( 'sentinel' => 'update' );
			$sentinel_details = (object) array( 'sentinel' => 'details' );
			$sentinel_error   = new WP_Error( 'sentinel', 'Sentinel.' );
			$request_count    = count( $GLOBALS['pwforms_console_requests'] );
			self::assertSame( $sentinel_update, $update_callback( $sentinel_update, array( 'UpdateURI' => $update_uri ), $plugin_key, array() ) );
			self::assertSame( $sentinel_details, $details_callback( $sentinel_details, 'plugin_information', (object) array( 'slug' => $slug ) ) );
			self::assertSame( $sentinel_error, $details_callback( $sentinel_error, 'plugin_information', (object) array( 'slug' => $slug ) ) );
			self::assertCount( $request_count, $GLOBALS['pwforms_console_requests'], 'Existing native results must prevent HTTP.' );

			$GLOBALS['pwforms_console_responses'][] = array( 'body' => '[]' );
			self::assertFalse( $update_callback( false, array( 'UpdateURI' => $update_uri ), $plugin_key, array() ) );
			$foreign = $update;
			$foreign['package'] = 'https://example.com/package.zip?sha256=' . $digest;
			$GLOBALS['pwforms_console_responses'][] = array( 'body' => json_encode( $foreign, JSON_THROW_ON_ERROR ) );
			self::assertFalse( $update_callback( false, array( 'UpdateURI' => $update_uri ), $plugin_key, array() ) );

			$GLOBALS['pwforms_console_responses'][] = array( 'body' => json_encode( $update, JSON_THROW_ON_ERROR ) );
			$offer = $update_callback( false, array( 'UpdateURI' => $update_uri ), $plugin_key, array() );
			self::assertIsArray( $offer );
			self::assertSame( $package, $offer['package'] ?? null );
			self::assertSame( $digest, $offer['sha256'] ?? null );
			$metadata_request = end( $GLOBALS['pwforms_console_requests'] );
			self::assertSame( 'https://console.presswow.com/wp-json/presswow-console/v1/plugins/presswow-forms/update', $metadata_request['url'] ?? null );
			self::assertSame( 'Basic ' . base64_encode( 'forms-user:forms-license' ), $metadata_request['args']['headers']['Authorization'] ?? null );
			self::assertSame( 0, $metadata_request['args']['redirection'] ?? null );

			$GLOBALS['pwforms_console_responses'][] = array( 'body' => json_encode( $details, JSON_THROW_ON_ERROR ) );
			$information = $details_callback( false, 'plugin_information', (object) array( 'slug' => $slug ) );
			self::assertIsObject( $information );
			self::assertSame( 'PressWOW Forms', $information->name ?? null );
			self::assertSame( $package, $information->download_link ?? null );
			$details_request = end( $GLOBALS['pwforms_console_requests'] );
			self::assertSame( 'https://console.presswow.com/wp-json/presswow-console/v1/plugins/presswow-forms', $details_request['url'] ?? null );
			self::assertSame( 'Basic ' . base64_encode( 'forms-user:forms-license' ), $details_request['args']['headers']['Authorization'] ?? null );
			self::assertSame( 0, $details_request['args']['redirection'] ?? null );

			$request_count = count( $GLOBALS['pwforms_console_requests'] );
			self::assertInstanceOf( WP_Error::class, $download_callback( false, 'https://example.com/package.zip?sha256=' . $digest, null, array( 'plugin' => $plugin_key ) ) );
			self::assertInstanceOf( WP_Error::class, $download_callback( false, $package . '&sha256=' . $digest, null, array( 'plugin' => $plugin_key ) ) );
			self::assertInstanceOf( WP_Error::class, $download_callback( false, str_replace( '/presswow-forms/', '/presswow-other/', $package ), null, array( 'plugin' => $plugin_key ) ) );
			self::assertCount( $request_count, $GLOBALS['pwforms_console_requests'], 'Foreign and duplicate-query packages must fail before HTTP.' );

			$uncached_variants = array(
				'foreign identity' => (object) array(
					'response' => array(
						'presswow-other/presswow-other.php' => (object) array(
							'package'     => $package,
							'new_version' => '2.0.0+build.1',
							'sha256'      => $digest,
						),
					),
				),
				'wrong version' => (object) array(
					'response' => array(
						$plugin_key => (object) array(
							'package'     => $package,
							'new_version' => '2.0.1',
							'sha256'      => $digest,
						),
					),
				),
				'wrong SHA-256' => (object) array(
					'response' => array(
						$plugin_key => (object) array(
							'package'     => $package,
							'new_version' => '2.0.0+build.1',
							'sha256'      => hash( 'sha256', 'different package' ),
						),
					),
				),
			);
			foreach ( $uncached_variants as $label => $transient ) {
				$GLOBALS['pwforms_console_update_plugins'] = $transient;
				$error = $download_callback( false, $package, null, array( 'plugin' => $plugin_key ) );
				self::assertInstanceOf( WP_Error::class, $error, $label );
				self::assertSame( 'presswow_console_uncached_package', $error->get_error_code(), $label );
			}
			self::assertCount( $request_count, $GLOBALS['pwforms_console_requests'], 'Uncached identity, version, and SHA-256 mismatches must fail before HTTP.' );

			$GLOBALS['pwforms_console_update_plugins'] = (object) array(
				'response' => array(
					$plugin_key => (object) array(
						'package'     => $package,
						'new_version' => '2.0.0+build.1',
						'sha256'      => $digest,
					),
				),
			);
			$GLOBALS['pwforms_console_responses'][] = array( 'body_bytes' => 'valid forms package' );
			$downloaded = $download_callback( false, $package, null, array( 'plugin' => $plugin_key ) );
			self::assertIsString( $downloaded );
			self::assertFileExists( $downloaded );
			self::assertSame( 'valid forms package', file_get_contents( $downloaded ) );
			$package_request = end( $GLOBALS['pwforms_console_requests'] );
			self::assertTrue( $package_request['args']['stream'] ?? false );
			self::assertSame( 0, $package_request['args']['redirection'] ?? null );
			self::assertSame( $downloaded, $package_request['args']['filename'] ?? null );
			self::assertSame( 'Basic ' . base64_encode( 'forms-user:forms-license' ), $package_request['args']['headers']['Authorization'] ?? null );
			unlink( $downloaded );

			$GLOBALS['pwforms_console_responses'][] = array( 'body_bytes' => 'tampered package' );
			$digest_error = $download_callback( false, $package, null, array( 'plugin' => $plugin_key ) );
			$partial      = end( $GLOBALS['pwforms_console_temporary_files'] );
			self::assertInstanceOf( WP_Error::class, $digest_error );
			self::assertSame( 'presswow_console_package_digest_mismatch', $digest_error->get_error_code() );
			self::assertIsString( $partial );
			self::assertFileDoesNotExist( $partial );

			$GLOBALS['pwforms_console_responses'][] = array( 'code' => 503, 'body_bytes' => 'partial package' );
			$status_error = $download_callback( false, $package, null, array( 'plugin' => $plugin_key ) );
			$partial      = end( $GLOBALS['pwforms_console_temporary_files'] );
			self::assertInstanceOf( WP_Error::class, $status_error );
			self::assertSame( 'presswow_console_package_request_failed', $status_error->get_error_code() );
			self::assertIsString( $partial );
			self::assertFileDoesNotExist( $partial );

			$GLOBALS['pwforms_console_responses'][] = new WP_Error( 'unsafe_upstream', 'Unsafe upstream detail.' );
			$request_error = $download_callback( false, $package, null, array( 'plugin' => $plugin_key ) );
			$partial       = end( $GLOBALS['pwforms_console_temporary_files'] );
			self::assertInstanceOf( WP_Error::class, $request_error );
			self::assertSame( 'presswow_console_package_request_failed', $request_error->get_error_code() );
			self::assertSame( 'The plugin package could not be downloaded.', $request_error->get_error_message() );
			self::assertIsString( $partial );
			self::assertFileDoesNotExist( $partial );
		}
	}
}

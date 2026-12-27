<?php
/**
 * REST controller trait unit tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\REST\REST_Controller_Trait;

final class RestControllerTraitUnitTest extends TestCase {

	public function test_handle_exception_converts_throwable_to_wp_error(): void {
		$controller = new class() {
			use REST_Controller_Trait;

			public function convert( Throwable $throwable ): WP_Error {
				return $this->handle_exception( $throwable );
			}
		};

		$error = $controller->convert( new RuntimeException( 'Boom' ) );

		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'pwforms_server_error', $error->get_error_code() );
		$this->assertSame( 'The request could not be completed.', $error->get_error_message() );
		$this->assertSame( array( 'status' => 500 ), $error->get_error_data() );
	}

	public function test_handle_exception_logs_details_when_wp_debug_enabled_without_response_leak(): void {
		$root     = dirname( __DIR__, 5 );
		$tmp_base = sys_get_temp_dir() . '/pwforms-rest-debug-' . bin2hex( random_bytes( 6 ) );
		$log_file = $tmp_base . '.log';
		$script   = $tmp_base . '.php';
		$bootstrap = var_export( $root . '/qa/phpunittests/bootstrap.php', true );
		$log_export = var_export( $log_file, true );

		$probe = <<<PHP
<?php
declare( strict_types=1 );

define( 'WP_DEBUG', true );
ini_set( 'log_errors', '1' );
ini_set( 'error_log', {$log_export} );

require {$bootstrap};

\$controller = new class() {
	use PressWOW\\Forms\\REST\\REST_Controller_Trait;

	public function convert( Throwable \$throwable ): WP_Error {
		return \$this->handle_exception( \$throwable );
	}
};

\$error = \$controller->convert( new RuntimeException( 'secret db password xyz' ) );
echo json_encode(
	array(
		'code'    => \$error->get_error_code(),
		'message' => \$error->get_error_message(),
		'data'    => \$error->get_error_data(),
		'log'     => is_file( {$log_export} ) ? (string) file_get_contents( {$log_export} ) : '',
	)
);
PHP;

		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			self::assertIsInt( file_put_contents( $script, $probe ) );
			$output = array();
			$code   = 0;
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' 2>&1', $output, $code );

			self::assertSame( 0, $code, implode( "\n", $output ) );
			$decoded = json_decode( implode( "\n", $output ), true );
			self::assertIsArray( $decoded );
			self::assertSame( 'pwforms_server_error', $decoded['code'] );
			self::assertSame( 'The request could not be completed.', $decoded['message'] );
			self::assertSame( array( 'status' => 500 ), $decoded['data'] );
			self::assertStringNotContainsString( 'secret db password xyz', (string) $decoded['message'] );
			self::assertStringNotContainsString( '.php', (string) $decoded['message'] );
			self::assertStringContainsString( 'RuntimeException', (string) $decoded['log'] );
			self::assertStringContainsString( 'secret db password xyz', (string) $decoded['log'] );
			self::assertStringContainsString( basename( $script ), (string) $decoded['log'] );
		} finally {
			if ( is_file( $script ) ) {
				unlink( $script );
			}
			if ( is_file( $log_file ) ) {
				unlink( $log_file );
			}
		}
	}
}

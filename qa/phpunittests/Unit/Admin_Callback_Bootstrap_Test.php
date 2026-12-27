<?php
/**
 * Early admin callback bootstrap regression tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

final class Admin_Callback_Bootstrap_Test extends TestCase {

	public function test_admin_callback_fails_safely_when_normal_boot_cannot_load_product_classes(): void {
		$root      = dirname( __DIR__, 3 );
		$fixture   = sys_get_temp_dir() . '/pwforms-admin-bootstrap-' . bin2hex( random_bytes( 6 ) );
		$generated = $fixture . '/src/Generated';

		self::assertTrue( mkdir( $generated, 0775, true ) );
		self::assertTrue( copy( $root . '/presswow-forms.php', $fixture . '/presswow-forms.php' ) );
		self::assertTrue( copy( $root . '/src/Generated/Plugin_Kernel.php', $generated . '/Plugin_Kernel.php' ) );

		$probe = <<<'PHP'
<?php
declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
$wp_version         = '6.9';
$GLOBALS['actions'] = array();
$GLOBALS['filters'] = array();

function plugin_dir_path( string $file ): string { return dirname( $file ) . '/'; }
function plugin_dir_url( string $file ): string { return ''; }
function plugin_basename( string $file ): string { return 'presswow-forms/' . basename( $file ); }
function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['actions'][ $hook ][] = array( $callback, $priority, $accepted_args );
}
function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void { $GLOBALS['filters'][ $hook ] = array( $callback, $priority, $accepted_args ); }
function register_activation_hook( string $file, callable $callback ): void {}
function register_deactivation_hook( string $file, callable $callback ): void {}
function __( string $message ): string { return $message; }
function esc_html( string $message ): string { return $message; }
function esc_html__( string $message ): string { return $message; }
function flush_rewrite_rules(): void {}
function wp_clear_scheduled_hook( string $hook ): void {}

require __DIR__ . '/presswow-forms.php';
foreach ( array( 'plugins_loaded', 'admin_init' ) as $hook ) {
	usort( $GLOBALS['actions'][ $hook ], static fn ( array $left, array $right ): int => $left[1] <=> $right[1] );
	foreach ( $GLOBALS['actions'][ $hook ] as $registration ) {
		$registration[0]();
	}
}

exit(
	! file_exists( __DIR__ . '/vendor/autoload.php' )
	&& ! class_exists( PressWOW\Forms\Plugin::class, false )
		? 0
		: 1
);
PHP;

		try {
			self::assertIsInt( file_put_contents( $fixture . '/probe.php', $probe ) );
			$output = array();
			$code   = 0;
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $fixture . '/probe.php' ) . ' 2>&1', $output, $code );

			self::assertSame( 0, $code, implode( "\n", $output ) );
		} finally {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $fixture, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $iterator as $entry ) {
				$entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
			}
			rmdir( $fixture );
		}
	}
}

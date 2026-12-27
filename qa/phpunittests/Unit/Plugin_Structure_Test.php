<?php
/**
 * Bootstrap and Console updater probes for PressWOW Forms.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

final class Plugin_Structure_Test extends PHPUnit\Framework\TestCase {

	public function test_plugin_bootstrap_handles_present_and_missing_console_client_without_composer_after_requirements_fail(): void {
		self::assertSame( 0, $this->run_bootstrap_probe( true ) );
		self::assertSame( 0, $this->run_bootstrap_probe( false ) );
	}

	public function test_plugin_bootstrap_registers_console_updates_when_requirements_pass_without_composer(): void {
		self::assertSame( 0, $this->run_requirements_pass_without_composer_probe() );
	}

	public function test_plugin_bootstrap_skips_console_updates_on_frontend_requests(): void {
		$root      = dirname( __DIR__, 3 );
		$fixture   = sys_get_temp_dir() . '/pwforms-frontend-boot-' . bin2hex( random_bytes( 6 ) );
		$generated = $fixture . '/src/Generated';

		self::assertTrue( mkdir( $generated, 0775, true ) );
		self::assertTrue( copy( $root . '/presswow-forms.php', $fixture . '/presswow-forms.php' ) );
		self::assertTrue( copy( $root . '/src/Generated/Plugin_Kernel.php', $generated . '/Plugin_Kernel.php' ) );
		self::assertTrue( copy( $root . '/src/Generated/Console_Update_Client.php', $generated . '/Console_Update_Client.php' ) );

		$probe = <<<'PHP'
<?php
declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
$wp_version         = '7.2';
$GLOBALS['actions'] = array();
$GLOBALS['filters'] = array();

function is_admin(): bool { return false; }
function wp_doing_cron(): bool { return false; }
function plugin_dir_path( string $file ): string { return dirname( $file ) . '/'; }
function plugin_dir_url( string $file ): string { return ''; }
function plugin_basename( string $file ): string { return 'presswow-forms/' . basename( $file ); }
function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['actions'][ $hook ][] = array( $callback, $priority, $accepted_args );
}
function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['filters'][ $hook ] = array( $callback, $priority, $accepted_args );
}
function register_activation_hook( string $file, callable $callback ): void {}
function register_deactivation_hook( string $file, callable $callback ): void {}
function __( string $message ): string { return $message; }
function esc_html( string $message ): string { return $message; }
function esc_html__( string $message ): string { return $message; }
function flush_rewrite_rules(): void {}
function wp_clear_scheduled_hook( string $hook ): void {}

require __DIR__ . '/presswow-forms.php';
foreach ( array( 'plugins_loaded', 'init' ) as $hook ) {
	$registrations = $GLOBALS['actions'][ $hook ] ?? array();
	usort( $registrations, static fn ( array $left, array $right ): int => $left[1] <=> $right[1] );
	foreach ( $registrations as $registration ) {
		$registration[0]();
	}
}

exit(
	! class_exists( PressWOW\Forms\Generated\Console_Update_Client::class, false )
	&& array() === $GLOBALS['filters']
	&& ! empty( $GLOBALS['actions']['init'] )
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

	private function run_requirements_pass_without_composer_probe(): int {
		$root      = dirname( __DIR__, 3 );
		$fixture   = sys_get_temp_dir() . '/pwforms-requirements-pass-' . bin2hex( random_bytes( 6 ) );
		$generated = $fixture . '/src/Generated';

		self::assertTrue( mkdir( $generated, 0775, true ) );
		self::assertTrue( copy( $root . '/presswow-forms.php', $fixture . '/presswow-forms.php' ) );
		self::assertTrue( copy( $root . '/src/Generated/Plugin_Kernel.php', $generated . '/Plugin_Kernel.php' ) );
		self::assertTrue( copy( $root . '/src/Generated/Console_Update_Client.php', $generated . '/Console_Update_Client.php' ) );

		$probe = <<<'PHP'
<?php
declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
$wp_version         = '7.2';
$GLOBALS['actions'] = array();
$GLOBALS['filters'] = array();

function plugin_dir_path( string $file ): string { return dirname( $file ) . '/'; }
function plugin_dir_url( string $file ): string { return ''; }
function plugin_basename( string $file ): string { return 'presswow-forms/' . basename( $file ); }
function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['actions'][ $hook ][] = array( $callback, $priority, $accepted_args );
}
function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['filters'][ $hook ] = array( $callback, $priority, $accepted_args );
}
function register_activation_hook( string $file, callable $callback ): void {}
function register_deactivation_hook( string $file, callable $callback ): void {}
function __( string $message ): string { return $message; }
function esc_html( string $message ): string { return $message; }
function esc_html__( string $message ): string { return $message; }
function flush_rewrite_rules(): void {}
function wp_clear_scheduled_hook( string $hook ): void {}

function run_probe_action( string $hook ): void {
	$registrations = $GLOBALS['actions'][ $hook ] ?? array();
	usort( $registrations, static fn ( array $left, array $right ): int => $left[1] <=> $right[1] );
	foreach ( $registrations as $registration ) {
		$registration[0]();
	}
}

require __DIR__ . '/presswow-forms.php';
run_probe_action( 'plugins_loaded' );
run_probe_action( 'init' );

$expected_filters = array(
	'plugins_api',
	'update_plugins_console.presswow.com',
	'upgrader_pre_download',
);
$registered_filters = array_keys( $GLOBALS['filters'] );
sort( $registered_filters );

$admin_init = $GLOBALS['actions']['admin_init'] ?? array();
$admin_safe = 1 === count( $admin_init )
	&& is_callable( $admin_init[0][0] )
	&& null === $admin_init[0][0]();

ob_start();
run_probe_action( 'admin_notices' );
$notice_html = (string) ob_get_clean();
$dependency_notice = 'PressWOW Forms: Please run "composer install" in the plugin directory.';

exit(
	! file_exists( __DIR__ . '/vendor/autoload.php' )
	&& ! class_exists( PressWOW\Forms\Plugin::class, false )
	&& class_exists( PressWOW\Forms\Generated\Console_Update_Client::class, false )
	&& $expected_filters === $registered_filters
	&& 3 === count( array_filter( $GLOBALS['filters'], static fn ( array $registration ): bool => is_callable( $registration[0] ) ) )
	&& 1 === count( $GLOBALS['actions']['admin_notices'] ?? array() )
	&& 1 === substr_count( $notice_html, $dependency_notice )
	&& ! str_contains( $notice_html, 'requires WordPress' )
	&& $admin_safe
		? 0
		: 1
);
PHP;

		try {
			self::assertIsInt( file_put_contents( $fixture . '/probe.php', $probe ) );
			$output = array();
			$code   = 0;
			exec(
				escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $fixture . '/probe.php' ) . ' 2>&1',
				$output,
				$code
			);

			self::assertSame( 0, $code, implode( "\n", $output ) );
			return $code;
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

	private function run_bootstrap_probe( bool $include_client ): int {
		$root      = dirname( __DIR__, 3 );
		$fixture   = sys_get_temp_dir() . '/pwforms-bootstrap-' . bin2hex( random_bytes( 6 ) );
		$generated = $fixture . '/src/Generated';

		self::assertTrue( mkdir( $generated, 0775, true ) );
		self::assertTrue( copy( $root . '/presswow-forms.php', $fixture . '/presswow-forms.php' ) );
		self::assertTrue( copy( $root . '/src/Generated/Plugin_Kernel.php', $generated . '/Plugin_Kernel.php' ) );
		if ( $include_client ) {
			self::assertTrue( copy( $root . '/src/Generated/Console_Update_Client.php', $generated . '/Console_Update_Client.php' ) );
		}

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
foreach ( array( 'plugins_loaded', 'init' ) as $hook ) {
	usort( $GLOBALS['actions'][ $hook ], static fn ( array $left, array $right ): int => $left[1] <=> $right[1] );
	foreach ( $GLOBALS['actions'][ $hook ] as $registration ) {
		$registration[0]();
	}
}

$expected_client = 'present' === ( $argv[1] ?? '' );
$client_loaded   = class_exists( PressWOW\Forms\Generated\Console_Update_Client::class, false );
$filter_count    = count( $GLOBALS['filters'] );

exit(
	! file_exists( __DIR__ . '/vendor/autoload.php' )
	&& ! class_exists( PressWOW\Forms\Plugin::class, false )
	&& $expected_client === $client_loaded
	&& ( $expected_client ? 3 === $filter_count : 0 === $filter_count )
		? 0
		: 1
);
PHP;

		try {
			self::assertIsInt( file_put_contents( $fixture . '/probe.php', $probe ) );
			$output = array();
			$code   = 0;
			exec(
				escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $fixture . '/probe.php' ) . ' ' . escapeshellarg( $include_client ? 'present' : 'missing' ) . ' 2>&1',
				$output,
				$code
			);

			self::assertSame( 0, $code, implode( "\n", $output ) );
			return $code;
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

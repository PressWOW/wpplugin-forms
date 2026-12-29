<?php
/**
 * Unit regression tests for strict-types hook boundaries and Multisite uninstall cleanup.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Options\Settings_Repository;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Submission_Privacy;

final class Hook_Boundary_Hardening_Test extends TestCase {

	public function test_widened_hook_callbacks_and_guards_tolerate_non_canonical_inputs(): void {
		$settings = new Settings_Repository();
		$settings->handle_change( 123, 'ignored' );
		$settings->handle_update( null, 'old', 'new' );
		$settings->handle_delete( false );

		Submission_Post_Type::enqueue_list_table_styles( null );
		self::assertArrayHasKey( 'pwforms_results', Submission_Post_Type::add_results_column( 'unexpected' ) );
		self::assertSame( array(), Submission_Post_Type::remove_bulk_edit_action( null ) );
		Submission_Post_Type::render_results_column( 99, 'not-an-int' );

		$privacy = new Submission_Privacy();
		self::assertArrayHasKey( 'presswow-forms', $privacy->register_exporter( null ) );
		self::assertArrayHasKey( 'presswow-forms', $privacy->register_eraser( 'unexpected' ) );
		self::assertSame(
			array(
				'data' => array(),
				'done' => true,
			),
			$privacy->export_personal_data( array(), 'bad-page' )
		);
		self::assertSame(
			array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			),
			$privacy->erase_personal_data( 123, null )
		);
		self::assertFalse( Action_Resolver::is_exact_settings( 'not-an-array' ) );
	}

	public function test_uninstall_exits_when_constant_missing_and_cleans_multisite_when_defined(): void {
		$root          = dirname( __DIR__, 3 );
		$uninstall_exp = var_export( $root . '/uninstall.php', true );
		$guard_script  = sys_get_temp_dir() . '/pwforms-uninstall-guard-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$ms_script     = sys_get_temp_dir() . '/pwforms-uninstall-probe-' . bin2hex( random_bytes( 6 ) ) . '.php';

		$guard_probe = <<<PHP
<?php
declare( strict_types=1 );

function is_multisite(): bool { echo 'SHOULD_NOT_RUN'; return false; }
require {$uninstall_exp};
echo 'EXITED_CLEANLY';
PHP;

		$ms_probe = <<<PHP
<?php
declare( strict_types=1 );

\$GLOBALS['calls'] = array(
	'cleared_hooks'  => array(),
	'deleted_meta'   => array(),
	'switched_blogs' => array(),
	'restored'       => 0,
);

function is_multisite(): bool { return true; }
function get_sites( array \$args = array() ): array { return array( 1, 2 ); }
function switch_to_blog( int \$blog_id ): void { \$GLOBALS['calls']['switched_blogs'][] = \$blog_id; }
function restore_current_blog(): void { ++\$GLOBALS['calls']['restored']; }
function wp_clear_scheduled_hook( string \$hook ): void {
	\$GLOBALS['calls']['cleared_hooks'][] = array( end( \$GLOBALS['calls']['switched_blogs'] ), \$hook );
}
function delete_post_meta_by_key( string \$key ): void {
	\$GLOBALS['calls']['deleted_meta'][] = array( end( \$GLOBALS['calls']['switched_blogs'] ), \$key );
}

define( 'WP_UNINSTALL_PLUGIN', 'presswow-forms/presswow-forms.php' );
require {$uninstall_exp};

echo json_encode( \$GLOBALS['calls'] );
PHP;

		try {
			self::assertIsInt( file_put_contents( $guard_script, $guard_probe ) );
			$guard_output = array();
			$guard_code   = 0;
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $guard_script ) . ' 2>&1', $guard_output, $guard_code );
			self::assertSame( 0, $guard_code, implode( "\n", $guard_output ) );
			self::assertSame( '', implode( "\n", $guard_output ) );

			self::assertIsInt( file_put_contents( $ms_script, $ms_probe ) );
			$output = array();
			$code   = 0;
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $ms_script ) . ' 2>&1', $output, $code );

			self::assertSame( 0, $code, implode( "\n", $output ) );
			$decoded = json_decode( implode( "\n", $output ), true );
			self::assertIsArray( $decoded );
			self::assertSame( array( 1, 2 ), $decoded['switched_blogs'] );
			self::assertSame( 2, $decoded['restored'] );
			self::assertSame(
				array(
					array( 1, 'pwforms_cleanup_expired_drafts' ),
					array( 1, 'pwforms_cleanup_submission_client_ids' ),
					array( 2, 'pwforms_cleanup_expired_drafts' ),
					array( 2, 'pwforms_cleanup_submission_client_ids' ),
				),
				$decoded['cleared_hooks']
			);
			self::assertSame(
				array(
					array( 1, '_pwforms_client_id' ),
					array( 2, '_pwforms_client_id' ),
				),
				$decoded['deleted_meta']
			);
		} finally {
			foreach ( array( $guard_script, $ms_script ) as $file ) {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
		}
	}
}

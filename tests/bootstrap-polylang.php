<?php
/** Bootstrap for real Polylang compatibility tests. */

declare( strict_types=1 );

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' );

$wp_phpunit_dir = getenv( 'WP_TESTS_DIR' ) ?: getenv( 'WP_PHPUNIT_DIR' );
if ( ! $wp_phpunit_dir ) {
	$wp_phpunit_dir = dirname( __DIR__ ) . '/vendor/wp-phpunit/wp-phpunit';
}
if ( ! is_readable( $wp_phpunit_dir . '/includes/functions.php' ) ) {
	$wp_env_config  = $wp_phpunit_dir . '/wp-tests-config.php';
	$wp_phpunit_dir = dirname( __DIR__ ) . '/vendor/wp-phpunit/wp-phpunit';
	if ( ! defined( 'WP_TESTS_CONFIG_FILE_PATH' ) ) {
		define( 'WP_TESTS_CONFIG_FILE_PATH', is_readable( $wp_env_config ) ? $wp_env_config : __DIR__ . '/wp-config.php' );
	}
}

require_once $wp_phpunit_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require dirname( __DIR__ ) . '/presswow-forms.php';
		// WordPress's integration-test bootstrap has neither an admin nor frontend
		// request. Force Polylang's admin context so its real model/API can initialize
		// before the adapter creates the first language.
		add_filter( 'pll_context', static fn(): string => 'PLL_Admin' );
		$polylang_files = glob( WP_PLUGIN_DIR . '/polylang*/polylang.php' );
		if ( ! is_array( $polylang_files ) || empty( $polylang_files ) ) {
			throw new RuntimeException( 'The real Polylang plugin is not installed in the test environment.' );
		}
		require $polylang_files[0];
	}
);

require $wp_phpunit_dir . '/includes/bootstrap.php';

require_once __DIR__ . '/compatibility/Provider_Behavior_Adapter.php';
require_once __DIR__ . '/compatibility/Polylang_Behavior_Adapter.php';

function pwforms_multilingual_behavior_adapter(): PWForms_Provider_Behavior_Adapter {
	return new PWForms_Polylang_Behavior_Adapter();
}

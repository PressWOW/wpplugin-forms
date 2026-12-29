<?php
/**
 * PHPUnit bootstrap for PressWOW Forms.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' );

$wp_phpunit_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $wp_phpunit_dir ) {
	$wp_phpunit_dir = getenv( 'WP_PHPUNIT_DIR' );
	if ( ! defined( 'WP_TESTS_CONFIG_FILE_PATH' ) ) {
		define( 'WP_TESTS_CONFIG_FILE_PATH', dirname( __DIR__ ) . '/tests/wp-config.php' );
	}
}

if ( ! $wp_phpunit_dir ) {
	$wp_phpunit_dir = dirname( __DIR__ ) . '/vendor/wp-phpunit/wp-phpunit';
}

if ( ! is_readable( $wp_phpunit_dir . '/includes/functions.php' ) ) {
	$wp_env_config  = $wp_phpunit_dir . '/wp-tests-config.php';
	$wp_phpunit_dir = dirname( __DIR__ ) . '/vendor/wp-phpunit/wp-phpunit';
	if ( ! defined( 'WP_TESTS_CONFIG_FILE_PATH' ) ) {
		define(
			'WP_TESTS_CONFIG_FILE_PATH',
			is_readable( $wp_env_config ) ? $wp_env_config : dirname( __DIR__ ) . '/tests/wp-config.php'
		);
	}
}

require_once $wp_phpunit_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		// Browser-only action providers are mounted by wp-env but are not part of
		// the canonical PHP integration registry.
		remove_all_filters( 'pwforms_action_types' );
		require dirname( __DIR__ ) . '/presswow-forms.php';
	}
);

require $wp_phpunit_dir . '/includes/bootstrap.php';
require_once __DIR__ . '/phpunit/Support/Integration_Test_Case.php';

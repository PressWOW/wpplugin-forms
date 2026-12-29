<?php
/** Bootstrap for real PressWOW Multi-Language integration tests. */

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
		// Strip browser-only action providers mounted by wp-env and load Forms BEFORE
		// Multi-Language so provider selection survives same-priority load order.
		remove_all_filters( 'pwforms_action_types' );
		require dirname( __DIR__ ) . '/presswow-forms.php';
		$entrypoint = WP_PLUGIN_DIR . '/presswow-multilanguage/presswow-multilanguage.php';
		if ( ! is_readable( $entrypoint ) ) {
			throw new RuntimeException( 'The mapped PressWOW Multi-Language entrypoint is unavailable.' );
		}
		require $entrypoint;
	}
);

require $wp_phpunit_dir . '/includes/bootstrap.php';

require_once ABSPATH . 'wp-admin/includes/plugin.php';
$activation = activate_plugin( 'presswow-multilanguage/presswow-multilanguage.php' );
if ( is_wp_error( $activation ) ) {
	throw new RuntimeException( $activation->get_error_message() );
}

require_once __DIR__ . '/multilingual/Provider_Behavior_Adapter.php';
require_once __DIR__ . '/multilingual/MultiLanguage_Behavior_Adapter.php';

function pwforms_multilingual_behavior_adapter(): PWForms_Provider_Behavior_Adapter {
	return new PWForms_MultiLanguage_Behavior_Adapter();
}

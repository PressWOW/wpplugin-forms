<?php
/**
 * Plugin Name: PressWOW Forms
 * Plugin URI: https://presswow.com/forms
 * Description: Build Gutenberg-native reusable forms for email notifications and automation.
 * Version: 2.2.0
 * Requires at least: 7.2
 * Requires PHP: 8.5
 * Update URI: https://console.presswow.com/plugins/presswow-forms
 * Author: PressWOW
 * Author URI: https://presswow.com
 * License: MIT
 * Copyright: Copyright (c) 2026 Stefanie Hetjens
 * Text Domain: presswow-forms
 * Domain Path: /languages
 *
 * @package PressWOW\Forms
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PWFORMS_VERSION', '2.2.0' );
define( 'PWFORMS_FILE', __FILE__ );
define( 'PWFORMS_PATH', plugin_dir_path( __FILE__ ) );
define( 'PWFORMS_URL', plugin_dir_url( __FILE__ ) );
define( 'PWFORMS_BASENAME', plugin_basename( __FILE__ ) );

require_once PWFORMS_PATH . 'src/Generated/Plugin_Kernel.php';

/**
 * Check plugin requirements.
 *
 * @return bool True when requirements are met.
 */
function pwforms_check_requirements(): bool {
	return \PressWOW\Forms\Generated\Plugin_Kernel::check_requirements();
}

/**
 * Load Composer autoloader.
 *
 * @return bool True when the autoloader exists and was loaded.
 */
function pwforms_load_autoloader(): bool {
	return \PressWOW\Forms\Generated\Plugin_Kernel::load_autoloader();
}

/**
 * Initialize plugin services.
 *
 * @return void
 */
function pwforms_init(): void {
	\PressWOW\Forms\Generated\Plugin_Kernel::boot();
}
add_action( 'plugins_loaded', 'pwforms_init' );

/**
 * Initialize the Console update client.
 *
 * @return void
 */
function pwforms_init_update_checker(): void {
	\PressWOW\Forms\Generated\Plugin_Kernel::init_update_checker();
}
add_action( 'init', 'pwforms_init_update_checker' );

/**
 * Plugin activation.
 *
 * @param mixed $network_wide Whether activated network-wide.
 * @return void
 */
function pwforms_activate( mixed $network_wide = false ): void {
	if ( ! pwforms_load_autoloader() ) {
		return;
	}

	$is_network_wide = (bool) $network_wide;

	// Flag Akismet integration to auto-enable on the next admin_init when
	// Akismet is active at activation time (deferred so the setting flips with
	// the autoloader/settings class fully available).
	if ( ( function_exists( 'is_plugin_active' ) && is_plugin_active( 'akismet/akismet.php' ) ) || class_exists( 'Akismet' ) ) {
		( new \PressWOW\Forms\Options\Settings_Repository() )->mark_akismet_auto_enable();
	}

	\PressWOW\Forms\PostTypes\Form_Post_Type::register_post_type();
	\PressWOW\Forms\PostTypes\Submission_Post_Type::register_post_type();
	\PressWOW\Forms\Services\Draft_Retention::activate( $is_network_wide );
	\PressWOW\Forms\Services\Submission_Rate_Limiter::activate( $is_network_wide );

	flush_rewrite_rules();
}

/**
 * Auto-enable Akismet integration when Akismet was active on plugin activation.
 *
 * @return void
 */
function pwforms_maybe_enable_akismet(): void {
	if ( ! class_exists( \PressWOW\Forms\Options\Settings_Repository::class ) ) {
		return;
	}

	$settings = new \PressWOW\Forms\Options\Settings_Repository();
	if ( ! $settings->consume_akismet_auto_enable() ) {
		return;
	}

	$settings->update( 'akismet_enabled', true );
}
add_action( 'admin_init', 'pwforms_maybe_enable_akismet', 25 );

/**
 * Plugin deactivation.
 *
 * @param mixed $network_wide Whether deactivated network-wide.
 * @return void
 */
function pwforms_deactivate( mixed $network_wide = false ): void {
	if ( pwforms_load_autoloader() ) {
		$is_network_wide = (bool) $network_wide;
		\PressWOW\Forms\Services\Draft_Retention::deactivate( $is_network_wide );
		\PressWOW\Forms\Services\Submission_Rate_Limiter::deactivate( $is_network_wide );
	}
	flush_rewrite_rules();
}
\PressWOW\Forms\Generated\Plugin_Kernel::register_lifecycle_hooks(
	'pwforms_activate',
	'pwforms_deactivate',
	activation_accepts_network: true,
	deactivation_accepts_network: true
);

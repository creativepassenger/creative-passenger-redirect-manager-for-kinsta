<?php
/**
 * Creative Passenger Redirect Manager for Kinsta
 *
 * @package           Creative_Passenger_Redirect_Manager_For_Kinsta
 * @author            Creative Passenger
 * @copyright         2026 Creative Passenger
 * @license           GPL-2.0-or-later
 *
 * @wordpress-plugin
 * Plugin Name:       Creative Passenger Redirect Manager for Kinsta
 * Plugin URI:        https://creativepassenger.com/wordpress-plugins/creative-passenger-redirect-manager-for-kinsta/
 * Description:       Automatically creates server-level redirects in Kinsta when WordPress post/page slugs are changed. Manage all your redirects from one place.
 * Version:           1.0.0
 * Requires at least: 7.0
 * Requires PHP:      8.1
 * Author:            Creative Passenger
 * Author URI:        https://creativepassenger.com
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       creative-passenger-redirect-manager-for-kinsta
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Define plugin constants.
define( 'CPRMK_VERSION', '1.0.0' );
define( 'CPRMK_PLUGIN_FILE', __FILE__ );
define( 'CPRMK_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'CPRMK_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'CPRMK_SETTINGS_OPTION', 'cprmk_settings' );
define( 'CPRMK_TIMESTAMPS_OPTION', 'cprmk_redirect_timestamps' );

/**
 * Checks whether the current environment meets the plugin requirements.
 *
 * @return bool True when PHP 8.1+ and WordPress 7.0+ are available.
 */
function cprmk_requirements_met() {
	global $wp_version;

	return version_compare( PHP_VERSION, '8.1', '>=' ) && version_compare( $wp_version, '7.0', '>=' );
}

/**
 * Prints an admin notice when the environment requirements are not met.
 *
 * @return void
 */
function cprmk_requirements_notice() {
	printf(
		'<div class="notice notice-error"><p>%s</p></div>',
		esc_html__( 'Creative Passenger Redirect Manager for Kinsta requires WordPress 7.0+ and PHP 8.1+. The plugin is inactive until the requirements are met.', 'creative-passenger-redirect-manager-for-kinsta' )
	);
}

if ( ! cprmk_requirements_met() ) {
	add_action( 'admin_notices', 'cprmk_requirements_notice' );
	return;
}

require_once CPRMK_PLUGIN_DIR . 'includes/class-cprmk-kinsta-api.php';
require_once CPRMK_PLUGIN_DIR . 'includes/class-cprmk-admin.php';
require_once CPRMK_PLUGIN_DIR . 'includes/class-cprmk-ajax.php';
require_once CPRMK_PLUGIN_DIR . 'includes/class-cprmk-plugin.php';
require_once CPRMK_PLUGIN_DIR . 'includes/connectors.php';
require_once CPRMK_PLUGIN_DIR . 'includes/abilities.php';

/**
 * Returns the shared plugin instance.
 *
 * @return CPRMK_Plugin The plugin singleton.
 */
function cprmk() {
	return CPRMK_Plugin::instance();
}

/**
 * Returns the plugin settings merged with their defaults.
 *
 * @return array{api_key:string,environment_id:string,debug_mode:bool,native_fallback:bool,notice_duration:int} Plugin settings.
 */
function cprmk_get_settings() {
	$defaults = array(
		'api_key'         => '',
		'environment_id'  => '',
		'debug_mode'      => false,
		'native_fallback' => false,
		'notice_duration' => 5,
	);

	$settings = get_option( CPRMK_SETTINGS_OPTION, array() );

	if ( ! is_array( $settings ) ) {
		$settings = array();
	}

	return wp_parse_args( $settings, $defaults );
}

/**
 * Sanitizes a URL path, slug or redirect source pattern.
 *
 * Unlike sanitize_text_field() this keeps percent-encoded octets such as
 * %c3%a9, which occur in rules for non-ASCII slugs. Tags, control
 * characters and surrounding whitespace are removed.
 *
 * @param mixed $value Raw value.
 * @return string Sanitized value.
 */
function cprmk_sanitize_path( $value ) {
	$value = wp_check_invalid_utf8( (string) $value );
	$value = wp_strip_all_tags( $value, true );

	return trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $value ) );
}

/**
 * Plugin activation routine: stores the default settings.
 *
 * @return void
 */
function cprmk_activate() {
	if ( false === get_option( CPRMK_SETTINGS_OPTION ) ) {
		add_option( CPRMK_SETTINGS_OPTION, cprmk_get_settings() );
	}
}
register_activation_hook( __FILE__, 'cprmk_activate' );

// Boot the plugin.
cprmk();

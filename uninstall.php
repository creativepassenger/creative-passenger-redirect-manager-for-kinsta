<?php
/**
 * Uninstall routine for Creative Passenger Redirect Manager for Kinsta.
 *
 * Removes the plugin's own options, transients and user meta.
 * The Connectors API key setting (connectors_hosting_kinsta_api_key) is
 * intentionally left alone: it is managed by WordPress core and may be
 * shared with other plugins.
 *
 * @package Creative_Passenger_Redirect_Manager_For_Kinsta
 */

// Prevent direct access.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'cprmk_settings' );
delete_option( 'cprmk_redirect_timestamps' );
delete_option( 'cprmk_redirect_queue' );

delete_transient( 'cprmk_rules_cache' );

wp_clear_scheduled_hook( 'cprmk_process_redirect_queue' );

delete_metadata( 'user', 0, 'cprmk_redirects_per_page', '', true );

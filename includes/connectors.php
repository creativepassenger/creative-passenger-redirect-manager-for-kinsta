<?php
/**
 * WordPress Connectors API integration.
 *
 * Registers Kinsta as an api_key connector so the API key can be managed on
 * the native Settings → Connectors screen, resolved via the standard chain
 * (environment variable → PHP constant → database setting).
 *
 * @package Creative_Passenger_Redirect_Manager_For_Kinsta
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the Kinsta connector with the Connectors registry.
 *
 * @param WP_Connector_Registry $registry The connector registry instance.
 * @return void
 */
function cprmk_register_connector( $registry ) {
	if ( ! class_exists( 'WP_Connector_Registry' ) || ! $registry instanceof WP_Connector_Registry ) {
		return;
	}

	if ( method_exists( $registry, 'is_registered' ) && $registry->is_registered( 'kinsta' ) ) {
		return;
	}

	$registry->register(
		'kinsta',
		array(
			'name'           => 'Kinsta',
			'description'    => __( 'Server-level redirect management through the Kinsta hosting API.', 'creative-passenger-redirect-manager-for-kinsta' ),
			'type'           => 'hosting',
			'authentication' => array(
				'method'          => 'api_key',
				'credentials_url' => 'https://kinsta.com/docs/kinsta-api/',
				'setting_name'    => 'connectors_hosting_kinsta_api_key',
				'env_var_name'    => 'KINSTA_API_KEY',
				'constant_name'   => 'KINSTA_API_KEY',
			),
			'plugin'         => array(
				'file' => plugin_basename( CPRMK_PLUGIN_FILE ),
			),
		)
	);
}
add_action( 'wp_connectors_init', 'cprmk_register_connector' );

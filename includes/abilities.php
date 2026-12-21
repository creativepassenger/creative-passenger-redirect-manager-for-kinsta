<?php
/**
 * WordPress Abilities API integration.
 *
 * Exposes redirect management as first-class abilities, making the plugin
 * usable via the REST API, WP-CLI tooling and MCP-connected AI agents.
 *
 * @package Creative_Passenger_Redirect_Manager_For_Kinsta
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the ability category for this plugin.
 *
 * @return void
 */
function cprmk_register_ability_category() {
	if ( ! function_exists( 'wp_register_ability_category' ) ) {
		return;
	}

	wp_register_ability_category(
		'creative-passenger-redirect-manager-for-kinsta',
		array(
			'label'       => __( 'Creative Passenger Redirect Manager for Kinsta', 'creative-passenger-redirect-manager-for-kinsta' ),
			'description' => __( 'Manage server-level redirects on Kinsta hosting.', 'creative-passenger-redirect-manager-for-kinsta' ),
		)
	);
}
add_action( 'wp_abilities_api_categories_init', 'cprmk_register_ability_category' );

/**
 * Checks whether the current user may execute redirect abilities.
 *
 * @return bool True when the user can manage options.
 */
function cprmk_ability_permission() {
	return current_user_can( 'manage_options' );
}

/**
 * Registers the redirect abilities.
 *
 * @return void
 */
function cprmk_register_abilities() {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}

	$meta = array(
		'show_in_rest' => true,
		'mcp'          => array( 'public' => true ),
	);

	wp_register_ability(
		'creative-passenger-redirect-manager-for-kinsta/create-redirect',
		array(
			'label'               => __( 'Create Kinsta redirect', 'creative-passenger-redirect-manager-for-kinsta' ),
			'description'         => __( 'Creates a server-level redirect rule in Kinsta. The source path must be in regex format, for example ^/old-page/?$.', 'creative-passenger-redirect-manager-for-kinsta' ),
			'category'            => 'creative-passenger-redirect-manager-for-kinsta',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'from' => array(
						'type'        => 'string',
						'description' => __( 'Source path in regex format, e.g. ^/old-page/?$.', 'creative-passenger-redirect-manager-for-kinsta' ),
					),
					'to'   => array(
						'type'        => 'string',
						'description' => __( 'Destination path or full URL.', 'creative-passenger-redirect-manager-for-kinsta' ),
					),
					'type' => array(
						'type'        => 'string',
						'enum'        => array( 'permanent', 'redirect' ),
						'default'     => 'permanent',
						'description' => __( 'Redirect type: permanent (301) or redirect (302).', 'creative-passenger-redirect-manager-for-kinsta' ),
					),
				),
				'required'             => array( 'from', 'to' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'message' => array( 'type' => 'string' ),
				),
			),
			'execute_callback'    => 'cprmk_ability_create_redirect',
			'permission_callback' => 'cprmk_ability_permission',
			'meta'                => $meta + array(
				'annotations' => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => false,
				),
			),
		)
	);

	wp_register_ability(
		'creative-passenger-redirect-manager-for-kinsta/list-redirects',
		array(
			'label'               => __( 'List Kinsta redirects', 'creative-passenger-redirect-manager-for-kinsta' ),
			'description'         => __( 'Returns all server-level redirect rules configured for the connected Kinsta environment.', 'creative-passenger-redirect-manager-for-kinsta' ),
			'category'            => 'creative-passenger-redirect-manager-for-kinsta',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'force_refresh' => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => __( 'Bypass the local cache and fetch fresh data from Kinsta.', 'creative-passenger-redirect-manager-for-kinsta' ),
					),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'count' => array( 'type' => 'integer' ),
					'rules' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'from'   => array( 'type' => 'string' ),
								'to'     => array( 'type' => 'string' ),
								'type'   => array( 'type' => 'string' ),
								'domain' => array( 'type' => 'string' ),
							),
						),
					),
				),
			),
			'execute_callback'    => 'cprmk_ability_list_redirects',
			'permission_callback' => 'cprmk_ability_permission',
			'meta'                => $meta + array(
				'annotations' => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'creative-passenger-redirect-manager-for-kinsta/delete-redirect',
		array(
			'label'               => __( 'Delete Kinsta redirect', 'creative-passenger-redirect-manager-for-kinsta' ),
			'description'         => __( 'Deletes a server-level redirect rule in Kinsta, identified by its source path and domain.', 'creative-passenger-redirect-manager-for-kinsta' ),
			'category'            => 'creative-passenger-redirect-manager-for-kinsta',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'from'   => array(
						'type'        => 'string',
						'description' => __( 'Source path of the redirect rule to delete.', 'creative-passenger-redirect-manager-for-kinsta' ),
					),
					'domain' => array(
						'type'        => 'string',
						'description' => __( 'Domain of the redirect rule. Defaults to the site host.', 'creative-passenger-redirect-manager-for-kinsta' ),
					),
				),
				'required'             => array( 'from' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'message' => array( 'type' => 'string' ),
				),
			),
			'execute_callback'    => 'cprmk_ability_delete_redirect',
			'permission_callback' => 'cprmk_ability_permission',
			'meta'                => $meta + array(
				'annotations' => array(
					'readonly'    => false,
					'destructive' => true,
					'idempotent'  => true,
				),
			),
		)
	);
}
add_action( 'wp_abilities_api_init', 'cprmk_register_abilities' );

/**
 * Ability callback: creates a redirect rule.
 *
 * @param array $input Validated ability input.
 * @return array|WP_Error Result payload or an error object.
 */
function cprmk_ability_create_redirect( $input ) {
	$api = cprmk()->api();

	if ( ! $api->is_configured() ) {
		return new WP_Error( 'cprmk_not_configured', __( 'Kinsta API credentials not configured.', 'creative-passenger-redirect-manager-for-kinsta' ) );
	}

	$from = isset( $input['from'] ) ? cprmk_sanitize_path( $input['from'] ) : '';
	$to   = isset( $input['to'] ) ? esc_url_raw( $input['to'] ) : '';
	$type = ( isset( $input['type'] ) && 'redirect' === $input['type'] ) ? 'redirect' : 'permanent';

	if ( '' === $from || '' === $to ) {
		return new WP_Error( 'cprmk_missing_fields', __( 'Both "from" and "to" are required.', 'creative-passenger-redirect-manager-for-kinsta' ) );
	}

	$domain = wp_parse_url( home_url(), PHP_URL_HOST );
	$result = $api->create_redirect( $from, $to, $domain, $type );

	if ( ! $result['success'] ) {
		return new WP_Error( 'cprmk_create_failed', $result['message'] );
	}

	return array( 'message' => $result['message'] );
}

/**
 * Ability callback: lists all redirect rules.
 *
 * @param array $input Validated ability input.
 * @return array|WP_Error Result payload or an error object.
 */
function cprmk_ability_list_redirects( $input ) {
	$api = cprmk()->api();

	if ( ! $api->is_configured() ) {
		return new WP_Error( 'cprmk_not_configured', __( 'Kinsta API credentials not configured.', 'creative-passenger-redirect-manager-for-kinsta' ) );
	}

	$force = ! empty( $input['force_refresh'] );
	$rules = $api->get_redirects( $force );

	if ( false === $rules ) {
		return new WP_Error( 'cprmk_list_failed', __( 'Failed to retrieve redirects from the Kinsta API.', 'creative-passenger-redirect-manager-for-kinsta' ) );
	}

	$output = array();

	foreach ( $rules as $rule ) {
		$output[] = array(
			'from'   => isset( $rule['from'] ) ? (string) $rule['from'] : '',
			'to'     => isset( $rule['to'] ) ? (string) $rule['to'] : '',
			'type'   => isset( $rule['type'] ) ? (string) $rule['type'] : '',
			'domain' => isset( $rule['domain'] ) ? (string) $rule['domain'] : '',
		);
	}

	return array(
		'count' => count( $output ),
		'rules' => $output,
	);
}

/**
 * Ability callback: deletes a redirect rule.
 *
 * @param array $input Validated ability input.
 * @return array|WP_Error Result payload or an error object.
 */
function cprmk_ability_delete_redirect( $input ) {
	$api = cprmk()->api();

	if ( ! $api->is_configured() ) {
		return new WP_Error( 'cprmk_not_configured', __( 'Kinsta API credentials not configured.', 'creative-passenger-redirect-manager-for-kinsta' ) );
	}

	$from   = isset( $input['from'] ) ? cprmk_sanitize_path( $input['from'] ) : '';
	$domain = isset( $input['domain'] ) && '' !== $input['domain'] ? sanitize_text_field( $input['domain'] ) : wp_parse_url( home_url(), PHP_URL_HOST );

	if ( '' === $from ) {
		return new WP_Error( 'cprmk_missing_fields', __( 'The "from" field is required.', 'creative-passenger-redirect-manager-for-kinsta' ) );
	}

	$result = $api->delete_redirect( $from, $domain );

	if ( ! $result['success'] ) {
		return new WP_Error( 'cprmk_delete_failed', $result['message'] );
	}

	return array( 'message' => $result['message'] );
}

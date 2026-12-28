<?php
/**
 * Kinsta API client.
 *
 * @package Creative_Passenger_Redirect_Manager_For_Kinsta
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Talks to the Kinsta REST API for server-level redirect management.
 */
class CPRMK_Kinsta_API {

	/**
	 * Base URL of the Kinsta REST API.
	 *
	 * @var string
	 */
	private $api_base_url = 'https://api.kinsta.com/v2';

	/**
	 * Transient key used to cache the redirect rules list.
	 *
	 * @var string
	 */
	private $cache_key = 'cprmk_rules_cache';

	/**
	 * Cache lifetime for the redirect rules list, in seconds.
	 *
	 * @var int
	 */
	private $cache_ttl = 300;

	/**
	 * Resolves the Kinsta API key and where it comes from.
	 *
	 * Resolution order matches the WordPress Connectors API convention:
	 * environment variable, PHP constant, Connectors setting, plugin setting.
	 *
	 * @return array{0:string,1:string} The key and its source: 'env', 'constant', 'connector', 'plugin' or 'none'.
	 */
	private function resolve_api_key() {
		$env_key = getenv( 'KINSTA_API_KEY' );
		if ( is_string( $env_key ) && '' !== $env_key ) {
			return array( $env_key, 'env' );
		}

		if ( defined( 'KINSTA_API_KEY' ) && is_string( KINSTA_API_KEY ) && '' !== KINSTA_API_KEY ) {
			return array( KINSTA_API_KEY, 'constant' );
		}

		$connector_key = get_option( 'connectors_hosting_kinsta_api_key', '' );
		if ( is_string( $connector_key ) && '' !== $connector_key ) {
			return array( $connector_key, 'connector' );
		}

		$settings = cprmk_get_settings();
		if ( is_string( $settings['api_key'] ) && '' !== $settings['api_key'] ) {
			return array( $settings['api_key'], 'plugin' );
		}

		return array( '', 'none' );
	}

	/**
	 * Returns the active Kinsta API key.
	 *
	 * @return string The API key, or an empty string when none is configured.
	 */
	public function get_api_key() {
		return $this->resolve_api_key()[0];
	}

	/**
	 * Describes where the active API key comes from.
	 *
	 * @return string One of 'env', 'constant', 'connector', 'plugin' or 'none'.
	 */
	public function get_api_key_source() {
		return $this->resolve_api_key()[1];
	}

	/**
	 * Builds the key that identifies a rule by source pattern and domain.
	 *
	 * @param string $from   Source pattern.
	 * @param string $domain Domain.
	 * @return string Lookup key.
	 */
	public function rule_key( $from, $domain ) {
		return md5( (string) $from . '|' . (string) $domain );
	}

	/**
	 * Returns the configured Kinsta environment ID.
	 *
	 * @return string The environment ID, or an empty string.
	 */
	public function get_environment_id() {
		$settings = cprmk_get_settings();

		return is_string( $settings['environment_id'] ) ? $settings['environment_id'] : '';
	}

	/**
	 * Checks whether both API credentials are available.
	 *
	 * @return bool True when an API key and environment ID are configured.
	 */
	public function is_configured() {
		return '' !== $this->get_api_key() && '' !== $this->get_environment_id();
	}

	/**
	 * Returns the redirect-rules endpoint for the configured environment.
	 *
	 * @return string Endpoint URL.
	 */
	private function get_endpoint() {
		return $this->api_base_url . '/sites/environments/' . rawurlencode( $this->get_environment_id() ) . '/redirect-rules';
	}

	/**
	 * Performs a GET request against the Kinsta API.
	 *
	 * @param string $url Request URL.
	 * @return array|WP_Error Raw response from wp_remote_get().
	 */
	private function remote_get( $url ) {
		return wp_remote_get(
			$url,
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $this->get_api_key(),
				),
				'timeout' => 30,
			)
		);
	}

	/**
	 * Performs a POST request against the redirect-rules endpoint.
	 *
	 * @param array $body Request body, encoded as JSON.
	 * @return array|WP_Error Raw response from wp_remote_post().
	 */
	private function remote_post( $body ) {
		return wp_remote_post(
			$this->get_endpoint(),
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $this->get_api_key(),
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( $body ),
				'timeout' => 30,
			)
		);
	}

	/**
	 * Strips locally added fields from a rule before sending it to Kinsta.
	 *
	 * @param array $rule Redirect rule.
	 * @return array Rule containing only fields known to the Kinsta API.
	 */
	private function normalize_rule( $rule ) {
		unset( $rule['created_at'], $rule['updated_at'] );

		return $rule;
	}

	/**
	 * Sanitizes a redirect rule and keeps only the fields the plugin uses.
	 *
	 * Applied to rules from the Kinsta API before they are cached, and to
	 * rules sent back by the browser. The optional location fields are kept
	 * because Kinsta needs them to recognize a location-based rule when it
	 * is updated or deleted. Null means "all domains" or "all locations".
	 *
	 * @param mixed $rule Raw rule data.
	 * @return array Sanitized rule.
	 */
	public function sanitize_rule( $rule ) {
		$raw  = is_array( $rule ) ? $rule : array();
		$rule = array_filter( $raw, 'is_scalar' );

		$sanitized = array(
			'domain' => isset( $rule['domain'] ) ? sanitize_text_field( $rule['domain'] ) : null,
			'from'   => cprmk_sanitize_path( $rule['from'] ?? '' ),
			'to'     => $this->sanitize_destination( (string) ( $rule['to'] ?? '' ) ),
			'type'   => 'redirect' === ( $rule['type'] ?? '' ) ? 'redirect' : 'permanent',
		);

		foreach ( array( 'traffic_from_country', 'traffic_from_country_name', 'traffic_from_city', 'displayed_location' ) as $field ) {
			if ( array_key_exists( $field, $raw ) ) {
				$sanitized[ $field ] = isset( $rule[ $field ] ) ? sanitize_text_field( $rule[ $field ] ) : null;
			}
		}

		return $sanitized;
	}

	/**
	 * Sanitizes a redirect destination: a full URL or a relative path.
	 *
	 * The esc_url_raw() function puts http:// in front of a value without a
	 * scheme or leading slash. That would no longer match the rule in Kinsta,
	 * so such a value is sanitized as a path instead.
	 *
	 * @param string $destination Raw destination.
	 * @return string Sanitized destination.
	 */
	private function sanitize_destination( $destination ) {
		$destination = trim( $destination );

		if ( '' !== $destination && ! preg_match( '~^[/?#]|:~', $destination ) ) {
			return substr( esc_url_raw( '/' . $destination ), 1 );
		}

		return esc_url_raw( $destination );
	}

	/**
	 * Reads the sanitized error message from a decoded API response.
	 *
	 * @param mixed  $body     Decoded response body.
	 * @param string $fallback Message to use when the response has none.
	 * @return string Error message.
	 */
	private function response_message( $body, $fallback ) {
		$message = is_array( $body ) && isset( $body['message'] ) && is_string( $body['message'] ) ? sanitize_text_field( $body['message'] ) : '';

		return '' !== $message ? $message : $fallback;
	}

	/**
	 * Tests the API connection and reports the number of existing redirects.
	 *
	 * @return array{success:bool,message:string} Result of the connection test.
	 */
	public function test_connection() {
		if ( ! $this->is_configured() ) {
			return array(
				'success' => false,
				'message' => __( 'API key and Environment ID are both required', 'creative-passenger-redirect-manager-for-kinsta' ),
			);
		}

		$response = $this->remote_get( $this->get_endpoint() );

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'message' => sprintf(
					/* translators: %s: error message. */
					__( 'Connection failed: %s', 'creative-passenger-redirect-manager-for-kinsta' ),
					$response->get_error_message()
				),
			);
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 === $status_code ) {
			$redirect_count = isset( $body['environment']['container_info']['redirect_rules']['redirect_rules_count'] ) ? (int) $body['environment']['container_info']['redirect_rules']['redirect_rules_count'] : 0;

			return array(
				'success' => true,
				'message' => sprintf(
					/* translators: %d: number of existing redirects. */
					__( 'Connection successful! Environment found with %d existing redirect(s).', 'creative-passenger-redirect-manager-for-kinsta' ),
					$redirect_count
				),
			);
		}

		$error_message = $this->response_message( $body, __( 'Unknown error', 'creative-passenger-redirect-manager-for-kinsta' ) );

		return array(
			'success' => false,
			'message' => sprintf(
				/* translators: 1: HTTP status code, 2: error message. */
				__( 'Connection failed (Status %1$d): %2$s', 'creative-passenger-redirect-manager-for-kinsta' ),
				$status_code,
				$error_message
			),
		);
	}

	/**
	 * Retrieves all redirect rules for the configured environment.
	 *
	 * Results are cached in a transient. The Kinsta API only returns a subset
	 * of rules per request, so remaining pages are fetched with limit/offset
	 * until the reported total is reached, deduplicating along the way.
	 *
	 * @param bool $force_refresh Whether to bypass and rebuild the cache.
	 * @return array|false List of redirect rules, or false on failure.
	 */
	public function get_redirects( $force_refresh = false ) {
		if ( ! $this->is_configured() ) {
			return false;
		}

		if ( ! $force_refresh ) {
			$cached = get_transient( $this->cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$endpoint = $this->get_endpoint();
		$response = $this->remote_get( $endpoint );

		if ( is_wp_error( $response ) ) {
			$this->log_debug( 'API Error: ' . $response->get_error_message() );
			return false;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = json_decode( wp_remote_retrieve_body( $response ), true );

		$this->log_debug( 'First API Response - Status: ' . $status_code );

		if ( 200 !== $status_code ) {
			return false;
		}

		$all_rules   = array();
		$total_count = 0;

		if ( isset( $body['environment']['container_info']['redirect_rules'] ) ) {
			$redirect_data = $body['environment']['container_info']['redirect_rules'];
			$all_rules     = isset( $redirect_data['rules'] ) && is_array( $redirect_data['rules'] ) ? $redirect_data['rules'] : array();
			$total_count   = isset( $redirect_data['redirect_rules_count'] ) ? (int) $redirect_data['redirect_rules_count'] : count( $all_rules );
		} elseif ( isset( $body['rules'] ) && is_array( $body['rules'] ) ) {
			$all_rules   = $body['rules'];
			$total_count = isset( $body['redirect_rules_count'] ) ? (int) $body['redirect_rules_count'] : count( $all_rules );
		} else {
			$this->log_debug( 'Unexpected response structure: ' . wp_json_encode( $body ) );
			return array();
		}

		$all_rules = array_map( array( $this, 'sanitize_rule' ), array_values( $all_rules ) );

		$seen = array();
		foreach ( $all_rules as $rule ) {
			$seen[ $this->rule_key( $rule['from'], $rule['domain'] ) ] = true;
		}

		$limit          = 100;
		$max_iterations = 50;
		$iteration      = 0;
		$received       = count( $all_rules );

		while ( $received < $total_count && $iteration < $max_iterations ) {
			++$iteration;

			$paginated_response = $this->remote_get(
				add_query_arg(
					array(
						'limit'  => $limit,
						'offset' => $received,
					),
					$endpoint
				)
			);

			if ( is_wp_error( $paginated_response ) ) {
				$this->log_debug( 'Pagination API Error: ' . $paginated_response->get_error_message() );
				break;
			}

			if ( 200 !== wp_remote_retrieve_response_code( $paginated_response ) ) {
				$this->log_debug( 'Pagination request failed on page ' . $iteration );
				break;
			}

			$paginated_body = json_decode( wp_remote_retrieve_body( $paginated_response ), true );
			$page_rules     = $paginated_body['environment']['container_info']['redirect_rules']['rules'] ?? $paginated_body['rules'] ?? array();

			if ( empty( $page_rules ) || ! is_array( $page_rules ) ) {
				$this->log_debug( 'No more rules found on page ' . $iteration );
				break;
			}

			$new_rules_count = 0;
			foreach ( $page_rules as $rule ) {
				$rule = $this->sanitize_rule( $rule );
				$key  = $this->rule_key( $rule['from'], $rule['domain'] );

				if ( ! isset( $seen[ $key ] ) ) {
					$seen[ $key ] = true;
					++$new_rules_count;
				}

				$all_rules[] = $rule;
				++$received;
			}

			if ( 0 === $new_rules_count ) {
				$this->log_debug( 'Page ' . $iteration . ' only repeated known rules' );
				break;
			}
		}

		$unique_redirects = array();
		$timestamps       = $this->get_timestamps();

		foreach ( $all_rules as $rule ) {
			if ( '' === $rule['from'] ) {
				continue;
			}

			$key                = $this->rule_key( $rule['from'], $rule['domain'] );
			$rule['created_at'] = $timestamps[ $key ]['created'] ?? 0;
			$rule['updated_at'] = $timestamps[ $key ]['updated'] ?? 0;

			$unique_redirects[ $key ] = $rule;
		}

		$all_rules = array_values( $unique_redirects );

		$this->log_debug( 'Returning ' . count( $all_rules ) . ' total unique redirects (API reported total: ' . $total_count . ')' );

		set_transient( $this->cache_key, $all_rules, $this->cache_ttl );

		return $all_rules;
	}

	/**
	 * Creates a redirect rule in Kinsta.
	 *
	 * @param string $from_path Source path in regex format.
	 * @param string $to_path   Destination path or full URL.
	 * @param string $domain    Domain the rule applies to.
	 * @param string $type      Redirect type: 'permanent' (301) or 'redirect' (302).
	 * @return array{success:bool,message:string} Result of the operation.
	 */
	public function create_redirect( $from_path, $to_path, $domain, $type = 'permanent' ) {
		$result = $this->create_redirects(
			array(
				array(
					'domain' => $domain,
					'from'   => $from_path,
					'to'     => $to_path,
					'type'   => $type,
				),
			)
		);

		if ( $result['success'] ) {
			$result['message'] = __( 'Redirect successfully created', 'creative-passenger-redirect-manager-for-kinsta' );
		}

		return $result;
	}

	/**
	 * Creates one or more redirect rules in Kinsta with a single API call.
	 *
	 * @param array $rules List of rules with 'domain', 'from', 'to' and 'type' keys.
	 *                     A 'to' value without a scheme is resolved against the site URL.
	 * @return array{success:bool,message:string} Result of the operation.
	 */
	public function create_redirects( $rules ) {
		if ( ! $this->is_configured() ) {
			return array(
				'success' => false,
				'message' => __( 'Kinsta API credentials not fully configured', 'creative-passenger-redirect-manager-for-kinsta' ),
			);
		}

		foreach ( $rules as &$rule ) {
			if ( ! preg_match( '#^https?://#i', $rule['to'] ) ) {
				$rule['to'] = home_url( $rule['to'] );
			}
		}
		unset( $rule );

		$response = $this->remote_post(
			array(
				'rules_to_update' => array_values( $rules ),
				'action_type'     => 'NEW',
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'message' => $response->get_error_message(),
			);
		}

		$status_code   = wp_remote_retrieve_response_code( $response );
		$response_body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 404 === $status_code ) {
			return array(
				'success' => false,
				'message' => __( 'Environment not found. Check if your Environment ID is correct.', 'creative-passenger-redirect-manager-for-kinsta' ),
			);
		}

		if ( $status_code >= 200 && $status_code < 300 ) {
			$changes = array();
			foreach ( $rules as $rule ) {
				$changes[ $this->rule_key( $rule['from'], $rule['domain'] ) ] = array(
					'created' => time(),
					'updated' => 0,
				);
			}
			$this->save_timestamps( $changes );

			$this->flush_cache();

			return array(
				'success' => true,
				'message' => sprintf(
					/* translators: %d: number of created redirect rules. */
					_n( '%d redirect successfully created', '%d redirects successfully created', count( $rules ), 'creative-passenger-redirect-manager-for-kinsta' ),
					count( $rules )
				),
			);
		}

		return array(
			'success' => false,
			'message' => $this->response_message( $response_body, __( 'Unknown error', 'creative-passenger-redirect-manager-for-kinsta' ) ),
		);
	}

	/**
	 * Updates an existing redirect rule in Kinsta.
	 *
	 * @param array $old_redirect The current rule as known by Kinsta.
	 * @param array $new_redirect The replacement rule values.
	 * @return array{success:bool,message:string} Result of the operation.
	 */
	public function update_redirect( $old_redirect, $new_redirect ) {
		if ( ! $this->is_configured() ) {
			return array(
				'success' => false,
				'message' => __( 'Kinsta API credentials not fully configured', 'creative-passenger-redirect-manager-for-kinsta' ),
			);
		}

		$response = $this->remote_post(
			array(
				'rules_to_update' => array( $this->normalize_rule( $old_redirect ) ),
				'new_value'       => $this->normalize_rule( $new_redirect ),
				'action_type'     => 'UPDATE',
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'message' => $response->get_error_message(),
			);
		}

		$status_code = wp_remote_retrieve_response_code( $response );

		if ( $status_code >= 200 && $status_code < 300 ) {
			// Same source: the same redirect got a new target. New source: a new redirect.
			$old_key = $this->rule_key( $old_redirect['from'], $old_redirect['domain'] ?? '' );
			$new_key = $this->rule_key( $new_redirect['from'], $new_redirect['domain'] ?? '' );

			if ( $old_key === $new_key ) {
				$known = $this->get_timestamps();

				$this->save_timestamps(
					array(
						$new_key => array(
							'created' => $known[ $new_key ]['created'] ?? 0,
							'updated' => time(),
						),
					)
				);
			} else {
				$this->save_timestamps(
					array(
						$old_key => null,
						$new_key => array(
							'created' => time(),
							'updated' => 0,
						),
					)
				);
			}
			$this->flush_cache();

			return array(
				'success' => true,
				'message' => __( 'Redirect successfully updated', 'creative-passenger-redirect-manager-for-kinsta' ),
			);
		}

		$response_body = json_decode( wp_remote_retrieve_body( $response ), true );

		return array(
			'success' => false,
			'message' => $this->response_message( $response_body, __( 'Failed to update redirect', 'creative-passenger-redirect-manager-for-kinsta' ) ),
		);
	}

	/**
	 * Deletes a redirect rule in Kinsta, including any duplicate instances.
	 *
	 * @param string $from   Source path of the rule to delete.
	 * @param string $domain Domain of the rule to delete.
	 * @return array{success:bool,message:string} Result of the operation.
	 */
	public function delete_redirect( $from, $domain ) {
		return $this->delete_redirects(
			array(
				array(
					'from'   => $from,
					'domain' => $domain,
				),
			)
		);
	}

	/**
	 * Deletes multiple redirect rules in as few API calls as possible.
	 *
	 * All matching rules are sent to Kinsta in a single POST. Kinsta deploys
	 * rule changes asynchronously: its list endpoint can briefly return stale
	 * data and rapid consecutive modifications can be rejected while a
	 * deployment is still in progress. The method therefore pauses between
	 * passes, re-checks the list until no matches survive (three passes at
	 * most) and verifies the end state before reporting a failure.
	 *
	 * @param array $pairs List of arrays with 'from' and 'domain' keys.
	 * @return array{success:bool,message:string} Result of the operation.
	 */
	public function delete_redirects( $pairs ) {
		if ( ! $this->is_configured() ) {
			return array(
				'success' => false,
				'message' => __( 'Kinsta API credentials not fully configured', 'creative-passenger-redirect-manager-for-kinsta' ),
			);
		}

		$wanted = array();
		foreach ( $pairs as $pair ) {
			$wanted[ $this->rule_key( $pair['from'], $pair['domain'] ) ] = true;
		}

		$matched_initial = 0;
		$posted          = false;
		$last_error      = '';

		for ( $pass = 0; $pass < 3; $pass++ ) {
			if ( $pass > 0 ) {
				sleep( 2 );
			}

			$existing = $this->get_redirects( true );

			if ( false === $existing ) {
				if ( 0 === $pass ) {
					return array(
						'success' => false,
						'message' => __( 'Failed to retrieve existing redirects', 'creative-passenger-redirect-manager-for-kinsta' ),
					);
				}

				break;
			}

			$to_delete     = array();
			$matched_pairs = array();

			foreach ( $existing as $rule ) {
				$key = $this->rule_key( $rule['from'], $rule['domain'] ?? '' );

				if ( isset( $wanted[ $key ] ) ) {
					$to_delete[]           = $this->normalize_rule( $rule );
					$matched_pairs[ $key ] = true;
				}
			}

			if ( 0 === $pass ) {
				$matched_initial = count( $matched_pairs );
			}

			if ( empty( $to_delete ) ) {
				$last_error = '';
				break;
			}

			$response = $this->remote_post(
				array(
					'rules_to_update' => $to_delete,
					'action_type'     => 'DELETE',
				)
			);

			if ( is_wp_error( $response ) ) {
				$last_error = $response->get_error_message();
				break;
			}

			$status_code = wp_remote_retrieve_response_code( $response );

			if ( $status_code < 200 || $status_code >= 300 ) {
				$body       = json_decode( wp_remote_retrieve_body( $response ), true );
				$last_error = $this->response_message( $body, __( 'Failed to delete redirect(s)', 'creative-passenger-redirect-manager-for-kinsta' ) );
				break;
			}

			$posted     = true;
			$last_error = '';
		}

		if ( 0 === $matched_initial ) {
			return array(
				'success' => false,
				'message' => __( 'Redirect not found', 'creative-passenger-redirect-manager-for-kinsta' ),
			);
		}

		if ( '' !== $last_error && $posted ) {
			sleep( 2 );

			$existing  = $this->get_redirects( true );
			$remaining = false;

			if ( is_array( $existing ) ) {
				foreach ( $existing as $rule ) {
					if ( isset( $wanted[ $this->rule_key( $rule['from'], $rule['domain'] ?? '' ) ] ) ) {
						$remaining = true;
						break;
					}
				}

				if ( ! $remaining ) {
					$last_error = '';
				}
			}
		}

		if ( '' !== $last_error ) {
			return array(
				'success' => false,
				'message' => $last_error,
			);
		}

		$this->save_timestamps( array_fill_keys( array_keys( $wanted ), null ) );

		$this->flush_cache();

		return array(
			'success' => true,
			'message' => sprintf(
				/* translators: %d: number of deleted redirect rules. */
				_n( '%d redirect successfully deleted', '%d redirects successfully deleted', $matched_initial, 'creative-passenger-redirect-manager-for-kinsta' ),
				$matched_initial
			),
		);
	}

	/**
	 * Clears the cached redirect rules list.
	 *
	 * @return void
	 */
	public function flush_cache() {
		delete_transient( $this->cache_key );
	}

	/**
	 * Returns the locally stored creation and update times of the rules.
	 *
	 * The Kinsta API does not expose these dates, so the plugin keeps its own
	 * registry keyed by the rule's source pattern and domain. Entries written
	 * by earlier versions hold only the creation time as an integer.
	 *
	 * @return array<string,array{created:int,updated:int}> Times per rule key.
	 */
	private function get_timestamps() {
		$stored     = get_option( CPRMK_TIMESTAMPS_OPTION, array() );
		$timestamps = array();

		if ( ! is_array( $stored ) ) {
			return $timestamps;
		}

		foreach ( $stored as $key => $entry ) {
			$timestamps[ $key ] = array(
				'created' => is_array( $entry ) ? (int) ( $entry['created'] ?? 0 ) : (int) $entry,
				'updated' => is_array( $entry ) ? (int) ( $entry['updated'] ?? 0 ) : 0,
			);
		}

		return $timestamps;
	}

	/**
	 * Applies changes to the timestamp registry in one write.
	 *
	 * @param array $changes Rule key => times array, or null to remove the entry.
	 * @return void
	 */
	private function save_timestamps( $changes ) {
		$timestamps = $this->get_timestamps();

		foreach ( $changes as $key => $times ) {
			if ( null === $times ) {
				unset( $timestamps[ $key ] );
			} else {
				$timestamps[ $key ] = $times;
			}
		}

		update_option( CPRMK_TIMESTAMPS_OPTION, $timestamps, false );
	}

	/**
	 * Writes debug output to the WordPress debug log when debug mode is on.
	 *
	 * @param string|array $messages One or more messages to log.
	 * @return void
	 */
	public function log_debug( $messages ) {
		$settings = cprmk_get_settings();

		if ( empty( $settings['debug_mode'] ) ) {
			return;
		}

		if ( ! is_array( $messages ) ) {
			$messages = array( $messages );
		}

		$log_entry = "\n" . gmdate( 'Y-m-d H:i:s' ) . " - Creative Passenger Redirect Manager for Kinsta Debug:\n";
		foreach ( $messages as $message ) {
			$log_entry .= '  ' . $message . "\n";
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional opt-in debug logging.
		error_log( $log_entry );
	}
}

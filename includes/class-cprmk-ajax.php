<?php
/**
 * AJAX request controller.
 *
 * @package Creative_Passenger_Redirect_Manager_For_Kinsta
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles all admin-ajax requests of the plugin.
 */
class CPRMK_Ajax {

	/**
	 * Kinsta API client.
	 *
	 * @var CPRMK_Kinsta_API
	 */
	private $api;

	/**
	 * Core plugin instance.
	 *
	 * @var CPRMK_Plugin
	 */
	private $plugin;

	/**
	 * Registers the AJAX actions.
	 *
	 * @param CPRMK_Kinsta_API $api    Kinsta API client.
	 * @param CPRMK_Plugin     $plugin Core plugin instance.
	 */
	public function __construct( CPRMK_Kinsta_API $api, CPRMK_Plugin $plugin ) {
		$this->api    = $api;
		$this->plugin = $plugin;

		$actions = array(
			'parse_kinsta_url',
			'test_connection',
			'get_redirects',
			'get_wp_redirects',
			'export_redirects',
			'add_redirect',
			'update_redirect',
			'delete_redirect',
			'bulk_delete_redirects',
			'convert_wp_redirect',
			'delete_wp_redirect',
			'get_pending_notice',
		);

		foreach ( $actions as $action ) {
			add_action( 'wp_ajax_cprmk_' . $action, array( $this, 'ajax_' . $action ) );
		}
	}

	/**
	 * Ensures the current user may manage redirects.
	 *
	 * Sends a 403 JSON error response and terminates when the check fails.
	 * Every handler calls check_ajax_referer() directly before this check.
	 *
	 * @return void
	 */
	private function require_capability() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'You are not allowed to manage redirects.', 'creative-passenger-redirect-manager-for-kinsta' ) ),
				403
			);
		}
	}

	/**
	 * Sends a JSON error when the API credentials are incomplete.
	 *
	 * @return void
	 */
	private function require_configuration() {
		if ( ! $this->api->is_configured() ) {
			wp_send_json_error( array( 'message' => __( 'API credentials not configured', 'creative-passenger-redirect-manager-for-kinsta' ) ) );
		}
	}

	/**
	 * Reads a posted path or source pattern, keeping percent-encoded octets.
	 *
	 * @param string $key Field name.
	 * @return string Sanitized value, or an empty string.
	 */
	private function posted_path( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Callers verify the nonce; cprmk_sanitize_path() sanitizes the value.
		return isset( $_POST[ $key ] ) ? cprmk_sanitize_path( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	/**
	 * Extracts the environment ID from a pasted MyKinsta URL.
	 *
	 * @return void
	 */
	public function ajax_parse_kinsta_url() {
		check_ajax_referer( 'cprmk_parse_kinsta_url' );
		$this->require_capability();

		$url = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';

		if ( empty( $url ) ) {
			wp_send_json_error( array( 'message' => __( 'No URL provided', 'creative-passenger-redirect-manager-for-kinsta' ) ) );
		}

		if ( preg_match( '/\/sites\/details\/[a-f0-9-]+\/([a-f0-9-]+)/', $url, $matches ) ) {
			wp_send_json_success( array( 'environment_id' => $matches[1] ) );
		} else {
			wp_send_json_error( array( 'message' => __( 'Invalid MyKinsta URL format', 'creative-passenger-redirect-manager-for-kinsta' ) ) );
		}
	}

	/**
	 * Tests the Kinsta API connection.
	 *
	 * @return void
	 */
	public function ajax_test_connection() {
		check_ajax_referer( 'cprmk_test_connection' );
		$this->require_capability();

		$result = $this->api->test_connection();

		if ( $result['success'] ) {
			wp_send_json_success( array( 'message' => $result['message'] ) );
		}

		wp_send_json_error( array( 'message' => $result['message'] ) );
	}

	/**
	 * Returns the redirect rules for the configured environment.
	 *
	 * @return void
	 */
	public function ajax_get_redirects() {
		check_ajax_referer( 'cprmk_get_redirects' );
		$this->require_capability();
		$this->require_configuration();

		$force     = ! empty( $_POST['force'] );
		$redirects = $this->api->get_redirects( $force );

		if ( false === $redirects ) {
			wp_send_json_error( array( 'message' => __( 'Failed to retrieve redirects from Kinsta API', 'creative-passenger-redirect-manager-for-kinsta' ) ) );
		}

		$this->api->log_debug( 'Sending ' . count( $redirects ) . ' redirects to frontend' );

		wp_send_json_success(
			array(
				'redirects' => $redirects,
				'total'     => count( $redirects ),
			)
		);
	}

	/**
	 * Returns the WordPress native redirects stored in post meta.
	 *
	 * @return void
	 */
	public function ajax_get_wp_redirects() {
		check_ajax_referer( 'cprmk_get_wp_redirects' );
		$this->require_capability();

		wp_send_json_success( array( 'redirects' => $this->plugin->get_wp_redirects() ) );
	}

	/**
	 * Exports all redirect rules as CSV.
	 *
	 * @return void
	 */
	public function ajax_export_redirects() {
		check_ajax_referer( 'cprmk_export_redirects' );
		$this->require_capability();
		$this->require_configuration();

		$redirects = $this->api->get_redirects();

		if ( false === $redirects || empty( $redirects ) ) {
			wp_send_json_error( array( 'message' => __( 'No redirects to export', 'creative-passenger-redirect-manager-for-kinsta' ) ) );
		}

		$csv = "From,To,Type,Status Code,Domain\n";

		foreach ( $redirects as $redirect ) {
			$status_code = ( 'permanent' === $redirect['type'] ) ? '301' : '302';

			$csv .= implode(
				',',
				array(
					$this->csv_cell( $redirect['from'] ),
					$this->csv_cell( $redirect['to'] ),
					$this->csv_cell( $redirect['type'] ),
					$this->csv_cell( $status_code ),
					$this->csv_cell( $redirect['domain'] ?? '' ),
				)
			) . "\n";
		}

		wp_send_json_success( array( 'csv' => $csv ) );
	}

	/**
	 * Quotes a CSV cell and neutralizes spreadsheet formula injection.
	 *
	 * @param string $value Raw cell value.
	 * @return string Safely quoted cell value.
	 */
	private function csv_cell( $value ) {
		$value = (string) $value;

		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@' ), true ) ) {
			$value = "'" . $value;
		}

		return '"' . str_replace( '"', '""', $value ) . '"';
	}

	/**
	 * Creates a redirect rule from the Add New Redirect form.
	 *
	 * @return void
	 */
	public function ajax_add_redirect() {
		check_ajax_referer( 'cprmk_add_redirect' );
		$this->require_capability();
		$this->require_configuration();

		$from = $this->posted_path( 'from' );
		$to   = isset( $_POST['to'] ) ? esc_url_raw( wp_unslash( $_POST['to'] ) ) : '';
		$type = isset( $_POST['type'] ) ? sanitize_text_field( wp_unslash( $_POST['type'] ) ) : 'permanent';

		if ( ! in_array( $type, array( 'permanent', 'redirect' ), true ) ) {
			$type = 'permanent';
		}

		if ( empty( $from ) || empty( $to ) ) {
			wp_send_json_error( array( 'message' => __( 'Both fields are required', 'creative-passenger-redirect-manager-for-kinsta' ) ) );
		}

		$domain = wp_parse_url( home_url(), PHP_URL_HOST );
		$result = $this->api->create_redirect( $from, $to, $domain, $type );

		if ( $result['success'] ) {
			wp_send_json_success( array( 'message' => $result['message'] ) );
		}

		wp_send_json_error( array( 'message' => $result['message'] ) );
	}

	/**
	 * Updates an existing redirect rule via inline editing.
	 *
	 * @return void
	 */
	public function ajax_update_redirect() {
		check_ajax_referer( 'cprmk_update_redirect' );
		$this->require_capability();
		$this->require_configuration();

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The JSON payload is decoded and every field is sanitized individually below.
		$old_raw = isset( $_POST['old_redirect'] ) ? json_decode( wp_unslash( $_POST['old_redirect'] ), true ) : null;

		$new_from = $this->posted_path( 'new_from' );
		$new_to   = isset( $_POST['new_to'] ) ? esc_url_raw( wp_unslash( $_POST['new_to'] ) ) : '';
		$new_type = isset( $_POST['new_type'] ) ? sanitize_text_field( wp_unslash( $_POST['new_type'] ) ) : 'permanent';

		if ( ! in_array( $new_type, array( 'permanent', 'redirect' ), true ) ) {
			$new_type = 'permanent';
		}

		if ( ! is_array( $old_raw ) || empty( $new_from ) || empty( $new_to ) ) {
			wp_send_json_error( array( 'message' => __( 'Missing required data', 'creative-passenger-redirect-manager-for-kinsta' ) ) );
		}

		$old_redirect = $this->sanitize_rule( $old_raw );

		$new_redirect = array(
			'domain' => $old_redirect['domain'],
			'from'   => $new_from,
			'to'     => $new_to,
			'type'   => $new_type,
		);

		$result = $this->api->update_redirect( $old_redirect, $new_redirect );

		if ( $result['success'] ) {
			wp_send_json_success( array( 'message' => $result['message'] ) );
		}

		wp_send_json_error( array( 'message' => $result['message'] ) );
	}

	/**
	 * Sanitizes a redirect rule received from the browser.
	 *
	 * @param array $rule Raw rule data.
	 * @return array Sanitized rule containing only known fields.
	 */
	private function sanitize_rule( $rule ) {
		$sanitized = array(
			'domain' => isset( $rule['domain'] ) ? sanitize_text_field( $rule['domain'] ) : '',
			'from'   => isset( $rule['from'] ) ? cprmk_sanitize_path( $rule['from'] ) : '',
			'to'     => isset( $rule['to'] ) ? esc_url_raw( $rule['to'] ) : '',
			'type'   => ( isset( $rule['type'] ) && 'redirect' === $rule['type'] ) ? 'redirect' : 'permanent',
		);

		$geo_fields = array( 'traffic_from_country', 'traffic_from_country_name', 'traffic_from_city', 'displayed_location' );

		foreach ( $geo_fields as $field ) {
			if ( isset( $rule[ $field ] ) && is_string( $rule[ $field ] ) ) {
				$sanitized[ $field ] = sanitize_text_field( $rule[ $field ] );
			}
		}

		return $sanitized;
	}

	/**
	 * Deletes a redirect rule.
	 *
	 * @return void
	 */
	public function ajax_delete_redirect() {
		check_ajax_referer( 'cprmk_delete_redirect' );
		$this->require_capability();
		$this->require_configuration();

		$from   = $this->posted_path( 'from' );
		$domain = isset( $_POST['domain'] ) ? sanitize_text_field( wp_unslash( $_POST['domain'] ) ) : '';

		if ( empty( $from ) ) {
			wp_send_json_error( array( 'message' => __( 'Redirect path is required', 'creative-passenger-redirect-manager-for-kinsta' ) ) );
		}

		$result = $this->api->delete_redirect( $from, $domain );

		if ( $result['success'] ) {
			wp_send_json_success( array( 'message' => $result['message'] ) );
		}

		wp_send_json_error( array( 'message' => $result['message'] ) );
	}

	/**
	 * Deletes multiple redirect rules in one request.
	 *
	 * @return void
	 */
	public function ajax_bulk_delete_redirects() {
		check_ajax_referer( 'cprmk_bulk_delete_redirects' );
		$this->require_capability();
		$this->require_configuration();

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The JSON payload is decoded and every field is sanitized individually below.
		$raw_pairs = isset( $_POST['pairs'] ) ? json_decode( wp_unslash( $_POST['pairs'] ), true ) : null;

		if ( ! is_array( $raw_pairs ) || empty( $raw_pairs ) ) {
			wp_send_json_error( array( 'message' => __( 'No redirects selected', 'creative-passenger-redirect-manager-for-kinsta' ) ) );
		}

		$pairs = array();

		foreach ( $raw_pairs as $pair ) {
			if ( ! is_array( $pair ) || empty( $pair['from'] ) ) {
				continue;
			}

			$pairs[] = array(
				'from'   => cprmk_sanitize_path( $pair['from'] ),
				'domain' => isset( $pair['domain'] ) ? sanitize_text_field( $pair['domain'] ) : '',
			);
		}

		if ( empty( $pairs ) ) {
			wp_send_json_error( array( 'message' => __( 'No redirects selected', 'creative-passenger-redirect-manager-for-kinsta' ) ) );
		}

		$result = $this->api->delete_redirects( $pairs );

		if ( $result['success'] ) {
			wp_send_json_success( array( 'message' => $result['message'] ) );
		}

		wp_send_json_error( array( 'message' => $result['message'] ) );
	}

	/**
	 * Reads the WordPress redirects (post ID and old slug) posted as JSON.
	 *
	 * @return array List of arrays with 'post_id' and 'old_slug' keys.
	 */
	private function get_posted_wp_redirects() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Callers verify the nonce; every field is sanitized below.
		$raw   = isset( $_POST['items'] ) ? json_decode( wp_unslash( $_POST['items'] ), true ) : null;
		$items = array();

		if ( ! is_array( $raw ) ) {
			return $items;
		}

		foreach ( $raw as $item ) {
			$post_id  = isset( $item['post_id'] ) ? absint( $item['post_id'] ) : 0;
			$old_slug = isset( $item['old_slug'] ) ? cprmk_sanitize_path( $item['old_slug'] ) : '';

			if ( $post_id && '' !== $old_slug ) {
				$items[] = array(
					'post_id'  => $post_id,
					'old_slug' => $old_slug,
				);
			}
		}

		return $items;
	}

	/**
	 * Converts WordPress `_wp_old_slug` entries into Kinsta redirects.
	 *
	 * All new rules are sent to Kinsta in one API call; the old slug entries
	 * of the converted redirects are removed afterwards.
	 *
	 * @return void
	 */
	public function ajax_convert_wp_redirect() {
		check_ajax_referer( 'cprmk_convert_wp_redirect' );
		$this->require_capability();
		$this->require_configuration();

		$items = array();

		foreach ( $this->get_posted_wp_redirects() as $item ) {
			$post = get_post( $item['post_id'] );

			if ( $post ) {
				$item['post'] = $post;
				$items[]      = $item;
			}
		}

		if ( empty( $items ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid data', 'creative-passenger-redirect-manager-for-kinsta' ) ) );
		}

		$results   = $this->plugin->create_slug_redirects( $items );
		$converted = 0;
		$errors    = array();

		foreach ( $results as $i => $result ) {
			if ( $result['success'] || $result['skipped'] ) {
				delete_post_meta( $items[ $i ]['post_id'], '_wp_old_slug', $items[ $i ]['old_slug'] );
				++$converted;
			} else {
				$errors[] = $result['message'];
			}
		}

		wp_cache_delete( 'cprmk_wp_redirects', 'creative-passenger-redirect-manager-for-kinsta' );

		if ( $errors ) {
			wp_send_json_error( array( 'message' => implode( ' ', array_unique( $errors ) ) ) );
		}

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %d: number of converted redirects. */
					_n( '%d redirect converted to Kinsta and removed from WordPress', '%d redirects converted to Kinsta and removed from WordPress', $converted, 'creative-passenger-redirect-manager-for-kinsta' ),
					$converted
				),
			)
		);
	}

	/**
	 * Deletes WordPress `_wp_old_slug` entries.
	 *
	 * @return void
	 */
	public function ajax_delete_wp_redirect() {
		check_ajax_referer( 'cprmk_delete_wp_redirect' );
		$this->require_capability();

		$items = $this->get_posted_wp_redirects();

		if ( empty( $items ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid data', 'creative-passenger-redirect-manager-for-kinsta' ) ) );
		}

		foreach ( $items as $item ) {
			delete_post_meta( $item['post_id'], '_wp_old_slug', $item['old_slug'] );
		}

		wp_cache_delete( 'cprmk_wp_redirects', 'creative-passenger-redirect-manager-for-kinsta' );

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %d: number of deleted WordPress redirects. */
					_n( '%d WordPress redirect deleted', '%d WordPress redirects deleted', count( $items ), 'creative-passenger-redirect-manager-for-kinsta' ),
					count( $items )
				),
			)
		);
	}

	/**
	 * Reports on, processes and returns the pending redirect notice.
	 *
	 * Two modes: with `peek=1` it only reports whether a job is queued or
	 * running (plus any finished result), so screens can show live progress;
	 * without it the request acts as the background worker, processing the
	 * queue before returning the result. Requires edit_posts, because every
	 * user who can trigger a slug change should also receive the result.
	 *
	 * @return void
	 */
	public function ajax_get_pending_notice() {
		check_ajax_referer( 'cprmk_get_pending_notice' );

		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'You are not allowed to do that.', 'creative-passenger-redirect-manager-for-kinsta' ) ),
				403
			);
		}

		$user_id = get_current_user_id();

		$peek = isset( $_POST['peek'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['peek'] ) );

		// Peek mode: report status without doing any work, so admin screens
		// can show live progress the moment a job is queued or running.
		if ( $peek ) {
			$redirect_info = get_transient( 'cprmk_redirect_created_' . $user_id );

			if ( $redirect_info && isset( $redirect_info['message'] ) ) {
				delete_transient( 'cprmk_redirect_created_' . $user_id );
				wp_send_json_success(
					array(
						'message' => $redirect_info['message'],
						'type'    => isset( $redirect_info['type'] ) ? $redirect_info['type'] : 'success',
						'pending' => false,
					)
				);
			}

			wp_send_json_success(
				array(
					'message' => '',
					'pending' => $this->plugin->has_pending_redirect_job( $user_id ),
				)
			);
		}

		// Worker mode: process queued jobs in this request, so the result
		// never depends on WP-Cron loopback timing.
		$this->plugin->process_redirect_queue();

		$redirect_info = get_transient( 'cprmk_redirect_created_' . $user_id );

		if ( $redirect_info && isset( $redirect_info['message'] ) ) {
			delete_transient( 'cprmk_redirect_created_' . $user_id );
			wp_send_json_success(
				array(
					'message' => $redirect_info['message'],
					'type'    => isset( $redirect_info['type'] ) ? $redirect_info['type'] : 'success',
				)
			);
		}

		wp_send_json_success( array( 'message' => '' ) );
	}
}

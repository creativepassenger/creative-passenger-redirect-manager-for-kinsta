<?php
/**
 * Core plugin class.
 *
 * @package Creative_Passenger_Redirect_Manager_For_Kinsta
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wires the plugin together and handles automatic slug-change detection.
 */
final class CPRMK_Plugin {

	/**
	 * Option that holds queued redirect jobs.
	 *
	 * @var string
	 */
	const QUEUE_OPTION = 'cprmk_redirect_queue';

	/**
	 * Shared plugin instance.
	 *
	 * @var CPRMK_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Kinsta API client.
	 *
	 * @var CPRMK_Kinsta_API
	 */
	private $api;

	/**
	 * Admin screen controller.
	 *
	 * @var CPRMK_Admin
	 */
	private $admin;

	/**
	 * AJAX request controller.
	 *
	 * @var CPRMK_Ajax
	 */
	private $ajax;

	/**
	 * Returns the shared plugin instance, creating it on first use.
	 *
	 * @return CPRMK_Plugin The plugin singleton.
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Sets up components and registers hooks.
	 */
	private function __construct() {
		$this->api   = new CPRMK_Kinsta_API();
		$this->admin = new CPRMK_Admin( $this->api, $this );
		$this->ajax  = new CPRMK_Ajax( $this->api, $this );

		// Slug-change detection: block editor, classic editor and Quick Edit.
		add_action( 'post_updated', array( $this, 'check_slug_change' ), 10, 3 );

		// Let Kinsta take over new slug changes; runs before core records the old slug.
		add_action( 'post_updated', array( $this, 'maybe_stop_recording_old_slugs' ), 1 );

		// Background processing of queued redirect jobs.
		add_action( 'cprmk_process_redirect_queue', array( $this, 'process_redirect_queue' ) );

		// Settings registration.
		add_action( 'admin_init', array( $this, 'register_settings' ) );
	}

	/**
	 * Returns the Kinsta API client.
	 *
	 * @return CPRMK_Kinsta_API The API client.
	 */
	public function api() {
		return $this->api;
	}

	/**
	 * Registers the plugin settings with the Settings API.
	 *
	 * @return void
	 */
	public function register_settings() {
		register_setting(
			CPRMK_SETTINGS_OPTION,
			CPRMK_SETTINGS_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
			)
		);
	}

	/**
	 * Sanitizes submitted settings while preserving values from other tabs.
	 *
	 * The Settings and Advanced tabs each submit their own subset of fields.
	 * A hidden marker field identifies the submitting form so checkbox values
	 * belonging to the other tab are never reset unintentionally.
	 *
	 * @param array $input Raw settings input.
	 * @return array Sanitized settings.
	 */
	public function sanitize_settings( $input ) {
		$current = cprmk_get_settings();

		if ( ! is_array( $input ) ) {
			return $current;
		}

		$form = isset( $input['_cprmk_form'] ) ? sanitize_key( $input['_cprmk_form'] ) : '';

		if ( 'advanced' === $form ) {
			$current['debug_mode']      = ! empty( $input['debug_mode'] );
			$current['native_fallback'] = ! empty( $input['native_fallback'] );

			$allowed_durations = array( 0, 3, 5, 10, 20 );
			$duration          = isset( $input['notice_duration'] ) ? (int) $input['notice_duration'] : 5;

			$current['notice_duration'] = in_array( $duration, $allowed_durations, true ) ? $duration : 5;

			return $current;
		}

		// The key is never printed back into the form: an empty field keeps it.
		if ( isset( $input['api_key'] ) && '' !== trim( (string) $input['api_key'] ) ) {
			$current['api_key'] = sanitize_text_field( $input['api_key'] );
		} elseif ( ! empty( $input['remove_api_key'] ) ) {
			$current['api_key'] = '';
		}

		if ( isset( $input['environment_id'] ) ) {
			$current['environment_id'] = sanitize_text_field( $input['environment_id'] );
		}

		return $current;
	}

	/**
	 * Stops WordPress from recording old slugs that Kinsta redirects instead.
	 *
	 * Only applies when the Kinsta credentials are configured and the
	 * WordPress fallback setting is off. Old slugs that WordPress recorded
	 * earlier always keep redirecting: wp_old_slug_redirect() stays hooked.
	 *
	 * @return void
	 */
	public function maybe_stop_recording_old_slugs() {
		$settings = cprmk_get_settings();

		if ( ! empty( $settings['native_fallback'] ) || ! $this->api->is_configured() ) {
			return;
		}

		remove_action( 'post_updated', 'wp_check_for_changed_slugs', 12 );
	}

	/**
	 * Queues a redirect when the slug of a published, viewable post changes.
	 *
	 * Runs for every save path (REST, post.php and the Quick Edit AJAX call),
	 * because core passes the pre-update post to `post_updated` in all cases.
	 *
	 * @param int     $post_id     Post ID.
	 * @param WP_Post $post_after  Post object after the update.
	 * @param WP_Post $post_before Post object before the update.
	 * @return void
	 */
	public function check_slug_change( $post_id, $post_after, $post_before ) {
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		if ( 'publish' !== $post_after->post_status || 'publish' !== $post_before->post_status ) {
			return;
		}

		if ( $post_before->post_name === $post_after->post_name || '' === $post_before->post_name ) {
			return;
		}

		if ( ! is_post_type_viewable( $post_after->post_type ) ) {
			return;
		}

		// Without credentials WordPress keeps handling slug changes itself.
		if ( ! $this->api->is_configured() ) {
			return;
		}

		$this->queue_redirect_job( $post_id, $post_before->post_name );
	}

	/**
	 * Builds the old URL path for a post as if it still had the given slug.
	 *
	 * A clone of the post with the old slug is passed through get_permalink(),
	 * so every permalink structure (including %category% and date tags) and
	 * hierarchical page paths resolve correctly.
	 *
	 * @param WP_Post $post     The post object.
	 * @param string  $old_slug The previous slug.
	 * @return string The old URL path, or an empty string on failure.
	 */
	public function get_old_path( $post, $old_slug ) {
		$post_copy            = clone $post;
		$post_copy->post_name = $old_slug;

		$old_url = get_permalink( $post_copy );

		if ( ! $old_url ) {
			return '';
		}

		$old_path = wp_parse_url( $old_url, PHP_URL_PATH );

		return is_string( $old_path ) ? $old_path : '';
	}

	/**
	 * Turns a URL path into the anchored regex format Kinsta expects.
	 *
	 * Regex metacharacters are escaped, and the rule matches the path with
	 * and without a trailing slash.
	 *
	 * @param string $path URL path, e.g. /old-page/.
	 * @return string Source pattern, e.g. ^/old-page/?$.
	 */
	public function build_source_regex( $path ) {
		return '^' . addcslashes( untrailingslashit( $path ), '.\\+*?[^]$(){}|' ) . '/?$';
	}

	/**
	 * Queues a redirect job for background processing and triggers the runner.
	 *
	 * The Kinsta API call can take several seconds, so it never runs inside
	 * the save request. Jobs carry the acting user's ID because the cron
	 * runner executes without an authenticated user.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $old_slug The previous slug.
	 * @return void
	 */
	private function queue_redirect_job( $post_id, $old_slug ) {
		$queue = get_option( self::QUEUE_OPTION, array() );

		if ( ! is_array( $queue ) ) {
			$queue = array();
		}

		$queue[] = array(
			'post_id'  => (int) $post_id,
			'old_slug' => (string) $old_slug,
			'user_id'  => get_current_user_id(),
		);

		update_option( self::QUEUE_OPTION, $queue, false );

		if ( ! wp_next_scheduled( 'cprmk_process_redirect_queue' ) ) {
			wp_schedule_single_event( time(), 'cprmk_process_redirect_queue' );
		}

		spawn_cron();
	}

	/**
	 * Processes all queued redirect jobs.
	 *
	 * Both WP-Cron and the admin notice poller can run this at the same time.
	 * Only the request whose delete_option() actually removes the row gets to
	 * process the jobs, so no redirect is ever created twice.
	 *
	 * @return void
	 */
	public function process_redirect_queue() {
		$queue = get_option( self::QUEUE_OPTION, array() );

		if ( ! is_array( $queue ) || empty( $queue ) || ! delete_option( self::QUEUE_OPTION ) ) {
			return;
		}

		$user_ids = array();
		foreach ( $queue as $job ) {
			if ( is_array( $job ) && ! empty( $job['user_id'] ) ) {
				$user_ids[ (int) $job['user_id'] ] = true;
			}
		}

		foreach ( array_keys( $user_ids ) as $uid ) {
			set_transient( 'cprmk_redirect_processing_' . $uid, 1, MINUTE_IN_SECONDS );
		}

		foreach ( $queue as $job ) {
			if ( ! is_array( $job ) || empty( $job['post_id'] ) || empty( $job['old_slug'] ) ) {
				continue;
			}

			$this->create_redirect_for_slug_change(
				(int) $job['post_id'],
				(string) $job['old_slug'],
				isset( $job['user_id'] ) ? (int) $job['user_id'] : 0
			);
		}

		foreach ( array_keys( $user_ids ) as $uid ) {
			delete_transient( 'cprmk_redirect_processing_' . $uid );
		}
	}

	/**
	 * Whether a redirect job for the given user is queued or being processed.
	 *
	 * @param int $user_id User ID.
	 * @return bool True when a job for this user is pending.
	 */
	public function has_pending_redirect_job( $user_id ) {
		$user_id = (int) $user_id;

		if ( get_transient( 'cprmk_redirect_processing_' . $user_id ) ) {
			return true;
		}

		$queue = get_option( self::QUEUE_OPTION, array() );

		if ( is_array( $queue ) ) {
			foreach ( $queue as $job ) {
				if ( is_array( $job ) && isset( $job['user_id'] ) && (int) $job['user_id'] === $user_id ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Creates a Kinsta redirect for a slug change and stores a result notice.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $old_slug The previous slug.
	 * @param int    $user_id  User to notify about the result.
	 * @return void
	 */
	private function create_redirect_for_slug_change( $post_id, $old_slug, $user_id = 0 ) {
		$post = get_post( $post_id );

		if ( ! $post ) {
			return;
		}

		$results = $this->create_slug_redirects(
			array(
				array(
					'post'     => $post,
					'old_slug' => $old_slug,
				),
			)
		);
		$result  = $results[0];

		if ( ! $user_id || ! empty( $result['skipped'] ) ) {
			return;
		}

		if ( $result['success'] ) {
			$message = sprintf(
				/* translators: 1: old path, 2: new URL. */
				__( 'Redirect created in Kinsta: %1$s → %2$s', 'creative-passenger-redirect-manager-for-kinsta' ),
				$result['from'],
				$result['to']
			);

			if ( $result['chained'] ) {
				$message .= ' ' . sprintf(
					/* translators: %d: number of older redirect rules. */
					_n( '%d older redirect now points straight to the new URL.', '%d older redirects now point straight to the new URL.', $result['chained'], 'creative-passenger-redirect-manager-for-kinsta' ),
					$result['chained']
				);
			}

			$notice = array(
				'type'    => 'success',
				'message' => $message,
			);
		} else {
			$notice = array(
				'type'    => 'error',
				'message' => sprintf(
					/* translators: 1: old path, 2: error message from the Kinsta API. */
					__( 'Could not create the Kinsta redirect for %1$s: %2$s — you can add it manually on the Kinsta Redirects screen.', 'creative-passenger-redirect-manager-for-kinsta' ),
					$result['from'],
					$result['message']
				),
			);
		}

		set_transient( 'cprmk_redirect_created_' . $user_id, $notice, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Creates Kinsta redirects from old slugs to the current post URLs.
	 *
	 * New rules go to Kinsta in a single API call. When a rule already exists
	 * for the old path, or for the new path (the slug was changed back), that
	 * rule is updated instead: creating a new one would leave a duplicate or
	 * a redirect loop. Older rules that pointed to the old path are pointed
	 * straight at the new URL, so visitors never pass through a chain.
	 *
	 * @param array $items List of arrays with 'post' (WP_Post) and 'old_slug' keys.
	 * @return array Per item, in input order: success, skipped, message, from, to and chained.
	 */
	public function create_slug_redirects( $items ) {
		$domain    = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$results   = array();
		$new_rules = array();
		$new_index = array();
		$updates   = array();

		$existing = $this->api->get_redirects();
		$by_from  = array();

		if ( is_array( $existing ) ) {
			foreach ( $existing as $rule ) {
				$by_from[ $this->api->rule_key( $rule['from'] ?? '', $rule['domain'] ?? '' ) ] = $rule;
			}
		}

		$targets = array();

		foreach ( array_values( $items ) as $i => $item ) {
			$old_path = $this->get_old_path( $item['post'], $item['old_slug'] );
			$new_url  = (string) get_permalink( $item['post'] );
			$new_path = (string) wp_parse_url( $new_url, PHP_URL_PATH );

			$results[ $i ] = array(
				'success' => false,
				'skipped' => false,
				'message' => '',
				'from'    => $old_path,
				'to'      => $new_url,
				'chained' => 0,
			);

			if ( '' === $old_path || '' === untrailingslashit( $old_path ) || untrailingslashit( $old_path ) === untrailingslashit( $new_path ) ) {
				$results[ $i ]['skipped'] = true;
				$results[ $i ]['message'] = __( 'The old URL is the same as the current URL, so no redirect is needed.', 'creative-passenger-redirect-manager-for-kinsta' );
				continue;
			}

			$rule = array(
				'domain' => $domain,
				'from'   => $this->build_source_regex( $old_path ),
				'to'     => $new_url,
				'type'   => 'permanent',
			);

			$same_source = $this->api->rule_key( $rule['from'], $domain );
			$loop_source = $this->api->rule_key( $this->build_source_regex( $new_path ), $domain );

			if ( isset( $by_from[ $loop_source ] ) ) {
				$updates[] = array( $i, $by_from[ $loop_source ], $rule, false );
				unset( $by_from[ $loop_source ] );
			} elseif ( isset( $by_from[ $same_source ] ) ) {
				$updates[] = array( $i, $by_from[ $same_source ], $rule, false );
				unset( $by_from[ $same_source ] );
			} else {
				$new_rules[] = $rule;
				$new_index[] = $i;
			}

			$targets[ untrailingslashit( $old_path ) ] = array( $i, $new_url );
		}

		// Rules that end on a path that now redirects get the final URL instead.
		foreach ( $by_from as $rule ) {
			if ( ( $rule['domain'] ?? '' ) !== $domain || ! isset( $rule['to'] ) ) {
				continue;
			}

			$to_host = wp_parse_url( $rule['to'], PHP_URL_HOST );
			$to_path = untrailingslashit( (string) wp_parse_url( $rule['to'], PHP_URL_PATH ) );

			if ( ( null !== $to_host && $to_host !== $domain ) || ! isset( $targets[ $to_path ] ) ) {
				continue;
			}

			list( $i, $final_url ) = $targets[ $to_path ];

			$updated_rule       = $rule;
			$updated_rule['to'] = $final_url;

			$updates[] = array( $i, $rule, $updated_rule, true );
		}

		if ( $new_rules ) {
			$created = $this->with_retry(
				function () use ( $new_rules ) {
					return $this->api->create_redirects( $new_rules );
				}
			);

			foreach ( $new_index as $i ) {
				$results[ $i ]['success'] = $created['success'];
				$results[ $i ]['message'] = $created['message'];
			}
		}

		foreach ( $updates as $update ) {
			list( $i, $old_rule, $new_rule, $is_chain ) = $update;

			$updated = $this->with_retry(
				function () use ( $old_rule, $new_rule ) {
					return $this->api->update_redirect( $old_rule, $new_rule );
				}
			);

			if ( $is_chain ) {
				// A failed chain fix leaves a working two-step redirect, so it never fails the item.
				$results[ $i ]['chained'] += $updated['success'] ? 1 : 0;
				continue;
			}

			$results[ $i ]['success'] = $updated['success'];
			$results[ $i ]['message'] = $updated['message'];
		}

		return $results;
	}

	/**
	 * Runs a Kinsta API call, retrying while an earlier change is still deploying.
	 *
	 * Kinsta applies rule changes asynchronously and can reject a change that
	 * follows the previous one too quickly.
	 *
	 * @param callable $call Function returning an array with a 'success' key.
	 * @return array{success:bool,message:string} Result of the last attempt.
	 */
	private function with_retry( $call ) {
		for ( $attempt = 1; ; $attempt++ ) {
			$result = $call();

			if ( $result['success'] || $attempt >= 3 ) {
				return $result;
			}

			sleep( 2 );
		}
	}

	/**
	 * Retrieves the WordPress native redirects stored as `_wp_old_slug` meta.
	 *
	 * @return array List of legacy redirect descriptors.
	 */
	public function get_wp_redirects() {
		global $wpdb;

		$results = wp_cache_get( 'cprmk_wp_redirects', 'creative-passenger-redirect-manager-for-kinsta' );

		if ( false === $results ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- Meta/posts join has no core API equivalent; result is cached below.
			$results = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT pm.post_id, pm.meta_value AS old_slug, p.post_type
					FROM {$wpdb->postmeta} pm
					INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
					WHERE pm.meta_key = %s
					AND p.post_status = %s
					ORDER BY p.post_modified DESC",
					'_wp_old_slug',
					'publish'
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery

			wp_cache_set( 'cprmk_wp_redirects', $results, 'creative-passenger-redirect-manager-for-kinsta', 60 );
		}

		$redirects = array();

		foreach ( $results as $row ) {
			$post = get_post( (int) $row->post_id );

			if ( ! $post ) {
				continue;
			}

			$redirects[] = array(
				'post_id'   => (int) $row->post_id,
				'old_slug'  => $row->old_slug,
				'from'      => $this->get_old_path( $post, $row->old_slug ),
				'to'        => get_permalink( $post ),
				'post_type' => $row->post_type,
				'modified'  => (int) get_post_modified_time( 'U', true, $post ),
			);
		}

		return $redirects;
	}
}

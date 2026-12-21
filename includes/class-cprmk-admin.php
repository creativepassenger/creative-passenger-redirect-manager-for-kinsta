<?php
/**
 * Admin screen controller.
 *
 * @package Creative_Passenger_Redirect_Manager_For_Kinsta
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the settings screen and manages admin assets and notices.
 */
class CPRMK_Admin {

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
	 * Screen hook suffix of the plugin settings page.
	 *
	 * @var string
	 */
	private $hook_suffix = 'settings_page_creative-passenger-redirect-manager-for-kinsta';

	/**
	 * Sets up admin hooks.
	 *
	 * @param CPRMK_Kinsta_API $api    Kinsta API client.
	 * @param CPRMK_Plugin     $plugin Core plugin instance.
	 */
	public function __construct( CPRMK_Kinsta_API $api, CPRMK_Plugin $plugin ) {
		$this->api    = $api;
		$this->plugin = $plugin;

		add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor_assets' ) );
		add_filter( 'set_screen_option_cprmk_redirects_per_page', array( $this, 'save_per_page_option' ), 10, 3 );
		add_action( 'admin_notices', array( $this, 'show_admin_notices' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CPRMK_PLUGIN_FILE ), array( $this, 'add_settings_link' ) );
	}

	/**
	 * Registers the settings page under the Settings menu.
	 *
	 * @return void
	 */
	public function add_admin_menu() {
		$hook_suffix = add_options_page(
			__( 'Creative Passenger Redirect Manager for Kinsta', 'creative-passenger-redirect-manager-for-kinsta' ),
			__( 'Redirect Manager', 'creative-passenger-redirect-manager-for-kinsta' ),
			'manage_options',
			'creative-passenger-redirect-manager-for-kinsta',
			array( $this, 'settings_page' )
		);

		if ( ! $hook_suffix ) {
			return;
		}

		$this->hook_suffix = $hook_suffix;

		add_action( 'load-' . $this->hook_suffix, array( $this, 'add_screen_options' ) );
	}

	/**
	 * Registers the per-page Screen Option on the plugin screen.
	 *
	 * @return void
	 */
	public function add_screen_options() {
		add_screen_option(
			'per_page',
			array(
				'label'   => __( 'Number of items per page:', 'creative-passenger-redirect-manager-for-kinsta' ),
				'default' => 25,
				'option'  => 'cprmk_redirects_per_page',
			)
		);
	}

	/**
	 * Saves the per-page Screen Option for the current user.
	 *
	 * @param mixed  $screen_option The value to save (false by default).
	 * @param string $option        Option name.
	 * @param mixed  $value         Submitted value.
	 * @return int Sanitized per-page value.
	 */
	public function save_per_page_option( $screen_option, $option, $value ) {
		return max( 1, min( 999, (int) $value ) );
	}

	/**
	 * Adds a Settings link on the Plugins list screen.
	 *
	 * @param array $links Existing action links.
	 * @return array Action links including the Settings link.
	 */
	public function add_settings_link( $links ) {
		$settings_link = '<a href="' . esc_url( admin_url( 'options-general.php?page=creative-passenger-redirect-manager-for-kinsta' ) ) . '">' . esc_html__( 'Settings', 'creative-passenger-redirect-manager-for-kinsta' ) . '</a>';
		array_unshift( $links, $settings_link );

		return $links;
	}

	/**
	 * Enqueues the plugin stylesheet and script on its own settings page.
	 *
	 * The stylesheet declares the WordPress 7.1 `wp-theme` design-token
	 * stylesheet as a dependency when it is available, so the plugin UI
	 * follows the admin design system; every token has a fallback value.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_admin_assets( $hook ) {
		$this->enqueue_notices_assets();

		if ( $this->hook_suffix !== $hook ) {
			return;
		}

		$style_deps = wp_style_is( 'wp-theme', 'registered' ) ? array( 'wp-theme' ) : array();

		wp_enqueue_style(
			'cprmk-admin',
			CPRMK_PLUGIN_URL . 'assets/css/admin.css',
			$style_deps,
			CPRMK_VERSION
		);

		wp_enqueue_script(
			'cprmk-admin',
			CPRMK_PLUGIN_URL . 'assets/js/admin.js',
			array( 'jquery', 'wp-a11y' ),
			CPRMK_VERSION,
			true
		);

		wp_add_inline_script(
			'cprmk-admin',
			'var cprmkConfig = ' . wp_json_encode( $this->get_js_config() ) . ';',
			'before'
		);
	}

	/**
	 * Enqueues the live notices script for users who can trigger slug changes.
	 *
	 * The script shows a progress notice while a queued redirect job is
	 * being created in the background and replaces it with the result. This
	 * covers Quick Edit saves and navigating to any admin page while a job
	 * is still running. It only calls the server on page load when a job is
	 * pending, so ordinary admin page views cost no extra request. The block
	 * editor has its own integration.
	 *
	 * @return void
	 */
	private function enqueue_notices_assets() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$screen = get_current_screen();

		if ( $screen && $screen->is_block_editor() ) {
			return;
		}

		$settings = cprmk_get_settings();

		wp_enqueue_script(
			'cprmk-notices',
			CPRMK_PLUGIN_URL . 'assets/js/notices.js',
			array( 'jquery', 'wp-a11y' ),
			CPRMK_VERSION,
			true
		);

		wp_add_inline_script(
			'cprmk-notices',
			'var cprmkNoticesConfig = ' . wp_json_encode(
				array(
					'nonce'          => wp_create_nonce( 'cprmk_get_pending_notice' ),
					'pending'        => $this->plugin->has_pending_redirect_job( get_current_user_id() ),
					'noticeDuration' => (int) $settings['notice_duration'],
					'prefix'         => __( 'Kinsta Redirect:', 'creative-passenger-redirect-manager-for-kinsta' ),
					'creating'       => __( 'Creating server-level redirect in Kinsta…', 'creative-passenger-redirect-manager-for-kinsta' ),
					'dismiss'        => __( 'Dismiss this notice.', 'creative-passenger-redirect-manager-for-kinsta' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Enqueues the block editor integration script.
	 *
	 * After a successful editor save the script asks the server whether a
	 * redirect was just created and shows it as a native snackbar notice.
	 *
	 * @return void
	 */
	public function enqueue_editor_assets() {
		wp_enqueue_script(
			'cprmk-editor',
			CPRMK_PLUGIN_URL . 'assets/js/editor.js',
			array( 'wp-data', 'wp-notices' ),
			CPRMK_VERSION,
			true
		);

		wp_add_inline_script(
			'cprmk-editor',
			'var cprmkEditorConfig = ' . wp_json_encode(
				array(
					'nonce'    => wp_create_nonce( 'cprmk_get_pending_notice' ),
					'creating' => __( 'Creating server-level redirect in Kinsta…', 'creative-passenger-redirect-manager-for-kinsta' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Builds the configuration object handed to the admin script.
	 *
	 * @return array Nonces and translated strings for the admin script.
	 */
	private function get_js_config() {
		$settings = cprmk_get_settings();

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
		);

		$nonces = array();
		foreach ( $actions as $action ) {
			$nonces[ $action ] = wp_create_nonce( 'cprmk_' . $action );
		}

		$per_page = (int) get_user_option( 'cprmk_redirects_per_page' );

		if ( $per_page < 1 ) {
			$per_page = 25;
		}

		return array(
			'nonces'         => $nonces,
			'noticeDuration' => (int) $settings['notice_duration'],
			'perPage'        => $per_page,
			'hasKey'         => '' !== $this->api->get_api_key(),
			'i18n'           => array(
				'dismiss'             => __( 'Dismiss this notice.', 'creative-passenger-redirect-manager-for-kinsta' ),
				'item'                => __( 'item', 'creative-passenger-redirect-manager-for-kinsta' ),
				'currentPage'         => __( 'Current Page', 'creative-passenger-redirect-manager-for-kinsta' ),
				'error'               => __( 'Error:', 'creative-passenger-redirect-manager-for-kinsta' ),
				'fillAllFields'       => __( 'Please fill in all fields', 'creative-passenger-redirect-manager-for-kinsta' ),
				'saving'              => __( 'Saving...', 'creative-passenger-redirect-manager-for-kinsta' ),
				'creating'            => __( 'Creating redirect...', 'creative-passenger-redirect-manager-for-kinsta' ),
				'saveRedirect'        => __( 'Save Redirect', 'creative-passenger-redirect-manager-for-kinsta' ),
				'update'              => __( 'Update', 'creative-passenger-redirect-manager-for-kinsta' ),
				'cancel'              => __( 'Cancel', 'creative-passenger-redirect-manager-for-kinsta' ),
				'updating'            => __( 'Updating redirect...', 'creative-passenger-redirect-manager-for-kinsta' ),
				'noExport'            => __( 'No redirects to export', 'creative-passenger-redirect-manager-for-kinsta' ),
				'exporting'           => __( 'Exporting...', 'creative-passenger-redirect-manager-for-kinsta' ),
				'exported'            => __( 'Redirects exported successfully!', 'creative-passenger-redirect-manager-for-kinsta' ),
				'exportBtn'           => __( 'Export to CSV', 'creative-passenger-redirect-manager-for-kinsta' ),
				'refreshing'          => __( 'Refreshing redirects...', 'creative-passenger-redirect-manager-for-kinsta' ),
				'refreshingWp'        => __( 'Refreshing WordPress redirects...', 'creative-passenger-redirect-manager-for-kinsta' ),
				'redirectNotFound'    => __( 'Error: Redirect not found', 'creative-passenger-redirect-manager-for-kinsta' ),
				'confirmDelete'       => __( 'Are you sure you want to delete this redirect?', 'creative-passenger-redirect-manager-for-kinsta' ),
				'confirmBulkDelete'   => __( 'Are you sure you want to delete the selected redirect(s)?', 'creative-passenger-redirect-manager-for-kinsta' ),
				'deleting'            => __( 'Deleting...', 'creative-passenger-redirect-manager-for-kinsta' ),
				'deletingRedirect'    => __( 'Deleting redirect...', 'creative-passenger-redirect-manager-for-kinsta' ),
				'deletingProgress'    => __( 'Deleting redirects...', 'creative-passenger-redirect-manager-for-kinsta' ),
				'delete'              => __( 'Delete', 'creative-passenger-redirect-manager-for-kinsta' ),
				'edit'                => __( 'Edit', 'creative-passenger-redirect-manager-for-kinsta' ),
				'loadError'           => __( 'Error loading redirects:', 'creative-passenger-redirect-manager-for-kinsta' ),
				'loadErrorWp'         => __( 'Error loading WordPress redirects:', 'creative-passenger-redirect-manager-for-kinsta' ),
				'ajaxError'           => __( 'AJAX Error:', 'creative-passenger-redirect-manager-for-kinsta' ),
				'selectAll'           => __( 'Select All', 'creative-passenger-redirect-manager-for-kinsta' ),
				'colFrom'             => __( 'From', 'creative-passenger-redirect-manager-for-kinsta' ),
				'colTo'               => __( 'To', 'creative-passenger-redirect-manager-for-kinsta' ),
				'colStatus'           => __( 'Status Code', 'creative-passenger-redirect-manager-for-kinsta' ),
				'colDomain'           => __( 'Domain', 'creative-passenger-redirect-manager-for-kinsta' ),
				'colCreated'          => __( 'Created', 'creative-passenger-redirect-manager-for-kinsta' ),
				'colUpdated'          => __( 'Updated', 'creative-passenger-redirect-manager-for-kinsta' ),
				'colOldSlug'          => __( 'From (Old Slug)', 'creative-passenger-redirect-manager-for-kinsta' ),
				'colCurrentUrl'       => __( 'To (Current URL)', 'creative-passenger-redirect-manager-for-kinsta' ),
				'colPostType'         => __( 'Post Type', 'creative-passenger-redirect-manager-for-kinsta' ),
				'colModified'         => __( 'Last Modified', 'creative-passenger-redirect-manager-for-kinsta' ),
				'noRedirects'         => __( 'No redirects found', 'creative-passenger-redirect-manager-for-kinsta' ),
				'noWpRedirects'       => __( 'No WordPress redirects found', 'creative-passenger-redirect-manager-for-kinsta' ),
				'items'               => __( 'items', 'creative-passenger-redirect-manager-for-kinsta' ),
				'of'                  => __( 'of', 'creative-passenger-redirect-manager-for-kinsta' ),
				'firstPage'           => __( 'First page', 'creative-passenger-redirect-manager-for-kinsta' ),
				'prevPage'            => __( 'Previous page', 'creative-passenger-redirect-manager-for-kinsta' ),
				'nextPage'            => __( 'Next page', 'creative-passenger-redirect-manager-for-kinsta' ),
				'lastPage'            => __( 'Last page', 'creative-passenger-redirect-manager-for-kinsta' ),
				'convertingRedirect'  => __( 'Converting redirect...', 'creative-passenger-redirect-manager-for-kinsta' ),
				'convertToKinsta'     => __( 'Convert to Kinsta', 'creative-passenger-redirect-manager-for-kinsta' ),
				'confirmBulkConvert'  => __( 'Convert the selected redirect(s) to Kinsta?', 'creative-passenger-redirect-manager-for-kinsta' ),
				'confirmDeleteWp'     => __( 'Are you sure you want to delete this WordPress redirect?', 'creative-passenger-redirect-manager-for-kinsta' ),
				'confirmBulkDeleteWp' => __( 'Delete the selected WordPress redirect(s)?', 'creative-passenger-redirect-manager-for-kinsta' ),
				'enterUrlFirst'       => __( 'Please enter a MyKinsta URL first', 'creative-passenger-redirect-manager-for-kinsta' ),
				'parsing'             => __( 'Parsing...', 'creative-passenger-redirect-manager-for-kinsta' ),
				'parsed'              => __( 'Environment ID extracted successfully!', 'creative-passenger-redirect-manager-for-kinsta' ),
				'parseBtn'            => __( 'Parse URL', 'creative-passenger-redirect-manager-for-kinsta' ),
				'testing'             => __( 'Testing...', 'creative-passenger-redirect-manager-for-kinsta' ),
				'testingConnection'   => __( 'Testing connection...', 'creative-passenger-redirect-manager-for-kinsta' ),
				'testBtn'             => __( 'Test Connection', 'creative-passenger-redirect-manager-for-kinsta' ),
			),
		);
	}

	/**
	 * Prints queued admin notices using the core notice API.
	 *
	 * @return void
	 */
	public function show_admin_notices() {
		$user_id       = get_current_user_id();
		$redirect_info = get_transient( 'cprmk_redirect_created_' . $user_id );

		if ( $redirect_info && isset( $redirect_info['message'] ) ) {
			$is_error = isset( $redirect_info['type'] ) && 'error' === $redirect_info['type'];

			wp_admin_notice(
				'<strong>' . esc_html__( 'Kinsta Redirect:', 'creative-passenger-redirect-manager-for-kinsta' ) . '</strong> ' . esc_html( $redirect_info['message'] ),
				array(
					'type'               => $is_error ? 'error' : 'success',
					'dismissible'        => true,
					'additional_classes' => $is_error ? array() : array( 'cprmk-transient-notice' ),
				)
			);

			delete_transient( 'cprmk_redirect_created_' . $user_id );

			$settings = cprmk_get_settings();
			$duration = (int) $settings['notice_duration'];

			if ( ! $is_error && $duration > 0 ) {
				wp_print_inline_script_tag(
					sprintf(
						'(function(){Array.prototype.forEach.call(document.querySelectorAll(".cprmk-transient-notice"),function(el){setTimeout(function(){el.style.transition="opacity .3s";el.style.opacity="0";setTimeout(function(){if(el.parentNode){el.parentNode.removeChild(el);}},350);},%d);});})();',
						$duration * 1000
					)
				);
			}
		}
	}

	/**
	 * Renders the tabbed settings page.
	 *
	 * @return void
	 */
	public function settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The tab parameter only selects which view to display.
		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'kinsta-redirects';

		$tabs = array(
			'kinsta-redirects' => __( 'Kinsta Redirects', 'creative-passenger-redirect-manager-for-kinsta' ),
			'wp-redirects'     => __( 'WordPress Redirects', 'creative-passenger-redirect-manager-for-kinsta' ),
			'settings'         => __( 'Settings', 'creative-passenger-redirect-manager-for-kinsta' ),
			'advanced'         => __( 'Advanced', 'creative-passenger-redirect-manager-for-kinsta' ),
			'info'             => __( 'How It Works', 'creative-passenger-redirect-manager-for-kinsta' ),
		);

		if ( ! isset( $tabs[ $active_tab ] ) ) {
			$active_tab = 'kinsta-redirects';
		}
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<?php if ( 'kinsta-redirects' === $active_tab ) : ?>
				<a href="#" id="cprmk-add-redirect-btn" class="page-title-action"><?php esc_html_e( 'Add New Redirect', 'creative-passenger-redirect-manager-for-kinsta' ); ?></a>
			<?php endif; ?>
			<hr class="wp-header-end">

			<div id="cprmk-inline-notices"></div>

			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Secondary menu', 'creative-passenger-redirect-manager-for-kinsta' ); ?>">
				<?php foreach ( $tabs as $tab_slug => $tab_label ) : ?>
					<?php
					$tab_url = add_query_arg(
						array(
							'page' => 'creative-passenger-redirect-manager-for-kinsta',
							'tab'  => $tab_slug,
						),
						admin_url( 'options-general.php' )
					);
					?>
					<a href="<?php echo esc_url( $tab_url ); ?>" class="nav-tab<?php echo $active_tab === $tab_slug ? ' nav-tab-active' : ''; ?>"<?php echo $active_tab === $tab_slug ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $tab_label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<?php
			switch ( $active_tab ) {
				case 'wp-redirects':
					$this->render_wp_redirects_tab();
					break;
				case 'settings':
					$this->render_settings_tab();
					break;
				case 'advanced':
					$this->render_advanced_tab();
					break;
				case 'info':
					$this->render_info_tab();
					break;
				case 'kinsta-redirects':
				default:
					$this->render_kinsta_redirects_tab();
					break;
			}
			?>
		</div>
		<?php
	}

	/**
	 * Renders a native bulk-actions control for one of the list tables.
	 *
	 * @param string $context Table context: 'kinsta' or 'wp'.
	 * @param string $which   Position: 'top' or 'bottom'.
	 * @return void
	 */
	private function render_bulk_actions( $context, $which ) {
		$select_id = 'cprmk-bulk-action-' . $context . '-' . $which;
		?>
		<div class="alignleft actions bulkactions">
			<label for="<?php echo esc_attr( $select_id ); ?>" class="screen-reader-text"><?php esc_html_e( 'Select bulk action', 'creative-passenger-redirect-manager-for-kinsta' ); ?></label>
			<select id="<?php echo esc_attr( $select_id ); ?>">
				<option value="-1"><?php esc_html_e( 'Bulk actions', 'creative-passenger-redirect-manager-for-kinsta' ); ?></option>
				<?php if ( 'wp' === $context ) : ?>
					<option value="convert"><?php esc_html_e( 'Convert to Kinsta', 'creative-passenger-redirect-manager-for-kinsta' ); ?></option>
				<?php endif; ?>
				<option value="delete"><?php esc_html_e( 'Delete', 'creative-passenger-redirect-manager-for-kinsta' ); ?></option>
			</select>
			<button type="button" class="button action cprmk-do-bulk-action"><?php esc_html_e( 'Apply', 'creative-passenger-redirect-manager-for-kinsta' ); ?></button>
		</div>
		<?php
	}

	/**
	 * Renders the Kinsta redirects management tab.
	 *
	 * @return void
	 */
	private function render_kinsta_redirects_tab() {
		?>
		<div id="cprmk-kinsta-redirects">
			<p class="search-box">
				<label class="screen-reader-text" for="cprmk-search-input"><?php esc_html_e( 'Search redirects', 'creative-passenger-redirect-manager-for-kinsta' ); ?></label>
				<input type="search" id="cprmk-search-input" name="cprmk-search-input">
				<button type="button" class="button" id="cprmk-search-submit"><?php esc_html_e( 'Search Redirects', 'creative-passenger-redirect-manager-for-kinsta' ); ?></button>
			</p>

			<div id="cprmk-add-redirect-form" class="card cprmk-add-form" hidden>
				<h2><?php esc_html_e( 'Add New Redirect', 'creative-passenger-redirect-manager-for-kinsta' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="cprmk-new-from"><?php esc_html_e( 'From (Path)', 'creative-passenger-redirect-manager-for-kinsta' ); ?></label></th>
						<td>
							<input type="text" id="cprmk-new-from" class="regular-text cprmk-clear-placeholder" placeholder="^/old-page/?$">
							<p class="description">
								<?php
								echo wp_kses(
									__( 'Use <strong>regex format</strong> for Kinsta redirects. Example: <code>^/old-page/?$</code>', 'creative-passenger-redirect-manager-for-kinsta' ),
									array(
										'strong' => array(),
										'code'   => array(),
									)
								);
								?>
								<br>
								<strong><?php esc_html_e( 'Regex explanation:', 'creative-passenger-redirect-manager-for-kinsta' ); ?></strong>
								<code>^</code> = <?php esc_html_e( 'start of URL', 'creative-passenger-redirect-manager-for-kinsta' ); ?>,
								<code>/?</code> = <?php esc_html_e( 'optional trailing slash', 'creative-passenger-redirect-manager-for-kinsta' ); ?>,
								<code>$</code> = <?php esc_html_e( 'end of URL', 'creative-passenger-redirect-manager-for-kinsta' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cprmk-new-to"><?php esc_html_e( 'To (Full URL)', 'creative-passenger-redirect-manager-for-kinsta' ); ?></label></th>
						<td>
							<input type="text" id="cprmk-new-to" class="regular-text cprmk-clear-placeholder" placeholder="https://<?php echo esc_attr( wp_parse_url( home_url(), PHP_URL_HOST ) ); ?>/new-page/">
							<p class="description"><?php esc_html_e( 'Full URL including https://', 'creative-passenger-redirect-manager-for-kinsta' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cprmk-new-type"><?php esc_html_e( 'Type', 'creative-passenger-redirect-manager-for-kinsta' ); ?></label></th>
						<td>
							<select id="cprmk-new-type">
								<option value="permanent"><?php esc_html_e( '301 - Permanent', 'creative-passenger-redirect-manager-for-kinsta' ); ?></option>
								<option value="redirect"><?php esc_html_e( '302 - Temporary', 'creative-passenger-redirect-manager-for-kinsta' ); ?></option>
							</select>
						</td>
					</tr>
				</table>
				<button type="button" class="button button-primary" id="cprmk-save-redirect"><?php esc_html_e( 'Save Redirect', 'creative-passenger-redirect-manager-for-kinsta' ); ?></button>
				<button type="button" class="button" id="cprmk-cancel-redirect"><?php esc_html_e( 'Cancel', 'creative-passenger-redirect-manager-for-kinsta' ); ?></button>
			</div>

			<div class="tablenav top">
				<?php $this->render_bulk_actions( 'kinsta', 'top' ); ?>
				<div class="alignleft actions">
					<button type="button" class="button" id="cprmk-refresh-kinsta-redirects"><?php esc_html_e( 'Refresh List', 'creative-passenger-redirect-manager-for-kinsta' ); ?></button>
					<button type="button" class="button" id="cprmk-export-redirects"><?php esc_html_e( 'Export to CSV', 'creative-passenger-redirect-manager-for-kinsta' ); ?></button>
				</div>
				<br class="clear">
			</div>

			<div id="cprmk-redirects-loading">
				<p><?php esc_html_e( 'Loading redirects...', 'creative-passenger-redirect-manager-for-kinsta' ); ?></p>
			</div>

			<div id="cprmk-redirects-list" hidden></div>

			<div class="tablenav bottom">
				<?php $this->render_bulk_actions( 'kinsta', 'bottom' ); ?>
				<br class="clear">
			</div>
		</div>
		<?php
	}

	/**
	 * Renders the WordPress redirects tab.
	 *
	 * @return void
	 */
	private function render_wp_redirects_tab() {
		?>
		<div id="cprmk-wp-redirects">
			<p class="search-box">
				<label class="screen-reader-text" for="cprmk-wp-search-input"><?php esc_html_e( 'Search redirects', 'creative-passenger-redirect-manager-for-kinsta' ); ?></label>
				<input type="search" id="cprmk-wp-search-input" name="cprmk-wp-search-input">
				<button type="button" class="button" id="cprmk-wp-search-submit"><?php esc_html_e( 'Search Redirects', 'creative-passenger-redirect-manager-for-kinsta' ); ?></button>
			</p>

			<div class="tablenav top">
				<?php $this->render_bulk_actions( 'wp', 'top' ); ?>
				<div class="alignleft actions">
					<button type="button" class="button" id="cprmk-refresh-wp-redirects"><?php esc_html_e( 'Refresh', 'creative-passenger-redirect-manager-for-kinsta' ); ?></button>
				</div>
				<br class="clear">
			</div>

			<div id="cprmk-wp-redirects-loading">
				<p><?php esc_html_e( 'Loading WordPress redirects...', 'creative-passenger-redirect-manager-for-kinsta' ); ?></p>
			</div>

			<div id="cprmk-wp-redirects-list" hidden></div>

			<div class="tablenav bottom">
				<?php $this->render_bulk_actions( 'wp', 'bottom' ); ?>
				<br class="clear">
			</div>
		</div>
		<?php
	}

	/**
	 * Renders the Settings tab.
	 *
	 * @return void
	 */
	private function render_settings_tab() {
		$settings      = cprmk_get_settings();
		$key_source    = $this->api->get_api_key_source();
		$has_saved_key = is_string( $settings['api_key'] ) && '' !== $settings['api_key'];

		$source_labels = array(
			'env'       => __( 'the KINSTA_API_KEY environment variable', 'creative-passenger-redirect-manager-for-kinsta' ),
			'constant'  => __( 'the KINSTA_API_KEY PHP constant', 'creative-passenger-redirect-manager-for-kinsta' ),
			'connector' => __( 'the Kinsta connector on the Settings → Connectors screen', 'creative-passenger-redirect-manager-for-kinsta' ),
		);
		?>
		<form method="post" action="options.php" class="cprmk-settings-form cprmk-tab-headroom">
			<?php settings_fields( CPRMK_SETTINGS_OPTION ); ?>
			<input type="hidden" name="<?php echo esc_attr( CPRMK_SETTINGS_OPTION ); ?>[_cprmk_form]" value="settings">

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">
						<label for="api_key"><?php esc_html_e( 'API Key', 'creative-passenger-redirect-manager-for-kinsta' ); ?></label>
					</th>
					<td>
						<?php if ( isset( $source_labels[ $key_source ] ) ) : ?>
							<?php
							wp_admin_notice(
								sprintf(
									/* translators: %s: description of where the active API key comes from. */
									esc_html__( 'The active Kinsta API key is currently provided via %s. The field below is only used as a fallback.', 'creative-passenger-redirect-manager-for-kinsta' ),
									esc_html( $source_labels[ $key_source ] )
								),
								array(
									'type'               => 'info',
									'additional_classes' => array( 'inline' ),
									'dismissible'        => false,
								)
							);
							?>
						<?php endif; ?>
						<input type="password"
							id="api_key"
							name="<?php echo esc_attr( CPRMK_SETTINGS_OPTION ); ?>[api_key]"
							value=""
							class="regular-text cprmk-clear-placeholder"
							autocomplete="new-password"
							spellcheck="false"
							placeholder="<?php echo esc_attr( $has_saved_key ? str_repeat( '•', 16 ) . substr( $settings['api_key'], -4 ) : 'knt_xxxxxxxxxxxxxxxxxxxx' ); ?>">
						<?php if ( $has_saved_key ) : ?>
							<p class="description">
								<?php
								printf(
									/* translators: %s: last four characters of the saved API key. */
									esc_html__( 'A key ending in %s is saved. Leave the field empty to keep it, or enter a new key to replace it.', 'creative-passenger-redirect-manager-for-kinsta' ),
									'<code>' . esc_html( substr( $settings['api_key'], -4 ) ) . '</code>'
								);
								?>
							</p>
							<p>
								<label for="cprmk_remove_api_key">
									<input type="checkbox" id="cprmk_remove_api_key" name="<?php echo esc_attr( CPRMK_SETTINGS_OPTION ); ?>[remove_api_key]" value="1">
									<?php esc_html_e( 'Remove the saved key', 'creative-passenger-redirect-manager-for-kinsta' ); ?>
								</label>
							</p>
						<?php endif; ?>
						<p class="description">
							<?php
							printf(
								/* translators: %s: path to the API key screen in MyKinsta. */
								esc_html__( 'Your Kinsta API key. Get it from: %s', 'creative-passenger-redirect-manager-for-kinsta' ),
								'<strong>MyKinsta → Company Settings → API Keys → Create API Key</strong>'
							);
							?>
							<br>
							<?php
							printf(
								/* translators: %s: link to the Connectors screen. */
								esc_html__( 'Recommended: store the key once on the %s screen (or as a KINSTA_API_KEY environment variable) instead of in this field.', 'creative-passenger-redirect-manager-for-kinsta' ),
								'<a href="' . esc_url( admin_url( 'options-connectors.php' ) ) . '">' . esc_html__( 'Settings → Connectors', 'creative-passenger-redirect-manager-for-kinsta' ) . '</a>'
							);
							?>
						</p>
					</td>
				</tr>

				<tr>
					<th scope="row">
						<label for="environment_id"><?php esc_html_e( 'Environment ID', 'creative-passenger-redirect-manager-for-kinsta' ); ?></label>
					</th>
					<td>
						<input type="text"
							id="environment_id"
							name="<?php echo esc_attr( CPRMK_SETTINGS_OPTION ); ?>[environment_id]"
							value="<?php echo esc_attr( $settings['environment_id'] ); ?>"
							class="regular-text cprmk-clear-placeholder"
							placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx">
						<p class="description">
							<?php esc_html_e( 'The second UUID in your MyKinsta site URL (usually your Live environment)', 'creative-passenger-redirect-manager-for-kinsta' ); ?><br>
							<?php esc_html_e( 'Example:', 'creative-passenger-redirect-manager-for-kinsta' ); ?>
							<span class="cprmk-url-example">https://my.kinsta.com/sites/details/xxxxxxxx/<span class="cprmk-uuid-bold">yyyyyyyy</span>?idCompany=zzzzzzzz</span><br>
							<?php esc_html_e( 'Use the bold part (second UUID)', 'creative-passenger-redirect-manager-for-kinsta' ); ?>
						</p>
						<div class="card cprmk-quick-setup">
							<strong><?php esc_html_e( 'Quick Setup (Optional):', 'creative-passenger-redirect-manager-for-kinsta' ); ?></strong><br>
							<div class="cprmk-parse-wrapper">
								<label for="cprmk_kinsta_url" class="screen-reader-text"><?php esc_html_e( 'MyKinsta site URL', 'creative-passenger-redirect-manager-for-kinsta' ); ?></label>
								<input type="text"
									id="cprmk_kinsta_url"
									class="regular-text cprmk-clear-placeholder"
									placeholder="https://my.kinsta.com/sites/details/...">
								<button type="button" class="button" id="cprmk-parse-kinsta-url"><?php esc_html_e( 'Parse URL', 'creative-passenger-redirect-manager-for-kinsta' ); ?></button>
							</div>
							<p class="description">
								<?php esc_html_e( 'Paste your full MyKinsta site URL here and click "Parse URL" to automatically extract the Environment ID', 'creative-passenger-redirect-manager-for-kinsta' ); ?>
							</p>
						</div>
					</td>
				</tr>
			</table>

			<p class="submit">
				<?php submit_button( __( 'Save Settings', 'creative-passenger-redirect-manager-for-kinsta' ), 'primary', 'submit', false ); ?>
				<button type="button" class="button" id="cprmk-test-connection" <?php disabled( ! $this->api->is_configured() ); ?>>
					<?php esc_html_e( 'Test Connection', 'creative-passenger-redirect-manager-for-kinsta' ); ?>
				</button>
			</p>
		</form>
		<?php
	}

	/**
	 * Renders the Advanced tab.
	 *
	 * @return void
	 */
	private function render_advanced_tab() {
		$settings = cprmk_get_settings();
		?>
		<form method="post" action="options.php" class="cprmk-settings-form cprmk-tab-headroom">
			<?php settings_fields( CPRMK_SETTINGS_OPTION ); ?>
			<input type="hidden" name="<?php echo esc_attr( CPRMK_SETTINGS_OPTION ); ?>[_cprmk_form]" value="advanced">

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'WordPress fallback', 'creative-passenger-redirect-manager-for-kinsta' ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><span><?php esc_html_e( 'WordPress fallback', 'creative-passenger-redirect-manager-for-kinsta' ); ?></span></legend>
							<label for="cprmk_native_fallback">
								<input type="checkbox"
									id="cprmk_native_fallback"
									name="<?php echo esc_attr( CPRMK_SETTINGS_OPTION ); ?>[native_fallback]"
									value="1"
									<?php checked( ! empty( $settings['native_fallback'] ) ); ?>>
								<?php esc_html_e( 'Keep WordPress native slug redirects enabled as a safety net', 'creative-passenger-redirect-manager-for-kinsta' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'By default this plugin disables WordPress native slug redirects and handles them via Kinsta for maximum performance; existing old slug entries can be converted on the WordPress Redirects tab.', 'creative-passenger-redirect-manager-for-kinsta' ); ?>
								<?php esc_html_e( 'When enabled, WordPress keeps redirecting old slugs itself, so visitors still reach the right page even if the Kinsta API is temporarily unreachable.', 'creative-passenger-redirect-manager-for-kinsta' ); ?>
							</p>
						</fieldset>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="cprmk_notice_duration"><?php esc_html_e( 'Notice duration', 'creative-passenger-redirect-manager-for-kinsta' ); ?></label></th>
					<td>
						<select id="cprmk_notice_duration" name="<?php echo esc_attr( CPRMK_SETTINGS_OPTION ); ?>[notice_duration]">
							<?php
							$durations = array(
								3  => __( '3 seconds', 'creative-passenger-redirect-manager-for-kinsta' ),
								5  => __( '5 seconds', 'creative-passenger-redirect-manager-for-kinsta' ),
								10 => __( '10 seconds', 'creative-passenger-redirect-manager-for-kinsta' ),
								20 => __( '20 seconds', 'creative-passenger-redirect-manager-for-kinsta' ),
								0  => __( 'Keep until dismissed', 'creative-passenger-redirect-manager-for-kinsta' ),
							);
							foreach ( $durations as $duration_value => $duration_label ) :
								?>
								<option value="<?php echo esc_attr( $duration_value ); ?>" <?php selected( (int) $settings['notice_duration'], $duration_value ); ?>><?php echo esc_html( $duration_label ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description">
							<?php esc_html_e( 'How long success and info notices stay visible on this screen. Error and warning notices always stay visible until dismissed.', 'creative-passenger-redirect-manager-for-kinsta' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Debug Mode', 'creative-passenger-redirect-manager-for-kinsta' ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><span><?php esc_html_e( 'Debug Mode', 'creative-passenger-redirect-manager-for-kinsta' ); ?></span></legend>
							<label for="cprmk_debug_mode">
								<input type="checkbox"
									id="cprmk_debug_mode"
									name="<?php echo esc_attr( CPRMK_SETTINGS_OPTION ); ?>[debug_mode]"
									value="1"
									<?php checked( ! empty( $settings['debug_mode'] ) ); ?>>
								<?php esc_html_e( 'Enable debug logging', 'creative-passenger-redirect-manager-for-kinsta' ); ?>
							</label>
							<p class="description">
								<?php
								printf(
									/* translators: %s: path to the debug.log file. */
									esc_html__( 'Writes detailed logs to the WordPress debug.log file (located in %s). Only enable this for troubleshooting.', 'creative-passenger-redirect-manager-for-kinsta' ),
									'<strong>wp-content/debug.log</strong>'
								);
								?>
							</p>
						</fieldset>
					</td>
				</tr>
			</table>

			<?php submit_button( __( 'Save Advanced Settings', 'creative-passenger-redirect-manager-for-kinsta' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Renders the How It Works tab.
	 *
	 * @return void
	 */
	private function render_info_tab() {
		?>
		<div class="cprmk-info cprmk-tab-headroom">
			<h2><?php esc_html_e( 'Automatic Redirect Creation', 'creative-passenger-redirect-manager-for-kinsta' ); ?></h2>
			<ul class="cprmk-info-list">
				<li><?php esc_html_e( 'When you change the slug of a post/page, a 301 redirect is automatically created', 'creative-passenger-redirect-manager-for-kinsta' ); ?></li>
				<li><?php esc_html_e( 'Redirect creation runs in the background, so saving posts stays fast', 'creative-passenger-redirect-manager-for-kinsta' ); ?></li>
				<li><?php esc_html_e( 'Works with both the regular post editor AND Quick Edit', 'creative-passenger-redirect-manager-for-kinsta' ); ?></li>
				<li><?php esc_html_e( 'The redirect is created at server-level in Kinsta (very fast)', 'creative-passenger-redirect-manager-for-kinsta' ); ?></li>
				<li><?php esc_html_e( 'The redirect works both WITH and WITHOUT trailing slash', 'creative-passenger-redirect-manager-for-kinsta' ); ?></li>
				<li><?php esc_html_e( 'You receive a notification when a redirect is created', 'creative-passenger-redirect-manager-for-kinsta' ); ?></li>
				<li><?php esc_html_e( 'WordPress native redirects are disabled by default; enable the fallback option on the Advanced tab to keep them as a safety net', 'creative-passenger-redirect-manager-for-kinsta' ); ?></li>
			</ul>

			<h2><?php esc_html_e( 'Getting Started', 'creative-passenger-redirect-manager-for-kinsta' ); ?></h2>
			<ol>
				<li><strong><?php esc_html_e( 'Create an API Key:', 'creative-passenger-redirect-manager-for-kinsta' ); ?></strong> <?php esc_html_e( 'MyKinsta → Company Settings → API Keys → Create API Key', 'creative-passenger-redirect-manager-for-kinsta' ); ?></li>
				<li><strong><?php esc_html_e( 'Store the key:', 'creative-passenger-redirect-manager-for-kinsta' ); ?></strong>
					<?php
					printf(
						/* translators: %s: link to the Connectors screen. */
						esc_html__( 'Preferably on the %s screen (Kinsta connector) or as a KINSTA_API_KEY environment variable; the Settings tab field works as a fallback', 'creative-passenger-redirect-manager-for-kinsta' ),
						'<a href="' . esc_url( admin_url( 'options-connectors.php' ) ) . '">' . esc_html__( 'Settings → Connectors', 'creative-passenger-redirect-manager-for-kinsta' ) . '</a>'
					);
					?>
				</li>
				<li><strong><?php esc_html_e( 'Get your Environment ID:', 'creative-passenger-redirect-manager-for-kinsta' ); ?></strong> <?php esc_html_e( 'Either paste your full MyKinsta URL and use "Parse URL", or manually copy the second UUID from the URL', 'creative-passenger-redirect-manager-for-kinsta' ); ?></li>
				<li><strong><?php esc_html_e( 'Test connection:', 'creative-passenger-redirect-manager-for-kinsta' ); ?></strong> <?php esc_html_e( 'Click "Test Connection" to verify everything works', 'creative-passenger-redirect-manager-for-kinsta' ); ?></li>
				<li><strong><?php esc_html_e( 'Done!', 'creative-passenger-redirect-manager-for-kinsta' ); ?></strong> <?php esc_html_e( 'Redirects will now be created automatically', 'creative-passenger-redirect-manager-for-kinsta' ); ?></li>
			</ol>

			<h2><?php esc_html_e( 'WordPress Redirects', 'creative-passenger-redirect-manager-for-kinsta' ); ?></h2>
			<p><?php esc_html_e( 'The WordPress Redirects tab lists old slug entries stored by WordPress itself — created before this plugin took over redirect handling, or while the WordPress fallback on the Advanced tab is enabled. You can convert them to Kinsta server-level redirects or delete them; with the fallback disabled, new entries are no longer created.', 'creative-passenger-redirect-manager-for-kinsta' ); ?></p>

			<h2><?php esc_html_e( 'Automation & AI Agents', 'creative-passenger-redirect-manager-for-kinsta' ); ?></h2>
			<p><?php esc_html_e( 'This plugin registers WordPress Abilities (create, list and delete redirects), so administrators can also manage redirects through the REST API, WP-CLI tooling or MCP-connected AI agents.', 'creative-passenger-redirect-manager-for-kinsta' ); ?></p>

			<h2><?php esc_html_e( 'Support', 'creative-passenger-redirect-manager-for-kinsta' ); ?></h2>
			<p>
				<?php esc_html_e( 'Need help?', 'creative-passenger-redirect-manager-for-kinsta' ); ?><br>
				<a href="https://creativepassenger.com" target="_blank" rel="noopener"><strong><?php esc_html_e( 'Visit our website', 'creative-passenger-redirect-manager-for-kinsta' ); ?></strong></a> |
				<a href="https://www.linkedin.com/in/wimkroegman/" target="_blank" rel="noopener"><strong><?php esc_html_e( 'Connect on LinkedIn', 'creative-passenger-redirect-manager-for-kinsta' ); ?></strong></a>
			</p>

			<p class="description">
				<?php esc_html_e( 'Kinsta® is a registered trademark of Kinsta Inc. This plugin is an independent product of Creative Passenger and is not affiliated with or endorsed by Kinsta Inc.', 'creative-passenger-redirect-manager-for-kinsta' ); ?>
			</p>
		</div>
		<?php
	}
}

<?php
/**
 * Admin page — WordPress admin UI for the GEE2 Bridge plugin.
 *
 * Registers a settings page under the Tools menu where administrators
 * can configure the API connection and trigger sync operations.
 *
 * @package GEE2_Bridge
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class GEE2_Admin_Page
 *
 * Handles the admin settings page rendering, asset enqueueing, and form processing.
 */
class GEE2_Admin_Page {

	/**
	 * Page hook suffix returned by add_management_page().
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_init', array( $this, 'handle_settings_save' ) );
	}

	/**
	 * Add the plugin page under the Tools menu.
	 *
	 * @return void
	 */
	public function add_menu_page(): void {
		$this->hook_suffix = add_management_page(
			__( 'GEE2 Bridge', 'gee2-bridge' ),
			__( 'GEE2 Bridge', 'gee2-bridge' ),
			'manage_options',
			'gee2-bridge',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Enqueue admin JS and CSS only on the plugin page.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'gee2-bridge-admin',
			GEE2_BRIDGE_URL . 'assets/css/admin.css',
			array(),
			GEE2_BRIDGE_VERSION
		);

		wp_enqueue_script(
			'gee2-bridge-admin',
			GEE2_BRIDGE_URL . 'assets/js/admin.js',
			array( 'wp-api-fetch' ),
			GEE2_BRIDGE_VERSION,
			true
		);

		wp_localize_script(
			'gee2-bridge-admin',
			'gee2Bridge',
			array(
				'restBase' => rest_url( 'gee2-bridge/v1/' ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
			)
		);
	}

	/**
	 * Handle the settings form submission.
	 *
	 * @return void
	 */
	public function handle_settings_save(): void {
		// Only process on our page.
		if ( ! isset( $_POST['gee2_bridge_save_settings'] ) ) {
			return;
		}

		// Verify nonce.
		if (
			! isset( $_POST['gee2_bridge_nonce'] )
			|| ! wp_verify_nonce(
				sanitize_text_field( wp_unslash( $_POST['gee2_bridge_nonce'] ) ),
				'gee2_bridge_settings'
			)
		) {
			add_settings_error(
				'gee2_bridge',
				'nonce_failed',
				__( 'Security check failed. Please try again.', 'gee2-bridge' ),
				'error'
			);
			return;
		}

		// Check capability.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = get_option( 'gee2_bridge_settings', array() );

		// Save endpoint URL.
		$endpoint_url = isset( $_POST['gee2_endpoint_url'] )
			? esc_url_raw( wp_unslash( $_POST['gee2_endpoint_url'] ) )
			: '';

		$settings['endpoint_url'] = $endpoint_url;

		// Save API key (only if a new one was provided).
		$api_key = isset( $_POST['gee2_api_key'] )
			? sanitize_text_field( wp_unslash( $_POST['gee2_api_key'] ) )
			: '';

		if ( ! empty( $api_key ) ) {
			$security = new GEE2_Security();
			$security->save_api_key( $api_key );
			// Re-read settings since save_api_key updated them.
			$settings = get_option( 'gee2_bridge_settings', array() );
		}

		$settings['endpoint_url'] = $endpoint_url;
		update_option( 'gee2_bridge_settings', $settings );

		add_settings_error(
			'gee2_bridge',
			'settings_saved',
			__( 'Settings saved.', 'gee2-bridge' ),
			'success'
		);
	}

	/**
	 * Render the admin page.
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings    = get_option( 'gee2_bridge_settings', array() );
		$endpoint    = $settings['endpoint_url'] ?? '';
		$has_api_key = ! empty( $settings['api_key'] );
		$last_sync   = $settings['last_sync'] ?? '';
		$last_job_id = $settings['last_job_id'] ?? '';

		settings_errors( 'gee2_bridge' );

		?>
		<div class="wrap gee2-bridge-wrap">
			<h1><?php esc_html_e( 'GEE2 Bridge', 'gee2-bridge' ); ?></h1>
			<p class="gee2-bridge-description">
				<?php esc_html_e( 'Connect your WordPress site to the GEE2 platform for migration.', 'gee2-bridge' ); ?>
			</p>

			<!-- Settings Form -->
			<div class="gee2-bridge-card">
				<h2><?php esc_html_e( 'Connection Settings', 'gee2-bridge' ); ?></h2>
				<form method="post" action="">
					<?php wp_nonce_field( 'gee2_bridge_settings', 'gee2_bridge_nonce' ); ?>

					<table class="form-table" role="presentation">
						<tr>
							<th scope="row">
								<label for="gee2_endpoint_url">
									<?php esc_html_e( 'GEE2 Endpoint URL', 'gee2-bridge' ); ?>
								</label>
							</th>
							<td>
								<input
									type="url"
									id="gee2_endpoint_url"
									name="gee2_endpoint_url"
									value="<?php echo esc_attr( $endpoint ); ?>"
									class="regular-text"
									placeholder="https://your-gee2-instance.com"
								/>
								<p class="description">
									<?php esc_html_e( 'The base URL of your GEE2 platform instance.', 'gee2-bridge' ); ?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="gee2_api_key">
									<?php esc_html_e( 'API Key', 'gee2-bridge' ); ?>
								</label>
							</th>
							<td>
								<input
									type="password"
									id="gee2_api_key"
									name="gee2_api_key"
									value=""
									class="regular-text"
									placeholder="<?php echo $has_api_key ? esc_attr__( '(key saved — enter new key to change)', 'gee2-bridge' ) : ''; ?>"
									autocomplete="off"
								/>
								<p class="description">
									<?php if ( $has_api_key ) : ?>
										<?php esc_html_e( 'An API key is saved. Enter a new key to replace it.', 'gee2-bridge' ); ?>
									<?php else : ?>
										<?php esc_html_e( 'Enter the API key provided by your GEE2 administrator.', 'gee2-bridge' ); ?>
									<?php endif; ?>
								</p>
							</td>
						</tr>
					</table>

					<?php submit_button( __( 'Save Settings', 'gee2-bridge' ), 'primary', 'gee2_bridge_save_settings' ); ?>
				</form>
			</div>

			<!-- Connection Test -->
			<div class="gee2-bridge-card">
				<h2><?php esc_html_e( 'Connection Test', 'gee2-bridge' ); ?></h2>
				<p><?php esc_html_e( 'Verify that the plugin can reach your GEE2 instance.', 'gee2-bridge' ); ?></p>
				<button type="button" class="button button-secondary" id="gee2-test-connection">
					<?php esc_html_e( 'Test Connection', 'gee2-bridge' ); ?>
				</button>
				<span id="gee2-test-result" class="gee2-bridge-status"></span>
			</div>

			<!-- Sync Operations -->
			<div class="gee2-bridge-card">
				<h2><?php esc_html_e( 'Sync Operations', 'gee2-bridge' ); ?></h2>

				<?php if ( ! empty( $last_sync ) ) : ?>
					<div class="gee2-bridge-last-sync">
						<strong><?php esc_html_e( 'Last sync:', 'gee2-bridge' ); ?></strong>
						<?php echo esc_html( $last_sync ); ?>
						<?php if ( ! empty( $last_job_id ) ) : ?>
							<br />
							<strong><?php esc_html_e( 'Job ID:', 'gee2-bridge' ); ?></strong>
							<code><?php echo esc_html( $last_job_id ); ?></code>
						<?php endif; ?>
					</div>
				<?php endif; ?>

				<div class="gee2-bridge-sync-buttons">
					<button type="button" class="button button-primary" id="gee2-full-sync">
						<?php esc_html_e( 'Full Sync', 'gee2-bridge' ); ?>
					</button>
					<button type="button" class="button button-secondary" id="gee2-incremental-sync">
						<?php esc_html_e( 'Incremental Sync', 'gee2-bridge' ); ?>
					</button>
				</div>

				<!-- Progress display -->
				<div id="gee2-sync-progress" class="gee2-bridge-progress" style="display: none;">
					<div class="gee2-bridge-progress-bar">
						<div class="gee2-bridge-progress-fill" id="gee2-progress-fill"></div>
					</div>
					<p id="gee2-sync-status-text" class="gee2-bridge-status-text"></p>
				</div>

				<!-- Result display -->
				<div id="gee2-sync-result" class="gee2-bridge-result" style="display: none;">
					<h3 id="gee2-result-title"></h3>
					<div id="gee2-result-details"></div>
				</div>
			</div>
		</div>
		<?php
	}
}

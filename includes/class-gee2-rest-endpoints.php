<?php
/**
 * REST endpoints — internal API for the admin JS to trigger operations.
 *
 * Registers routes under the `gee2-bridge/v1` namespace for sync triggers,
 * status checks, and connection testing.
 *
 * @package GEE2_Bridge
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class GEE2_REST_Endpoints
 *
 * Provides REST API routes for the plugin admin UI.
 */
class GEE2_REST_Endpoints {

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	private const NAMESPACE = 'gee2-bridge/v1';

	/**
	 * Reference to the main bridge orchestrator.
	 *
	 * @var GEE2_Bridge
	 */
	private GEE2_Bridge $bridge;

	/**
	 * Constructor.
	 *
	 * @param GEE2_Bridge $bridge Main plugin orchestrator.
	 */
	public function __construct( GEE2_Bridge $bridge ) {
		$this->bridge = $bridge;
	}

	/**
	 * Register REST API hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register REST routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/sync',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_sync' ),
				'permission_callback' => array( $this, 'check_permissions' ),
				'args'                => array(
					'mode' => array(
						'type'              => 'string',
						'enum'              => array( 'full', 'incremental' ),
						'default'           => 'full',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/status',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'handle_status' ),
				'permission_callback' => array( $this, 'check_permissions' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/test-connection',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_test_connection' ),
				'permission_callback' => array( $this, 'check_permissions' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/background-sync',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_background_sync' ),
				'permission_callback' => array( $this, 'check_permissions' ),
				'args'                => array(
					'mode' => array(
						'type'              => 'string',
						'enum'              => array( 'full', 'incremental' ),
						'default'           => 'full',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/background-status',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'handle_background_status' ),
				'permission_callback' => array( $this, 'check_permissions' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/cancel-sync',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_cancel_sync' ),
				'permission_callback' => array( $this, 'check_permissions' ),
			)
		);
	}

	/**
	 * Permission check: require manage_options capability.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return bool|\WP_Error
	 */
	public function check_permissions( \WP_REST_Request $request ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to use GEE2 Bridge.', 'gee2-bridge' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Handle sync request.
	 *
	 * Triggers a full or incremental sync and returns the result.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function handle_sync( \WP_REST_Request $request ): \WP_REST_Response {
		$mode = $request->get_param( 'mode' ) ?? 'full';

		// Set a transient to indicate sync is in progress.
		set_transient( 'gee2_bridge_sync_in_progress', true, 300 );

		$result = $this->bridge->run_sync( $mode );

		// Clear the in-progress transient.
		delete_transient( 'gee2_bridge_sync_in_progress' );

		$status_code = $result['ok'] ? 200 : 500;

		return new \WP_REST_Response( $result, $status_code );
	}

	/**
	 * Handle status request.
	 *
	 * Returns the current sync state and last sync info.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function handle_status( \WP_REST_Request $request ): \WP_REST_Response {
		$settings    = get_option( 'gee2_bridge_settings', array() );
		$tracker     = new GEE2_Sync_Tracker();
		$state       = $tracker->get_state();
		$in_progress = (bool) get_transient( 'gee2_bridge_sync_in_progress' );

		$response = array(
			'ok'         => true,
			'data'       => array(
				'inProgress'    => $in_progress,
				'lastSync'      => $settings['last_sync'] ?? null,
				'lastJobId'     => $settings['last_job_id'] ?? null,
				'trackedPages'  => count( $state['pages'] ?? array() ),
				'pagesNeedSync' => count( $tracker->get_pages_needing_sync() ),
			),
			'error'      => null,
		);

		return new \WP_REST_Response( $response, 200 );
	}

	/**
	 * Handle background sync request.
	 *
	 * Starts a background (WP-Cron) sync instead of synchronous.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function handle_background_sync( \WP_REST_Request $request ): \WP_REST_Response {
		$mode      = $request->get_param( 'mode' ) ?? 'full';
		$processor = new GEE2_Background_Processor();
		$result    = $processor->enqueue_sync( $mode );

		return new \WP_REST_Response( $result, $result['ok'] ? 200 : 400 );
	}

	/**
	 * Handle background status request.
	 *
	 * Returns the current background sync progress.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function handle_background_status( \WP_REST_Request $request ): \WP_REST_Response {
		$processor = new GEE2_Background_Processor();

		return new \WP_REST_Response( array( 'ok' => true, 'data' => $processor->get_status() ) );
	}

	/**
	 * Handle cancel sync request.
	 *
	 * Cancels a running background sync.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function handle_cancel_sync( \WP_REST_Request $request ): \WP_REST_Response {
		$processor = new GEE2_Background_Processor();
		$processor->cancel();

		return new \WP_REST_Response( array( 'ok' => true ) );
	}

	/**
	 * Handle test connection request.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function handle_test_connection( \WP_REST_Request $request ): \WP_REST_Response {
		$client = GEE2_API_Client::from_settings();

		if ( ! $client ) {
			return new \WP_REST_Response(
				array(
					'ok'    => false,
					'data'  => null,
					'error' => __( 'Plugin is not configured. Please set the endpoint URL and API key first.', 'gee2-bridge' ),
				),
				400
			);
		}

		$result      = $client->test_connection();
		$status_code = $result['ok'] ? 200 : 502;

		return new \WP_REST_Response( $result, $status_code );
	}
}

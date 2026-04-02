<?php
/**
 * Main orchestrator for the GEE2 Bridge plugin.
 *
 * Registers hooks, admin pages, REST endpoints, and coordinates the sync process.
 *
 * @package GEE2_Bridge
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class GEE2_Bridge
 *
 * Central controller that wires together all plugin components.
 */
class GEE2_Bridge {

	/**
	 * Admin page instance.
	 *
	 * @var GEE2_Admin_Page
	 */
	private GEE2_Admin_Page $admin_page;

	/**
	 * REST endpoints instance.
	 *
	 * @var GEE2_REST_Endpoints
	 */
	private GEE2_REST_Endpoints $rest_endpoints;

	/**
	 * Initialize the plugin components.
	 *
	 * @return void
	 */
	public function init(): void {
		$this->admin_page    = new GEE2_Admin_Page();
		$this->rest_endpoints = new GEE2_REST_Endpoints( $this );

		$this->admin_page->register();
		$this->rest_endpoints->register();
	}

	/**
	 * Run a sync operation.
	 *
	 * Orchestrates the full sync workflow: initiates a job on the GEE2 API,
	 * renders and sends each published page, sends site-wide data, then
	 * marks the job complete.
	 *
	 * @param string $mode Sync mode — 'full' or 'incremental'.
	 * @return array{ok: bool, data: mixed, error: string|null}
	 */
	public function run_sync( string $mode = 'full' ): array {
		$api_client     = GEE2_API_Client::from_settings();
		$page_renderer  = new GEE2_Page_Renderer();
		$data_extractor = new GEE2_Data_Extractor();
		$sync_tracker   = new GEE2_Sync_Tracker();
		$asset_streamer = null;

		if ( ! $api_client ) {
			return array(
				'ok'    => false,
				'data'  => null,
				'error' => 'Plugin is not configured. Please set the endpoint URL and API key.',
			);
		}

		$asset_streamer = new GEE2_Asset_Streamer( $api_client );

		// Step 1: Gather site info and initiate sync job.
		$site_data = $data_extractor->extract_site_data();
		$site_info = array(
			'siteUrl'   => $site_data['siteUrl'],
			'siteTitle' => $site_data['siteTitle'],
			'mode'      => $mode,
			'version'   => GEE2_BRIDGE_VERSION,
		);

		$init_result = $api_client->initiate_sync( $site_info );

		if ( ! $init_result['ok'] ) {
			return $init_result;
		}

		$job_id = $init_result['data']['jobId'] ?? '';

		if ( empty( $job_id ) ) {
			return array(
				'ok'    => false,
				'data'  => null,
				'error' => 'API did not return a jobId.',
			);
		}

		// Step 2: Get pages to sync.
		if ( 'incremental' === $mode ) {
			$post_ids = $sync_tracker->get_pages_needing_sync();
		} else {
			$sync_tracker->reset();
			$posts    = get_posts(
				array(
					'post_type'      => 'page',
					'post_status'    => 'publish',
					'posts_per_page' => -1,
					'fields'         => 'ids',
				)
			);
			$post_ids = $posts;
		}

		$pages_sent = 0;
		$errors     = array();

		// Step 3: Render and send each page.
		foreach ( $post_ids as $post_id ) {
			$post_id = (int) $post_id;

			$rendered  = $page_renderer->render_page( $post_id );
			$page_meta = $data_extractor->extract_page_data( $post_id );

			// Extract and upload assets.
			$assets    = $asset_streamer->extract_assets( $rendered['html'], $rendered['css'] );
			$asset_map = array();
			if ( ! empty( $assets ) ) {
				$asset_map       = $asset_streamer->upload_page_assets( $assets );
				$rendered['html'] = $asset_streamer->rewrite_urls( $rendered['html'], $asset_map );
				$rendered['css']  = $asset_streamer->rewrite_urls( $rendered['css'], $asset_map );
			}

			$page_payload = array_merge( $page_meta, $rendered );

			$send_result = $api_client->send_page( $job_id, $page_payload );

			if ( $send_result['ok'] ) {
				++$pages_sent;
				$content_hash = $sync_tracker->compute_content_hash( $post_id );
				$gee2_page_id = $send_result['data']['pageId'] ?? '';
				$sync_tracker->mark_page_synced( $post_id, $content_hash, $gee2_page_id );
			} else {
				$errors[] = sprintf(
					'Page %d (%s): %s',
					$post_id,
					get_the_title( $post_id ),
					$send_result['error'] ?? 'Unknown error'
				);
			}
		}

		// Step 4: Send site-wide data.
		$site_result = $api_client->send_site_data( $job_id, $site_data );

		if ( ! $site_result['ok'] ) {
			$errors[] = 'Site data: ' . ( $site_result['error'] ?? 'Unknown error' );
		}

		// Step 5: Complete the sync.
		$complete_result = $api_client->complete_sync( $job_id );

		if ( ! $complete_result['ok'] ) {
			return array(
				'ok'    => false,
				'data'  => array(
					'jobId'     => $job_id,
					'pagesSent' => $pages_sent,
					'errors'    => $errors,
				),
				'error' => 'Failed to complete sync: ' . ( $complete_result['error'] ?? 'Unknown error' ),
			);
		}

		// Clean up temp asset files.
		$asset_streamer->cleanup();

		// Update last sync timestamp.
		$settings                = get_option( 'gee2_bridge_settings', array() );
		$settings['last_sync']   = current_time( 'mysql' );
		$settings['last_job_id'] = $job_id;
		update_option( 'gee2_bridge_settings', $settings );

		return array(
			'ok'    => true,
			'data'  => array(
				'jobId'      => $job_id,
				'pagesSent'  => $pages_sent,
				'totalPages' => count( $post_ids ),
				'errors'     => $errors,
				'mode'       => $mode,
			),
			'error' => null,
		);
	}
}

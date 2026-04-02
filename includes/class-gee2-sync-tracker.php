<?php
/**
 * Sync tracker — manages incremental sync state.
 *
 * Tracks content hashes per page so that only changed pages are re-synced.
 * State is persisted in wp_options as JSON.
 *
 * @package GEE2_Bridge
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class GEE2_Sync_Tracker
 *
 * Manages per-page content hashes to enable incremental syncing.
 */
class GEE2_Sync_Tracker {

	/**
	 * WordPress option key for sync state.
	 *
	 * @var string
	 */
	private const OPTION_KEY = 'gee2_bridge_sync_state';

	/**
	 * Get the current sync state.
	 *
	 * @return array{pages: array<int, array{hash: string, gee2PageId: string, syncedAt: string}>}
	 */
	public function get_state(): array {
		$raw = get_option( self::OPTION_KEY, '' );

		if ( empty( $raw ) ) {
			return $this->default_state();
		}

		$decoded = json_decode( $raw, true );

		if ( ! is_array( $decoded ) ) {
			return $this->default_state();
		}

		return $decoded;
	}

	/**
	 * Save the sync state to wp_options.
	 *
	 * @param array $state Full state array.
	 * @return void
	 */
	public function save_state( array $state ): void {
		update_option( self::OPTION_KEY, wp_json_encode( $state ), false );
	}

	/**
	 * Compute a content hash for a page.
	 *
	 * The hash is based on the post modification date, post content, and
	 * Elementor data (if present). A change in any of these triggers a re-sync.
	 *
	 * @param int $post_id WordPress post ID.
	 * @return string MD5 hash.
	 */
	public function compute_content_hash( int $post_id ): string {
		$post = get_post( $post_id );

		if ( ! $post ) {
			return '';
		}

		$parts = array(
			$post->post_modified,
			$post->post_content,
			(string) get_post_meta( $post_id, '_elementor_data', true ),
		);

		return md5( implode( '|', $parts ) );
	}

	/**
	 * Get the IDs of published pages that need syncing.
	 *
	 * Compares current content hashes against stored hashes and returns
	 * post IDs where the content has changed or was never synced.
	 *
	 * @return int[] Post IDs that need syncing.
	 */
	public function get_pages_needing_sync(): array {
		$state = $this->get_state();
		$pages = $state['pages'] ?? array();

		$all_pages = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);

		$needs_sync = array();

		foreach ( $all_pages as $post_id ) {
			$post_id     = (int) $post_id;
			$current_hash = $this->compute_content_hash( $post_id );
			$stored_hash  = $pages[ $post_id ]['hash'] ?? '';

			if ( $current_hash !== $stored_hash ) {
				$needs_sync[] = $post_id;
			}
		}

		return $needs_sync;
	}

	/**
	 * Mark a page as successfully synced.
	 *
	 * @param int    $post_id      WordPress post ID.
	 * @param string $hash         Content hash at time of sync.
	 * @param string $gee2_page_id Page ID returned by the GEE2 API.
	 * @return void
	 */
	public function mark_page_synced( int $post_id, string $hash, string $gee2_page_id ): void {
		$state = $this->get_state();

		$state['pages'][ $post_id ] = array(
			'hash'       => $hash,
			'gee2PageId' => $gee2_page_id,
			'syncedAt'   => current_time( 'mysql' ),
		);

		$this->save_state( $state );
	}

	/**
	 * Reset all sync state to force a full re-sync.
	 *
	 * @return void
	 */
	public function reset(): void {
		delete_option( self::OPTION_KEY );
	}

	/**
	 * Get the default empty state structure.
	 *
	 * @return array
	 */
	private function default_state(): array {
		return array(
			'pages' => array(),
		);
	}
}

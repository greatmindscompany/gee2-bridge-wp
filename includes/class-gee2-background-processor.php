<?php
class GEE2_Background_Processor {

    const CRON_HOOK = 'gee2_bridge_process_queue';
    const BATCH_SIZE = 5;
    const QUEUE_OPTION = 'gee2_bridge_queue';
    const STATUS_OPTION = 'gee2_bridge_bg_status';

    public function __construct() {
        add_action(self::CRON_HOOK, [$this, 'process_batch']);
    }

    /**
     * Enqueue a sync job for background processing.
     * Splits pages into batches and processes via WP-Cron.
     */
    public function enqueue_sync(string $mode = 'full'): array {
        // Prevent concurrent syncs
        if ($this->is_running()) {
            return ['ok' => false, 'error' => 'A background sync is already running.'];
        }

        $client = GEE2_API_Client::from_settings();
        if (!$client) {
            return ['ok' => false, 'error' => 'GEE2 Bridge is not configured.'];
        }

        $tracker = new GEE2_Sync_Tracker();

        // Get pages to sync
        if ($mode === 'incremental') {
            $page_ids = $tracker->get_pages_needing_sync();
        } else {
            $page_ids = get_posts([
                'post_type' => 'page',
                'post_status' => 'publish',
                'posts_per_page' => -1,
                'fields' => 'ids',
            ]);
        }

        if (empty($page_ids)) {
            return ['ok' => true, 'data' => ['message' => 'No pages need syncing.']];
        }

        // Initiate job on GEE2
        $inventory = new GEE2_Plugin_Inventory();
        $site_info = [
            'siteUrl' => get_site_url(),
            'pluginVersion' => GEE2_BRIDGE_VERSION,
            'wpVersion' => get_bloginfo('version'),
            'phpVersion' => PHP_VERSION,
            'pageCount' => count($page_ids),
            'mode' => $mode,
            'overwrite' => ($mode === 'full'),
        ];

        $init = $client->initiate_sync($site_info);
        if (!$init['ok']) {
            return $init;
        }

        $job_id = $init['data']['jobId'];

        // Build queue
        $queue = [
            'job_id' => $job_id,
            'mode' => $mode,
            'pages' => $page_ids,
            'current_index' => 0,
            'phase' => 'pages', // pages -> site_data -> complete
            'errors' => [],
            'pages_sent' => 0,
            'started_at' => current_time('mysql'),
        ];

        update_option(self::QUEUE_OPTION, $queue);
        update_option(self::STATUS_OPTION, [
            'running' => true,
            'job_id' => $job_id,
            'total_pages' => count($page_ids),
            'pages_sent' => 0,
            'phase' => 'pages',
            'started_at' => current_time('mysql'),
        ]);

        // Schedule immediate processing
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_single_event(time(), self::CRON_HOOK);
        }

        // Spawn the cron to run immediately
        spawn_cron();

        return ['ok' => true, 'data' => ['jobId' => $job_id, 'totalPages' => count($page_ids)]];
    }

    /**
     * Process the next batch of pages from the queue.
     */
    public function process_batch(): void {
        $queue = get_option(self::QUEUE_OPTION);
        if (!$queue || empty($queue['job_id'])) return;

        $client = GEE2_API_Client::from_settings();
        if (!$client) {
            $this->finish_with_error('GEE2 Bridge not configured.');
            return;
        }

        $renderer = new GEE2_Page_Renderer();
        $extractor = new GEE2_Data_Extractor();
        $tracker = new GEE2_Sync_Tracker();
        $streamer = new GEE2_Asset_Streamer($client);

        if ($queue['phase'] === 'pages') {
            $batch = array_slice($queue['pages'], $queue['current_index'], self::BATCH_SIZE);

            foreach ($batch as $post_id) {
                $rendered = $renderer->render_page($post_id);
                $page_data = $extractor->extract_page_data($post_id);

                // Extract and upload assets
                $assets = $streamer->extract_assets($rendered['html'], $rendered['css']);
                $asset_map = [];
                if (!empty($assets)) {
                    $asset_map = $streamer->upload_page_assets($assets);
                    $rendered['html'] = $streamer->rewrite_urls($rendered['html'], $asset_map);
                    $rendered['css'] = $streamer->rewrite_urls($rendered['css'], $asset_map);
                }

                $payload = array_merge($page_data, [
                    'renderedHtml' => $rendered['html'],
                    'renderedCss' => $rendered['css'],
                    'rendererType' => $rendered['rendererType'],
                    'structuredData' => array_merge($page_data['structuredData'] ?? [], [
                        'elementorWidgets' => $rendered['widgetTypes'] ?? [],
                        'hasElementor' => $rendered['rendererType'] === 'elementor',
                    ]),
                    'contentHash' => $tracker->compute_content_hash($post_id),
                    'wpModifiedAt' => get_post_field('post_modified_gmt', $post_id),
                ]);

                $result = $client->send_page($queue['job_id'], $payload);

                if ($result['ok']) {
                    $queue['pages_sent']++;
                    $gee2_id = $result['data']['pageId'] ?? '';
                    $tracker->mark_page_synced($post_id, $payload['contentHash'], $gee2_id);
                } else {
                    $queue['errors'][] = "Page {$post_id}: " . ($result['error'] ?? 'Unknown error');
                }

                $streamer->cleanup();
            }

            $queue['current_index'] += self::BATCH_SIZE;

            // Check if all pages processed
            if ($queue['current_index'] >= count($queue['pages'])) {
                $queue['phase'] = 'site_data';
            }

            // Update status
            update_option(self::STATUS_OPTION, [
                'running' => true,
                'job_id' => $queue['job_id'],
                'total_pages' => count($queue['pages']),
                'pages_sent' => $queue['pages_sent'],
                'phase' => $queue['phase'],
                'started_at' => $queue['started_at'],
            ]);

            update_option(self::QUEUE_OPTION, $queue);

            // Schedule next batch if still in pages phase
            if ($queue['phase'] === 'pages') {
                wp_schedule_single_event(time() + 1, self::CRON_HOOK);
                spawn_cron();
                return;
            }
        }

        if ($queue['phase'] === 'site_data') {
            $site_data = $extractor->extract_site_data();
            $result = $client->send_site_data($queue['job_id'], $site_data);
            if (!$result['ok']) {
                $queue['errors'][] = 'Site data: ' . ($result['error'] ?? 'Unknown error');
            }
            $queue['phase'] = 'complete';
            update_option(self::QUEUE_OPTION, $queue);
        }

        if ($queue['phase'] === 'complete') {
            $result = $client->complete_sync($queue['job_id']);
            if (!$result['ok']) {
                $queue['errors'][] = 'Completion: ' . ($result['error'] ?? 'Unknown error');
            }

            // Save result
            $settings = get_option('gee2_bridge_settings', []);
            $settings['last_sync'] = current_time('mysql');
            $settings['last_job_id'] = $queue['job_id'];
            update_option('gee2_bridge_settings', $settings);

            // Clean up
            update_option(self::STATUS_OPTION, [
                'running' => false,
                'job_id' => $queue['job_id'],
                'total_pages' => count($queue['pages']),
                'pages_sent' => $queue['pages_sent'],
                'phase' => 'done',
                'errors' => $queue['errors'],
                'completed_at' => current_time('mysql'),
                'started_at' => $queue['started_at'],
            ]);
            delete_option(self::QUEUE_OPTION);
        }
    }

    /**
     * Check if a background sync is currently running.
     */
    public function is_running(): bool {
        $status = get_option(self::STATUS_OPTION, []);
        return !empty($status['running']);
    }

    /**
     * Get current background sync status.
     */
    public function get_status(): array {
        return get_option(self::STATUS_OPTION, [
            'running' => false,
            'phase' => 'idle',
        ]);
    }

    /**
     * Cancel a running background sync.
     */
    public function cancel(): void {
        wp_clear_scheduled_hook(self::CRON_HOOK);
        delete_option(self::QUEUE_OPTION);
        update_option(self::STATUS_OPTION, [
            'running' => false,
            'phase' => 'cancelled',
            'cancelled_at' => current_time('mysql'),
        ]);
    }

    private function finish_with_error(string $error): void {
        $queue = get_option(self::QUEUE_OPTION, []);
        update_option(self::STATUS_OPTION, [
            'running' => false,
            'phase' => 'error',
            'error' => $error,
            'completed_at' => current_time('mysql'),
        ]);
        delete_option(self::QUEUE_OPTION);
    }
}

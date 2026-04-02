<?php
if (!defined('WP_CLI') || !WP_CLI) return;

class GEE2_CLI_Commands extends WP_CLI_Command {

    /**
     * Run a sync to GEE2.
     *
     * ## OPTIONS
     *
     * [--mode=<mode>]
     * : Sync mode. 'full' sends all pages, 'incremental' only changed ones.
     * ---
     * default: full
     * options:
     *   - full
     *   - incremental
     * ---
     *
     * ## EXAMPLES
     *
     *     wp gee2 sync
     *     wp gee2 sync --mode=incremental
     *
     * @when after_wp_load
     */
    public function sync($args, $assoc_args) {
        $mode = $assoc_args['mode'] ?? 'full';

        $client = GEE2_API_Client::from_settings();
        if (!$client) {
            WP_CLI::error('GEE2 Bridge is not configured. Run: wp gee2 config set --endpoint=<url> --key=<api_key>');
        }

        // Test connection first
        WP_CLI::log('Testing connection to GEE2...');
        $test = $client->test_connection();
        if (!$test['ok']) {
            WP_CLI::error('Connection failed: ' . ($test['error'] ?? 'Unknown error'));
        }
        WP_CLI::success('Connected to GEE2.');

        // Check for concurrent sync
        if (get_transient('gee2_bridge_sync_in_progress')) {
            WP_CLI::error('A sync is already in progress. Use --force to override.');
        }

        set_transient('gee2_bridge_sync_in_progress', true, 600);

        $bridge = new GEE2_Bridge();
        WP_CLI::log("Starting {$mode} sync...");

        $progress = null;
        $result = $bridge->run_sync($mode);

        delete_transient('gee2_bridge_sync_in_progress');

        if ($result['ok']) {
            $data = $result['data'];
            WP_CLI::success(sprintf(
                'Sync complete. %d/%d pages sent (%s mode). Job ID: %s',
                $data['pagesSent'],
                $data['totalPages'],
                $data['mode'],
                $data['jobId']
            ));

            if (!empty($data['errors'])) {
                WP_CLI::warning('Errors during sync:');
                foreach ($data['errors'] as $error) {
                    WP_CLI::log("  - {$error}");
                }
            }
        } else {
            WP_CLI::error('Sync failed: ' . ($result['error'] ?? 'Unknown error'));
        }
    }

    /**
     * Configure GEE2 Bridge settings.
     *
     * ## OPTIONS
     *
     * <action>
     * : Action to perform: 'set', 'get', or 'test'
     *
     * [--endpoint=<url>]
     * : GEE2 API endpoint URL
     *
     * [--key=<api_key>]
     * : GEE2 API key
     *
     * ## EXAMPLES
     *
     *     wp gee2 config set --endpoint=https://app.growthengine.ai --key=myapikey123
     *     wp gee2 config get
     *     wp gee2 config test
     *
     * @when after_wp_load
     */
    public function config($args, $assoc_args) {
        $action = $args[0] ?? 'get';
        $settings = get_option('gee2_bridge_settings', []);

        switch ($action) {
            case 'set':
                if (isset($assoc_args['endpoint'])) {
                    $settings['endpoint_url'] = esc_url_raw($assoc_args['endpoint']);
                }
                if (isset($assoc_args['key'])) {
                    $security = new GEE2_Security();
                    $security->save_api_key($assoc_args['key']);
                }
                update_option('gee2_bridge_settings', $settings);
                WP_CLI::success('Settings updated.');
                break;

            case 'get':
                WP_CLI::log('Endpoint URL: ' . ($settings['endpoint_url'] ?? '(not set)'));
                $security = new GEE2_Security();
                $key = $security->get_api_key();
                WP_CLI::log('API Key: ' . ($key ? substr($key, 0, 8) . '...' : '(not set)'));
                WP_CLI::log('Last Sync: ' . ($settings['last_sync'] ?? '(never)'));
                WP_CLI::log('Last Job ID: ' . ($settings['last_job_id'] ?? '(none)'));
                break;

            case 'test':
                $client = GEE2_API_Client::from_settings();
                if (!$client) {
                    WP_CLI::error('GEE2 Bridge is not configured.');
                }
                $result = $client->test_connection();
                if ($result['ok']) {
                    WP_CLI::success('Connection successful.');
                } else {
                    WP_CLI::error('Connection failed: ' . ($result['error'] ?? 'Unknown error'));
                }
                break;

            default:
                WP_CLI::error("Unknown action: {$action}. Use 'set', 'get', or 'test'.");
        }
    }

    /**
     * Show sync status and statistics.
     *
     * ## EXAMPLES
     *
     *     wp gee2 status
     *
     * @when after_wp_load
     */
    public function status($args, $assoc_args) {
        $settings = get_option('gee2_bridge_settings', []);
        $tracker = new GEE2_Sync_Tracker();
        $state = $tracker->get_state();

        $pages_tracked = count($state['pages'] ?? []);
        $pages_needing_sync = count($tracker->get_pages_needing_sync());
        $total_pages = wp_count_posts('page')->publish;
        $in_progress = (bool) get_transient('gee2_bridge_sync_in_progress');

        WP_CLI::log('=== GEE2 Bridge Status ===');
        WP_CLI::log('');
        WP_CLI::log('Sync in progress: ' . ($in_progress ? 'Yes' : 'No'));
        WP_CLI::log('Last sync: ' . ($settings['last_sync'] ?? 'Never'));
        WP_CLI::log('Last job ID: ' . ($settings['last_job_id'] ?? 'None'));
        WP_CLI::log('');
        WP_CLI::log("Published pages: {$total_pages}");
        WP_CLI::log("Pages tracked: {$pages_tracked}");
        WP_CLI::log("Pages needing sync: {$pages_needing_sync}");

        if ($pages_needing_sync > 0) {
            WP_CLI::log('');
            WP_CLI::log('Run `wp gee2 sync --mode=incremental` to sync changed pages.');
        }
    }

    /**
     * Reset sync state (forces full re-sync on next run).
     *
     * ## EXAMPLES
     *
     *     wp gee2 reset
     *
     * @when after_wp_load
     */
    public function reset($args, $assoc_args) {
        WP_CLI::confirm('This will reset all sync tracking. Next sync will be a full sync. Continue?');
        $tracker = new GEE2_Sync_Tracker();
        $tracker->reset();
        WP_CLI::success('Sync state reset. Run `wp gee2 sync` for a full sync.');
    }
}

WP_CLI::add_command('gee2', 'GEE2_CLI_Commands');

<?php
class GEE2_Asset_Streamer {
    private GEE2_API_Client $api_client;
    private string $temp_dir;

    public function __construct(GEE2_API_Client $api_client) {
        $this->api_client = $api_client;
        $this->temp_dir = wp_upload_dir()['basedir'] . '/gee2-bridge-temp/';
        wp_mkdir_p($this->temp_dir);
    }

    /**
     * Extract all asset URLs from rendered HTML + CSS
     * Returns array of ['url' => string, 'type' => 'image'|'font'|'css'|'other']
     */
    public function extract_assets(string $html, string $css): array {
        $assets = [];
        $site_url = get_site_url();

        // Images from HTML: <img src="...">, background-image: url(...)
        preg_match_all('/(?:src|data-src)=["\']([^"\']+\.(?:jpg|jpeg|png|gif|webp|svg|avif))/i', $html, $img_matches);
        foreach ($img_matches[1] as $url) {
            $url = $this->resolve_url($url, $site_url);
            if ($url) $assets[] = ['url' => $url, 'type' => 'image'];
        }

        // Background images from HTML inline styles and CSS
        $combined = $html . "\n" . $css;
        preg_match_all('/url\s*\(\s*["\']?([^"\')\s]+\.(?:jpg|jpeg|png|gif|webp|svg|avif|woff2?|ttf|eot|otf))["\']?\s*\)/i', $combined, $bg_matches);
        foreach ($bg_matches[1] as $url) {
            $url = $this->resolve_url($url, $site_url);
            if (!$url) continue;
            $type = preg_match('/\.(woff2?|ttf|eot|otf)$/i', $url) ? 'font' : 'image';
            $assets[] = ['url' => $url, 'type' => $type];
        }

        // <source srcset="...">
        preg_match_all('/srcset=["\']([^"\']+)/i', $html, $srcset_matches);
        foreach ($srcset_matches[1] as $srcset) {
            foreach (explode(',', $srcset) as $entry) {
                $parts = preg_split('/\s+/', trim($entry));
                if (!empty($parts[0])) {
                    $url = $this->resolve_url($parts[0], $site_url);
                    if ($url) $assets[] = ['url' => $url, 'type' => 'image'];
                }
            }
        }

        // Deduplicate by URL
        $seen = [];
        $unique = [];
        foreach ($assets as $asset) {
            if (!isset($seen[$asset['url']])) {
                $seen[$asset['url']] = true;
                $unique[] = $asset;
            }
        }

        return $unique;
    }

    /**
     * Upload all assets for a page to GEE2 /api/media
     * Returns Map of original_url => gee2_media_url
     */
    public function upload_page_assets(array $assets): array {
        $asset_map = [];

        foreach ($assets as $asset) {
            $url = $asset['url'];

            // Download to temp dir
            $local_path = $this->download_asset($url);
            if (!$local_path) continue;

            // Upload to GEE2
            $result = $this->api_client->send_asset($local_path, $url);
            if ($result['ok'] && !empty($result['data']['doc']['url'])) {
                $asset_map[$url] = $result['data']['doc']['url'];
            }

            // Clean up temp file
            @unlink($local_path);
        }

        return $asset_map;
    }

    /**
     * Rewrite asset URLs in HTML and CSS using the upload map
     */
    public function rewrite_urls(string $content, array $asset_map): string {
        // Sort by URL length descending to avoid partial replacements
        uksort($asset_map, function($a, $b) { return strlen($b) - strlen($a); });

        foreach ($asset_map as $original => $replacement) {
            $content = str_replace($original, $replacement, $content);
        }

        return $content;
    }

    /**
     * Download an asset to the temp directory
     */
    private function download_asset(string $url): ?string {
        $response = wp_remote_get($url, [
            'timeout' => 30,
            'sslverify' => false,
        ]);

        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }

        $body = wp_remote_retrieve_body($response);
        if (empty($body)) return null;

        $filename = sanitize_file_name(basename(parse_url($url, PHP_URL_PATH) ?: 'asset'));
        if (!$filename) $filename = 'asset-' . md5($url);

        $local_path = $this->temp_dir . uniqid('gee2_') . '_' . $filename;
        file_put_contents($local_path, $body);

        return $local_path;
    }

    /**
     * Resolve a potentially relative URL to absolute
     */
    private function resolve_url(string $url, string $base): ?string {
        $url = trim($url);
        if (empty($url) || strpos($url, 'data:') === 0) return null;

        if (strpos($url, '//') === 0) {
            return 'https:' . $url;
        }

        if (strpos($url, 'http') !== 0) {
            return rtrim($base, '/') . '/' . ltrim($url, '/');
        }

        return $url;
    }

    /**
     * Clean up temp directory
     */
    public function cleanup(): void {
        $files = glob($this->temp_dir . 'gee2_*');
        if ($files) {
            foreach ($files as $file) {
                @unlink($file);
            }
        }
    }
}

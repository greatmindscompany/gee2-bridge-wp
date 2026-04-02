<?php
/**
 * HTTP client for the GEE2 API.
 *
 * Handles all outbound communication with the GEE2 platform,
 * including sync initiation, page/data upload, and status polling.
 *
 * @package GEE2_Bridge
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class GEE2_API_Client
 *
 * Wraps WordPress HTTP functions with GEE2-specific endpoints and auth.
 */
class GEE2_API_Client {

	/**
	 * Base URL of the GEE2 API (no trailing slash).
	 *
	 * @var string
	 */
	private string $endpoint_url;

	/**
	 * Plain-text API key.
	 *
	 * @var string
	 */
	private string $api_key;

	/**
	 * Request timeout in seconds.
	 *
	 * @var int
	 */
	private const TIMEOUT = 30;

	/**
	 * Constructor.
	 *
	 * @param string $endpoint_url Base URL of the GEE2 API.
	 * @param string $api_key      Plain-text API key.
	 */
	public function __construct( string $endpoint_url, string $api_key ) {
		$this->endpoint_url = rtrim( $endpoint_url, '/' );
		$this->api_key      = $api_key;
	}

	/**
	 * Factory: create an instance from stored WordPress options.
	 *
	 * @return self|null Null when settings are missing or incomplete.
	 */
	public static function from_settings(): ?self {
		$settings = get_option( 'gee2_bridge_settings', array() );

		$endpoint_url = $settings['endpoint_url'] ?? '';

		// Decrypt the API key if the security class is available.
		$security = new GEE2_Security();
		$api_key  = $security->get_api_key();

		if ( empty( $endpoint_url ) || empty( $api_key ) ) {
			return null;
		}

		return new self( $endpoint_url, $api_key );
	}

	/**
	 * Test the connection to the GEE2 API.
	 *
	 * @return array{ok: bool, data: mixed, error: string|null}
	 */
	public function test_connection(): array {
		$response = wp_remote_get(
			$this->endpoint_url . '/api/health',
			array(
				'timeout' => self::TIMEOUT,
				'headers' => $this->get_headers(),
			)
		);

		return $this->parse_response( $response );
	}

	/**
	 * Initiate a sync job on the GEE2 platform.
	 *
	 * @param array $site_info Basic site information for the job.
	 * @return array{ok: bool, data: mixed, error: string|null}
	 */
	public function initiate_sync( array $site_info ): array {
		$response = wp_remote_post(
			$this->endpoint_url . '/api/import/wordpress-live',
			array(
				'timeout' => self::TIMEOUT,
				'headers' => $this->get_headers( true ),
				'body'    => wp_json_encode( $site_info ),
			)
		);

		return $this->parse_response( $response );
	}

	/**
	 * Send a rendered page to the GEE2 platform.
	 *
	 * @param string $job_id       Sync job ID.
	 * @param array  $page_payload Page HTML, CSS, and metadata.
	 * @return array{ok: bool, data: mixed, error: string|null}
	 */
	public function send_page( string $job_id, array $page_payload ): array {
		$response = wp_remote_post(
			$this->endpoint_url . '/api/import/wordpress-live/' . rawurlencode( $job_id ) . '/pages',
			array(
				'timeout' => self::TIMEOUT,
				'headers' => $this->get_headers( true ),
				'body'    => wp_json_encode( $page_payload ),
			)
		);

		return $this->parse_response( $response );
	}

	/**
	 * Send site-wide data (menus, design tokens, plugin list, etc.).
	 *
	 * @param string $job_id    Sync job ID.
	 * @param array  $site_data Structured site data from GEE2_Data_Extractor.
	 * @return array{ok: bool, data: mixed, error: string|null}
	 */
	public function send_site_data( string $job_id, array $site_data ): array {
		$response = wp_remote_post(
			$this->endpoint_url . '/api/import/wordpress-live/' . rawurlencode( $job_id ) . '/site',
			array(
				'timeout' => self::TIMEOUT,
				'headers' => $this->get_headers( true ),
				'body'    => wp_json_encode( $site_data ),
			)
		);

		return $this->parse_response( $response );
	}

	/**
	 * Upload a media asset to the GEE2 platform.
	 *
	 * @param string $file_path    Absolute local file path.
	 * @param string $original_url Original URL of the asset on the WordPress site.
	 * @return array{ok: bool, data: mixed, error: string|null}
	 */
	public function send_asset( string $file_path, string $original_url ): array {
		if ( ! file_exists( $file_path ) || ! is_readable( $file_path ) ) {
			return array(
				'ok'    => false,
				'data'  => null,
				'error' => 'File not found or not readable: ' . $file_path,
			);
		}

		$boundary = wp_generate_password( 24, false );
		$filename = basename( $file_path );
		$mimetype = mime_content_type( $file_path ) ?: 'application/octet-stream';

		// Build multipart body manually.
		$body  = '';
		$body .= '--' . $boundary . "\r\n";
		$body .= 'Content-Disposition: form-data; name="originalUrl"' . "\r\n\r\n";
		$body .= $original_url . "\r\n";
		$body .= '--' . $boundary . "\r\n";
		$body .= 'Content-Disposition: form-data; name="file"; filename="' . $filename . '"' . "\r\n";
		$body .= 'Content-Type: ' . $mimetype . "\r\n\r\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$body .= file_get_contents( $file_path ) . "\r\n";
		$body .= '--' . $boundary . '--' . "\r\n";

		$headers                 = $this->get_headers( false );
		$headers['Content-Type'] = 'multipart/form-data; boundary=' . $boundary;

		$response = wp_remote_post(
			$this->endpoint_url . '/api/media',
			array(
				'timeout' => self::TIMEOUT,
				'headers' => $headers,
				'body'    => $body,
			)
		);

		return $this->parse_response( $response );
	}

	/**
	 * Mark a sync job as complete.
	 *
	 * @param string $job_id Sync job ID.
	 * @return array{ok: bool, data: mixed, error: string|null}
	 */
	public function complete_sync( string $job_id ): array {
		$response = wp_remote_post(
			$this->endpoint_url . '/api/import/wordpress-live/' . rawurlencode( $job_id ) . '/complete',
			array(
				'timeout' => self::TIMEOUT,
				'headers' => $this->get_headers( true ),
				'body'    => wp_json_encode( array( 'jobId' => $job_id ) ),
			)
		);

		return $this->parse_response( $response );
	}

	/**
	 * Get the current status of a sync job.
	 *
	 * @param string $job_id Sync job ID.
	 * @return array{ok: bool, data: mixed, error: string|null}
	 */
	public function get_sync_status( string $job_id ): array {
		$response = wp_remote_get(
			add_query_arg( 'jobId', $job_id, $this->endpoint_url . '/api/import/wordpress-live' ),
			array(
				'timeout' => self::TIMEOUT,
				'headers' => $this->get_headers(),
			)
		);

		return $this->parse_response( $response );
	}

	/**
	 * Build common request headers.
	 *
	 * @param bool $json Whether to include JSON content-type header.
	 * @return array<string, string>
	 */
	private function get_headers( bool $json = false ): array {
		$headers = array(
			'Authorization' => 'Bearer gee2_bridge_' . $this->api_key,
			'Accept'        => 'application/json',
			'User-Agent'    => 'GEE2-Bridge/' . GEE2_BRIDGE_VERSION,
		);

		if ( $json ) {
			$headers['Content-Type'] = 'application/json; charset=utf-8';
		}

		return $headers;
	}

	/**
	 * Parse a WordPress HTTP API response into a standardized result.
	 *
	 * @param array|\WP_Error $response The raw response from wp_remote_*.
	 * @return array{ok: bool, data: mixed, error: string|null}
	 */
	private function parse_response( $response ): array {
		if ( is_wp_error( $response ) ) {
			return array(
				'ok'    => false,
				'data'  => null,
				'error' => $response->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( $code >= 200 && $code < 300 ) {
			return array(
				'ok'    => true,
				'data'  => $data,
				'error' => null,
			);
		}

		$error_message = $data['error'] ?? $data['message'] ?? wp_remote_retrieve_response_message( $response );

		return array(
			'ok'    => false,
			'data'  => $data,
			'error' => sprintf( 'HTTP %d: %s', $code, $error_message ),
		);
	}
}

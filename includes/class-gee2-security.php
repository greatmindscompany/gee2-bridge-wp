<?php
/**
 * Security helper — handles API key encryption and decryption.
 *
 * Uses AES-256-CBC with wp_salt('auth') as the encryption key to
 * protect the API key at rest in wp_options.
 *
 * @package GEE2_Bridge
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class GEE2_Security
 *
 * Encrypts and decrypts the GEE2 API key using WordPress salts.
 */
class GEE2_Security {

	/**
	 * OpenSSL cipher method.
	 *
	 * @var string
	 */
	private const CIPHER = 'aes-256-cbc';

	/**
	 * Encrypt a plain-text API key.
	 *
	 * @param string $key Plain-text API key.
	 * @return string Base64-encoded string containing IV + ciphertext.
	 */
	public function encrypt_key( string $key ): string {
		if ( empty( $key ) ) {
			return '';
		}

		$encryption_key = $this->get_encryption_key();
		$iv_length      = openssl_cipher_iv_length( self::CIPHER );
		$iv             = openssl_random_pseudo_bytes( $iv_length );

		$encrypted = openssl_encrypt( $key, self::CIPHER, $encryption_key, OPENSSL_RAW_DATA, $iv );

		if ( false === $encrypted ) {
			return '';
		}

		// Prepend IV to ciphertext so we can extract it on decryption.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return base64_encode( $iv . $encrypted );
	}

	/**
	 * Decrypt an encrypted API key.
	 *
	 * @param string $encrypted Base64-encoded IV + ciphertext.
	 * @return string Plain-text API key, or empty string on failure.
	 */
	public function decrypt_key( string $encrypted ): string {
		if ( empty( $encrypted ) ) {
			return '';
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$data = base64_decode( $encrypted, true );

		if ( false === $data ) {
			return '';
		}

		$encryption_key = $this->get_encryption_key();
		$iv_length      = openssl_cipher_iv_length( self::CIPHER );

		if ( strlen( $data ) <= $iv_length ) {
			return '';
		}

		$iv         = substr( $data, 0, $iv_length );
		$ciphertext = substr( $data, $iv_length );

		$decrypted = openssl_decrypt( $ciphertext, self::CIPHER, $encryption_key, OPENSSL_RAW_DATA, $iv );

		if ( false === $decrypted ) {
			return '';
		}

		return $decrypted;
	}

	/**
	 * Get the decrypted API key from plugin settings.
	 *
	 * @return string Plain-text API key.
	 */
	public function get_api_key(): string {
		$settings      = get_option( 'gee2_bridge_settings', array() );
		$encrypted_key = $settings['api_key'] ?? '';

		return $this->decrypt_key( $encrypted_key );
	}

	/**
	 * Encrypt and save an API key to plugin settings.
	 *
	 * @param string $key Plain-text API key.
	 * @return void
	 */
	public function save_api_key( string $key ): void {
		$settings           = get_option( 'gee2_bridge_settings', array() );
		$settings['api_key'] = $this->encrypt_key( $key );
		update_option( 'gee2_bridge_settings', $settings );
	}

	/**
	 * Derive the encryption key from WordPress auth salt.
	 *
	 * Uses SHA-256 to produce a consistent 32-byte key from the salt.
	 *
	 * @return string 32-byte binary key.
	 */
	private function get_encryption_key(): string {
		return hash( 'sha256', wp_salt( 'auth' ), true );
	}
}

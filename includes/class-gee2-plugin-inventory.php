<?php
/**
 * Plugin inventory — enumerates installed plugins and maps capabilities.
 *
 * Provides a list of all plugins with active status and maps known plugin
 * slugs to GEE2 capability categories for migration planning.
 *
 * @package GEE2_Bridge
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class GEE2_Plugin_Inventory
 *
 * Catalogues installed WordPress plugins and maps them to capability hints.
 */
class GEE2_Plugin_Inventory {

	/**
	 * Mapping of known plugin slug patterns to capability categories.
	 *
	 * @var array<string, string>
	 */
	private const CAPABILITY_MAP = array(
		'woocommerce'                      => 'commerce',
		'simply-schedule-appointments'     => 'booking',
		'metform'                          => 'forms',
		'contact-form-7'                   => 'forms',
		'wpforms-lite'                     => 'forms',
		'wpforms'                          => 'forms',
		'sitepress-multilingual-cms'       => 'multilingual',
		'wpml-string-translation'          => 'multilingual',
		'wpml-translation-management'      => 'multilingual',
	);

	/**
	 * Prefix patterns mapped to capability categories.
	 *
	 * @var array<string, string>
	 */
	private const PREFIX_MAP = array(
		'trustindex' => 'reviews',
	);

	/**
	 * Get the full plugin inventory.
	 *
	 * Returns an array of all installed plugins with their active status.
	 *
	 * @return array[] Each entry: {slug, name, version, active, description}.
	 */
	public function get_inventory(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$all_plugins    = get_plugins();
		$active_plugins = get_option( 'active_plugins', array() );
		$inventory      = array();

		foreach ( $all_plugins as $plugin_file => $plugin_data ) {
			$slug = $this->extract_slug( $plugin_file );

			$inventory[] = array(
				'slug'        => $slug,
				'file'        => $plugin_file,
				'name'        => $plugin_data['Name'] ?? '',
				'version'     => $plugin_data['Version'] ?? '',
				'active'      => in_array( $plugin_file, $active_plugins, true ),
				'description' => $plugin_data['Description'] ?? '',
			);
		}

		return $inventory;
	}

	/**
	 * Get capability hints for all installed plugins.
	 *
	 * Maps known plugin slugs to functional categories that inform
	 * the GEE2 migration engine about required capabilities.
	 *
	 * @return array<string, string> Plugin slug => capability category.
	 */
	public function get_capability_hints(): array {
		$inventory = $this->get_inventory();
		$hints     = array();

		foreach ( $inventory as $plugin ) {
			if ( ! $plugin['active'] ) {
				continue;
			}

			$slug = $plugin['slug'];

			// Exact match first.
			if ( isset( self::CAPABILITY_MAP[ $slug ] ) ) {
				$hints[ $slug ] = self::CAPABILITY_MAP[ $slug ];
				continue;
			}

			// Prefix match.
			$matched = false;
			foreach ( self::PREFIX_MAP as $prefix => $capability ) {
				if ( str_starts_with( $slug, $prefix ) ) {
					$hints[ $slug ] = $capability;
					$matched        = true;
					break;
				}
			}

			if ( ! $matched ) {
				$hints[ $slug ] = 'unknown';
			}
		}

		return $hints;
	}

	/**
	 * Extract the plugin slug from its file path.
	 *
	 * @param string $plugin_file Plugin file path (e.g., 'plugin-dir/plugin.php').
	 * @return string Plugin slug (directory name or filename without extension).
	 */
	private function extract_slug( string $plugin_file ): string {
		if ( str_contains( $plugin_file, '/' ) ) {
			return dirname( $plugin_file );
		}

		// Single-file plugin (no directory).
		return pathinfo( $plugin_file, PATHINFO_FILENAME );
	}
}

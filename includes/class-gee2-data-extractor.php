<?php
/**
 * Data extractor — pulls structured site and page metadata from WordPress.
 *
 * Extracts navigation menus, design tokens, SEO metadata, plugin inventory,
 * and form definitions to send to the GEE2 platform.
 *
 * @package GEE2_Bridge
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class GEE2_Data_Extractor
 *
 * Gathers structured data about the WordPress site for migration.
 */
class GEE2_Data_Extractor {

	/**
	 * Extract comprehensive site-wide data.
	 *
	 * @return array Full site data payload.
	 */
	public function extract_site_data(): array {
		$plugin_inventory = new GEE2_Plugin_Inventory();

		return array(
			'siteTitle'   => get_bloginfo( 'name' ),
			'siteTagline' => get_bloginfo( 'description' ),
			'siteUrl'     => get_site_url(),
			'navMenus'    => $this->extract_nav_menus(),
			'designTokens' => $this->extract_design_tokens(),
			'plugins'     => $plugin_inventory->get_inventory(),
			'forms'       => $this->extract_forms(),
		);
	}

	/**
	 * Extract per-page metadata.
	 *
	 * @param int $post_id WordPress post ID.
	 * @return array Page metadata payload.
	 */
	public function extract_page_data( int $post_id ): array {
		$post = get_post( $post_id );

		if ( ! $post ) {
			return array();
		}

		return array(
			'wpPostId'      => $post_id,
			'slug'          => $post->post_name,
			'title'         => get_the_title( $post_id ),
			'seo'           => $this->extract_seo_data( $post_id ),
			'featuredImage'  => get_the_post_thumbnail_url( $post_id, 'full' ) ?: null,
			'template'      => get_page_template_slug( $post_id ) ?: 'default',
			'isFrontPage'   => $this->is_front_page( $post_id ),
		);
	}

	/**
	 * Extract all registered navigation menus and their items.
	 *
	 * @return array[] Array of menu objects with name, slug, and items.
	 */
	private function extract_nav_menus(): array {
		$menus  = wp_get_nav_menus();
		$result = array();

		if ( empty( $menus ) ) {
			return $result;
		}

		foreach ( $menus as $menu ) {
			$items     = wp_get_nav_menu_items( $menu->term_id );
			$menu_data = array(
				'name'  => $menu->name,
				'slug'  => $menu->slug,
				'items' => array(),
			);

			if ( is_array( $items ) ) {
				foreach ( $items as $item ) {
					$menu_data['items'][] = array(
						'label'    => $item->title,
						'url'      => $item->url,
						'target'   => $item->target ?: '_self',
						'parentId' => (int) $item->menu_item_parent,
						'order'    => (int) $item->menu_order,
					);
				}
			}

			$result[] = $menu_data;
		}

		return $result;
	}

	/**
	 * Extract design tokens from Elementor kit if available.
	 *
	 * Reads global colors and typography settings from the active Elementor kit.
	 *
	 * @return array Design tokens (colors, typography) or empty array.
	 */
	private function extract_design_tokens(): array {
		if ( ! did_action( 'elementor/loaded' ) || ! class_exists( '\Elementor\Plugin' ) ) {
			return array(
				'colors'     => array(),
				'typography' => array(),
			);
		}

		$tokens = array(
			'colors'     => array(),
			'typography' => array(),
		);

		try {
			$kit = \Elementor\Plugin::$instance->kits_manager->get_active_kit_for_frontend();

			if ( ! $kit || is_wp_error( $kit ) ) {
				return $tokens;
			}

			// Extract system colors.
			$system_colors = $kit->get_settings( 'system_colors' );
			if ( is_array( $system_colors ) ) {
				foreach ( $system_colors as $color ) {
					$tokens['colors'][] = array(
						'id'    => $color['_id'] ?? '',
						'title' => $color['title'] ?? '',
						'color' => $color['color'] ?? '',
					);
				}
			}

			// Extract custom colors.
			$custom_colors = $kit->get_settings( 'custom_colors' );
			if ( is_array( $custom_colors ) ) {
				foreach ( $custom_colors as $color ) {
					$tokens['colors'][] = array(
						'id'    => $color['_id'] ?? '',
						'title' => $color['title'] ?? '',
						'color' => $color['color'] ?? '',
					);
				}
			}

			// Extract system typography.
			$system_typography = $kit->get_settings( 'system_typography' );
			if ( is_array( $system_typography ) ) {
				foreach ( $system_typography as $typo ) {
					$tokens['typography'][] = array(
						'id'             => $typo['_id'] ?? '',
						'title'          => $typo['title'] ?? '',
						'fontFamily'     => $typo['typography_font_family'] ?? '',
						'fontSize'       => $typo['typography_font_size'] ?? '',
						'fontWeight'     => $typo['typography_font_weight'] ?? '',
						'lineHeight'     => $typo['typography_line_height'] ?? '',
						'letterSpacing'  => $typo['typography_letter_spacing'] ?? '',
					);
				}
			}

			// Extract custom typography.
			$custom_typography = $kit->get_settings( 'custom_typography' );
			if ( is_array( $custom_typography ) ) {
				foreach ( $custom_typography as $typo ) {
					$tokens['typography'][] = array(
						'id'             => $typo['_id'] ?? '',
						'title'          => $typo['title'] ?? '',
						'fontFamily'     => $typo['typography_font_family'] ?? '',
						'fontSize'       => $typo['typography_font_size'] ?? '',
						'fontWeight'     => $typo['typography_font_weight'] ?? '',
						'lineHeight'     => $typo['typography_line_height'] ?? '',
						'letterSpacing'  => $typo['typography_letter_spacing'] ?? '',
					);
				}
			}
		} catch ( \Throwable $e ) {
			// Elementor may not be fully initialized; return what we have.
			return $tokens;
		}

		return $tokens;
	}

	/**
	 * Extract SEO metadata for a page.
	 *
	 * Checks RankMath, Yoast, then falls back to post title and excerpt.
	 *
	 * @param int $post_id WordPress post ID.
	 * @return array{title: string, description: string, source: string}
	 */
	private function extract_seo_data( int $post_id ): array {
		// Check RankMath first.
		$rm_title = get_post_meta( $post_id, 'rank_math_title', true );
		$rm_desc  = get_post_meta( $post_id, 'rank_math_description', true );

		if ( ! empty( $rm_title ) || ! empty( $rm_desc ) ) {
			return array(
				'title'       => $rm_title ?: get_the_title( $post_id ),
				'description' => $rm_desc ?: '',
				'source'      => 'rankmath',
			);
		}

		// Check Yoast.
		$yoast_title = get_post_meta( $post_id, '_yoast_wpseo_title', true );
		$yoast_desc  = get_post_meta( $post_id, '_yoast_wpseo_metadesc', true );

		if ( ! empty( $yoast_title ) || ! empty( $yoast_desc ) ) {
			return array(
				'title'       => $yoast_title ?: get_the_title( $post_id ),
				'description' => $yoast_desc ?: '',
				'source'      => 'yoast',
			);
		}

		// Fallback to post title and excerpt.
		return array(
			'title'       => get_the_title( $post_id ),
			'description' => get_the_excerpt( $post_id ) ?: '',
			'source'      => 'fallback',
		);
	}

	/**
	 * Check if a post is the static front page.
	 *
	 * @param int $post_id WordPress post ID.
	 * @return bool
	 */
	private function is_front_page( int $post_id ): bool {
		return 'page' === get_option( 'show_on_front' )
			&& $post_id === (int) get_option( 'page_on_front' );
	}

	/**
	 * Extract form data from supported form plugins.
	 *
	 * Currently supports MetForm.
	 *
	 * @return array[] Array of form definitions.
	 */
	private function extract_forms(): array {
		$forms = array();

		// MetForm detection.
		$metform_posts = get_posts(
			array(
				'post_type'      => 'metform-form',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
			)
		);

		if ( ! empty( $metform_posts ) ) {
			foreach ( $metform_posts as $form_post ) {
				$form_data = array(
					'id'     => $form_post->ID,
					'title'  => $form_post->post_title,
					'slug'   => $form_post->post_name,
					'source' => 'metform',
					'fields' => array(),
				);

				// MetForm stores field config in post content as Elementor data.
				$elementor_data = get_post_meta( $form_post->ID, '_elementor_data', true );

				if ( ! empty( $elementor_data ) ) {
					$decoded = json_decode( $elementor_data, true );
					if ( is_array( $decoded ) ) {
						$form_data['fields'] = $this->extract_metform_fields( $decoded );
					}
				}

				$forms[] = $form_data;
			}
		}

		return $forms;
	}

	/**
	 * Recursively extract MetForm field definitions from Elementor data.
	 *
	 * @param array $elements Elementor elements tree.
	 * @return array[] Extracted field definitions.
	 */
	private function extract_metform_fields( array $elements ): array {
		$fields = array();

		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}

			// MetForm widget types start with 'mf-'.
			if ( ! empty( $element['widgetType'] ) && str_starts_with( $element['widgetType'], 'mf-' ) ) {
				$settings = $element['settings'] ?? array();
				$fields[] = array(
					'type'        => $element['widgetType'],
					'name'        => $settings['mf_input_name'] ?? '',
					'label'       => $settings['mf_input_label'] ?? '',
					'placeholder' => $settings['mf_input_placeholder'] ?? '',
					'required'    => ! empty( $settings['mf_input_required'] ) && 'yes' === $settings['mf_input_required'],
				);
			}

			if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$fields = array_merge( $fields, $this->extract_metform_fields( $element['elements'] ) );
			}
		}

		return $fields;
	}
}

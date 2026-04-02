<?php
/**
 * Page renderer — captures HTML and CSS from WordPress pages.
 *
 * Supports both Elementor-built pages and standard WordPress content,
 * producing self-contained HTML + CSS for each page.
 *
 * @package GEE2_Bridge
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class GEE2_Page_Renderer
 *
 * Renders a WordPress page to HTML + CSS, auto-detecting the page builder.
 */
class GEE2_Page_Renderer {

	/**
	 * Render a page and return its HTML, CSS, renderer type, and widget inventory.
	 *
	 * @param int $post_id WordPress post ID.
	 * @return array{html: string, css: string, rendererType: string, widgetTypes: string[]}
	 */
	public function render_page( int $post_id ): array {
		if ( $this->is_elementor_page( $post_id ) ) {
			return $this->render_elementor_page( $post_id );
		}

		return $this->render_standard_page( $post_id );
	}

	/**
	 * Check whether a page is built with Elementor.
	 *
	 * @param int $post_id WordPress post ID.
	 * @return bool
	 */
	private function is_elementor_page( int $post_id ): bool {
		if ( ! did_action( 'elementor/loaded' ) ) {
			return false;
		}

		$edit_mode = get_post_meta( $post_id, '_elementor_edit_mode', true );

		return 'builder' === $edit_mode;
	}

	/**
	 * Render an Elementor page.
	 *
	 * @param int $post_id WordPress post ID.
	 * @return array{html: string, css: string, rendererType: string, widgetTypes: string[]}
	 */
	private function render_elementor_page( int $post_id ): array {
		$html = '';
		$css  = '';

		// Get rendered HTML from Elementor.
		if ( class_exists( '\Elementor\Plugin' ) ) {
			$html = \Elementor\Plugin::$instance->frontend->get_builder_content( $post_id, true );
		}

		// Collect CSS.
		$css = $this->get_elementor_css( $post_id );

		// Extract widget types from Elementor data.
		$widget_types = $this->extract_elementor_widget_types( $post_id );

		return array(
			'html'         => $html,
			'css'          => $css,
			'rendererType' => 'elementor',
			'widgetTypes'  => $widget_types,
		);
	}

	/**
	 * Get compiled CSS for an Elementor page (page CSS + global CSS).
	 *
	 * @param int $post_id WordPress post ID.
	 * @return string Combined CSS content.
	 */
	private function get_elementor_css( int $post_id ): string {
		$css_parts = array();

		// Global CSS.
		if ( class_exists( '\Elementor\Core\Files\CSS\Global_CSS' ) ) {
			$global_css = new \Elementor\Core\Files\CSS\Global_CSS( 'global.css' );
			$global_css->enqueue();

			$global_css_path = $global_css->get_path();
			if ( ! empty( $global_css_path ) && file_exists( $global_css_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$css_parts[] = file_get_contents( $global_css_path );
			}
		}

		// Page-specific CSS.
		if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
			$post_css = new \Elementor\Core\Files\CSS\Post( $post_id );
			$post_css->enqueue();

			$post_css_path = $post_css->get_path();
			if ( ! empty( $post_css_path ) && file_exists( $post_css_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$css_parts[] = file_get_contents( $post_css_path );
			}
		}

		return implode( "\n", $css_parts );
	}

	/**
	 * Extract Elementor widget types used on a page.
	 *
	 * Walks the Elementor JSON data tree and collects all `widgetType` values.
	 *
	 * @param int $post_id WordPress post ID.
	 * @return string[] Unique widget type slugs.
	 */
	private function extract_elementor_widget_types( int $post_id ): array {
		$raw_data = get_post_meta( $post_id, '_elementor_data', true );

		if ( empty( $raw_data ) ) {
			return array();
		}

		$data = json_decode( $raw_data, true );

		if ( ! is_array( $data ) ) {
			return array();
		}

		$widget_types = array();
		$this->walk_elementor_tree( $data, $widget_types );

		return array_values( array_unique( $widget_types ) );
	}

	/**
	 * Recursively walk the Elementor data tree and collect widget types.
	 *
	 * @param array    $elements    Elementor elements array.
	 * @param string[] $widget_types Collected widget types (passed by reference).
	 * @return void
	 */
	private function walk_elementor_tree( array $elements, array &$widget_types ): void {
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}

			if ( ! empty( $element['widgetType'] ) ) {
				$widget_types[] = $element['widgetType'];
			}

			if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$this->walk_elementor_tree( $element['elements'], $widget_types );
			}
		}
	}

	/**
	 * Render a standard (non-Elementor) WordPress page.
	 *
	 * @param int $post_id WordPress post ID.
	 * @return array{html: string, css: string, rendererType: string, widgetTypes: string[]}
	 */
	private function render_standard_page( int $post_id ): array {
		$post = get_post( $post_id );

		if ( ! $post ) {
			return array(
				'html'         => '',
				'css'          => '',
				'rendererType' => 'wp-core',
				'widgetTypes'  => array(),
			);
		}

		// Set up post data for template tags and filters.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$GLOBALS['post'] = $post;
		setup_postdata( $post );

		// Apply content filters to get final HTML.
		$html = apply_filters( 'the_content', $post->post_content );

		wp_reset_postdata();

		// Get the active theme's stylesheet URL.
		$css = sprintf(
			'/* Theme stylesheet: %s */' . "\n" . '@import url("%s");',
			get_stylesheet(),
			esc_url( get_stylesheet_uri() )
		);

		return array(
			'html'         => $html,
			'css'          => $css,
			'rendererType' => 'wp-core',
			'widgetTypes'  => array(),
		);
	}
}

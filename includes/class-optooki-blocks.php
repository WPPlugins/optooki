<?php
/**
 * Blocks for the block editor, and widgets for Elementor.
 *
 * Same output as the shortcodes: the "Manage cookies" button and the cookie list, which the
 * banner fills in the visitor's language. No build step: the editor script uses the wp.*
 * globals.
 *
 * @package Optooki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Blocks and page builder widgets.
 */
final class Optooki_Blocks {

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register_blocks' ) );
		add_action( 'elementor/widgets/register', array( __CLASS__, 'register_elementor' ) );
		add_action( 'elementor/elements/categories_registered', array( __CLASS__, 'elementor_category' ) );
	}

	/**
	 * Names of the categories of the catalog, for the editor preview.
	 *
	 * @return array<string, string>
	 */
	public static function category_names(): array {
		return array(
			'necessary'   => __( 'Necessary', 'optooki' ),
			'preferences' => __( 'Preferences', 'optooki' ),
			'analytics'   => __( 'Analytics', 'optooki' ),
			'marketing'   => __( 'Marketing', 'optooki' ),
		);
	}

	/**
	 * Registers the editor script and the two blocks.
	 */
	public static function register_blocks(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		wp_register_script(
			'optooki-blocks',
			OPTOOKI_URL . 'assets/blocks.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n' ),
			OPTOOKI_VERSION,
			true
		);
		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'optooki-blocks', 'optooki' );
		}
		$services = array();
		foreach ( (array) ( Optooki_Remote::data()['services'] ?? array() ) as $service ) {
			$services[] = array(
				'id'       => (string) $service['id'],
				'name'     => (string) $service['name'],
				'category' => (string) $service['category'],
			);
		}
		wp_add_inline_script(
			'optooki-blocks',
			'window.optookiBlocks = ' . wp_json_encode(
				array(
					'services'   => $services,
					'categories' => self::category_names(),
				)
			) . ';',
			'before'
		);
		register_block_type( OPTOOKI_DIR . 'blocks/preferences-button', array( 'render_callback' => array( __CLASS__, 'render_button' ) ) );
		register_block_type( OPTOOKI_DIR . 'blocks/cookie-list', array( 'render_callback' => array( __CLASS__, 'render_list' ) ) );
	}

	/**
	 * Front end of the "Manage cookies button" block.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	public static function render_button( $attributes ): string {
		$attributes = is_array( $attributes ) ? $attributes : array();
		$label      = trim( wp_strip_all_tags( (string) ( $attributes['label'] ?? '' ) ) );
		$align      = in_array( $attributes['textAlign'] ?? '', array( 'left', 'center', 'right' ), true ) ? (string) $attributes['textAlign'] : '';
		$wrapper    = function_exists( 'get_block_wrapper_attributes' )
			? get_block_wrapper_attributes( array( 'class' => 'optooki-preferences wp-element-button' ) )
			: 'class="optooki-preferences wp-element-button"';
		return sprintf(
			'<div class="optooki-preferences-block"%s><button type="button" %s data-cm-open>%s</button></div>',
			'' !== $align ? ' style="text-align:' . esc_attr( $align ) . '"' : '',
			$wrapper, // Escaped by WordPress.
			esc_html( '' !== $label ? $label : __( 'Manage cookies', 'optooki' ) )
		);
	}

	/**
	 * Front end of the "Cookie list" block.
	 */
	public static function render_list(): string {
		$wrapper = function_exists( 'get_block_wrapper_attributes' )
			? get_block_wrapper_attributes( array( 'class' => 'optooki-cookie-list' ) )
			: 'class="optooki-cookie-list"';
		return '<div ' . $wrapper . ' data-cm-cookie-list></div>';
	}

	/**
	 * Preview of the cookie list for page builders: the declared services by category.
	 */
	public static function editor_preview(): string {
		$groups = array();
		foreach ( (array) ( Optooki_Remote::data()['services'] ?? array() ) as $service ) {
			$groups[ (string) $service['category'] ][] = (string) $service['name'];
		}
		$names = self::category_names();
		$html  = '<div class="optooki-cookie-list-preview" style="border:1px dashed #94a3b8;border-radius:8px;padding:16px;font-size:14px">';
		$html .= '<p style="margin:0 0 8px;font-weight:600">' . esc_html__( 'Cookie list', 'optooki' ) . '</p>';
		if ( ! $groups ) {
			$html .= '<p style="margin:0">' . esc_html__( 'Declare your services in the Optooki dashboard: they show up here.', 'optooki' ) . '</p>';
		}
		foreach ( $groups as $category => $services ) {
			$html .= '<p style="margin:8px 0 2px"><strong>' . esc_html( $names[ $category ] ?? $category ) . '</strong>: ' . esc_html( implode( ', ', $services ) ) . '</p>';
		}
		return $html . '</div>';
	}

	/**
	 * Elementor: an "Optooki" group in the widget panel.
	 *
	 * @param object $manager Elements manager.
	 */
	public static function elementor_category( $manager ): void {
		if ( is_object( $manager ) && method_exists( $manager, 'add_category' ) ) {
			$manager->add_category(
				'optooki',
				array(
					'title' => __( 'Optooki', 'optooki' ),
					'icon'  => 'eicon-lock-user',
				)
			);
		}
	}

	/**
	 * Elementor: the two widgets, loaded only when Elementor is there.
	 *
	 * @param object $manager Widgets manager.
	 */
	public static function register_elementor( $manager ): void {
		if ( ! class_exists( '\Elementor\Widget_Base' ) || ! is_object( $manager ) || ! method_exists( $manager, 'register' ) ) {
			return;
		}
		require_once OPTOOKI_DIR . 'includes/elementor/class-optooki-elementor-widgets.php';
		$manager->register( new Optooki_Elementor_Button() );
		$manager->register( new Optooki_Elementor_Cookie_List() );
	}
}

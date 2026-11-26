<?php
/**
 * Shortcodes: preferences button and cookie list.
 *
 * @package Optooki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Public shortcodes.
 */
final class Optooki_Shortcodes {

	/**
	 * Registers the shortcodes.
	 */
	public static function init(): void {
		add_shortcode( 'optooki_preferences', array( __CLASS__, 'preferences_button' ) );
		add_shortcode( 'optooki_cookie_list', array( __CLASS__, 'cookie_list' ) );
	}

	/**
	 * [optooki_preferences label="Manage cookies" class=""]
	 *
	 * @param array<string, string>|string $atts Attributes.
	 */
	public static function preferences_button( $atts ): string {
		$atts = shortcode_atts(
			array(
				'label' => __( 'Manage cookies', 'optooki' ),
				'class' => '',
			),
			$atts,
			'optooki_preferences'
		);

		$classes = array( 'optooki-preferences' );
		foreach ( preg_split( '/\s+/', (string) $atts['class'] ) as $class ) {
			$class = sanitize_html_class( $class );
			if ( '' !== $class ) {
				$classes[] = $class;
			}
		}

		return sprintf(
			'<button type="button" class="%s" data-cm-open>%s</button>',
			esc_attr( implode( ' ', $classes ) ),
			esc_html( $atts['label'] )
		);
	}

	/**
	 * [optooki_cookie_list]: filled by the banner with the cookie tables.
	 */
	public static function cookie_list(): string {
		return '<div class="optooki-cookie-list" data-cm-cookie-list></div>';
	}
}

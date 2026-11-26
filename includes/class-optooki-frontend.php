<?php
/**
 * Banner injection and automatic blocking of WordPress scripts.
 *
 * @package Optooki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Public side of the site.
 */
final class Optooki_Frontend {

	/**
	 * Registers the public hooks.
	 */
	public static function init(): void {
		add_action( 'wp_head', array( __CLASS__, 'print_banner_script' ), -1000 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_scripts' ) );
		add_filter( 'script_loader_tag', array( __CLASS__, 'filter_script_tag' ), 10, 3 );
		add_filter( 'embed_oembed_html', array( __CLASS__, 'filter_oembed' ), 10, 2 );
		add_filter( 'wp_get_consent_type', array( __CLASS__, 'consent_type' ) );
	}

	/**
	 * Consent type declared to the WP Consent API (server side): opt-in.
	 *
	 * @param mixed $type Type set by other plugins.
	 * @return mixed
	 */
	public static function consent_type( $type ) {
		$settings = optooki_get_settings();
		return ! empty( $settings['wp_consent_api'] ) ? 'optin' : $type;
	}

	/**
	 * Should the banner be loaded on this request?
	 */
	public static function is_active(): bool {
		$settings = optooki_get_settings();
		if ( empty( $settings['enabled'] ) || '' === optooki_script_url() ) {
			return false;
		}
		if ( ! empty( $settings['exclude_logged_in_admins'] ) && current_user_can( 'manage_options' ) ) {
			return false;
		}
		// No banner in the admin, AJAX and REST answers, nor in feeds: a feed reader would
		// receive videos held back by a banner it never loads.
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_feed() ) {
			return false;
		}
		/**
		 * Disables the banner on some requests.
		 *
		 * @param bool $active Whether the banner is loaded.
		 */
		return (bool) apply_filters( 'optooki_is_active', true );
	}

	/**
	 * Synchronous script at the very top of <head>: required to block trackers before they run.
	 *
	 * It is printed rather than enqueued because it must come before every other script,
	 * without async or defer. data-cfasync="false" keeps Cloudflare Rocket Loader from deferring it.
	 */
	public static function print_banner_script(): void {
		if ( ! self::is_active() ) {
			return;
		}
		$settings = optooki_get_settings();
		if ( ! empty( $settings['wp_consent_api'] ) ) {
			wp_print_inline_script_tag( "window.wp_consent_type = 'optin';" );
		}
		wp_print_script_tag(
			array(
				'src'          => esc_url( optooki_script_url() ),
				'data-optooki' => true,
				'data-cfasync' => 'false',
			)
		);
	}

	/**
	 * Enqueues the menu link helper and the WP Consent API bridge.
	 */
	public static function enqueue_scripts(): void {
		if ( ! self::is_active() ) {
			return;
		}
		$settings = optooki_get_settings();

		// Menu link "#optooki" opens the preference center.
		wp_register_script( 'optooki-menu-link', false, array(), OPTOOKI_VERSION, true );
		wp_enqueue_script( 'optooki-menu-link' );
		wp_add_inline_script(
			'optooki-menu-link',
			"document.addEventListener('click',function(e){var a=e.target&&e.target.closest&&e.target.closest('a[href$=\"#optooki\"]');if(!a||!window.Optooki)return;e.preventDefault();window.Optooki.showPreferences();});"
		);

		if ( ! empty( $settings['wp_consent_api'] ) ) {
			wp_enqueue_script(
				'optooki-wp-consent-api',
				OPTOOKI_URL . 'assets/wp-consent-api.js',
				array(),
				OPTOOKI_VERSION,
				false
			);
		}
	}

	/**
	 * URL pattern to consent category map.
	 *
	 * These are patterns, not endpoints: the plugin never requests these addresses. It only
	 * compares the scripts already printed in the page against them, so that third-party
	 * trackers added by the theme or other plugins are held until the visitor consents.
	 *
	 * @return array<string, string>
	 */
	public static function blocked_scripts(): array {
		$map = array(
			'googletagmanager.com/gtag' => 'analytics',
			'google-analytics.com'      => 'analytics',
			'connect.facebook.net'      => 'marketing',
			'static.hotjar.com'         => 'analytics',
			'clarity.ms'                => 'analytics',
			'snap.licdn.com'            => 'marketing',
			'analytics.tiktok.com'      => 'marketing',
		);
		/**
		 * Extends the list of scripts blocked until consent.
		 *
		 * @param array<string, string> $map URL pattern => category (necessary, preferences, analytics, marketing).
		 */
		$map = apply_filters( 'optooki_blocked_scripts', $map );
		return is_array( $map ) ? $map : array();
	}

	/**
	 * Category matching a URL, or null.
	 *
	 * @param string $src Script URL.
	 */
	private static function category_for( string $src ): ?string {
		foreach ( self::blocked_scripts() as $pattern => $category ) {
			if ( '' !== $pattern && false !== stripos( $src, (string) $pattern ) ) {
				return sanitize_key( (string) $category );
			}
		}
		return null;
	}

	/**
	 * Is automatic blocking enabled on this request?
	 */
	private static function auto_block_enabled(): bool {
		$settings = optooki_get_settings();
		return ! empty( $settings['auto_block_wp_scripts'] ) && self::is_active();
	}

	/**
	 * Turns tracker scripts into `type="text/plain"` until consent.
	 *
	 * @param string $tag    Full script tag.
	 * @param string $handle Script handle.
	 * @param string $src    Script URL.
	 * @return string
	 */
	public static function filter_script_tag( $tag, $handle, $src ) {
		if ( ! is_string( $tag ) || ! is_string( $src ) || '' === $src || ! self::auto_block_enabled() ) {
			return $tag;
		}
		$category = self::category_for( $src );
		if ( null === $category ) {
			return $tag;
		}
		// $tag may hold inline scripts (wp_add_inline_script) before or after the external one:
		// only the tag carrying src is held. A specific type (module…) is kept in data-cm-type,
		// which the banner restores on activation.
		$result = preg_replace_callback(
			'/<script\b([^>]*\ssrc=[^>]*)>/i',
			static function ( array $m ) use ( $category ): string {
				$original = '';
				if ( preg_match( '/\stype=(["\']?)([^"\'\s>]*)\1/i', $m[1], $type ) ) {
					$original = strtolower( $type[2] );
				}
				$attrs = preg_replace( '/\stype=(["\']?)[^"\'\s>]*\1/i', '', $m[1] );
				$keep  = '' !== $original && ! in_array( $original, array( 'text/javascript', 'application/javascript' ), true );
				return sprintf(
					'<script type="text/plain" data-cm-category="%s"%s%s>',
					esc_attr( $category ),
					$keep ? sprintf( ' data-cm-type="%s"', esc_attr( $original ) ) : '',
					(string) $attrs
				);
			},
			$tag,
			1
		);
		return is_string( $result ) ? $result : $tag;
	}

	/**
	 * Blocks YouTube and Vimeo iframes embedded through oEmbed.
	 *
	 * @param string $html Embed HTML.
	 * @param string $url  Embedded URL.
	 * @return string
	 */
	public static function filter_oembed( $html, $url ) {
		if ( ! is_string( $html ) || ! self::auto_block_enabled() || false === stripos( $html, '<iframe' ) ) {
			return $html;
		}
		$embeds = array(
			'youtube.com'      => array( 'marketing', 'youtube' ),
			'youtu.be'         => array( 'marketing', 'youtube' ),
			'youtube-nocookie' => array( 'marketing', 'youtube' ),
			'vimeo.com'        => array( 'preferences', 'vimeo' ),
		);
		foreach ( $embeds as $needle => $info ) {
			if ( false !== stripos( $html, $needle ) || false !== stripos( (string) $url, $needle ) ) {
				return preg_replace(
					'/<iframe\b([^>]*?)\ssrc=/i',
					sprintf( '<iframe data-cm-category="%s" data-cm-service="%s"$1 data-cm-src=', esc_attr( $info[0] ), esc_attr( $info[1] ) ),
					$html,
					1
				);
			}
		}
		return $html;
	}
}

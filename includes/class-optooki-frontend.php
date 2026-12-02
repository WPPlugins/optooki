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
		// Iframes pasted in the content (map, booking widget, playlist…), not only oEmbed.
		foreach ( array( 'the_content', 'widget_text_content', 'widget_block_content' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'filter_iframes' ), 99 );
		}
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
		// No banner inside the preview of a page builder: it would cover the page being edited,
		// and hold the embeds the editor shows. Only for people allowed to edit.
		if ( self::builder_preview() ) {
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
	 * Is this request the preview of a page builder (Elementor, Divi, Beaver Builder, Bricks,
	 * Oxygen, Breakdance, the customizer)?
	 */
	private static function builder_preview(): bool {
		if ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) {
			return true;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read only.
		$keys = array( 'elementor-preview', 'et_fb', 'fl_builder', 'bricks', 'ct_builder', 'breakdance_iframe', 'vcv-editable' );
		$hit  = false;
		foreach ( $keys as $key ) {
			if ( isset( $_GET[ $key ] ) ) {
				$hit = true;
				break;
			}
		}
		// phpcs:enable
		return $hit && current_user_can( 'edit_posts' );
	}

	/**
	 * Synchronous script at the very top of <head>: required to block trackers before they run.
	 *
	 * It is printed rather than enqueued because it must come before every other script,
	 * without async or defer. The attributes of Optooki_Compat keep Cloudflare Rocket Loader, Autoptimize, LiteSpeed and
	 * other optimizers from deferring or combining it.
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
			array_merge(
				array(
					'src'          => esc_url( optooki_script_url() ),
					'data-optooki' => true,
				),
				Optooki_Compat::banner_attributes(),
				// Read by the banner: no banner on this page, trackers stay blocked.
				Optooki_Pages::hide_here() ? array( 'data-cm-hide' => true ) : array()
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
	 * Built-in list, used only until the configuration of the site has been read from the
	 * Optooki server (first minutes after the connection, server unreachable since then).
	 *
	 * These are patterns, not endpoints: the plugin never requests these addresses. It only
	 * compares the scripts already printed in the page against them.
	 *
	 * @return array<int, array{0: string, 1: string, 2: string}> [pattern, category, service].
	 */
	private static function builtin_patterns(): array {
		return array(
			array( 'googletagmanager.com/gtag', 'analytics', 'google-analytics' ),
			array( 'google-analytics.com', 'analytics', 'google-analytics' ),
			array( 'connect.facebook.net', 'marketing', 'facebook-pixel' ),
			array( 'static.hotjar.com', 'analytics', 'hotjar' ),
			array( 'clarity.ms', 'analytics', 'microsoft-clarity' ),
			array( 'snap.licdn.com', 'marketing', 'linkedin-insight' ),
			array( 'analytics.tiktok.com', 'marketing', 'tiktok-pixel' ),
			array( 'youtube-nocookie', 'marketing', 'youtube' ),
			array( 'youtube.com', 'marketing', 'youtube' ),
			array( 'youtu.be', 'marketing', 'youtube' ),
			array( 'player.vimeo.com', 'preferences', 'vimeo' ),
		);
	}

	/**
	 * Patterns held until consent: the services declared in the Optooki dashboard (with the
	 * address patterns of the catalog), plus those added by the `optooki_blocked_scripts` filter.
	 *
	 * @return array<int, array{0: string, 1: string, 2: string}> [pattern, category, service].
	 */
	public static function patterns(): array {
		$list = Optooki_Remote::patterns();
		if ( null === $list ) {
			$list = self::builtin_patterns();
		}
		/**
		 * Extends the list of scripts blocked until consent.
		 *
		 * @param array<string, string> $map URL pattern => category (preferences, analytics, marketing).
		 */
		$extra = apply_filters( 'optooki_blocked_scripts', array() );
		if ( is_array( $extra ) ) {
			foreach ( $extra as $pattern => $category ) {
				if ( is_string( $pattern ) && '' !== $pattern && is_string( $category ) ) {
					array_unshift( $list, array( $pattern, sanitize_key( $category ), '' ) );
				}
			}
		}
		return $list;
	}

	/**
	 * URL pattern to consent category map (kept for code that read it before 1.2).
	 *
	 * @return array<string, string>
	 */
	public static function blocked_scripts(): array {
		$map = array();
		foreach ( self::patterns() as $entry ) {
			if ( ! isset( $map[ $entry[0] ] ) ) {
				$map[ $entry[0] ] = $entry[1];
			}
		}
		return $map;
	}

	/**
	 * Category and service matching a URL, or null.
	 *
	 * @param string $src Script or iframe URL.
	 * @return array{0: string, 1: string}|null
	 */
	public static function match( string $src ): ?array {
		foreach ( self::patterns() as $entry ) {
			if ( '' !== $entry[0] && false !== stripos( $src, $entry[0] ) ) {
				return array( sanitize_key( $entry[1] ), sanitize_key( $entry[2] ) );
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
		$found = self::match( $src );
		if ( null === $found ) {
			return $tag;
		}
		$category = $found[0];
		// $tag may hold inline scripts (wp_add_inline_script) before or after the external one:
		// only the tag carrying src is held. A specific type (module…) is kept in data-cm-type,
		// which the banner restores on activation. data-no-delay-js: WP-Optimize would otherwise
		// move src to data-src, and the banner could not load the script after consent.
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
					'<script type="text/plain" data-cm-category="%s" data-no-delay-js%s%s>',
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
	 * Holds the iframes of declared services embedded through oEmbed (YouTube, Vimeo, Spotify…).
	 *
	 * @param string $html Embed HTML.
	 * @param string $url  Embedded URL.
	 * @return string
	 */
	public static function filter_oembed( $html, $url ) {
		if ( ! is_string( $html ) || ! self::auto_block_enabled() || false === stripos( $html, '<iframe' ) ) {
			return $html;
		}
		return self::hold_iframes( $html, is_string( $url ) ? $url : '' );
	}

	/**
	 * Holds the iframes of declared services written in the content (Google map, Calendly…).
	 *
	 * @param string $html Content.
	 * @return string
	 */
	public static function filter_iframes( $html ) {
		if ( ! is_string( $html ) || ! self::auto_block_enabled() || false === stripos( $html, '<iframe' ) ) {
			return $html;
		}
		return self::hold_iframes( $html, '' );
	}

	/**
	 * Moves `src` to `data-cm-src` on each iframe of a declared service: the banner puts a
	 * placeholder in its place, with a button to allow it.
	 *
	 * @param string $html     HTML holding iframes.
	 * @param string $fallback URL to test when the iframe address does not match (oEmbed URL).
	 */
	private static function hold_iframes( string $html, string $fallback ): string {
		$result = preg_replace_callback(
			'/<iframe\b([^>]*?)\ssrc=(["\'])([^"\']*)\2([^>]*)>/i',
			static function ( array $m ) use ( $fallback ): string {
				$found = self::match( html_entity_decode( $m[3] ) );
				if ( null === $found && '' !== $fallback ) {
					$found = self::match( $fallback );
				}
				if ( null === $found || false !== stripos( $m[1] . $m[4], 'data-cm-src' ) ) {
					return $m[0];
				}
				return sprintf(
					'<iframe data-cm-category="%s"%s%s data-cm-src=%s%s%s%s>',
					esc_attr( $found[0] ),
					'' !== $found[1] ? sprintf( ' data-cm-service="%s"', esc_attr( $found[1] ) ) : '',
					$m[1],
					$m[2],
					$m[3],
					$m[2],
					$m[4]
				);
			},
			$html
		);
		return is_string( $result ) ? $result : $html;
	}
}

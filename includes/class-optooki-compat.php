<?php
/**
 * Compatibility with optimization and tracking plugins.
 *
 * Optimization plugins combine, minify, defer or delay scripts. Two things must survive them:
 * the banner script, which has to run first and synchronously, and the scripts held until
 * consent, which must never end up inside a combined file that runs right away. Each plugin is
 * told so through its own filters, read in its source code.
 *
 * @package Optooki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Detection of the plugins around Optooki, and exclusions for the optimization ones.
 */
class Optooki_Compat {

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		// WP Rocket: delay, defer and minification of external files.
		add_filter( 'rocket_delay_js_exclusions', array( __CLASS__, 'rocket_delay_exclusions' ) );
		add_filter( 'rocket_exclude_defer_js', array( __CLASS__, 'add_banner_url' ) );
		add_filter( 'rocket_minify_excluded_external_js', array( __CLASS__, 'add_banner_host' ) );
		// SiteGround Optimizer: works on script handles.
		foreach ( array( 'sgo_javascript_combine_exclude', 'sgo_js_minify_exclude', 'sgo_js_async_exclude' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'add_held_handles' ) );
		}
		add_filter( 'sgo_javascript_combine_excluded_external_paths', array( __CLASS__, 'add_banner_host' ) );
		// W3 Total Cache: its automatic minification also takes scripts it cannot run.
		add_filter( 'w3tc_minify_js_do_tag_minification', array( __CLASS__, 'w3tc_tag' ), 10, 2 );
		// LiteSpeed Cache: the banner tag carries data-no-optimize and data-no-defer, which it reads.
		add_filter( 'litespeed_optm_js_defer_exc', array( __CLASS__, 'add_banner_attribute' ) );
		// Autoptimize: the banner tag carries data-noptimize; held scripts (text/plain) are skipped.
		add_filter( 'autoptimize_filter_js_exclude', array( __CLASS__, 'autoptimize_exclude' ) );
		// WP-Optimize: "delay JavaScript" skips tags carrying data-no-delay-js (banner and held
		// scripts); minify and combination skip the addresses of this list, matched as substrings.
		add_filter( 'wp-optimize-minify-default-exclusions', array( __CLASS__, 'wpo_exclusions' ) );
	}

	/**
	 * Attributes the optimization plugins read to leave the banner script alone.
	 *
	 * @return array<string, string|bool>
	 */
	public static function banner_attributes(): array {
		return array(
			'data-cfasync'           => 'false', // Cloudflare Rocket Loader.
			'data-noptimize'         => true,    // Autoptimize.
			'data-no-optimize'       => '1',     // LiteSpeed Cache.
			'data-no-defer'          => '1',     // LiteSpeed Cache.
			'data-no-minify'         => '1',
			'data-pagespeed-no-defer' => true,   // PageSpeed module.
			'data-no-delay-js'       => true,    // WP-Optimize.
		);
	}

	/**
	 * Host of the Optooki server, for the filters that take a host.
	 */
	private static function banner_host(): string {
		$host = wp_parse_url( optooki_api_url(), PHP_URL_HOST );
		return is_string( $host ) ? $host : '';
	}

	/**
	 * WP Rocket matches each pattern as a regular expression against the whole tag.
	 *
	 * @param mixed $list Patterns.
	 * @return mixed
	 */
	public static function rocket_delay_exclusions( $list ) {
		if ( ! is_array( $list ) ) {
			return $list;
		}
		$list[] = 'data-optooki';
		// Held scripts are text/plain, which WP Rocket leaves alone; a held script written by the
		// banner later must not be delayed either.
		$list[] = 'data-cm-category';
		return $list;
	}

	/**
	 * Adds the banner script URL to a list of URLs.
	 *
	 * @param mixed $list URLs.
	 * @return mixed
	 */
	public static function add_banner_url( $list ) {
		$url = optooki_script_url();
		if ( is_array( $list ) && '' !== $url ) {
			$list[] = wp_parse_url( $url, PHP_URL_PATH );
		}
		return $list;
	}

	/**
	 * Adds the host of the Optooki server to a list of hosts.
	 *
	 * @param mixed $list Hosts.
	 * @return mixed
	 */
	public static function add_banner_host( $list ) {
		$host = self::banner_host();
		if ( is_array( $list ) && '' !== $host ) {
			$list[] = $host;
		}
		return $list;
	}

	/**
	 * LiteSpeed Cache: substrings of the tags never deferred.
	 *
	 * @param mixed $list Substrings.
	 * @return mixed
	 */
	public static function add_banner_attribute( $list ) {
		if ( is_array( $list ) ) {
			$list[] = 'data-optooki';
		}
		return $list;
	}

	/**
	 * Autoptimize: comma separated string (or array) of excluded substrings.
	 *
	 * @param mixed $list Exclusions.
	 * @return mixed
	 */
	public static function autoptimize_exclude( $list ) {
		if ( is_array( $list ) ) {
			$list['data-optooki'] = '';
			return $list;
		}
		if ( is_string( $list ) ) {
			return '' === trim( $list ) ? 'data-optooki' : $list . ', data-optooki';
		}
		return $list;
	}

	/**
	 * WP-Optimize: addresses never minified, combined or deferred. The banner server, and every
	 * pattern held until consent (the same substrings the plugin matches against script URLs).
	 *
	 * @param mixed $list Address substrings.
	 * @return mixed
	 */
	public static function wpo_exclusions( $list ) {
		if ( ! is_array( $list ) ) {
			return $list;
		}
		$list = self::add_banner_host( $list );
		if ( Optooki_Frontend::is_active() ) {
			foreach ( Optooki_Frontend::patterns() as $entry ) {
				if ( '' !== $entry[0] ) {
					$list[] = $entry[0];
				}
			}
		}
		return array_values( array_unique( $list ) );
	}

	/**
	 * W3 Total Cache: never minifies (that is, runs inside a combined file) the banner or a
	 * script held until consent.
	 *
	 * @param mixed  $do  Whether the tag is minified.
	 * @param string $tag Script tag.
	 * @return mixed
	 */
	public static function w3tc_tag( $do, $tag = '' ) {
		if ( is_string( $tag ) && ( false !== strpos( $tag, 'data-optooki' ) || false !== strpos( $tag, 'data-cm-category' ) ) ) {
			return false;
		}
		return $do;
	}

	/**
	 * Handles of the registered scripts held until consent: SiteGround combines and minifies
	 * by handle, before WordPress prints the tag the plugin would have held.
	 *
	 * @param mixed $list Handles.
	 * @return mixed
	 */
	public static function add_held_handles( $list ) {
		if ( ! is_array( $list ) || ! Optooki_Frontend::is_active() ) {
			return $list;
		}
		return array_values( array_unique( array_merge( $list, self::held_handles() ) ) );
	}

	/**
	 * Handles of registered scripts whose address matches a held pattern.
	 *
	 * @return string[]
	 */
	public static function held_handles(): array {
		$scripts = wp_scripts();
		$handles = array();
		foreach ( $scripts->registered as $handle => $script ) {
			if ( is_string( $script->src ) && '' !== $script->src && null !== Optooki_Frontend::match( $script->src ) ) {
				$handles[] = (string) $handle;
			}
		}
		return $handles;
	}

	/**
	 * Folders of the active plugins (network-activated ones included).
	 *
	 * @return string[]
	 */
	public static function active_folders(): array {
		$plugins = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$folders = array();
		foreach ( $plugins as $plugin ) {
			$folders[] = strtok( (string) $plugin, '/' );
		}
		return array_values( array_unique( $folders ) );
	}

	/**
	 * Optimization plugins: handled by these exclusions, or to be checked by hand.
	 *
	 * @return array<string, array{name: string, handled: bool}>
	 */
	public static function optimizers(): array {
		return array(
			'autoptimize'      => array( 'name' => 'Autoptimize', 'handled' => true ),
			'wp-rocket'        => array( 'name' => 'WP Rocket', 'handled' => true ),
			'litespeed-cache'  => array( 'name' => 'LiteSpeed Cache', 'handled' => true ),
			'sg-cachepress'    => array( 'name' => 'SiteGround Optimizer', 'handled' => true ),
			'w3-total-cache'   => array( 'name' => 'W3 Total Cache', 'handled' => true ),
			'perfmatters'      => array( 'name' => 'Perfmatters', 'handled' => false ),
			'wp-optimize'      => array( 'name' => 'WP-Optimize', 'handled' => true ),
			'nitropack'        => array( 'name' => 'NitroPack', 'handled' => false ),
			'flying-scripts'   => array( 'name' => 'Flying Scripts', 'handled' => false ),
			'hummingbird-performance' => array( 'name' => 'Hummingbird', 'handled' => false ),
			'speed-optimizer'  => array( 'name' => 'Speed Optimizer', 'handled' => false ),
		);
	}

	/**
	 * Plugins that add trackers, with the catalog services that cover them.
	 *
	 * @return array<string, array{name: string, services: string[]}>
	 */
	public static function trackers(): array {
		return array(
			'pixelyoursite'                   => array( 'name' => 'PixelYourSite', 'services' => array( 'pixelyoursite', 'meta-pixel' ) ),
			'official-facebook-pixel'         => array( 'name' => 'Meta Pixel for WordPress', 'services' => array( 'meta-pixel' ) ),
			'google-site-kit'                 => array( 'name' => 'Site Kit by Google', 'services' => array( 'google-analytics', 'google-tag-manager' ) ),
			'duracelltomi-google-tag-manager' => array( 'name' => 'GTM4WP', 'services' => array( 'google-tag-manager' ) ),
			'google-analytics-for-wordpress'  => array( 'name' => 'MonsterInsights', 'services' => array( 'google-analytics' ) ),
			'woocommerce'                     => array( 'name' => 'WooCommerce', 'services' => array( 'woocommerce', 'woocommerce-attribution' ) ),
			'jetpack'                         => array( 'name' => 'Jetpack', 'services' => array( 'jetpack-stats' ) ),
			'mailchimp-for-wp'                => array( 'name' => 'MC4WP: Mailchimp', 'services' => array( 'mailchimp' ) ),
			'mailin'                          => array( 'name' => 'Brevo', 'services' => array( 'brevo', 'brevo-forms' ) ),
			'leadin'                          => array( 'name' => 'HubSpot', 'services' => array( 'hubspot' ) ),
			'wp-google-maps'                  => array( 'name' => 'WP Go Maps', 'services' => array( 'google-maps', 'openstreetmap' ) ),
			'wp-store-locator'                => array( 'name' => 'WP Store Locator', 'services' => array( 'google-maps' ) ),
			'wonderpush-web-push-notifications' => array( 'name' => 'WonderPush', 'services' => array( 'wonderpush' ) ),
			'onesignal-free-web-push-notifications' => array( 'name' => 'OneSignal', 'services' => array( 'onesignal' ) ),
		);
	}

	/**
	 * Other consent banners: two banners ask twice and block each other.
	 *
	 * @return array<string, string>
	 */
	public static function other_banners(): array {
		return array(
			'complianz-gdpr'              => 'Complianz',
			'complianz-gdpr-premium'      => 'Complianz',
			'cookie-law-info'             => 'CookieYes',
			'cookiebot'                   => 'Cookiebot',
			'axeptio-sdk-integration'     => 'Axeptio',
			'tarteaucitronjs'             => 'tarteaucitron',
			'gdpr-cookie-compliance'      => 'GDPR Cookie Compliance',
			'real-cookie-banner'          => 'Real Cookie Banner',
			'cookie-notice'               => 'Cookie Notice',
			'uk-cookie-consent'           => 'Termly',
			'iubenda-cookie-law-solution' => 'iubenda',
			'didomi'                      => 'Didomi',
			'usercentrics-cookiebot-wordpress' => 'Usercentrics',
		);
	}
}

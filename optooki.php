<?php
/**
 * Plugin Name:       Optooki
 * Plugin URI:        https://optooki.com/wordpress
 * Description:       GDPR cookie consent banner: blocks trackers until consent, Google Consent Mode v2, consent records and a preference center. Connects to your Optooki server.
 * Version:           1.2.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Optooki
 * Author URI:        https://optooki.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       optooki
 * Domain Path:       /languages
 *
 * @package Optooki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'OPTOOKI_VERSION', '1.2.0' );
define( 'OPTOOKI_FILE', __FILE__ );
define( 'OPTOOKI_DIR', plugin_dir_path( __FILE__ ) );
define( 'OPTOOKI_URL', plugin_dir_url( __FILE__ ) );
define( 'OPTOOKI_OPTION', 'optooki_settings' );

require_once OPTOOKI_DIR . 'includes/class-optooki-settings.php';
require_once OPTOOKI_DIR . 'includes/class-optooki-connect.php';
require_once OPTOOKI_DIR . 'includes/class-optooki-remote.php';
require_once OPTOOKI_DIR . 'includes/class-optooki-compat.php';
require_once OPTOOKI_DIR . 'includes/class-optooki-health.php';
require_once OPTOOKI_DIR . 'includes/class-optooki-frontend.php';
require_once OPTOOKI_DIR . 'includes/class-optooki-shortcodes.php';
require_once OPTOOKI_DIR . 'includes/class-optooki-blocks.php';
require_once OPTOOKI_DIR . 'includes/class-optooki-network.php';
require_once OPTOOKI_DIR . 'includes/class-optooki-pages.php';
require_once OPTOOKI_DIR . 'includes/class-optooki-journal.php';

/**
 * Default settings.
 *
 * @return array<string, mixed>
 */
function optooki_default_settings(): array {
	return array(
		'api_url'                  => '',
		'site_id'                  => '',
		'enabled'                  => true,
		'auto_block_wp_scripts'    => true,
		'wp_consent_api'           => false,
		'exclude_logged_in_admins' => false,
	);
}

/**
 * Current settings merged with the defaults.
 *
 * @return array<string, mixed>
 */
function optooki_get_settings(): array {
	$saved = get_option( OPTOOKI_OPTION, array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	return array_merge( optooki_default_settings(), $saved, optooki_locked_settings() );
}

/**
 * Settings fixed in wp-config.php, which the settings page shows but cannot change. For
 * agencies that deploy the same configuration on many sites:
 *
 *     define( 'OPTOOKI_SITE_ID', 'site_xxxxxxxx' );
 *     // On a network, one ID per site, by site number or by domain:
 *     define( 'OPTOOKI_SITE_ID', array( 2 => 'site_aaaa', 'shop.example.com' => 'site_bbbb' ) );
 *     define( 'OPTOOKI_ENABLED', true );
 *     define( 'OPTOOKI_AUTO_BLOCK', true );
 *     define( 'OPTOOKI_WP_CONSENT_API', true );
 *     define( 'OPTOOKI_HIDE_FOR_ADMINS', false );
 *
 * With a site ID set here, the server is the one of OPTOOKI_CUSTOM_SERVER, or the official one.
 *
 * @return array<string, mixed>
 */
function optooki_locked_settings(): array {
	$locked = array();
	if ( defined( 'OPTOOKI_SITE_ID' ) ) {
		$value = OPTOOKI_SITE_ID;
		if ( is_array( $value ) ) {
			$host  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			$blog  = function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 1;
			$value = $value[ $blog ] ?? ( $value[ (string) $blog ] ?? ( $value[ $host ] ?? '' ) );
		}
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( preg_match( '/^[A-Za-z0-9_-]{4,64}$/', $value ) ) {
			$locked['site_id'] = $value;
			$custom            = optooki_custom_server();
			$locked['api_url'] = '' !== $custom ? $custom : optooki_official_servers()[0];
		}
	}
	$flags = array(
		'OPTOOKI_ENABLED'         => 'enabled',
		'OPTOOKI_AUTO_BLOCK'      => 'auto_block_wp_scripts',
		'OPTOOKI_WP_CONSENT_API'  => 'wp_consent_api',
		'OPTOOKI_HIDE_FOR_ADMINS' => 'exclude_logged_in_admins',
	);
	foreach ( $flags as $constant => $key ) {
		if ( defined( $constant ) ) {
			$locked[ $key ] = (bool) constant( $constant );
		}
	}
	return $locked;
}

/**
 * Addresses of the official Optooki servers. The first one is used when the saved address is
 * not allowed.
 *
 * @return string[]
 */
function optooki_official_servers(): array {
	return array( 'https://consent.optooki.com', 'https://app.optooki.com' );
}

/**
 * HTTPS address, or plain HTTP on a local development host (localhost, *.test, *.local),
 * without query string, fragment or credentials.
 *
 * @param string $url Server URL.
 */
function optooki_is_secure_url( string $url ): bool {
	$parts = wp_parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] )
		|| isset( $parts['query'] ) || isset( $parts['fragment'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
		return false;
	}
	$scheme = strtolower( (string) $parts['scheme'] );
	if ( 'https' === $scheme ) {
		return true;
	}
	$host = strtolower( (string) $parts['host'] );
	return 'http' === $scheme && (
		in_array( $host, array( 'localhost', '127.0.0.1', '[::1]' ), true )
		|| (bool) preg_match( '/\.(test|local|localhost)$/', $host )
	);
}

/**
 * Self-hosted Optooki server declared in wp-config.php:
 * define( 'OPTOOKI_CUSTOM_SERVER', 'https://consent.example.com' );
 *
 * Never a setting: whoever chooses the server chooses the script run on every public page. On
 * a network, the administrator of a site can change its settings without being allowed to add
 * scripts (unfiltered_html): the server must be chosen by whoever controls the files.
 *
 * @return string The declared server, or an empty string.
 */
function optooki_custom_server(): string {
	if ( ! defined( 'OPTOOKI_CUSTOM_SERVER' ) || ! is_string( OPTOOKI_CUSTOM_SERVER ) ) {
		return '';
	}
	$url = untrailingslashit( trim( OPTOOKI_CUSTOM_SERVER ) );
	return '' !== $url && optooki_is_secure_url( $url ) ? $url : '';
}

/**
 * Same server: scheme, host, port and path, without the final slash.
 *
 * @param string $a First address.
 * @param string $b Second address.
 */
function optooki_same_server( string $a, string $b ): bool {
	$pa = wp_parse_url( untrailingslashit( trim( $a ) ) );
	$pb = wp_parse_url( untrailingslashit( trim( $b ) ) );
	if ( ! is_array( $pa ) || ! is_array( $pb ) || empty( $pa['host'] ) || empty( $pb['host'] ) ) {
		return false;
	}
	foreach ( array( 'query', 'fragment', 'user', 'pass' ) as $key ) {
		if ( isset( $pa[ $key ] ) ) {
			return false;
		}
	}
	return strtolower( (string) ( $pa['scheme'] ?? '' ) ) === strtolower( (string) ( $pb['scheme'] ?? '' ) )
		&& strtolower( (string) $pa['host'] ) === strtolower( (string) $pb['host'] )
		&& (int) ( $pa['port'] ?? 0 ) === (int) ( $pb['port'] ?? 0 )
		&& untrailingslashit( (string) ( $pa['path'] ?? '' ) ) === untrailingslashit( (string) ( $pb['path'] ?? '' ) );
}

/**
 * May the banner be loaded from this server? An official Optooki server, or the one declared
 * in wp-config.php.
 *
 * @param string $url Server URL.
 */
function optooki_is_allowed_api_url( string $url ): bool {
	$servers = optooki_official_servers();
	$custom  = optooki_custom_server();
	if ( '' !== $custom ) {
		$servers[] = $custom;
	}
	foreach ( $servers as $server ) {
		if ( optooki_same_server( $url, $server ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Server actually used: the saved address when it is allowed, the official server when it is
 * not (settings saved before 1.0.1, or a server no longer declared in wp-config.php), an empty
 * string when nothing is saved.
 */
function optooki_api_url(): string {
	$settings = optooki_get_settings();
	$saved    = untrailingslashit( trim( (string) $settings['api_url'] ) );
	if ( '' === $saved ) {
		return '';
	}
	return optooki_is_allowed_api_url( $saved ) ? $saved : optooki_official_servers()[0];
}

/**
 * Was the saved address replaced by the official server? The settings page says so.
 */
function optooki_api_url_replaced(): bool {
	$settings = optooki_get_settings();
	$saved    = untrailingslashit( trim( (string) $settings['api_url'] ) );
	return '' !== $saved && ! optooki_is_allowed_api_url( $saved );
}

/**
 * URL of the banner script for this site, or an empty string when not configured.
 */
function optooki_script_url(): string {
	$settings = optooki_get_settings();
	$api_url  = optooki_api_url();
	if ( '' === $api_url || empty( $settings['site_id'] ) ) {
		return '';
	}
	return $api_url . '/s/' . rawurlencode( $settings['site_id'] ) . '.js';
}

add_action(
	'plugins_loaded',
	static function () {
		Optooki_Settings::init();
		Optooki_Connect::init();
		Optooki_Remote::init();
		Optooki_Compat::init();
		Optooki_Health::init();
		Optooki_Frontend::init();
		Optooki_Shortcodes::init();
		Optooki_Blocks::init();
		Optooki_Network::init();
		Optooki_Pages::init();
	}
);

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once OPTOOKI_DIR . 'includes/class-optooki-cli.php';
	WP_CLI::add_command( 'optooki', 'Optooki_CLI' );
}

// Declares compatibility with the WP Consent API.
add_filter( 'wp_consent_api_registered_' . plugin_basename( __FILE__ ), '__return_true' );

register_activation_hook(
	__FILE__,
	static function () {
		if ( false === get_option( OPTOOKI_OPTION ) ) {
			add_option( OPTOOKI_OPTION, optooki_default_settings() );
		}
	}
);

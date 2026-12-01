<?php
/**
 * WP-CLI commands: set up and check the banner from the command line, on one site or on every
 * site of a network (with --url or `wp site list --field=url | xargs`).
 *
 * @package Optooki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sets up and checks the Optooki cookie banner.
 */
final class Optooki_CLI {

	/**
	 * Shows the state of the installation, in the same words as the settings page.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json, csv or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp optooki status
	 *     wp optooki status --format=json
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function status( $args, $assoc_args ): void {
		$rows = array();
		foreach ( Optooki_Health::checks() as $item ) {
			$rows[] = array(
				'status'  => $item['status'],
				'check'   => $item['label'],
				'details' => $item['description'],
			);
		}
		WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, array( 'status', 'check', 'details' ) );
		if ( Optooki_Health::problems( Optooki_Health::checks() ) > 0 ) {
			WP_CLI::warning( __( 'Some points need your attention.', 'optooki' ) );
		}
	}

	/**
	 * Sets the site ID (and optionally the server) of the banner.
	 *
	 * ## OPTIONS
	 *
	 * <site-id>
	 * : ID of the site in the Optooki dashboard ("Installation" tab).
	 *
	 * [--server=<url>]
	 * : An official Optooki server, or the one declared in OPTOOKI_CUSTOM_SERVER.
	 *
	 * ## EXAMPLES
	 *
	 *     wp optooki setup site_3e7gzKx1tcF1aC
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function setup( $args, $assoc_args ): void {
		if ( array_key_exists( 'site_id', optooki_locked_settings() ) ) {
			WP_CLI::error( __( 'The site ID is set in wp-config.php (OPTOOKI_SITE_ID).', 'optooki' ) );
		}
		$site_id = trim( (string) ( $args[0] ?? '' ) );
		if ( ! preg_match( '/^[A-Za-z0-9_-]{4,64}$/', $site_id ) ) {
			WP_CLI::error( __( 'The site ID must be 4 to 64 characters long (letters, digits, - and _).', 'optooki' ) );
		}
		$server = isset( $assoc_args['server'] ) ? untrailingslashit( trim( (string) $assoc_args['server'] ) ) : '';
		if ( '' === $server ) {
			$custom = optooki_custom_server();
			$server = '' !== $custom ? $custom : optooki_official_servers()[0];
		}
		if ( ! optooki_is_allowed_api_url( $server ) ) {
			WP_CLI::error( __( 'Only an official Optooki server, or the one declared in OPTOOKI_CUSTOM_SERVER, can be used.', 'optooki' ) );
		}
		$this->save(
			array(
				'site_id' => $site_id,
				'api_url' => $server,
			)
		);
		$remote = Optooki_Remote::refresh();
		if ( isset( $remote['error'] ) && 'not_published' === $remote['error'] ) {
			WP_CLI::warning( __( 'The banner is not published yet: publish it from the Optooki dashboard.', 'optooki' ) );
		} elseif ( isset( $remote['error'] ) ) {
			WP_CLI::warning( __( 'The Optooki server could not be reached.', 'optooki' ) );
		}
		WP_CLI::success( sprintf( /* translators: %s: banner script address. */ __( 'Banner set up: %s', 'optooki' ), optooki_script_url() ) );
	}

	/**
	 * Turns the banner on.
	 *
	 * @param array<int, string> $args Positional arguments.
	 */
	public function enable( $args ): void {
		$this->flag( 'enabled', true );
		WP_CLI::success( __( 'The banner is turned on.', 'optooki' ) );
	}

	/**
	 * Turns the banner off.
	 *
	 * @param array<int, string> $args Positional arguments.
	 */
	public function disable( $args ): void {
		$this->flag( 'enabled', false );
		WP_CLI::success( __( 'The banner is turned off.', 'optooki' ) );
	}

	/**
	 * Changes a setting.
	 *
	 * ## OPTIONS
	 *
	 * <setting>
	 * : auto-block, consent-api or hide-for-admins.
	 *
	 * <value>
	 * : on or off.
	 *
	 * ## EXAMPLES
	 *
	 *     wp optooki set consent-api on
	 *
	 * @param array<int, string> $args Positional arguments.
	 */
	public function set( $args ): void {
		$keys = array(
			'auto-block'      => 'auto_block_wp_scripts',
			'consent-api'     => 'wp_consent_api',
			'hide-for-admins' => 'exclude_logged_in_admins',
		);
		$name  = (string) ( $args[0] ?? '' );
		$value = strtolower( (string) ( $args[1] ?? '' ) );
		if ( ! isset( $keys[ $name ] ) || ! in_array( $value, array( 'on', 'off' ), true ) ) {
			WP_CLI::error( __( 'Usage: wp optooki set <auto-block|consent-api|hide-for-admins> <on|off>', 'optooki' ) );
		}
		$this->flag( $keys[ $name ], 'on' === $value );
		WP_CLI::success( __( 'Setting saved.', 'optooki' ) );
	}

	/**
	 * Reads the published configuration again (services held until consent).
	 *
	 * @param array<int, string> $args Positional arguments.
	 */
	public function refresh( $args ): void {
		$remote = Optooki_Remote::refresh();
		Optooki_Connect::flush_summary();
		if ( null === $remote ) {
			WP_CLI::error( __( 'The banner is not set up.', 'optooki' ) );
		}
		if ( isset( $remote['error'] ) ) {
			WP_CLI::warning( 'not_published' === $remote['error'] ? __( 'The banner is not published yet.', 'optooki' ) : __( 'The Optooki server could not be reached.', 'optooki' ) );
			return;
		}
		$count = count( (array) ( $remote['services'] ?? array() ) );
		WP_CLI::success( sprintf( /* translators: %d: number of services. */ _n( '%d service read.', '%d services read.', $count, 'optooki' ), $count ) );
	}

	/**
	 * Changes one switch, unless wp-config.php sets it.
	 *
	 * @param string $key   Setting.
	 * @param bool   $value Value.
	 */
	private function flag( string $key, bool $value ): void {
		if ( array_key_exists( $key, optooki_locked_settings() ) ) {
			WP_CLI::error( __( 'This setting is set in wp-config.php.', 'optooki' ) );
		}
		$this->save( array( $key => $value ) );
	}

	/**
	 * Saves settings without going through the form.
	 *
	 * @param array<string, mixed> $changes New values.
	 */
	private function save( array $changes ): void {
		$saved = get_option( OPTOOKI_OPTION, array() );
		$saved = array_merge( optooki_default_settings(), is_array( $saved ) ? $saved : array(), $changes );
		// The form's checks are not needed: the values are checked above.
		remove_filter( 'sanitize_option_' . OPTOOKI_OPTION, array( 'Optooki_Settings', 'sanitize' ) );
		update_option( OPTOOKI_OPTION, $saved );
	}
}

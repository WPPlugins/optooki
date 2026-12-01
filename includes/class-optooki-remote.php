<?php
/**
 * Published configuration of the site, read from the Optooki server.
 *
 * The services declared in the dashboard decide which scripts and embeds are held until
 * consent: one list, kept up to date by the dashboard, instead of a second one written into
 * the plugin. It is fetched in the background (scheduled event, settings page), never while a
 * visitor waits for a page.
 *
 * @package Optooki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cached copy of the published configuration.
 */
class Optooki_Remote {

	const OPTION = 'optooki_remote';
	const EVENT  = 'optooki_refresh_remote';

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_action( self::EVENT, array( __CLASS__, 'refresh' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( 'update_option_' . OPTOOKI_OPTION, array( __CLASS__, 'refresh_after_save' ), 10, 2 );
		add_action( 'add_option_' . OPTOOKI_OPTION, array( __CLASS__, 'refresh' ) );
	}

	/**
	 * Refreshes twice a day, and right away when no copy exists yet (in the background).
	 */
	public static function schedule(): void {
		if ( '' === optooki_script_url() ) {
			return;
		}
		if ( ! wp_next_scheduled( self::EVENT ) ) {
			wp_schedule_event( time() + 60, 'twicedaily', self::EVENT );
		}
		$data = self::data();
		$key  = self::key();
		// A different argument than the recurring event: WordPress would merge the two otherwise.
		if ( ( null === $data || ( $data['key'] ?? '' ) !== $key ) && ! wp_next_scheduled( self::EVENT, array( 'now' ) ) ) {
			wp_schedule_single_event( time(), self::EVENT, array( 'now' ) );
		}
	}

	/**
	 * Server and site the copy belongs to: a copy of another site is never used.
	 */
	private static function key(): string {
		$settings = optooki_get_settings();
		return optooki_api_url() . '|' . (string) $settings['site_id'];
	}

	/**
	 * Settings changed (connection, site ID, server): the copy is fetched again.
	 *
	 * @param mixed $old Previous settings.
	 * @param mixed $new New settings.
	 */
	public static function refresh_after_save( $old, $new ): void {
		$old = is_array( $old ) ? $old : array();
		$new = is_array( $new ) ? $new : array();
		if ( ( $old['site_id'] ?? '' ) !== ( $new['site_id'] ?? '' ) || ( $old['api_url'] ?? '' ) !== ( $new['api_url'] ?? '' ) ) {
			self::refresh();
		}
	}

	/**
	 * Current copy, or null. Only the copy of the configured site and server.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function data(): ?array {
		$data = get_option( self::OPTION );
		if ( ! is_array( $data ) || ( $data['key'] ?? '' ) !== self::key() ) {
			return null;
		}
		return $data;
	}

	/**
	 * Fetches the published configuration and keeps what the plugin needs.
	 *
	 * @param mixed $unused Argument of the scheduled event.
	 * @return array<string, mixed>|null The new copy, or null when nothing is configured.
	 */
	public static function refresh( $unused = null ): ?array {
		$settings = optooki_get_settings();
		$api_url  = optooki_api_url();
		if ( '' === $api_url || empty( $settings['site_id'] ) ) {
			delete_option( self::OPTION );
			return null;
		}
		$response = wp_remote_get(
			$api_url . '/v1/public/sites/' . rawurlencode( (string) $settings['site_id'] ) . '/config',
			array(
				'timeout' => 8,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);
		$data = array(
			'key'        => self::key(),
			'fetched_at' => time(),
		);
		if ( is_wp_error( $response ) ) {
			$data['error'] = 'unreachable';
		} else {
			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( 404 === $code ) {
				$data['error'] = 'not_published';
			} elseif ( 200 !== $code || ! is_array( $body ) ) {
				$data['error'] = 'unreachable';
			} else {
				$data += self::extract( $body );
			}
		}
		// A failed refresh keeps the services of the last good copy: a server that does not
		// answer for a moment must not let every tracker through.
		$previous = get_option( self::OPTION );
		if ( isset( $data['error'] ) && 'unreachable' === $data['error'] && is_array( $previous )
			&& ( $previous['key'] ?? '' ) === $data['key'] && isset( $previous['services'] ) ) {
			$data = array_merge( $previous, array( 'error' => 'unreachable', 'failed_at' => time() ) );
		}
		update_option( self::OPTION, $data, false );
		return $data;
	}

	/**
	 * What the plugin keeps from the configuration: services and the settings it shows.
	 *
	 * @param array<string, mixed> $config Published configuration.
	 * @return array<string, mixed>
	 */
	public static function extract( array $config ): array {
		$required = array();
		foreach ( (array) ( $config['categories'] ?? array() ) as $category ) {
			if ( is_array( $category ) && ! empty( $category['required'] ) ) {
				$required[] = (string) ( $category['id'] ?? '' );
			}
		}
		$services = array();
		foreach ( (array) ( $config['services'] ?? array() ) as $service ) {
			if ( ! is_array( $service ) || empty( $service['id'] ) ) {
				continue;
			}
			$patterns = array();
			foreach ( (array) ( $service['blockPatterns'] ?? array() ) as $pattern ) {
				$pattern = is_string( $pattern ) ? trim( $pattern ) : '';
				// Too short a pattern would match half the page.
				if ( strlen( $pattern ) >= 4 ) {
					$patterns[] = $pattern;
				}
			}
			$services[] = array(
				'id'       => sanitize_key( (string) $service['id'] ),
				'name'     => sanitize_text_field( (string) ( $service['name'] ?? $service['id'] ) ),
				'category' => sanitize_key( (string) ( $service['category'] ?? '' ) ),
				'required' => in_array( (string) ( $service['category'] ?? '' ), $required, true ),
				'patterns' => $patterns,
				'cookies'  => count( (array) ( $service['cookies'] ?? array() ) ),
			);
		}
		$behavior = (array) ( $config['behavior'] ?? array() );
		return array(
			'services'    => $services,
			'revision'    => (int) ( $config['revision'] ?? 0 ),
			'status'      => 'suspended' === ( $config['status'] ?? '' ) ? 'suspended' : 'active',
			'auto_block'  => ! empty( $behavior['autoBlock'] ),
			'gcm'         => ! empty( $behavior['googleConsentMode'] ),
			'hide_paths'  => array_values( array_filter( array_map( 'strval', (array) ( $behavior['hideOnPaths'] ?? array() ) ) ) ),
			'languages'   => array_values( array_map( 'strval', (array) ( $config['languages']['available'] ?? array() ) ) ),
		);
	}

	/**
	 * Patterns of the declared services that wait for consent: [pattern, category, service id].
	 * Null when no copy is available yet (the plugin then uses its built-in list).
	 *
	 * @return array<int, array{0: string, 1: string, 2: string}>|null
	 */
	public static function patterns(): ?array {
		$data = self::data();
		if ( null === $data || ! isset( $data['services'] ) ) {
			return null;
		}
		$list = array();
		foreach ( (array) $data['services'] as $service ) {
			if ( ! empty( $service['required'] ) || '' === ( $service['category'] ?? '' ) ) {
				continue;
			}
			foreach ( (array) ( $service['patterns'] ?? array() ) as $pattern ) {
				$list[] = array( (string) $pattern, (string) $service['category'], (string) $service['id'] );
			}
		}
		// Longest first: the most specific pattern wins, as in the banner.
		usort(
			$list,
			static function ( $a, $b ) {
				return strlen( $b[0] ) <=> strlen( $a[0] );
			}
		);
		return $list;
	}

	/**
	 * Is a service of this ID declared (whatever its category)?
	 *
	 * @param string $id Service ID from the catalog.
	 */
	public static function has_service( string $id ): bool {
		$data = self::data();
		foreach ( (array) ( $data['services'] ?? array() ) as $service ) {
			if ( ( $service['id'] ?? '' ) === $id ) {
				return true;
			}
		}
		return false;
	}
}

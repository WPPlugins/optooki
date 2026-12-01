<?php
/**
 * Network page: on a multisite, the state of the banner on every site at a glance.
 *
 * @package Optooki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Overview of the sites of a network.
 */
final class Optooki_Network {

	/** Sites listed on one screen: beyond that, `wp optooki status` site by site. */
	private const LIMIT = 200;

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		if ( ! is_multisite() ) {
			return;
		}
		add_action( 'network_admin_menu', array( __CLASS__, 'add_page' ) );
	}

	/**
	 * Adds the page under Settings in the network admin.
	 */
	public static function add_page(): void {
		$hook = add_submenu_page(
			'settings.php',
			__( 'Optooki', 'optooki' ),
			__( 'Optooki', 'optooki' ),
			'manage_network_options',
			'optooki-network',
			array( __CLASS__, 'render' )
		);
		add_action(
			'admin_print_styles-' . $hook,
			static function () {
				wp_enqueue_style( 'optooki-admin', OPTOOKI_URL . 'assets/admin.css', array(), OPTOOKI_VERSION );
			}
		);
	}

	/**
	 * State of the banner on the current site of the loop: read from the saved settings and
	 * the cached copy only, never from the network (one request per site would be too slow).
	 *
	 * @return array{label: string, tone: string}
	 */
	private static function state(): array {
		$settings = optooki_get_settings();
		if ( '' === optooki_script_url() ) {
			return array(
				'label' => __( 'Not set up', 'optooki' ),
				'tone'  => 'off',
			);
		}
		if ( empty( $settings['enabled'] ) ) {
			return array(
				'label' => __( 'Banner disabled', 'optooki' ),
				'tone'  => 'warn',
			);
		}
		$remote = Optooki_Remote::data();
		if ( null !== $remote && 'not_published' === ( $remote['error'] ?? '' ) ) {
			return array(
				'label' => __( 'Not published yet', 'optooki' ),
				'tone'  => 'warn',
			);
		}
		if ( null !== $remote && 'suspended' === ( $remote['status'] ?? '' ) ) {
			return array(
				'label' => __( 'Suspended in Optooki', 'optooki' ),
				'tone'  => 'warn',
			);
		}
		return array(
			'label' => __( 'Banner active', 'optooki' ),
			'tone'  => 'ok',
		);
	}

	/**
	 * Renders the page.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			return;
		}
		$sites  = get_sites(
			array(
				'number'   => self::LIMIT,
				'archived' => 0,
				'deleted'  => 0,
			)
		);
		$active = (array) get_site_option( 'active_sitewide_plugins', array() );
		$global = isset( $active[ plugin_basename( OPTOOKI_FILE ) ] );
		?>
		<div class="wrap optooki-wrap">
			<header class="optooki-header">
				<div class="optooki-brand">
					<img class="optooki-logo" src="<?php echo esc_url( OPTOOKI_URL . 'assets/icon.svg' ); ?>" width="44" height="44" alt="" />
					<div>
						<h1><?php esc_html_e( 'Optooki on the network', 'optooki' ); ?></h1>
						<p><?php esc_html_e( 'State of the cookie banner on each site.', 'optooki' ); ?></p>
					</div>
				</div>
			</header>
			<hr class="wp-header-end" />
			<section class="optooki-card">
				<table class="widefat striped optooki-network">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Site', 'optooki' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Site ID', 'optooki' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Banner', 'optooki' ); ?></th>
							<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'optooki' ); ?></span></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $sites as $site ) : ?>
							<?php
							switch_to_blog( (int) $site->blog_id );
							$enabled  = $global || in_array( plugin_basename( OPTOOKI_FILE ), (array) get_option( 'active_plugins', array() ), true );
							$settings = optooki_get_settings();
							$state    = $enabled ? self::state() : array(
								'label' => __( 'Plugin not active', 'optooki' ),
								'tone'  => 'off',
							);
							$name     = (string) get_option( 'blogname' );
							$url      = home_url( '/' );
							$admin    = admin_url( 'options-general.php?page=optooki' );
							restore_current_blog();
							?>
							<tr>
								<td>
									<strong><?php echo esc_html( '' !== $name ? $name : $url ); ?></strong><br />
									<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( untrailingslashit( preg_replace( '#^https?://#', '', $url ) ) ); ?></a>
								</td>
								<td><code><?php echo esc_html( '' !== (string) $settings['site_id'] ? (string) $settings['site_id'] : '–' ); ?></code></td>
								<td><span class="optooki-badge optooki-badge--<?php echo esc_attr( $state['tone'] ); ?>"><span class="optooki-dot"></span><?php echo esc_html( $state['label'] ); ?></span></td>
								<td><?php if ( $enabled ) : ?><a class="button optooki-button-secondary" href="<?php echo esc_url( $admin ); ?>"><?php esc_html_e( 'Settings', 'optooki' ); ?></a><?php endif; ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p class="optooki-help">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: WP-CLI command, 2: constant name. */
							__( 'To set up many sites at once, use %1$s, or set the site IDs in wp-config.php with %2$s.', 'optooki' ),
							'wp optooki setup <site-id> --url=<site>',
							'OPTOOKI_SITE_ID'
						)
					);
					?>
				</p>
			</section>
		</div>
		<?php
	}
}

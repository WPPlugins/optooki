<?php
/**
 * Settings page: Settings > Optooki.
 *
 * @package Optooki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin administration.
 */
final class Optooki_Settings {

	private const PAGE  = 'optooki';
	private const GROUP = 'optooki';

	/**
	 * Registers the admin hooks.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_policy_content' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'wp_ajax_optooki_test_connection', array( __CLASS__, 'ajax_test_connection' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( OPTOOKI_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Adds the page under Settings.
	 */
	public static function add_page(): void {
		add_options_page(
			__( 'Optooki', 'optooki' ),
			__( 'Optooki', 'optooki' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array<int|string, string> $links Existing links.
	 * @return array<int|string, string>
	 */
	public static function action_links( $links ): array {
		$links = is_array( $links ) ? $links : array();
		$url   = admin_url( 'options-general.php?page=' . self::PAGE );
		array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html__( 'Settings', 'optooki' ) ) );
		return $links;
	}

	/**
	 * Registers the option and its sanitization callback.
	 */
	public static function register(): void {
		register_setting(
			self::GROUP,
			OPTOOKI_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => optooki_default_settings(),
			)
		);
	}

	/**
	 * Suggests a paragraph for the site's privacy policy (Settings > Privacy > Policy Guide).
	 */
	public static function privacy_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content  = '<p class="privacy-policy-tutorial">' . esc_html__( 'Optooki records the consent choices of your visitors. Adapt this text to your Optooki server and to the services you declared.', 'optooki' ) . '</p>';
		$content .= '<strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'optooki' ) . ' </strong>';
		$content .= '<p>' . esc_html__( 'When you visit this site, a banner asks for your consent before any non-essential cookie or tracker is used. Your choice is stored on your device in a cookie named cm_consent, for the period shown in the banner (6 months by default). As proof of consent, we also keep a record of your choice for 13 months: a random identifier, the date, the categories accepted or refused, the banner version and language, the page address, your browser user agent, whether your browser sent a Global Privacy Control signal, and a truncated IP address. You can change your choice at any time with the "Manage cookies" link.', 'optooki' ) . '</p>';
		wp_add_privacy_policy_content( 'Optooki', wp_kses_post( $content ) );
	}

	/**
	 * Sanitizes the submitted settings.
	 *
	 * @param mixed $input Form values.
	 * @return array<string, mixed>
	 */
	public static function sanitize( $input ): array {
		// options.php has already unslashed the submitted values.
		$input    = is_array( $input ) ? $input : array();
		$previous = optooki_get_settings();
		$output   = optooki_default_settings();

		$api_url = isset( $input['api_url'] ) ? trim( sanitize_text_field( (string) $input['api_url'] ) ) : '';
		if ( '' !== $api_url ) {
			$api_url = untrailingslashit( esc_url_raw( $api_url, array( 'https', 'http' ) ) );
			if ( '' === $api_url ) {
				self::error( 'api_url', __( 'The server URL is not valid.', 'optooki' ) );
				$api_url = (string) $previous['api_url'];
			} elseif ( ! optooki_is_secure_url( $api_url ) ) {
				// The banner script runs on every public page: it is only loaded over HTTPS.
				self::error( 'api_url', __( 'The server URL must start with https://.', 'optooki' ) );
				$api_url = (string) $previous['api_url'];
			} elseif ( ! optooki_is_allowed_api_url( $api_url ) ) {
				// The address chooses the script run on every page: a self-hosted server is
				// declared in wp-config.php, never typed here.
				self::error(
					'api_url',
					sprintf(
						/* translators: %s: address of the official Optooki server. */
						__( 'Only an official Optooki server (%s) can be used. A self-hosted server is declared in wp-config.php (constant OPTOOKI_CUSTOM_SERVER), never here.', 'optooki' ),
						optooki_official_servers()[0]
					)
				);
				$api_url = (string) $previous['api_url'];
			}
		}
		// When a self-hosted server is allowed, choosing between it and the official one is
		// choosing the script of every page: only for users allowed to add scripts (on a
		// network, the super admins).
		if ( '' !== optooki_custom_server() && untrailingslashit( (string) $api_url ) !== untrailingslashit( (string) $previous['api_url'] )
			&& ! current_user_can( 'unfiltered_html' ) ) {
			self::error( 'api_url_capability', __( 'Only a user allowed to add scripts (unfiltered_html) can change the server URL.', 'optooki' ) );
			$api_url = (string) $previous['api_url'];
		}
		$output['api_url'] = $api_url;

		// Validated against a strict pattern below: anything else is rejected with an error.
		$site_id = isset( $input['site_id'] ) ? trim( (string) $input['site_id'] ) : '';
		if ( '' !== $site_id && ! preg_match( '/^[A-Za-z0-9_-]{4,64}$/', $site_id ) ) {
			self::error( 'site_id', __( 'The site ID must be 4 to 64 characters long (letters, digits, - and _).', 'optooki' ) );
			$site_id = (string) $previous['site_id'];
		}
		$output['site_id'] = $site_id;

		foreach ( array( 'enabled', 'auto_block_wp_scripts', 'wp_consent_api', 'exclude_logged_in_admins' ) as $key ) {
			$output[ $key ] = ! empty( $input[ $key ] );
		}

		// Settings fixed in wp-config.php are not in the form (their fields are disabled): the
		// saved value is kept as it was, for the day the constant is removed.
		$saved = get_option( OPTOOKI_OPTION, array() );
		$saved = array_merge( optooki_default_settings(), is_array( $saved ) ? $saved : array() );
		foreach ( array_keys( optooki_locked_settings() ) as $key ) {
			$output[ $key ] = $saved[ $key ];
		}

		return $output;
	}

	/**
	 * Adds a settings error once. WordPress runs the sanitization callback twice when the
	 * option does not exist yet (first save on a site of a network, for example): without this
	 * guard the same message would be shown twice.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message shown to the administrator.
	 */
	private static function error( string $code, string $message ): void {
		foreach ( get_settings_errors( OPTOOKI_OPTION ) as $error ) {
			if ( $code === $error['code'] ) {
				return;
			}
		}
		add_settings_error( OPTOOKI_OPTION, $code, $message );
	}

	/**
	 * Loads the settings page assets.
	 *
	 * @param string $hook Current admin page.
	 */
	public static function enqueue_assets( $hook ): void {
		if ( 'settings_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_style( 'optooki-admin', OPTOOKI_URL . 'assets/admin.css', array(), OPTOOKI_VERSION );
		wp_enqueue_script( 'optooki-admin', OPTOOKI_URL . 'assets/admin.js', array(), OPTOOKI_VERSION, true );
		$data = array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'optooki_test_connection' ),
			'i18n'    => array(
				'testing' => __( 'Testing…', 'optooki' ),
				'copied'  => __( 'Copied!', 'optooki' ),
				'error'   => __( 'Unexpected error.', 'optooki' ),
			),
		);
		wp_add_inline_script( 'optooki-admin', 'var optookiAdmin = ' . wp_json_encode( $data ) . ';', 'before' );
	}

	/**
	 * Checks that the server answers for this site (public configuration).
	 */
	public static function ajax_test_connection(): void {
		check_ajax_referer( 'optooki_test_connection', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'optooki' ) ), 403 );
		}

		$settings = optooki_get_settings();
		if ( empty( $settings['api_url'] ) || empty( $settings['site_id'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Fill in and save the server URL and the site ID first.', 'optooki' ) ) );
		}

		// The server actually used: official, or declared in wp-config.php.
		$url = optooki_api_url() . '/v1/public/sites/' . rawurlencode( $settings['site_id'] ) . '/config';
		// The address comes from a setting: wp_safe_remote_get() refuses local and private
		// network addresses and redirections to them.
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout' => 10,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			wp_send_json_error(
				array(
					/* translators: %s: network error message. */
					'message' => sprintf( __( 'Cannot connect: %s', 'optooki' ), $response->get_error_message() ),
				)
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 404 === $code ) {
			wp_send_json_error( array( 'message' => __( 'Site not found or not published. Check the site ID and publish the banner from your Optooki dashboard.', 'optooki' ) ) );
		}
		if ( 200 !== $code ) {
			wp_send_json_error(
				array(
					/* translators: %d: HTTP status code. */
					'message' => sprintf( __( 'The server answered with HTTP status %d.', 'optooki' ), $code ),
				)
			);
		}

		$config = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $config ) || empty( $config['siteId'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Unexpected answer: this is not an Optooki configuration.', 'optooki' ) ) );
		}

		if ( isset( $config['status'] ) && 'suspended' === $config['status'] ) {
			wp_send_json_error( array( 'message' => __( 'Connected, but the banner is suspended: the plan of your Optooki account must be settled (Billing page of the dashboard). Until then, no banner is shown and trackers stay blocked.', 'optooki' ) ) );
		}

		$layout = isset( $config['appearance']['layout'] ) ? sanitize_key( (string) $config['appearance']['layout'] ) : '?';
		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: 1: publication number, 2: banner layout (box, bar, island, modal or panel). */
					__( 'Connected! Publication #%1$s, layout "%2$s".', 'optooki' ),
					isset( $config['revision'] ) ? (int) $config['revision'] : 0,
					$layout
				),
			)
		);
	}

	/**
	 * Checkbox styled as a switch.
	 *
	 * @param string               $key      Setting key.
	 * @param string               $label    Label.
	 * @param string               $help     Help text.
	 * @param array<string, mixed> $settings Current settings.
	 */
	private static function toggle( string $key, string $label, string $help, array $settings ): void {
		$id     = 'optooki-' . str_replace( '_', '-', $key );
		$locked = array_key_exists( $key, optooki_locked_settings() );
		?>
		<div class="optooki-toggle-row">
			<label class="optooki-switch" for="<?php echo esc_attr( $id ); ?>">
				<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( OPTOOKI_OPTION . '[' . $key . ']' ); ?>" value="1" <?php checked( ! empty( $settings[ $key ] ) ); ?> <?php disabled( $locked ); ?> />
				<span class="optooki-switch__track" aria-hidden="true"></span>
			</label>
			<div>
				<label class="optooki-toggle-row__label" for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
				<p class="optooki-help"><?php echo esc_html( $help ); ?></p>
				<?php if ( $locked ) : ?>
					<p class="optooki-locked"><?php esc_html_e( 'Set in wp-config.php: it cannot be changed here.', 'optooki' ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders the settings page.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$settings   = optooki_get_settings();
		$script_url = optooki_script_url();
		$configured = '' !== $script_url;
		$active     = $configured && ! empty( $settings['enabled'] );
		?>
		<div class="wrap optooki-wrap">
			<header class="optooki-header">
				<div class="optooki-brand">
					<img class="optooki-logo" src="<?php echo esc_url( OPTOOKI_URL . 'assets/icon.svg' ); ?>" width="44" height="44" alt="" />
					<div>
						<h1><?php esc_html_e( 'Optooki', 'optooki' ); ?></h1>
						<p><?php esc_html_e( 'Cookie consent banner and consent records.', 'optooki' ); ?></p>
					</div>
				</div>
				<?php if ( $active ) : ?>
					<span class="optooki-badge optooki-badge--ok"><span class="optooki-dot"></span><?php esc_html_e( 'Banner active', 'optooki' ); ?></span>
				<?php elseif ( $configured ) : ?>
					<span class="optooki-badge optooki-badge--warn"><span class="optooki-dot"></span><?php esc_html_e( 'Banner disabled', 'optooki' ); ?></span>
				<?php else : ?>
					<span class="optooki-badge optooki-badge--off"><span class="optooki-dot"></span><?php esc_html_e( 'Not configured', 'optooki' ); ?></span>
				<?php endif; ?>
			</header>

			<?php
			// Notices are printed by WordPress core for pages under Settings (options-head.php),
			// then moved by core after this marker, below the header.
			?>
			<?php if ( optooki_api_url_replaced() ) : ?>
				<div class="notice notice-warning"><p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: saved server address, 2: address of the official Optooki server. */
						__( 'The saved server address (%1$s) is neither an official Optooki server nor the self-hosted server declared in wp-config.php: the banner is loaded from %2$s instead.', 'optooki' ),
						(string) $settings['api_url'],
						optooki_official_servers()[0]
					)
				);
				?>
				</p></div>
			<?php endif; ?>
			<?php
			list( $optooki_notice_type, $optooki_notice ) = Optooki_Connect::notice();
			if ( '' !== $optooki_notice ) :
				?>
				<div class="notice notice-<?php echo esc_attr( $optooki_notice_type ); ?> is-dismissible"><p><?php echo esc_html( $optooki_notice ); ?></p></div>
			<?php endif; ?>
			<?php $optooki_fixed = Optooki_Health::notice(); ?>
			<?php if ( '' !== $optooki_fixed ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $optooki_fixed ); ?></p></div>
			<?php endif; ?>
			<hr class="wp-header-end" />

			<?php
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choice of tab only.
			$optooki_tab = isset( $_GET['tab'] ) && 'journal' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ? 'journal' : 'settings';
			$optooki_url = admin_url( 'options-general.php?page=optooki' );
			?>
			<nav class="optooki-tabs" aria-label="<?php esc_attr_e( 'Optooki sections', 'optooki' ); ?>">
				<a class="optooki-tabs__tab" href="<?php echo esc_url( $optooki_url ); ?>"<?php echo 'settings' === $optooki_tab ? ' aria-current="page"' : ''; ?>><?php esc_html_e( 'Settings', 'optooki' ); ?></a>
				<a class="optooki-tabs__tab" href="<?php echo esc_url( add_query_arg( 'tab', 'journal', $optooki_url ) ); ?>"<?php echo 'journal' === $optooki_tab ? ' aria-current="page"' : ''; ?>><?php esc_html_e( 'Consent records', 'optooki' ); ?></a>
			</nav>

			<?php if ( 'journal' === $optooki_tab ) : ?>
				<?php Optooki_Journal::render(); ?>
		</div>
				<?php
				return;
			endif;
			?>

			<?php Optooki_Health::render_card(); ?>

			<div class="optooki-grid">
				<form method="post" action="options.php" class="optooki-main">
					<?php settings_fields( self::GROUP ); ?>

					<section class="optooki-card">
						<h2><?php esc_html_e( 'Connection', 'optooki' ); ?></h2>
						<?php $optooki_link = Optooki_Connect::connection(); ?>
						<?php if ( $optooki_link ) : ?>
							<div class="optooki-connect optooki-connect--linked">
								<p class="optooki-connect__title">
									<span class="optooki-dot optooki-dot--ok" aria-hidden="true"></span>
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: name of the site in the Optooki dashboard. */
											__( 'Connected to "%s" in Optooki', 'optooki' ),
											'' !== (string) ( $optooki_link['site_name'] ?? '' ) ? (string) $optooki_link['site_name'] : (string) $settings['site_id']
										)
									);
									?>
								</p>
								<p class="optooki-help"><?php esc_html_e( 'The banner settings are filled in. The figures show up in the Optooki widget of your WordPress dashboard.', 'optooki' ); ?></p>
								<p class="optooki-connect__actions">
									<?php if ( ! empty( $optooki_link['dashboard_url'] ) ) : ?>
										<a class="button optooki-button-secondary" href="<?php echo esc_url( (string) $optooki_link['dashboard_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open the Optooki dashboard', 'optooki' ); ?></a>
									<?php endif; ?>
									<a class="optooki-link-danger" href="<?php echo esc_url( Optooki_Connect::disconnect_url() ); ?>"><?php esc_html_e( 'Disconnect', 'optooki' ); ?></a>
								</p>
							</div>
						<?php else : ?>
							<div class="optooki-connect">
								<a class="button button-primary optooki-button-primary optooki-connect__button" href="<?php echo esc_url( Optooki_Connect::connect_url() ); ?>"><?php esc_html_e( 'Connect to Optooki', 'optooki' ); ?></a>
								<p class="optooki-help"><?php esc_html_e( 'Sign in to Optooki, pick or create the site: the settings below are filled in for you. No account yet? You can create one on the way.', 'optooki' ); ?></p>
							</div>
						<?php endif; ?>
						<details class="optooki-manual" <?php echo ( ( ! $optooki_link && '' !== (string) $settings['site_id'] ) || array_key_exists( 'site_id', optooki_locked_settings() ) ) ? 'open' : ''; ?>>
							<summary><?php esc_html_e( 'Enter the values by hand', 'optooki' ); ?></summary>
						<p class="optooki-card__intro"><?php esc_html_e( 'You will find these values in your Optooki dashboard, in the "Installation" tab of the site.', 'optooki' ); ?></p>

						<div class="optooki-field">
							<label for="optooki-api-url"><?php esc_html_e( 'Server URL', 'optooki' ); ?></label>
							<input type="url" id="optooki-api-url" class="optooki-input" name="<?php echo esc_attr( OPTOOKI_OPTION ); ?>[api_url]" <?php disabled( array_key_exists( 'api_url', optooki_locked_settings() ) ); ?> value="<?php echo esc_attr( '' !== (string) $settings['api_url'] ? (string) $settings['api_url'] : Optooki_Connect::server() ); ?>" placeholder="https://consent.optooki.com" autocomplete="off" />
						</div>

						<div class="optooki-field">
							<label for="optooki-site-id"><?php esc_html_e( 'Site ID', 'optooki' ); ?></label>
							<input type="text" id="optooki-site-id" class="optooki-input optooki-input--mono" name="<?php echo esc_attr( OPTOOKI_OPTION ); ?>[site_id]" <?php disabled( array_key_exists( 'site_id', optooki_locked_settings() ) ); ?> value="<?php echo esc_attr( (string) $settings['site_id'] ); ?>" pattern="[A-Za-z0-9_-]{4,64}" placeholder="site_xxxxxxxx" autocomplete="off" />
						</div>

						<?php if ( array_key_exists( 'site_id', optooki_locked_settings() ) ) : ?>
							<p class="optooki-locked"><?php esc_html_e( 'The server and the site ID are set in wp-config.php: they cannot be changed here.', 'optooki' ); ?></p>
						<?php endif; ?>
						<div class="optooki-test">
							<button type="button" class="button optooki-button-secondary" id="optooki-test" <?php disabled( ! $configured ); ?>>
								<?php esc_html_e( 'Test the connection', 'optooki' ); ?>
							</button>
							<span class="optooki-test__result" id="optooki-test-result" role="status" aria-live="polite"></span>
						</div>
						</details>
					</section>

					<section class="optooki-card">
						<h2><?php esc_html_e( 'Behavior', 'optooki' ); ?></h2>
						<?php
						self::toggle( 'enabled', __( 'Show the banner', 'optooki' ), __( 'Adds the Optooki script at the very top of the <head> on every public page.', 'optooki' ), $settings );
						self::toggle( 'auto_block_wp_scripts', __( 'Block trackers automatically', 'optooki' ), null !== Optooki_Remote::patterns() ? __( 'Holds the scripts and embeds (videos, maps…) of the services declared in your Optooki dashboard until the visitor consents.', 'optooki' ) : __( 'Holds the scripts and embeds of the services declared in your Optooki dashboard until the visitor consents. Until the list is read, common trackers (Google Analytics, Meta, YouTube…) are held.', 'optooki' ), $settings );
						self::toggle( 'wp_consent_api', __( 'WP Consent API compatibility', 'optooki' ), __( 'Shares the visitor\'s choices with compatible plugins (WooCommerce, Site Kit…). Requires the WP Consent API plugin.', 'optooki' ), $settings );
						self::toggle( 'exclude_logged_in_admins', __( 'Hide for administrators', 'optooki' ), __( 'The banner is not loaded for logged-in administrators.', 'optooki' ), $settings );
						?>
					</section>

					<div class="optooki-actions">
						<?php submit_button( __( 'Save settings', 'optooki' ), 'primary optooki-button-primary', 'submit', false ); ?>
					</div>
				</form>

				<aside class="optooki-side">
					<section class="optooki-card">
						<h2><?php esc_html_e( 'Set up in 3 steps', 'optooki' ); ?></h2>
						<ol class="optooki-steps">
							<li><strong><?php esc_html_e( 'Connect to Optooki', 'optooki' ); ?></strong><span><?php esc_html_e( 'and pick or create your site: the settings fill in on their own.', 'optooki' ); ?></span></li>
							<li><strong><?php esc_html_e( 'Customize the banner', 'optooki' ); ?></strong><span><?php esc_html_e( 'in the Optooki dashboard.', 'optooki' ); ?></span></li>
							<li><strong><?php esc_html_e( 'Publish', 'optooki' ); ?></strong><span><?php esc_html_e( 'the configuration. You are live!', 'optooki' ); ?></span></li>
						</ol>
					</section>

					<section class="optooki-card">
						<h2><?php esc_html_e( 'Banner script', 'optooki' ); ?></h2>
						<div class="optooki-snippet">
							<code id="optooki-snippet"><?php echo esc_html( $configured ? $script_url : 'https://consent.example.com/s/site_xxxxxxxx.js' ); ?></code>
							<button type="button" class="optooki-copy" data-copy-target="optooki-snippet"><?php esc_html_e( 'Copy', 'optooki' ); ?></button>
						</div>
						<p class="optooki-help"><?php esc_html_e( 'Loaded automatically at the top of every page: there is nothing to paste into your theme.', 'optooki' ); ?></p>
					</section>

					<section class="optooki-card">
						<h2><?php esc_html_e( 'Cookie policy page', 'optooki' ); ?></h2>
						<?php $optooki_policy = Optooki_Pages::policy_page(); ?>
						<?php if ( $optooki_policy ) : ?>
							<p class="optooki-help">
								<?php
								echo esc_html(
									'publish' === $optooki_policy->post_status
										? __( 'Your page lists the cookies of the site, kept up to date from your Optooki dashboard.', 'optooki' )
										: __( 'The page is ready as a draft: read it, then publish it.', 'optooki' )
								);
								?>
							</p>
							<p class="optooki-side-actions">
								<a class="button optooki-button-secondary" href="<?php echo esc_url( (string) get_edit_post_link( $optooki_policy->ID, 'url' ) ); ?>"><?php esc_html_e( 'Edit the page', 'optooki' ); ?></a>
								<?php if ( 'publish' === $optooki_policy->post_status ) : ?>
									<a href="<?php echo esc_url( (string) get_permalink( $optooki_policy ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View', 'optooki' ); ?></a>
								<?php endif; ?>
							</p>
						<?php else : ?>
							<p class="optooki-help"><?php esc_html_e( 'A page with a short text, the "Manage cookies" button and the list of cookies, which follows your Optooki dashboard. Created as a draft.', 'optooki' ); ?></p>
							<p class="optooki-side-actions"><a class="button optooki-button-secondary" href="<?php echo esc_url( Optooki_Pages::create_url() ); ?>"><?php esc_html_e( 'Create the page', 'optooki' ); ?></a></p>
						<?php endif; ?>
					</section>

					<section class="optooki-card">
						<h2><?php esc_html_e( 'Blocks and shortcodes', 'optooki' ); ?></h2>
						<p class="optooki-help"><?php esc_html_e( 'In the block editor and in Elementor, look for "Manage cookies button" and "Cookie list". Elsewhere:', 'optooki' ); ?></p>
						<dl class="optooki-shortcodes">
							<dt><code>[optooki_preferences]</code></dt>
							<dd><?php esc_html_e( '"Manage cookies" button (label and class attributes).', 'optooki' ); ?></dd>
							<dt><code>[optooki_cookie_list]</code></dt>
							<dd><?php esc_html_e( 'Table of cookies by category, for your cookie policy.', 'optooki' ); ?></dd>
							<dt><code>#optooki</code></dt>
							<dd><?php esc_html_e( 'Use this custom link in a menu to open the preferences.', 'optooki' ); ?></dd>
						</dl>
					</section>
				</aside>
			</div>
		</div>
		<?php
	}
}

<?php
/**
 * "Connect to Optooki" button and the dashboard widget.
 *
 * The button sends the administrator to the Optooki dashboard (through the server's
 * /v1/connect/start address), where they pick or create the site. The dashboard comes back to
 * the settings page with a one-time code, exchanged here, server to server, for the site ID and
 * a read-only token. The token only reads the summary shown by the dashboard widget.
 *
 * @package Optooki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Link with the Optooki dashboard.
 */
final class Optooki_Connect {

	/** Option holding the link: token, site name, dashboard address. Never autoloaded. */
	public const OPTION = 'optooki_connection';

	/** Cached summary for the dashboard widget. */
	private const SUMMARY_CACHE = 'optooki_summary';

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_action( 'admin_post_optooki_connect', array( __CLASS__, 'start' ) );
		add_action( 'admin_post_optooki_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'load-settings_page_optooki', array( __CLASS__, 'handle_return' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'add_widget' ) );
	}

	/**
	 * Server used for the link: the self-hosted server declared in wp-config.php, otherwise the
	 * saved one when it is allowed, otherwise the official server.
	 */
	public static function server(): string {
		$custom = optooki_custom_server();
		if ( '' !== $custom ) {
			return $custom;
		}
		$saved = optooki_api_url();
		return '' !== $saved ? $saved : optooki_official_servers()[0];
	}

	/**
	 * Saved link, or null.
	 *
	 * @return array<string, string>|null
	 */
	public static function connection(): ?array {
		$link = get_option( self::OPTION );
		return is_array( $link ) && ! empty( $link['token'] ) ? $link : null;
	}

	/**
	 * Address the dashboard comes back to: the settings page.
	 */
	private static function return_url(): string {
		return admin_url( 'options-general.php?page=optooki' );
	}

	/**
	 * Address of the "Connect" button.
	 */
	public static function connect_url(): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=optooki_connect' ), 'optooki_connect' );
	}

	/**
	 * Address of the "Disconnect" button.
	 */
	public static function disconnect_url(): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=optooki_disconnect' ), 'optooki_disconnect' );
	}

	/**
	 * Name of the state kept for the current user between the button and the return.
	 */
	private static function state_key(): string {
		return 'optooki_connect_state_' . get_current_user_id();
	}

	/**
	 * "Connect" button: remembers a random state, then opens the Optooki dashboard.
	 */
	public static function start(): void {
		check_admin_referer( 'optooki_connect' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'optooki' ), '', array( 'response' => 403 ) );
		}
		$state = wp_generate_password( 32, false, false );
		set_transient( self::state_key(), $state, 15 * MINUTE_IN_SECONDS );
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$url  = add_query_arg(
			array(
				'platform' => 'wordpress',
				'return'   => rawurlencode( self::return_url() ),
				'state'    => $state,
				'domain'   => rawurlencode( $host ),
			),
			self::server() . '/v1/connect/start'
		);
		// The server is official or declared in wp-config.php: an external address on purpose.
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * Back from the dashboard on the settings page: checks the state, exchanges the code.
	 */
	public static function handle_return(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the random state replaces the nonce: it was set by the button for this user.
		if ( ! isset( $_GET['optooki_state'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$state    = sanitize_text_field( wp_unslash( (string) $_GET['optooki_state'] ) );
		$code     = isset( $_GET['optooki_code'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['optooki_code'] ) ) : '';
		$error    = isset( $_GET['optooki_error'] ) ? sanitize_key( wp_unslash( (string) $_GET['optooki_error'] ) ) : '';
		// phpcs:enable
		$expected = get_transient( self::state_key() );
		delete_transient( self::state_key() );

		$result = 'cancelled';
		if ( '' === $error ) {
			$result = is_string( $expected ) && '' !== $expected && hash_equals( $expected, $state )
				? self::exchange( $code )
				: 'state';
		}
		wp_safe_redirect( add_query_arg( 'optooki_connected', $result, self::return_url() ) );
		exit;
	}

	/**
	 * Exchanges the one-time code for the site ID and a read-only token.
	 *
	 * @param string $code Code from the dashboard.
	 * @return string "ok", or the reason of the failure.
	 */
	public static function exchange( string $code ): string {
		if ( ! preg_match( '/^[A-Za-z0-9_-]{20,200}$/', $code ) ) {
			return 'code';
		}
		$server   = self::server();
		$response = wp_safe_remote_post(
			$server . '/v1/connect/exchange',
			array(
				'timeout' => 15,
				'headers' => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'code'      => $code,
						'returnUrl' => self::return_url(),
					)
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return 'network';
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return 'code';
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || empty( $data['siteId'] ) || empty( $data['token'] )
			|| ! preg_match( '/^[A-Za-z0-9_-]{4,64}$/', (string) $data['siteId'] )
			|| ! preg_match( '/^opk_[A-Za-z0-9_-]{20,200}$/', (string) $data['token'] ) ) {
			return 'code';
		}

		$settings            = optooki_get_settings();
		$settings['site_id'] = (string) $data['siteId'];
		// The address returned by the server is kept only if it is allowed; otherwise the one
		// that answered.
		$api_url             = isset( $data['apiUrl'] ) ? untrailingslashit( (string) $data['apiUrl'] ) : '';
		$settings['api_url'] = '' !== $api_url && optooki_is_allowed_api_url( $api_url ) ? $api_url : $server;
		update_option( OPTOOKI_OPTION, $settings );

		$dashboard = isset( $data['dashboardUrl'] ) ? esc_url_raw( (string) $data['dashboardUrl'], array( 'https', 'http' ) ) : '';
		update_option(
			self::OPTION,
			array(
				'token'         => (string) $data['token'],
				'site_name'     => isset( $data['siteName'] ) ? sanitize_text_field( (string) $data['siteName'] ) : '',
				'dashboard_url' => $dashboard,
				'linked_at'     => gmdate( 'c' ),
			),
			false
		);
		delete_transient( self::SUMMARY_CACHE );
		return 'ok';
	}

	/**
	 * "Disconnect": revokes the token on the server (best effort), then forgets it. The banner
	 * keeps working: the site ID stays.
	 */
	public static function disconnect(): void {
		check_admin_referer( 'optooki_disconnect' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'optooki' ), '', array( 'response' => 403 ) );
		}
		$link = self::connection();
		if ( $link ) {
			wp_safe_remote_post(
				self::server() . '/v1/connect/revoke',
				array(
					'timeout' => 10,
					'headers' => array( 'Authorization' => 'Bearer ' . $link['token'] ),
				)
			);
		}
		delete_option( self::OPTION );
		delete_transient( self::SUMMARY_CACHE );
		wp_safe_redirect( add_query_arg( 'optooki_connected', 'disconnected', self::return_url() ) );
		exit;
	}

	/**
	 * Message shown on the settings page after a link attempt, or an empty string.
	 *
	 * @return array{0: string, 1: string} Notice type and message.
	 */
	public static function notice(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$result = isset( $_GET['optooki_connected'] ) ? sanitize_key( wp_unslash( (string) $_GET['optooki_connected'] ) ) : '';
		switch ( $result ) {
			case 'ok':
				return array( 'success', __( 'Connected to Optooki. The site ID is filled in and the dashboard widget is ready.', 'optooki' ) );
			case 'disconnected':
				return array( 'info', __( 'Disconnected. The banner keeps working with the same site ID.', 'optooki' ) );
			case 'cancelled':
				return array( 'info', __( 'Connection cancelled.', 'optooki' ) );
			case 'network':
				return array( 'error', __( 'The Optooki server could not be reached. Try again in a moment.', 'optooki' ) );
			case 'state':
			case 'code':
				return array( 'error', __( 'The connection link has expired or was already used. Click "Connect to Optooki" again.', 'optooki' ) );
		}
		return array( '', '' );
	}

	/**
	 * Summary of the last 30 days, cached 15 minutes. Null when not linked or unreachable.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function summary(): ?array {
		$link = self::connection();
		if ( ! $link ) {
			return null;
		}
		$cached = get_transient( self::SUMMARY_CACHE );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$response = wp_safe_remote_get(
			self::server() . '/v1/connect/summary',
			array(
				'timeout' => 8,
				'headers' => array(
					'Authorization' => 'Bearer ' . $link['token'],
					'Accept'        => 'application/json',
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 401 === $code ) {
			// Revoked from the dashboard: the widget offers to connect again.
			delete_option( self::OPTION );
			return null;
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $data ) || ! isset( $data['consents'] ) ) {
			return null;
		}
		set_transient( self::SUMMARY_CACHE, $data, 15 * MINUTE_IN_SECONDS );
		return $data;
	}

	/**
	 * Forgets the cached summary: the next read asks the server again.
	 */
	public static function flush_summary(): void {
		delete_transient( self::SUMMARY_CACHE );
	}

	/**
	 * Adds the widget for administrators.
	 */
	public static function add_widget(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_add_dashboard_widget( 'optooki_summary', __( 'Optooki: cookie consent', 'optooki' ), array( __CLASS__, 'render_widget' ) );
		wp_enqueue_style( 'optooki-admin', OPTOOKI_URL . 'assets/admin.css', array(), OPTOOKI_VERSION );
	}

	/**
	 * Small bar chart of the daily consents (inline SVG, no script).
	 *
	 * @param array<int, array<string, mixed>> $daily Days of the period.
	 */
	private static function chart( array $daily ): string {
		$max = 1;
		foreach ( $daily as $day ) {
			$max = max( $max, (int) ( $day['total'] ?? 0 ) );
		}
		$count = max( 1, count( $daily ) );
		$width = 300 / $count;
		$bars  = '';
		foreach ( array_values( $daily ) as $i => $day ) {
			$total    = (int) ( $day['total'] ?? 0 );
			$accepted = (int) ( $day['acceptAll'] ?? 0 );
			$h        = $total ? max( 2, round( 56 * $total / $max, 1 ) ) : 0;
			$ha       = $total ? round( $h * $accepted / $total, 1 ) : 0;
			$x        = round( $i * $width + 1, 1 );
			$w        = round( max( 1, $width - 2 ), 1 );
			if ( $h > 0 ) {
				$bars .= sprintf( '<rect x="%s" y="%s" width="%s" height="%s" rx="1.5" class="optooki-chart__all"/>', $x, 60 - $h, $w, $h );
			}
			if ( $ha > 0 ) {
				$bars .= sprintf( '<rect x="%s" y="%s" width="%s" height="%s" rx="1.5" class="optooki-chart__accepted"/>', $x, 60 - $ha, $w, $ha );
			}
		}
		return '<svg class="optooki-chart" viewBox="0 0 300 60" preserveAspectRatio="none" aria-hidden="true">' . $bars . '</svg>';
	}

	/**
	 * Renders the widget.
	 */
	public static function render_widget(): void {
		$settings     = optooki_get_settings();
		$data         = self::summary();
		$link         = self::connection(); // Read after the summary: a revoked token is forgotten.
		$settings_url = admin_url( 'options-general.php?page=optooki' );

		if ( ! $link ) {
			?>
			<div class="optooki-widget">
				<p class="optooki-widget__intro">
					<?php
					echo esc_html(
						'' === (string) $settings['site_id']
							? __( 'Connect your Optooki account to set up the banner in one click and follow your consents here.', 'optooki' )
							: __( 'Connect your Optooki account to follow your consents and the last scan here.', 'optooki' )
					);
					?>
				</p>
				<a class="button button-primary" href="<?php echo esc_url( self::connect_url() ); ?>"><?php esc_html_e( 'Connect to Optooki', 'optooki' ); ?></a>
			</div>
			<?php
			return;
		}

		if ( ! $data ) {
			?>
			<div class="optooki-widget">
				<p class="optooki-widget__intro"><?php esc_html_e( 'The Optooki server could not be reached. The figures will come back on their own.', 'optooki' ); ?></p>
			</div>
			<?php
			return;
		}

		$consents  = is_array( $data['consents'] ) ? $data['consents'] : array();
		$total     = (int) ( $consents['total'] ?? 0 );
		$rate      = isset( $consents['acceptRate'] ) && null !== $consents['acceptRate'] ? (float) $consents['acceptRate'] : null;
		$scan      = isset( $data['lastScan'] ) && is_array( $data['lastScan'] ) ? $data['lastScan'] : null;
		$dashboard = ! empty( $link['dashboard_url'] ) ? $link['dashboard_url'] : '';
		$site      = isset( $data['site']['name'] ) ? (string) $data['site']['name'] : (string) ( $link['site_name'] ?? '' );
		?>
		<div class="optooki-widget">
			<p class="optooki-widget__site">
				<?php if ( ! empty( $data['published'] ) ) : ?>
					<span class="optooki-badge optooki-badge--ok"><span class="optooki-dot"></span><?php esc_html_e( 'Banner published', 'optooki' ); ?></span>
				<?php else : ?>
					<span class="optooki-badge optooki-badge--warn"><span class="optooki-dot"></span><?php esc_html_e( 'Not published yet', 'optooki' ); ?></span>
				<?php endif; ?>
				<span class="optooki-widget__name"><?php echo esc_html( $site ); ?></span>
			</p>
			<div class="optooki-widget__stats">
				<div>
					<span class="optooki-widget__value"><?php echo esc_html( null === $rate ? '–' : number_format_i18n( $rate * 100 ) . ' %' ); ?></span>
					<span class="optooki-widget__label"><?php esc_html_e( 'accept all', 'optooki' ); ?></span>
				</div>
				<div>
					<span class="optooki-widget__value"><?php echo esc_html( number_format_i18n( $total ) ); ?></span>
					<span class="optooki-widget__label"><?php esc_html_e( 'consents in 30 days', 'optooki' ); ?></span>
				</div>
			</div>
			<?php
			echo self::chart( isset( $consents['daily'] ) && is_array( $consents['daily'] ) ? $consents['daily'] : array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- numbers and fixed markup only.
			?>
			<p class="optooki-widget__legend"><span class="optooki-legend optooki-legend--accepted"></span><?php esc_html_e( 'Accept all', 'optooki' ); ?> <span class="optooki-legend"></span><?php esc_html_e( 'Other choices', 'optooki' ); ?></p>
			<p class="optooki-widget__scan">
				<?php
				if ( $scan ) {
					$when = strtotime( (string) $scan['at'] );
					echo esc_html(
						sprintf(
							/* translators: 1: date of the last scan, 2: number of problems, 3: number of warnings. */
							__( 'Last scan on %1$s. Problems: %2$d, warnings: %3$d.', 'optooki' ),
							$when ? date_i18n( (string) get_option( 'date_format' ), $when ) : '',
							(int) ( $scan['errors'] ?? 0 ),
							(int) ( $scan['warnings'] ?? 0 )
						)
					);
				} else {
					esc_html_e( 'No scan yet: run one from the Optooki dashboard to check your cookies.', 'optooki' );
				}
				?>
				<?php if ( $dashboard ) : ?>
					<a href="<?php echo esc_url( untrailingslashit( $dashboard ) . '/scanner' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Run a scan', 'optooki' ); ?></a>
				<?php endif; ?>
			</p>
			<?php $problems = Optooki_Health::problems( Optooki_Health::checks() ); ?>
			<?php if ( $problems > 0 ) : ?>
				<p class="optooki-widget__health">
					<a href="<?php echo esc_url( $settings_url . '#optooki-health' ); ?>">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: number of points to check. */
								_n( '%d point to check in the installation', '%d points to check in the installation', $problems, 'optooki' ),
								$problems
							)
						);
						?>
					</a>
				</p>
			<?php endif; ?>
			<p class="optooki-widget__actions">
				<?php if ( $dashboard ) : ?>
					<a class="button" href="<?php echo esc_url( $dashboard ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open the Optooki dashboard', 'optooki' ); ?></a>
				<?php endif; ?>
				<a href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Settings', 'optooki' ); ?></a>
			</p>
		</div>
		<?php
	}
}

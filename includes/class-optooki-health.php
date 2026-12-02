<?php
/**
 * State of the installation, in plain words.
 *
 * Lists what works and what does not, each time with the button that fixes it or leads to the
 * right place of the Optooki dashboard. Shown on the settings page and in the WordPress Site
 * Health screen.
 *
 * @package Optooki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checks of the installation.
 */
final class Optooki_Health {

	/** Plugins that read the visitor's choices through the WP Consent API. */
	private const CONSENT_API_USERS = array(
		'woocommerce'     => 'WooCommerce',
		'google-site-kit' => 'Site Kit by Google',
		'pixelyoursite'   => 'PixelYourSite',
	);

	/** Folder and main file of the WP Consent API plugin. */
	private const CONSENT_API_PLUGIN = 'wp-consent-api/wp-consent-api.php';

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_action( 'admin_post_optooki_fix', array( __CLASS__, 'fix' ) );
		add_filter( 'site_status_tests', array( __CLASS__, 'site_status_tests' ) );
	}

	/**
	 * Address of a page of the site in the Optooki dashboard, or '' when not linked.
	 *
	 * @param string $page Page of the site (cookies, scanner, settings…), '' for the overview.
	 */
	public static function dashboard_url( string $page = '' ): string {
		$link = Optooki_Connect::connection();
		$base = $link && ! empty( $link['dashboard_url'] ) ? untrailingslashit( (string) $link['dashboard_url'] ) : '';
		if ( '' === $base ) {
			return '';
		}
		return '' === $page ? $base : $base . '/' . $page;
	}

	/**
	 * Button leading to a page of the dashboard; without a link to the account, the button that
	 * makes the link instead (the dashboard address is only known once linked).
	 *
	 * @param string $label Label of the button.
	 * @param string $page  Page of the site in the dashboard.
	 * @return array{0: string, 1: string}
	 */
	private static function dashboard_action( string $label, string $page = '' ): array {
		$url = self::dashboard_url( $page );
		return '' !== $url ? array( $label, $url ) : array( __( 'Connect to Optooki', 'optooki' ), Optooki_Connect::connect_url() );
	}

	/**
	 * Address that runs one of the fixes below, protected by a nonce.
	 *
	 * @param string $fix Fix name.
	 */
	public static function fix_url( string $fix ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=optooki_fix&fix=' . rawurlencode( $fix ) ), 'optooki_fix_' . $fix );
	}

	/**
	 * Runs a fix, then goes back to the settings page.
	 */
	public static function fix(): void {
		$fix = isset( $_GET['fix'] ) ? sanitize_key( wp_unslash( $_GET['fix'] ) ) : '';
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'optooki' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'optooki_fix_' . $fix );
		$settings = get_option( OPTOOKI_OPTION, array() );
		$settings = is_array( $settings ) ? $settings : array();
		switch ( $fix ) {
			case 'enable':
				$settings['enabled'] = true;
				update_option( OPTOOKI_OPTION, $settings );
				break;
			case 'auto_block':
				$settings['auto_block_wp_scripts'] = true;
				update_option( OPTOOKI_OPTION, $settings );
				break;
			case 'consent_api':
				$settings['wp_consent_api'] = true;
				update_option( OPTOOKI_OPTION, $settings );
				break;
			case 'refresh':
				Optooki_Remote::refresh();
				Optooki_Connect::flush_summary();
				break;
		}
		wp_safe_redirect( admin_url( 'options-general.php?page=optooki&optooki_fixed=' . rawurlencode( $fix ) . '#optooki-health' ) );
		exit;
	}

	/**
	 * Message shown after a fix, or an empty string.
	 */
	public static function notice(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$fix = isset( $_GET['optooki_fixed'] ) ? sanitize_key( wp_unslash( (string) $_GET['optooki_fixed'] ) ) : '';
		switch ( $fix ) {
			case 'enable':
				return __( 'The banner is turned on.', 'optooki' );
			case 'auto_block':
				return __( 'Trackers added by WordPress are now held until consent.', 'optooki' );
			case 'consent_api':
				return __( 'The visitor\'s choices are now shared with your plugins.', 'optooki' );
			case 'refresh':
				return __( 'Settings read again from Optooki.', 'optooki' );
		}
		return '';
	}

	/**
	 * One check.
	 *
	 * @param string                                 $id          Identifier.
	 * @param string                                 $status      good, info, recommended or critical.
	 * @param string                                 $label       What it says, in one line.
	 * @param string                                 $description What it means and what to do.
	 * @param array<int, array{0: string, 1: string}> $actions     [label, url] pairs.
	 * @return array<string, mixed>
	 */
	private static function item( string $id, string $status, string $label, string $description = '', array $actions = array() ): array {
		return array(
			'id'          => $id,
			'status'      => $status,
			'label'       => $label,
			'description' => $description,
			'actions'     => array_values(
				array_filter(
					$actions,
					static function ( $action ) {
						return '' !== $action[1];
					}
				)
			),
		);
	}

	/**
	 * Is a plugin installed (whatever its state)?
	 *
	 * @param string $file Plugin file, relative to the plugins folder.
	 */
	private static function installed( string $file ): bool {
		return file_exists( trailingslashit( WP_PLUGIN_DIR ) . $file );
	}

	/**
	 * Every check, the most serious first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function checks(): array {
		$settings = optooki_get_settings();
		$items    = array();

		if ( '' === optooki_script_url() ) {
			$items[] = self::item(
				'setup',
				'critical',
				__( 'The banner is not set up', 'optooki' ),
				__( 'Connect your Optooki account, or enter the server address and the site ID by hand.', 'optooki' ),
				array( array( __( 'Connect to Optooki', 'optooki' ), Optooki_Connect::connect_url() ) )
			);
			return $items;
		}

		$link    = Optooki_Connect::connection();
		$active  = array_flip( Optooki_Compat::active_folders() );
		$remote  = Optooki_Remote::data();
		$summary = Optooki_Connect::summary();

		// Banner shown at all.
		if ( empty( $settings['enabled'] ) ) {
			$items[] = self::item(
				'enabled',
				'critical',
				__( 'The banner is turned off', 'optooki' ),
				__( 'Visitors see no banner and trackers are not held: no consent is asked.', 'optooki' ),
				array( array( __( 'Turn the banner on', 'optooki' ), self::fix_url( 'enable' ) ) )
			);
		}

		// Published configuration, read from the server.
		$error = null === $remote ? 'none' : (string) ( $remote['error'] ?? '' );
		if ( 'not_published' === $error ) {
			$items[] = self::item(
				'published',
				'critical',
				__( 'The banner is not published yet', 'optooki' ),
				__( 'Nothing shows on the site until you publish the configuration from the Optooki dashboard.', 'optooki' ),
				array(
					self::dashboard_action( __( 'Publish in Optooki', 'optooki' ) ),
					array( __( 'Check again', 'optooki' ), self::fix_url( 'refresh' ) ),
				)
			);
		} elseif ( null !== $remote && 'suspended' === ( $remote['status'] ?? '' ) ) {
			$items[] = self::item(
				'suspended',
				'critical',
				__( 'The site is suspended in Optooki', 'optooki' ),
				__( 'The banner is no longer served. Check the subscription in the Optooki dashboard.', 'optooki' ),
				array( self::dashboard_action( __( 'Open the Optooki dashboard', 'optooki' ) ) )
			);
		} elseif ( 'unreachable' === $error || 'none' === $error ) {
			$items[] = self::item(
				'remote',
				'recommended',
				'unreachable' === $error ? __( 'The Optooki server could not be reached', 'optooki' ) : __( 'The list of services has not been read yet', 'optooki' ),
				isset( $remote['services'] )
					? __( 'The services read last time are still used to hold the trackers.', 'optooki' )
					: __( 'Until then, a built-in list of common trackers is held.', 'optooki' ),
				array( array( __( 'Check again', 'optooki' ), self::fix_url( 'refresh' ) ) )
			);
		} else {
			$count   = count( (array) ( $remote['services'] ?? array() ) );
			$items[] = self::item(
				'remote',
				'good',
				sprintf(
					/* translators: %d: number of services declared in the Optooki dashboard. */
					_n( '%d service read from your Optooki dashboard', '%d services read from your Optooki dashboard', $count, 'optooki' ),
					$count
				),
				sprintf(
					/* translators: %s: time since the last update, for example "2 hours". */
					__( 'Their scripts and embeds wait for consent. Updated %s ago.', 'optooki' ),
					human_time_diff( (int) ( $remote['fetched_at'] ?? time() ) )
				),
				array( array( __( 'Update now', 'optooki' ), self::fix_url( 'refresh' ) ) )
			);
		}

		// Automatic blocking: in the plugin, and in the banner configuration.
		if ( empty( $settings['auto_block_wp_scripts'] ) ) {
			$items[] = self::item(
				'auto_block',
				'recommended',
				__( 'Trackers added by WordPress are not held', 'optooki' ),
				__( 'Scripts and embeds of your plugins and theme load before the visitor answers.', 'optooki' ),
				array( array( __( 'Hold them', 'optooki' ), self::fix_url( 'auto_block' ) ) )
			);
		}
		if ( null !== $remote && isset( $remote['auto_block'] ) && ! $remote['auto_block'] ) {
			$items[] = self::item(
				'banner_block',
				'recommended',
				__( 'Automatic blocking is off in the banner', 'optooki' ),
				__( 'Trackers added outside WordPress (by Google Tag Manager, for example) load before consent.', 'optooki' ),
				array( self::dashboard_action( __( 'Change it in Optooki', 'optooki' ), 'settings' ) )
			);
		}

		// A link made before the records could be read from WordPress only gives the statistics.
		if ( $link && is_array( $summary ) && isset( $summary['readsJournal'] ) && false === $summary['readsJournal'] ) {
			$items[] = self::item(
				'journal',
				'info',
				__( 'Connect again to read the consent records here', 'optooki' ),
				__( 'This connection was made before the records could be read from WordPress. They stay available in the Optooki dashboard.', 'optooki' ),
				array( array( __( 'Connect again', 'optooki' ), Optooki_Connect::connect_url() ) )
			);
		}

		// Last scan of the site.
		if ( $link && is_array( $summary ) ) {
			$scan = isset( $summary['lastScan'] ) && is_array( $summary['lastScan'] ) ? $summary['lastScan'] : null;
			// The server counts against the services declared today: `undeclared` for the published
			// banner, `undeclaredInDraft` for the draft. The gap is what is declared but not
			// published yet (older servers only send the first one).
			$published  = (int) ( $scan['undeclared'] ?? 0 );
			$undeclared = isset( $scan['undeclaredInDraft'] ) ? min( $published, (int) $scan['undeclaredInDraft'] ) : $published;
			$pending    = $published - $undeclared;
			if ( ! $scan ) {
				$items[] = self::item(
					'scan',
					'recommended',
					__( 'Your site has never been scanned', 'optooki' ),
					__( 'A scan lists the cookies your pages really set, and shows those you have not declared.', 'optooki' ),
					array( self::dashboard_action( __( 'Run a scan', 'optooki' ), 'scanner' ) )
				);
			} elseif ( 0 === $undeclared && $pending > 0 ) {
				$items[] = self::item(
					'scan',
					'recommended',
					sprintf(
						/* translators: %d: number of cookies declared in the dashboard but not published yet. */
						_n( '%d declared cookie is not published yet', '%d declared cookies are not published yet', $pending, 'optooki' ),
						$pending
					),
					__( 'They are declared in the Optooki dashboard, but the banner only holds them once you publish it again ("Publish" button at the top of the dashboard).', 'optooki' ),
					array( self::dashboard_action( __( 'Publish in Optooki', 'optooki' ), 'cookies' ) )
				);
			} elseif ( $undeclared > 0 ) {
				$items[] = self::item(
					'scan',
					'recommended',
					sprintf(
						/* translators: %d: number of cookies found by the scan and not declared. */
						_n( '%d cookie found on your site is not declared', '%d cookies found on your site are not declared', $undeclared, 'optooki' ),
						$undeclared
					),
					__( 'Add them to a service so that they are listed in the banner and held until consent.', 'optooki' )
						. ( $pending > 0
							? ' ' . sprintf(
								/* translators: %d: number of cookies declared in the dashboard but not published yet. */
								_n( '%d other is declared, but not published yet.', '%d others are declared, but not published yet.', $pending, 'optooki' ),
								$pending
							)
							: '' ),
					array(
						self::dashboard_action( __( 'Declare them', 'optooki' ), 'cookies' ),
						self::dashboard_action( __( 'See the scan', 'optooki' ), 'scanner' ),
					)
				);
			} else {
				$when    = strtotime( (string) ( $scan['at'] ?? '' ) );
				$items[] = self::item(
					'scan',
					'good',
					__( 'Every cookie found by the last scan is declared', 'optooki' ),
					$when
						? sprintf(
							/* translators: %s: date of the last scan. */
							__( 'Last scan on %s.', 'optooki' ),
							date_i18n( (string) get_option( 'date_format' ), $when )
						)
						: '',
					array( self::dashboard_action( __( 'Run a new scan', 'optooki' ), 'scanner' ) )
				);
			}
		} elseif ( ! $link ) {
			$items[] = self::item(
				'link',
				'info',
				__( 'Connect your account to see the last scan here', 'optooki' ),
				__( 'The plugin then also shows the consents of the last 30 days on the WordPress dashboard.', 'optooki' ),
				array( array( __( 'Connect to Optooki', 'optooki' ), Optooki_Connect::connect_url() ) )
			);
		}

		// Another consent banner.
		foreach ( Optooki_Compat::other_banners() as $folder => $name ) {
			if ( isset( $active[ $folder ] ) ) {
				$items[] = self::item(
					'banner_' . $folder,
					'critical',
					sprintf(
						/* translators: %s: name of another cookie banner plugin. */
						__( 'Another cookie banner is active: %s', 'optooki' ),
						$name
					),
					__( 'Visitors would be asked twice, and each banner would block the scripts of the other. Turn it off.', 'optooki' ),
					array( array( __( 'Go to the plugins', 'optooki' ), admin_url( 'plugins.php' ) ) )
				);
			}
		}

		// Trackers added by plugins, and whether their service is declared.
		foreach ( Optooki_Compat::trackers() as $folder => $tracker ) {
			if ( ! isset( $active[ $folder ] ) || null === $remote || ! isset( $remote['services'] ) ) {
				continue;
			}
			$declared = false;
			foreach ( $tracker['services'] as $service ) {
				if ( Optooki_Remote::has_service( $service ) ) {
					$declared = true;
					break;
				}
			}
			$items[] = $declared
				? self::item(
					'tracker_' . $folder,
					'good',
					sprintf(
						/* translators: %s: name of a plugin that adds trackers. */
						__( '%s: its service is declared', 'optooki' ),
						$tracker['name']
					)
				)
				: self::item(
					'tracker_' . $folder,
					'recommended',
					sprintf(
						/* translators: %s: name of a plugin that adds trackers. */
						__( '%s is active, but its service is not declared', 'optooki' ),
						$tracker['name']
					),
					__( 'Add it in the Optooki dashboard so that its cookies are listed in the banner and its scripts wait for consent.', 'optooki' ),
					array( self::dashboard_action( __( 'Add the service', 'optooki' ), 'cookies' ) )
				);
		}

		// Optimization plugins.
		foreach ( Optooki_Compat::optimizers() as $folder => $optimizer ) {
			if ( ! isset( $active[ $folder ] ) ) {
				continue;
			}
			$items[] = $optimizer['handled']
				? self::item(
					'optimizer_' . $folder,
					'good',
					sprintf(
						/* translators: %s: name of an optimization plugin. */
						__( '%s: exclusions set automatically', 'optooki' ),
						$optimizer['name']
					),
					__( 'It leaves the banner and the held scripts alone.', 'optooki' )
				)
				: self::item(
					'optimizer_' . $folder,
					'recommended',
					sprintf(
						/* translators: %s: name of an optimization plugin. */
						__( '%s may delay or combine the banner', 'optooki' ),
						$optimizer['name']
					),
					sprintf(
						/* translators: 1: attribute of the banner script, 2: attribute of the held scripts. */
						__( 'To speed up your pages, it can delay or merge the JavaScript: the banner would then show too late, and trackers could run before consent. Optooki cannot set it up by itself. In its JavaScript settings, add %1$s and %2$s to the scripts excluded from delay, deferral and merging.', 'optooki' ),
						'data-optooki',
						'data-cm-category'
					),
					array( array( __( 'Go to the plugins', 'optooki' ), admin_url( 'plugins.php' ) ) )
				);
		}

		// WP Consent API, read by WooCommerce, Site Kit and others.
		$users = array();
		foreach ( self::CONSENT_API_USERS as $folder => $name ) {
			if ( isset( $active[ $folder ] ) ) {
				$users[] = $name;
			}
		}
		$api_active = isset( $active['wp-consent-api'] );
		if ( $users || ! empty( $settings['wp_consent_api'] ) ) {
			$who = $users ? implode( ', ', $users ) : __( 'your plugins', 'optooki' );
			if ( ! $api_active ) {
				$installed = self::installed( self::CONSENT_API_PLUGIN );
				$items[]   = self::item(
					'consent_api',
					'recommended',
					__( 'The WP Consent API plugin is missing', 'optooki' ),
					sprintf(
						/* translators: %s: names of plugins, for example "WooCommerce, Site Kit by Google". */
						__( 'Without it, %s cannot know what the visitor accepted, and may set their cookies anyway.', 'optooki' ),
						$who
					),
					array(
						$installed
							? array( __( 'Activate WP Consent API', 'optooki' ), current_user_can( 'activate_plugins' ) ? wp_nonce_url( admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( self::CONSENT_API_PLUGIN ) ), 'activate-plugin_' . self::CONSENT_API_PLUGIN ) : '' )
							: array( __( 'Install WP Consent API', 'optooki' ), current_user_can( 'install_plugins' ) ? wp_nonce_url( self_admin_url( 'update.php?action=install-plugin&plugin=wp-consent-api' ), 'install-plugin_wp-consent-api' ) : '' ),
					)
				);
			} elseif ( empty( $settings['wp_consent_api'] ) ) {
				$items[] = self::item(
					'consent_api',
					'recommended',
					__( 'Choices are not shared with your plugins yet', 'optooki' ),
					sprintf(
						/* translators: %s: names of plugins, for example "WooCommerce, Site Kit by Google". */
						__( 'Turn on the WP Consent API compatibility so that %s follow the visitor\'s answer.', 'optooki' ),
						$who
					),
					array( array( __( 'Turn it on', 'optooki' ), self::fix_url( 'consent_api' ) ) )
				);
			} else {
				$items[] = self::item(
					'consent_api',
					'good',
					__( 'Choices are shared with your plugins (WP Consent API)', 'optooki' ),
					$users
						? sprintf(
							/* translators: %s: names of plugins, for example "WooCommerce, Site Kit by Google". */
							__( '%s follow the visitor\'s answer.', 'optooki' ),
							$who
						)
						: ''
				);
			}
		}

		// The admin does not see the banner: a common surprise.
		if ( ! empty( $settings['exclude_logged_in_admins'] ) && ! empty( $settings['enabled'] ) ) {
			$items[] = self::item(
				'admins',
				'info',
				__( 'The banner is hidden while you are logged in', 'optooki' ),
				__( 'To see it as your visitors do, open the site in a private window.', 'optooki' )
			);
		}

		$order = array(
			'critical'    => 0,
			'recommended' => 1,
			'info'        => 2,
			'good'        => 3,
		);
		usort(
			$items,
			static function ( $a, $b ) use ( $order ) {
				return $order[ $a['status'] ] <=> $order[ $b['status'] ];
			}
		);
		return $items;
	}

	/**
	 * Number of checks that need attention.
	 *
	 * @param array<int, array<string, mixed>> $items Checks.
	 */
	public static function problems( array $items ): int {
		$count = 0;
		foreach ( $items as $item ) {
			if ( 'critical' === $item['status'] || 'recommended' === $item['status'] ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Renders the card of the settings page.
	 */
	public static function render_card(): void {
		$items    = self::checks();
		$problems = self::problems( $items );
		?>
		<section class="optooki-card optooki-health" id="optooki-health">
			<div class="optooki-health__head">
				<h2><?php esc_html_e( 'State of your installation', 'optooki' ); ?></h2>
				<?php if ( 0 === $problems ) : ?>
					<span class="optooki-badge optooki-badge--ok"><span class="optooki-dot"></span><?php esc_html_e( 'Everything is in order', 'optooki' ); ?></span>
				<?php else : ?>
					<span class="optooki-badge optooki-badge--warn"><span class="optooki-dot"></span>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: number of points to check. */
								_n( '%d point to check', '%d points to check', $problems, 'optooki' ),
								$problems
							)
						);
						?>
					</span>
				<?php endif; ?>
			</div>
			<ul class="optooki-health__list">
				<?php foreach ( $items as $item ) : ?>
					<li class="optooki-health__item optooki-health__item--<?php echo esc_attr( $item['status'] ); ?>">
						<p class="optooki-health__title">
							<span class="optooki-health__icon" aria-hidden="true"><?php echo self::icon( $item['status'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG markup. ?></span>
							<span class="screen-reader-text"><?php echo esc_html( self::status_label( $item['status'] ) ); ?></span>
							<span><?php echo esc_html( $item['label'] ); ?></span>
						</p>
						<?php if ( '' !== $item['description'] ) : ?>
							<p class="optooki-health__text"><?php echo esc_html( $item['description'] ); ?></p>
						<?php endif; ?>
						<?php if ( $item['actions'] ) : ?>
							<p class="optooki-health__actions">
								<?php foreach ( $item['actions'] as $i => $action ) : ?>
									<?php $external = 0 !== strpos( $action[1], admin_url() ) && 0 !== strpos( $action[1], self_admin_url() ); ?>
									<a class="button <?php echo 0 === $i && in_array( $item['status'], array( 'critical', 'recommended' ), true ) ? 'optooki-button-primary button-primary' : 'optooki-button-secondary'; ?>" href="<?php echo esc_url( $action[1] ); ?>" <?php echo $external ? 'target="_blank" rel="noopener noreferrer"' : ''; ?>><?php echo esc_html( $action[0] ); ?></a>
								<?php endforeach; ?>
							</p>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
		<?php
	}

	/**
	 * Text read by screen readers instead of the icon.
	 *
	 * @param string $status Status.
	 */
	private static function status_label( string $status ): string {
		switch ( $status ) {
			case 'critical':
				return __( 'To fix:', 'optooki' );
			case 'recommended':
				return __( 'To check:', 'optooki' );
			case 'info':
				return __( 'Note:', 'optooki' );
			default:
				return __( 'OK:', 'optooki' );
		}
	}

	/**
	 * Small icon of a status (inline SVG, same strokes as the dashboard icons).
	 *
	 * @param string $status Status.
	 */
	private static function icon( string $status ): string {
		$paths = array(
			'good'        => '<circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/>',
			'recommended' => '<circle cx="12" cy="12" r="10"/><path d="M12 8v4"/><path d="M12 16h.01"/>',
			'critical'    => '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
			'info'        => '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/>',
		);
		return '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . ( $paths[ $status ] ?? $paths['info'] ) . '</svg>';
	}

	/**
	 * WordPress Site Health: one test that sums the checks up.
	 *
	 * @param mixed $tests Tests.
	 * @return mixed
	 */
	public static function site_status_tests( $tests ) {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}
		$tests['direct']['optooki'] = array(
			'label' => __( 'Optooki cookie banner', 'optooki' ),
			'test'  => array( __CLASS__, 'site_status_result' ),
		);
		return $tests;
	}

	/**
	 * Result shown in Site Health.
	 *
	 * @return array<string, mixed>
	 */
	public static function site_status_result(): array {
		$items  = self::checks();
		$worst  = 'good';
		$issues = array();
		foreach ( $items as $item ) {
			if ( 'critical' === $item['status'] || 'recommended' === $item['status'] ) {
				$issues[] = $item['label'];
				if ( 'critical' === $item['status'] || 'good' === $worst ) {
					$worst = 'critical' === $item['status'] ? 'critical' : 'recommended';
				}
			}
		}
		$description = $issues
			? '<p>' . esc_html__( 'Some points of the cookie banner need your attention:', 'optooki' ) . '</p><ul><li>' . implode( '</li><li>', array_map( 'esc_html', $issues ) ) . '</li></ul>'
			: '<p>' . esc_html__( 'The banner is set up, published, and holds the trackers until consent.', 'optooki' ) . '</p>';
		return array(
			'label'       => $issues
				? __( 'The cookie banner needs your attention', 'optooki' )
				: __( 'The cookie banner works', 'optooki' ),
			'status'      => $worst,
			'badge'       => array(
				'label' => __( 'Privacy', 'optooki' ),
				'color' => 'blue',
			),
			'description' => $description,
			'actions'     => sprintf( '<p><a href="%s">%s</a></p>', esc_url( admin_url( 'options-general.php?page=optooki#optooki-health' ) ), esc_html__( 'See the details in Optooki', 'optooki' ) ),
			'test'        => 'optooki',
		);
	}
}

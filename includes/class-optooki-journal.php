<?php
/**
 * Consent records, read-only, in the WordPress admin.
 *
 * The records stay on the Optooki server: they are the proof of consent, sealed by a chain of
 * fingerprints, and a copy that WordPress could edit would prove nothing. This page only reads
 * them with the connection key, without IP addresses or browsers; the official export and the
 * check of the chain stay in the Optooki dashboard.
 *
 * @package Optooki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Consent records" tab of the settings page.
 */
final class Optooki_Journal {

	/** Records per page. */
	private const PAGE_SIZE = 25;

	/**
	 * Filters of the current request, cleaned.
	 *
	 * @return array<string, string|int>
	 */
	public static function filters(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$get    = wp_unslash( $_GET );
		$action = isset( $get['action_filter'] ) ? sanitize_key( (string) $get['action_filter'] ) : '';
		$from   = isset( $get['from'] ) ? sanitize_text_field( (string) $get['from'] ) : '';
		$to     = isset( $get['to'] ) ? sanitize_text_field( (string) $get['to'] ) : '';
		$q      = isset( $get['q'] ) ? sanitize_text_field( (string) $get['q'] ) : '';
		$paged  = isset( $get['paged'] ) ? max( 1, (int) $get['paged'] ) : 1;
		// phpcs:enable
		return array(
			'action_filter' => in_array( $action, array( 'accept_all', 'reject_all', 'custom', 'close' ), true ) ? $action : '',
			'from'          => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ? $from : '',
			'to'            => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ? $to : '',
			'q'             => substr( preg_replace( '/[^A-Za-z0-9_-]/', '', $q ), 0, 100 ),
			'paged'         => min( 10000, $paged ),
		);
	}

	/**
	 * Reads one page of records. Never cached: they change with every visitor.
	 *
	 * @param array<string, string|int> $filters Filters.
	 * @return array{status: string, data?: array<string, mixed>}
	 */
	public static function fetch( array $filters ): array {
		$link = Optooki_Connect::connection();
		if ( ! $link ) {
			return array( 'status' => 'not_linked' );
		}
		$query = array_filter(
			array(
				'page'     => (int) $filters['paged'],
				'pageSize' => self::PAGE_SIZE,
				'action'   => $filters['action_filter'],
				'from'     => '' !== $filters['from'] ? $filters['from'] . 'T00:00:00Z' : '',
				'to'       => '' !== $filters['to'] ? $filters['to'] . 'T23:59:59Z' : '',
				'q'        => $filters['q'],
			)
		);
		$response = wp_safe_remote_get(
			add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $query ) ), Optooki_Connect::server() . '/v1/connect/journal' ),
			array(
				'timeout' => 10,
				'headers' => array(
					'Authorization' => 'Bearer ' . $link['token'],
					'Accept'        => 'application/json',
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return array( 'status' => 'unreachable' );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 401 === $code ) {
			return array( 'status' => 'revoked' );
		}
		if ( 403 === $code ) {
			return array( 'status' => 'old_link' );
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $data ) || ! isset( $data['consents'] ) ) {
			return array( 'status' => 'unreachable' );
		}
		return array(
			'status' => 'ok',
			'data'   => $data,
		);
	}

	/**
	 * Name of a choice, as shown in the table.
	 *
	 * @param string $action Action recorded by the banner.
	 * @return array{0: string, 1: string} Label and badge tone.
	 */
	private static function action_label( string $action ): array {
		switch ( $action ) {
			case 'accept_all':
				return array( __( 'Accepted all', 'optooki' ), 'ok' );
			case 'reject_all':
				return array( __( 'Refused all', 'optooki' ), 'off' );
			case 'custom':
				return array( __( 'Chose', 'optooki' ), 'warn' );
			default:
				return array( __( 'Closed', 'optooki' ), 'off' );
		}
	}

	/**
	 * Renders the tab.
	 */
	public static function render(): void {
		$filters = self::filters();
		$result  = self::fetch( $filters );
		$names   = Optooki_Blocks::category_names();
		$base    = admin_url( 'options-general.php?page=optooki&tab=journal' );
		?>
		<section class="optooki-card optooki-journal">
			<div class="optooki-health__head">
				<h2><?php esc_html_e( 'Consent records', 'optooki' ); ?></h2>
				<?php if ( 'ok' === $result['status'] && ! empty( $result['data']['dashboardUrl'] ) ) : ?>
					<a class="button optooki-button-secondary" href="<?php echo esc_url( (string) $result['data']['dashboardUrl'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Official export in Optooki', 'optooki' ); ?></a>
				<?php endif; ?>
			</div>
			<p class="optooki-help"><?php esc_html_e( 'Each choice of a visitor, read from the Optooki server where it is kept and sealed. Read-only: nothing can be changed or deleted here. Without IP addresses; the full export, which serves as proof, is in the Optooki dashboard.', 'optooki' ); ?></p>

			<?php if ( 'not_linked' === $result['status'] || 'revoked' === $result['status'] ) : ?>
				<div class="optooki-journal__empty">
					<p><?php esc_html_e( 'Connect your Optooki account to read the records here.', 'optooki' ); ?></p>
					<a class="button button-primary optooki-button-primary" href="<?php echo esc_url( Optooki_Connect::connect_url() ); ?>"><?php esc_html_e( 'Connect to Optooki', 'optooki' ); ?></a>
				</div>
			<?php elseif ( 'old_link' === $result['status'] ) : ?>
				<div class="optooki-journal__empty">
					<p><?php esc_html_e( 'This connection was made before the records could be read from WordPress: it only gives the statistics. Connect again to allow it.', 'optooki' ); ?></p>
					<a class="button button-primary optooki-button-primary" href="<?php echo esc_url( Optooki_Connect::connect_url() ); ?>"><?php esc_html_e( 'Connect again', 'optooki' ); ?></a>
				</div>
			<?php elseif ( 'unreachable' === $result['status'] ) : ?>
				<div class="optooki-journal__empty">
					<p><?php esc_html_e( 'The Optooki server could not be reached. Try again in a moment.', 'optooki' ); ?></p>
				</div>
			<?php else : ?>
				<?php
				$data       = $result['data'];
				$rows       = (array) $data['consents'];
				$total      = (int) ( $data['total'] ?? 0 );
				$categories = array_values( array_diff( (array) ( $data['categories'] ?? array() ), array( 'necessary' ) ) );
				$pages      = max( 1, (int) ceil( $total / self::PAGE_SIZE ) );
				?>
				<form method="get" class="optooki-journal__filters">
					<input type="hidden" name="page" value="optooki" />
					<input type="hidden" name="tab" value="journal" />
					<label>
						<span><?php esc_html_e( 'Consent ID', 'optooki' ); ?></span>
						<input type="search" name="q" class="optooki-input" value="<?php echo esc_attr( (string) $filters['q'] ); ?>" placeholder="96da6b5b-c20b-4ca7-…" />
					</label>
					<label>
						<span><?php esc_html_e( 'Choice', 'optooki' ); ?></span>
						<select name="action_filter" class="optooki-input">
							<option value=""><?php esc_html_e( 'All', 'optooki' ); ?></option>
							<?php foreach ( array( 'accept_all', 'reject_all', 'custom', 'close' ) as $option ) : ?>
								<option value="<?php echo esc_attr( $option ); ?>" <?php selected( $filters['action_filter'], $option ); ?>><?php echo esc_html( self::action_label( $option )[0] ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<label>
						<span><?php esc_html_e( 'From', 'optooki' ); ?></span>
						<input type="date" name="from" class="optooki-input" value="<?php echo esc_attr( (string) $filters['from'] ); ?>" />
					</label>
					<label>
						<span><?php esc_html_e( 'To', 'optooki' ); ?></span>
						<input type="date" name="to" class="optooki-input" value="<?php echo esc_attr( (string) $filters['to'] ); ?>" />
					</label>
					<button type="submit" class="button optooki-button-secondary"><?php esc_html_e( 'Filter', 'optooki' ); ?></button>
				</form>

				<p class="optooki-journal__count">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: number of consent records. */
							_n( '%s record', '%s records', $total, 'optooki' ),
							number_format_i18n( $total )
						)
					);
					?>
				</p>

				<?php if ( ! $rows ) : ?>
					<div class="optooki-journal__empty"><p><?php esc_html_e( 'No record matches these filters.', 'optooki' ); ?></p></div>
				<?php else : ?>
					<div class="optooki-journal__scroll">
						<table class="widefat striped optooki-journal__table">
							<thead>
								<tr>
									<th scope="col"><?php esc_html_e( 'Date', 'optooki' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Choice', 'optooki' ); ?></th>
									<?php foreach ( $categories as $category ) : ?>
										<th scope="col"><?php echo esc_html( $names[ $category ] ?? $category ); ?></th>
									<?php endforeach; ?>
									<th scope="col"><?php esc_html_e( 'Consent ID', 'optooki' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Page', 'optooki' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $rows as $row ) : ?>
									<?php
									$when                 = strtotime( (string) ( $row['createdAt'] ?? '' ) );
									list( $label, $tone ) = self::action_label( (string) ( $row['action'] ?? '' ) );
									$choices              = is_array( $row['choices'] ?? null ) ? $row['choices'] : array();
									$path                 = (string) wp_parse_url( (string) ( $row['url'] ?? '' ), PHP_URL_PATH );
									?>
									<tr>
										<td class="optooki-journal__when">
											<?php if ( $when ) : ?>
												<?php echo esc_html( wp_date( (string) get_option( 'date_format' ), $when ) ); ?>
												<span><?php echo esc_html( wp_date( (string) get_option( 'time_format' ), $when ) ); ?></span>
											<?php endif; ?>
										</td>
										<td><span class="optooki-badge optooki-badge--<?php echo esc_attr( $tone ); ?>"><?php echo esc_html( $label ); ?></span></td>
										<?php foreach ( $categories as $category ) : ?>
											<td><?php echo esc_html( ! array_key_exists( $category, $choices ) ? '–' : ( $choices[ $category ] ? __( 'Yes', 'optooki' ) : __( 'No', 'optooki' ) ) ); ?></td>
										<?php endforeach; ?>
										<td><code><?php echo esc_html( (string) ( $row['consentId'] ?? '' ) ); ?></code></td>
										<td class="optooki-journal__url"><?php echo esc_html( '' !== $path ? $path : '/' ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
					<?php if ( $pages > 1 ) : ?>
						<p class="optooki-journal__pages">
							<?php
							echo wp_kses_post(
								paginate_links(
									array(
										'base'      => add_query_arg( 'paged', '%#%', add_query_arg( array_filter( array_diff_key( $filters, array( 'paged' => 0 ) ) ), $base ) ),
										'format'    => '',
										'current'   => (int) $filters['paged'],
										'total'     => min( $pages, 10000 ),
										'prev_text' => __( 'Previous', 'optooki' ),
										'next_text' => __( 'Next', 'optooki' ),
									)
								)
							);
							?>
						</p>
					<?php endif; ?>
				<?php endif; ?>
			<?php endif; ?>
		</section>
		<?php
	}
}

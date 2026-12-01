<?php
/**
 * Pages: no banner on a chosen page, and the cookie policy page generated in one click.
 *
 * @package Optooki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Page-level settings.
 */
final class Optooki_Pages {

	/** Post meta: the banner does not open on this page (trackers stay blocked). */
	public const META = '_optooki_hide_banner';

	/** Option: ID of the cookie policy page created by the plugin. */
	public const POLICY_OPTION = 'optooki_policy_page';

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register_meta' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'save_post', array( __CLASS__, 'save_meta' ), 10, 2 );
		add_action( 'admin_post_optooki_policy_page', array( __CLASS__, 'create_policy_page' ) );
	}

	/**
	 * The meta, readable by the block editor.
	 */
	public static function register_meta(): void {
		register_post_meta(
			'',
			self::META,
			array(
				'type'          => 'boolean',
				'single'        => true,
				'default'       => false,
				'show_in_rest'  => true,
				'auth_callback' => static function ( $allowed, $key, $post_id ) {
					return current_user_can( 'edit_post', (int) $post_id );
				},
			)
		);
	}

	/**
	 * Small box beside the content of public post types.
	 */
	public static function add_meta_box(): void {
		$types = get_post_types( array( 'public' => true ) );
		unset( $types['attachment'] );
		add_meta_box( 'optooki-page', __( 'Cookie banner', 'optooki' ), array( __CLASS__, 'render_meta_box' ), array_values( $types ), 'side', 'low' );
	}

	/**
	 * The checkbox.
	 *
	 * @param WP_Post $post Post being edited.
	 */
	public static function render_meta_box( $post ): void {
		wp_nonce_field( 'optooki_page_' . $post->ID, 'optooki_page_nonce' );
		?>
		<p>
			<label>
				<input type="checkbox" name="optooki_hide_banner" value="1" <?php checked( (bool) get_post_meta( $post->ID, self::META, true ) ); ?> />
				<?php esc_html_e( 'Do not open the banner on this page', 'optooki' ); ?>
			</label>
		</p>
		<p class="description"><?php esc_html_e( 'For a legal notice or a cookie policy page. Trackers stay blocked until the visitor answers, and the small button to reopen the choices stays.', 'optooki' ); ?></p>
		<?php
	}

	/**
	 * Saves the checkbox of the classic box.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 */
	public static function save_meta( $post_id, $post ): void {
		if ( ! isset( $_POST['optooki_page_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['optooki_page_nonce'] ) ), 'optooki_page_' . $post_id ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( ! empty( $_POST['optooki_hide_banner'] ) ) {
			update_post_meta( $post_id, self::META, true );
		} else {
			delete_post_meta( $post_id, self::META );
		}
	}

	/**
	 * Should the banner stay closed on this request?
	 */
	public static function hide_here(): bool {
		$hide = false;
		if ( function_exists( 'is_singular' ) && is_singular() ) {
			$hide = (bool) get_post_meta( (int) get_queried_object_id(), self::META, true );
		}
		/**
		 * Keeps the banner closed on some pages (trackers stay blocked).
		 *
		 * @param bool $hide Whether the banner stays closed.
		 */
		return (bool) apply_filters( 'optooki_hide_banner', $hide );
	}

	/**
	 * Cookie policy page created by the plugin, if it still exists.
	 */
	public static function policy_page(): ?WP_Post {
		$id   = (int) get_option( self::POLICY_OPTION, 0 );
		$page = $id ? get_post( $id ) : null;
		return $page instanceof WP_Post && 'trash' !== $page->post_status ? $page : null;
	}

	/**
	 * Address that creates the cookie policy page.
	 */
	public static function create_url(): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=optooki_policy_page' ), 'optooki_policy_page' );
	}

	/**
	 * Content of the generated page: a short text, the button and the list of cookies, which
	 * the banner fills from the Optooki dashboard in the visitor's language.
	 */
	public static function policy_content(): string {
		$paragraphs = array(
			__( 'This page lists the cookies and similar technologies this site uses, what they are for and how long they are kept.', 'optooki' ),
			__( 'Cookies that are needed for the site to work are set without asking. The others (audience measurement, advertising, embedded content) are only set once you have agreed. You can change your choices at any time with the button below.', 'optooki' ),
		);
		$blocks = '';
		foreach ( $paragraphs as $paragraph ) {
			$blocks .= "<!-- wp:paragraph -->\n<p>" . esc_html( $paragraph ) . "</p>\n<!-- /wp:paragraph -->\n\n";
		}
		$blocks .= '<!-- wp:optooki/preferences-button ' . wp_json_encode( array( 'label' => __( 'Change my cookie choices', 'optooki' ) ) ) . " /-->\n\n";
		$blocks .= "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">" . esc_html__( 'Cookies used on this site', 'optooki' ) . "</h2>\n<!-- /wp:heading -->\n\n";
		$blocks .= "<!-- wp:optooki/cookie-list /-->\n";
		return $blocks;
	}

	/**
	 * Creates the page (as a draft, so that it is read before being published) and opens it.
	 */
	public static function create_policy_page(): void {
		if ( ! current_user_can( 'publish_pages' ) || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to create pages.', 'optooki' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'optooki_policy_page' );
		$existing = self::policy_page();
		if ( $existing ) {
			wp_safe_redirect( get_edit_post_link( $existing->ID, 'url' ) );
			exit;
		}
		$id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => __( 'Cookie policy', 'optooki' ),
				'post_content' => self::policy_content(),
				'meta_input'   => array( self::META => true ),
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			wp_die( esc_html( $id->get_error_message() ) );
		}
		update_option( self::POLICY_OPTION, (int) $id, false );
		wp_safe_redirect( (string) get_edit_post_link( (int) $id, 'url' ) );
		exit;
	}
}

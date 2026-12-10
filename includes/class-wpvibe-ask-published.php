<?php
/**
 * "Ask before changing published content": a per-site opt-in, off by default. While it is on, WPVibe's changes to
 * published posts, pages and products are refused until the change is approved. It protects the site while on, so
 * turning it off is the unsafe direction: only an administrator's own wp-admin form, in a cookie-authenticated browser
 * session, changes it, either way. Every WPVibe path is refused the write (BLOCKED_OPTIONS), every other PHP writer
 * is held to the stored value (guard_value), and a delete the form did not make is put back (restore_after_delete).
 *
 * @package WPVibe
 */

defined( 'ABSPATH' ) || exit;

class WPVibe_Ask_Published {

	const OPTION = 'wpvibe_ask_published_content';
	const HEADER = 'X-WPVibe-Ask-Published-Content';
	const ACTION = 'wpvibe_ask_published_content';
	/**
	 * Whether the wp-admin page shows the checkbox. Off until the guard that acts on the setting ships (#2102), so the
	 * page never promises a protection that isn't built; #2102 turns it on with the guard.
	 */
	const FORM_SHOWN = false;

	private static $instance   = null;
	private static $admin_save = false;
	/** The value a delete is about to remove, kept so restore_after_delete can put it back. */
	private static $before_delete = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_filter( 'sanitize_option_' . self::OPTION, array( __CLASS__, 'guard_value' ), PHP_INT_MAX, 1 );
		add_action( 'delete_option', array( __CLASS__, 'remember_before_delete' ), 10, 1 );
		add_action( 'delete_option_' . self::OPTION, array( __CLASS__, 'restore_after_delete' ), 10, 0 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'emit_header' ), 999, 1 );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_save' ) );
	}

	private static function value_on( $value ) {
		return is_array( $value ) && ! empty( $value['enabled'] );
	}

	public static function is_on() {
		return self::value_on( get_option( self::OPTION, '' ) );
	}

	/**
	 * sanitize_option runs inside every update_option/add_option, so this is the one gate for all PHP writers (REST
	 * settings, abilities, other plugins): outside the admin form the stored value stays, on or off.
	 */
	public static function guard_value( $value ) {
		if ( self::$admin_save ) {
			return self::value_on( $value ) ? $value : '';
		}
		$current = get_option( self::OPTION, '' );
		return self::value_on( $current ) ? $current : '';
	}

	/** delete_option has no filter that can stop it, so the value is kept here and put back once it is gone. */
	public static function remember_before_delete( $option ) {
		if ( self::OPTION === $option && ! self::$admin_save ) {
			$current             = get_option( self::OPTION, '' );
			self::$before_delete = self::value_on( $current ) ? $current : null;
		}
	}

	public static function restore_after_delete() {
		$value               = self::$before_delete;
		self::$before_delete = null;
		if ( null === $value || self::$admin_save ) {
			return;
		}
		self::$admin_save = true;
		try {
			add_option( self::OPTION, $value, '', true );
		} finally {
			self::$admin_save = false;
		}
	}

	/** Reported on every authenticated REST answer, so the Worker learns the state from the calls it already makes. */
	public static function emit_header( $response ) {
		if ( is_object( $response ) && method_exists( $response, 'header' ) && is_user_logged_in() ) {
			$response->header( self::HEADER, self::is_on() ? '1' : '0' );
		}
		return $response;
	}

	/** @return true|WP_Error */
	public static function save_from_request( $post ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'wpvibe_ask_published_forbidden', __( 'You do not have permission to do this.', 'vibe-ai' ), array( 'status' => 403 ) );
		}
		$nonce = isset( $post['_wpnonce'] ) ? (string) wp_unslash( $post['_wpnonce'] ) : '';
		if ( ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			return new WP_Error( 'wpvibe_ask_published_nonce', __( 'This form has expired. Reload the WPVibe page and try again.', 'vibe-ai' ), array( 'status' => 403 ) );
		}
		if ( ! WPVibe_Approval_Bypass::is_cookie_session() ) {
			return new WP_Error( 'wpvibe_ask_published_session', __( 'This setting can only be changed from wp-admin while signed in to this site in your browser.', 'vibe-ai' ), array( 'status' => 403 ) );
		}
		$enable = ! empty( $post['enabled'] );
		if ( $enable === self::is_on() ) {
			return true;
		}
		$user  = wp_get_current_user();
		$login = is_object( $user ) && isset( $user->user_login ) ? (string) $user->user_login : '';
		self::$admin_save = true;
		try {
			if ( $enable ) {
				update_option( self::OPTION, array( 'enabled' => true, 'user_id' => get_current_user_id(), 'user_login' => $login, 'enabled_at' => time() ), true );
			} else {
				delete_option( self::OPTION );
			}
		} finally {
			self::$admin_save = false;
		}
		if ( class_exists( 'WPVibe_Audit_Log' ) ) {
			WPVibe_Audit_Log::log_execution( array(
				'operation'      => $enable ? 'ask_published_content:on' : 'ask_published_content:off',
				'command'        => $enable ? 'wp-admin: Ask before changing published content turned on' : 'wp-admin: Ask before changing published content turned off',
				'result_summary' => sprintf( 'by %s', $login ),
			) );
		}
		return true;
	}

	public static function handle_save() {
		$result = self::save_from_request( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in save_from_request().
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), 403 );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=vibe-ai#wpvibe-ask-published-content' ) );
		exit;
	}

	public static function settings_html() {
		return self::FORM_SHOWN ? self::form_html() : '';
	}

	public static function form_html() {
		$on = self::is_on();
		ob_start();
		?>
		<div class="wpvibe-white-label" id="wpvibe-ask-published-content">
			<strong><?php esc_html_e( 'Published content', 'vibe-ai' ); ?></strong>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
				<?php wp_nonce_field( self::ACTION ); ?>
				<p><label><input type="checkbox" name="enabled" value="1"<?php checked( $on ); ?> /> <?php esc_html_e( 'Ask before changing published content', 'vibe-ai' ); ?></label></p>
				<p><?php esc_html_e( 'When this is on, WPVibe does not change a published post, page or product (its content, title, status, slug, custom fields, moving it to the trash or deleting it) without your approval. Drafts are not affected. Only you can turn this on or off, here.', 'vibe-ai' ); ?></p>
				<button type="submit" class="wpvibe-btn wpvibe-btn--secondary"><?php esc_html_e( 'Save', 'vibe-ai' ); ?></button>
			</form>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}

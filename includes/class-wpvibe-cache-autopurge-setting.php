<?php
/**
 * The site owner's switch for WPVibe's automatic cache purge (#2225).
 *
 * After a write that page caches don't see, WPVibe runs `cache purge --auto` on its own. With this
 * switch off, that purge is skipped and says so; a `cache purge` the user or their AI asks for still runs.
 */

defined( 'ABSPATH' ) || exit;

class WPVibe_Cache_Autopurge_Setting {

	const OPTION = 'wpvibe_cache_autopurge_off';
	const ACTION = 'wpvibe_cache_autopurge';

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_save' ) );
	}

	/** Whether the site's owner turned WPVibe's automatic purge off. */
	public static function is_off() {
		return '1' === (string) get_option( self::OPTION, '' );
	}

	/** @return true|WP_Error */
	public static function save_from_request( $post ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'wpvibe_cache_autopurge_forbidden', __( 'You do not have permission to do this.', 'vibe-ai' ), array( 'status' => 403 ) );
		}
		$nonce = isset( $post['_wpnonce'] ) ? (string) wp_unslash( $post['_wpnonce'] ) : '';
		if ( ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			return new WP_Error( 'wpvibe_cache_autopurge_nonce', __( 'This form has expired. Reload the WPVibe page and try again.', 'vibe-ai' ), array( 'status' => 403 ) );
		}
		if ( empty( $post['off'] ) ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, '1', true );
		}
		return true;
	}

	public static function handle_save() {
		$result = self::save_from_request( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in save_from_request().
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), 403 );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=vibe-ai#wpvibe-cache-autopurge' ) );
		exit;
	}

	/** The WPVibe page's card: one button that switches the automatic purge for the whole site. */
	public static function settings_html() {
		$off = self::is_off();
		ob_start();
		?>
		<div class="wpvibe-white-label" id="wpvibe-cache-autopurge">
			<strong><?php esc_html_e( 'Automatic cache purge', 'vibe-ai' ); ?></strong>
			<p><?php echo $off
				? esc_html__( 'Off for this site: WPVibe no longer clears your caches on its own after your AI changes something. Visitors may see the old page until your cache expires, or until you or your AI purge it. WPVibe still clears them after publishing or restoring a theme and after turning off or deleting a code snippet.', 'vibe-ai' )
				: esc_html__( 'After your AI makes a change your cache plugin may not notice, WPVibe clears this site\'s caches so visitors see it. Turn it off if you would rather clear caches yourself. Even when it is off, WPVibe still clears them after publishing or restoring a theme and after turning off or deleting a code snippet.', 'vibe-ai' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
				<?php wp_nonce_field( self::ACTION ); ?>
				<?php if ( ! $off ) : ?>
				<input type="hidden" name="off" value="1" />
				<?php endif; ?>
				<button type="submit" class="wpvibe-btn wpvibe-btn--secondary"><?php echo $off ? esc_html__( 'Turn automatic cache purge back on', 'vibe-ai' ) : esc_html__( 'Turn off automatic cache purge', 'vibe-ai' ); ?></button>
			</form>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}

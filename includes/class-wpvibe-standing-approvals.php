<?php
/**
 * Always allowed kinds of task (#2203): an administrator ticks kinds in wp-admin, and WPVibe runs an operation of a
 * ticked kind without an approval prompt. The Worker claims one kind in the operation's proof (WPVibe_Op_Proof_V2);
 * the plugin runs it only while the kind is ticked here, and only when the operation is of that kind (allows()). Only
 * the administrator's own wp-admin form changes the list: every WPVibe path is refused the write (BLOCKED_OPTIONS),
 * and every other PHP writer is held to the stored value (guard_value). Nothing is ticked by default.
 *
 * @package WPVibe
 */

defined( 'ABSPATH' ) || exit;

class WPVibe_Standing_Approvals {

	const OPTION = 'wpvibe_standing_approvals';
	const HEADER = 'X-WPVibe-Standing-Approvals';
	const ACTION = 'wpvibe_standing_approvals';
	/** The only route a standing claim may execute on: snippet buckets are never offered. */
	const ROUTE = '/wpvibe/v1/cli/run-approved';

	/**
	 * The kinds the approval page can remember for a session (the Worker's bucketFor()), each with its label and any
	 * warning. Record-only refunds (rest_wc_refund) are not offered until #2172 is live; snippets, code-running abilities,
	 * search-replace, white label, batches and untagged SQL have no kind.
	 */
	public static function catalog() {
		$money  = __( 'Refunds go back to the customer through the payment gateway with no click from you. WPVibe cannot pull the money back.', 'vibe-ai' );
		$code   = __( 'New plugin or theme code starts running on this site with no click from you, and that code can do anything on the site.', 'vibe-ai' );
		$people = __( 'The AI can create or change user accounts and roles with no click from you, including giving someone administrator access.', 'vibe-ai' );
		$delete = __( 'The AI can delete user accounts with no click from you. Their posts are deleted or handed to another user.', 'vibe-ai' );
		return array(
			'sql'                           => array( __( 'SQL row changes (never schema, code or account tables)', 'vibe-ai' ), '' ),
			'option delete'                 => array( __( 'Deleting options', 'vibe-ai' ), '' ),
			'option patch delete'           => array( __( 'Deleting keys inside options', 'vibe-ai' ), '' ),
			'transient_delete_all'          => array( __( 'Deleting all transients', 'vibe-ai' ), '' ),
			'post_delete_force'             => array( __( 'Permanently deleting posts (no trash)', 'vibe-ai' ), '' ),
			'comment_delete_force'          => array( __( 'Permanently deleting comments (no trash)', 'vibe-ai' ), '' ),
			'post_meta_delete_force'        => array( __( 'Deleting protected post meta', 'vibe-ai' ), '' ),
			'term delete'                   => array( __( 'Deleting categories, tags and other terms', 'vibe-ai' ), '' ),
			'rest_force_delete'             => array( __( 'Permanent deletes through the REST API (no trash)', 'vibe-ai' ), '' ),
			'rest_wc_batch_delete'          => array( __( 'WooCommerce permanent batch deletes', 'vibe-ai' ), '' ),
			'rest_wc_refund_gateway'        => array( __( 'WooCommerce refunds sent through the payment gateway', 'vibe-ai' ), $money ),
			'cron event run'                => array( __( 'Running scheduled (cron) events', 'vibe-ai' ), '' ),
			'cron event delete'             => array( __( 'Deleting scheduled (cron) events', 'vibe-ai' ), '' ),
			'rewrite_structure'             => array( __( 'Changing the permalink structure', 'vibe-ai' ), '' ),
			'builder_option_write'          => array( __( 'Page builder design-system writes', 'vibe-ai' ), '' ),
			'core_update'                   => array( __( 'WordPress core updates', 'vibe-ai' ), '' ),
			'plugin uninstall'              => array( __( 'Plugin uninstalls (removing plugin files)', 'vibe-ai' ), '' ),
			'rest_plugin_uninstall'         => array( __( 'Plugin uninstalls through the REST API', 'vibe-ai' ), '' ),
			'theme delete'                  => array( __( 'Theme deletes', 'vibe-ai' ), '' ),
			'rest_plugin_install'           => array( __( 'Plugin installs from WordPress.org, not activated', 'vibe-ai' ), '' ),
			'rest_plugin_install_activate'  => array( __( 'Plugin installs that also activate the plugin', 'vibe-ai' ), $code ),
			'plugin_install_activate'       => array( __( 'Plugin installs that also activate the plugin (WP-CLI)', 'vibe-ai' ), $code ),
			'rest_plugin_activate'          => array( __( 'Plugin activations', 'vibe-ai' ), $code ),
			'plugin_activate'               => array( __( 'Plugin activations (WP-CLI)', 'vibe-ai' ), $code ),
			'plugin_install_force'          => array( __( 'Forced plugin reinstalls', 'vibe-ai' ), $code ),
			'plugin_install_force_activate' => array( __( 'Forced plugin reinstalls that also activate the plugin', 'vibe-ai' ), $code ),
			'theme_activate'                => array( __( 'Theme activations', 'vibe-ai' ), $code ),
			'theme_install_activate'        => array( __( 'Theme installs that also activate the theme', 'vibe-ai' ), $code ),
			'angie_super_admin_enable'      => array( __( 'Turning on Angie\'s Super Admin mode', 'vibe-ai' ), __( 'Angie can then read every file on this site, wp-config.php and its database password included, and run PHP, with no click from you.', 'vibe-ai' ) ),
			'users'                         => array( __( 'User, role and capability changes', 'vibe-ai' ), $people ),
			'user delete'                   => array( __( 'User deletions', 'vibe-ai' ), $delete ),
			'rest_user_delete'              => array( __( 'User deletions through the REST API', 'vibe-ai' ), $delete ),
			'settings'                      => array( __( 'Changes to the WordPress address and admin email', 'vibe-ai' ), __( 'With no click from you, the AI can change the WordPress address (a wrong one can lock everyone out) and the admin email that gets this site\'s notices. It can also let anyone register and set the role new users get, if another plugin opens those settings to the REST API.', 'vibe-ai' ) ),
		);
	}

	private static $instance   = null;
	private static $admin_save = false;
	/** The kind this request's proof was accepted for, or '' when it carried no standing claim. */
	public static $request_kind = '';

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_filter( 'sanitize_option_' . self::OPTION, array( __CLASS__, 'guard_value' ), PHP_INT_MAX, 1 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'emit_header' ), 999, 1 );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
	}

	/** The offered kinds among $kinds, in the catalog's order. */
	private static function offered( $kinds ) {
		$kinds = is_array( $kinds ) ? array_filter( $kinds, 'is_string' ) : array();
		return array_values( array_intersect( array_keys( self::catalog() ), $kinds ) );
	}

	private static function stored_kinds( $value ) {
		return is_array( $value ) && isset( $value['kinds'] ) ? self::offered( $value['kinds'] ) : array();
	}

	/** The kinds ticked on this site. */
	public static function kinds() {
		return self::stored_kinds( get_option( self::OPTION, '' ) );
	}

	/** Outside the admin form the stored list stays, whatever is written. */
	public static function guard_value( $value ) {
		if ( self::$admin_save ) {
			return self::stored_kinds( $value ) ? $value : '';
		}
		$current = get_option( self::OPTION, '' );
		return self::stored_kinds( $current ) ? $current : '';
	}

	/** Reported beside X-WPVibe-Bypass-Approvals, to the same requests; empty when nothing is ticked. */
	public static function emit_header( $response ) {
		if ( is_object( $response ) && method_exists( $response, 'header' ) && WPVibe_Approval_Bypass::reports_approval_headers() ) {
			$response->header( self::HEADER, implode( ',', self::kinds() ) );
		}
		return $response;
	}

	/** @return true|WP_Error A claim the site won't honor is refused as wpvibe_bypass_off, so the Worker asks a human. */
	public static function accepts_claim( $kind, $route ) {
		if ( self::ROUTE === $route && in_array( $kind, self::kinds(), true ) ) {
			return true;
		}
		return new WP_Error( 'wpvibe_bypass_off', __( 'Not run: this site does not list this kind of task as always allowed, so this operation needs an approval. Nothing was changed.', 'vibe-ai' ), array( 'status' => 403 ) );
	}

	/**
	 * The PHP twin of the Worker's bucketFor() (src/lib/batch-approval.ts) for the operations this plugin classifies.
	 * Where it can't vouch for a kind (snippets, abilities, search-replace, batches, white label, untagged SQL) it says
	 * null, which never matches a claim: a disagreement asks, it never runs.
	 */
	public static function bucket_for( $operation ) {
		$op = (string) $operation;
		if ( '' === $op ) {
			return null;
		}
		if ( 0 === strpos( $op, 'db_query_' ) ) {
			return preg_match( '/^db_query_(update|insert|delete|replace):sql$/D', $op ) ? 'sql' : null;
		}
		if ( preg_match( '/^(code_snippet_|ability_run:|search_replace:)|^(rest_(identity_batch|identity_ambiguous|batch_request|code_snippets_write|fluent_snippets_write)|white_label_enable)(:|$)/', $op ) ) {
			return null;
		}
		if ( preg_match( '/^(user (create|update|set-role|add-role|remove-role|add-cap|remove-cap)|cap (add|remove)|role (create|delete|reset))(:|$)|^rest_user_(create_|set_role_)|^rest_user_update(:|$)/', $op ) ) {
			return 'users';
		}
		if ( preg_match( '/^rest_(settings_update|app_password_create)(:|$)/', $op ) ) {
			return 'settings';
		}
		foreach ( array( 'plugin_install_force', 'builder_option_write' ) as $bucket ) {
			if ( $bucket === $op || 0 === strpos( $op, $bucket . ':' ) ) {
				return $bucket;
			}
		}
		$idx = strpos( $op, ':' );
		return false === $idx ? $op : substr( $op, 0, $idx );
	}

	/** @return true|WP_Error Under a standing claim, only an operation of the claimed kind runs. */
	public static function allows( $operation ) {
		if ( '' === self::$request_kind || self::bucket_for( $operation ) === self::$request_kind ) {
			return true;
		}
		return new WP_Error( 'wpvibe_bypass_off', __( 'Not run: this operation is not of the kind this site lists as always allowed, so it needs an approval. Nothing was changed.', 'vibe-ai' ), array( 'status' => 403 ) );
	}

	/** @return true|WP_Error */
	public static function save_from_request( $post ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'wpvibe_standing_forbidden', __( 'You do not have permission to do this.', 'vibe-ai' ), array( 'status' => 403 ) );
		}
		$nonce = isset( $post['_wpnonce'] ) ? (string) wp_unslash( $post['_wpnonce'] ) : '';
		if ( ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			return new WP_Error( 'wpvibe_standing_nonce', __( 'This form has expired. Reload the WPVibe page and try again.', 'vibe-ai' ), array( 'status' => 403 ) );
		}
		if ( ! WPVibe_Approval_Bypass::is_cookie_session() ) {
			return new WP_Error( 'wpvibe_standing_session', __( 'This setting can only be changed from wp-admin while signed in to this site in your browser.', 'vibe-ai' ), array( 'status' => 403 ) );
		}
		$want    = self::offered( isset( $post['kinds'] ) && is_array( $post['kinds'] ) ? wp_unslash( $post['kinds'] ) : array() );
		$have    = self::kinds();
		$added   = array_values( array_diff( $want, $have ) );
		$removed = array_values( array_diff( $have, $want ) );
		// As with the bypass: a subsite admin must not switch off approvals for a super admin who works there.
		if ( $added && is_multisite() && ! is_super_admin() ) {
			return new WP_Error( 'wpvibe_standing_forbidden', __( 'On a multisite network, only a super admin can add kinds of task that are always allowed.', 'vibe-ai' ), array( 'status' => 403 ) );
		}
		if ( ! $added && ! $removed ) {
			return true;
		}
		$user  = wp_get_current_user();
		$login = is_object( $user ) && isset( $user->user_login ) ? (string) $user->user_login : '';
		self::$admin_save = true;
		try {
			if ( $want ) {
				update_option( self::OPTION, array( 'kinds' => $want, 'user_id' => get_current_user_id(), 'user_login' => $login, 'updated_at' => time() ), true );
			} else {
				delete_option( self::OPTION );
			}
		} finally {
			self::$admin_save = false;
		}
		if ( class_exists( 'WPVibe_Audit_Log' ) ) {
			WPVibe_Audit_Log::log_execution( array(
				'operation'      => 'standing_approvals:update',
				'command'        => 'wp-admin: always allowed kinds of task changed',
				'result_summary' => sprintf( 'by %s; added: %s; removed: %s', $login, $added ? implode( ', ', $added ) : 'none', $removed ? implode( ', ', $removed ) : 'none' ),
			) );
		}
		return true;
	}

	public static function handle_save() {
		$result = self::save_from_request( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in save_from_request().
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), 403 );
		}
		wp_safe_redirect( self::redirect_after_save() );
		exit;
	}

	/** The settings page, or, while white label hides it (it is not registered then), the page the form was on, as the bypass does (#887). */
	public static function redirect_after_save() {
		if ( class_exists( 'WPVibe_White_Label' ) && WPVibe_White_Label::is_hidden() ) {
			$back = wp_get_referer();
			return $back ? $back : admin_url();
		}
		return admin_url( 'admin.php?page=vibe-ai#wpvibe-standing-approvals' );
	}

	/** While white label hides the WPVibe page, the ticked kinds are named here, with an off switch, like the bypass's banner (#2292). */
	public static function render_notice() {
		if ( ! current_user_can( 'manage_options' ) || ! class_exists( 'WPVibe_White_Label' ) || ! WPVibe_White_Label::is_hidden() ) {
			return;
		}
		$ticked = self::kinds();
		if ( ! $ticked ) {
			return;
		}
		$catalog = self::catalog();
		$labels  = array();
		foreach ( $ticked as $kind ) {
			$labels[] = $catalog[ $kind ][0];
		}
		printf(
			'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s</p><form method="post" action="%3$s" style="margin:0 0 0.75em"><input type="hidden" name="action" value="%4$s" />%5$s<button type="submit" class="button">%6$s</button></form></div>',
			esc_html__( 'WPVibe runs some kinds of task on this site with no approval prompt.', 'vibe-ai' ),
			esc_html( sprintf(
				/* translators: %s: list of kinds of task */
				__( 'Always allowed: %s.', 'vibe-ai' ),
				implode( '; ', $labels )
			) ),
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( self::ACTION ),
			wp_nonce_field( self::ACTION, '_wpnonce', true, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core-built hidden inputs.
			esc_html__( 'Ask for all of them again', 'vibe-ai' )
		);
	}

	public static function settings_html() {
		$ticked = self::kinds();
		ob_start();
		?>
		<div class="wpvibe-white-label" id="wpvibe-standing-approvals">
			<strong><?php esc_html_e( 'Always allowed', 'vibe-ai' ); ?></strong>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
				<?php wp_nonce_field( self::ACTION ); ?>
				<p><?php esc_html_e( 'WPVibe runs the kinds of task you tick here with no approval prompt. Every run is still in the Activity Log. Anything the AI reads on this site, such as reviews, comments or form entries, could steer it into one of these tasks. Leave a kind unticked to be asked each time.', 'vibe-ai' ); ?></p>
				<?php foreach ( self::catalog() as $kind => $info ) : ?>
					<p><label><input type="checkbox" name="kinds[]" value="<?php echo esc_attr( $kind ); ?>"<?php checked( in_array( $kind, $ticked, true ) ); ?> /> <?php echo esc_html( $info[0] ); ?></label>
					<?php if ( '' !== $info[1] ) : ?>
						<br /><span class="wpvibe-white-label-warning"><?php echo esc_html( $info[1] ); ?></span>
					<?php endif; ?></p>
				<?php endforeach; ?>
				<button type="submit" class="wpvibe-btn wpvibe-btn--secondary"><?php esc_html_e( 'Save', 'vibe-ai' ); ?></button>
			</form>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}

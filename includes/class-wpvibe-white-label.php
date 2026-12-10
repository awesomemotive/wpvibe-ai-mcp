<?php
/**
 * White-label mode for agency-managed sites.
 *
 * When the wpvibe_hide_from_admins option is truthy, every WPVibe surface
 * in wp-admin is suppressed for every user: admin menu, dashboard widget,
 * Plugins-row entry, post-edit sidebar, and Site Health plugin entries.
 * Update notices stay visible: WordPress.org forbids hiding them, so the
 * Plugins row comes back while an update is available. The
 * site keeps working through the MCP connection; the agency manages it
 * via AI.
 *
 * Rails: enabling requires an active WPVibe connection, the plugin enrolls
 * itself in core auto-updates while hidden (the Plugins row shows only while
 * an update is pending, and it cannot update itself over its own connection), and
 * hiding self-reverts after 30 days without an authenticated WPVibe request
 * so abandoned sites always resurface.
 *
 * @package WPVibe
 */

defined( 'ABSPATH' ) || exit;

class WPVibe_White_Label {

	const OPTION = 'wpvibe_hide_from_admins';

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_filter( 'all_plugins', array( $this, 'filter_plugins_list' ) );
		add_filter( 'debug_information', array( $this, 'filter_site_health' ) );
		add_action( 'admin_init', array( $this, 'maybe_auto_unhide' ), 5 );
		add_action( 'add_option_' . self::OPTION, array( $this, 'on_option_added' ), 10, 2 );
		add_action( 'update_option_' . self::OPTION, array( $this, 'on_option_updated' ), 10, 2 );
	}

	/**
	 * Whether WPVibe surfaces should be hidden on this request.
	 *
	 * Never hides in network admin: the option is per-site, and network
	 * admins must always be able to see and manage the plugin.
	 *
	 * @return bool
	 */
	public static function is_hidden() {
		$hidden = self::truthy( get_option( self::OPTION ) );
		if ( $hidden && function_exists( 'is_network_admin' ) && is_network_admin() ) {
			$hidden = false;
		}
		return (bool) apply_filters( 'wpvibe_hide_from_admins', $hidden );
	}

	/**
	 * Shared truthiness rule for the option value, so "0", "no", "off",
	 * and "false" disable regardless of which write path stored them.
	 *
	 * @param mixed $value
	 * @return bool
	 */
	public static function truthy( $value ) {
		if ( is_string( $value ) ) {
			return ! in_array( strtolower( trim( $value ) ), array( '', '0', 'no', 'off', 'false' ), true );
		}
		return ! empty( $value );
	}

	/**
	 * Connected = an authenticated WPVibe request landed within 30 days.
	 * Same rule the admin page status badge uses.
	 *
	 * @return bool
	 */
	public static function site_is_connected() {
		$last_active = (int) get_option( 'wpvibe_last_active', 0 );
		return $last_active > 0 && ( time() - $last_active ) < 30 * DAY_IN_SECONDS;
	}

	/**
	 * Why WPVibe can't be hidden now, or '' (#2027). With WP 2FA applied to WPVibe's Application Passwords, hiding takes
	 * away the WPVibe page, where that is turned back, while an AI on an account with 2FA set up can't connect to unhide it.
	 *
	 * @return string
	 */
	public static function hide_refusal() {
		if ( ! class_exists( 'WPVibe_App_Password_Policy' ) || ! get_option( WPVibe_App_Password_Policy::WP2FA_OFF )
			|| ! WPVibe_App_Password_Policy::wp2fa_blocks_api_logins() ) {
			return '';
		}
		$why = __( 'WPVibe can\'t be hidden while WP 2FA applies to WPVibe\'s Application Passwords: the WPVibe page, where that is turned back, would be hidden too, and your AI usually can\'t connect with an account that has 2FA set up to unhide it.', 'vibe-ai' );
		return $why . ' ' . ( WPVibe_App_Password_Policy::can_restore_wp2fa_exception()
			? __( 'Let WPVibe past WP 2FA on the WPVibe page first.', 'vibe-ai' )
			: __( 'A network administrator has to let WPVibe past WP 2FA here first.', 'vibe-ai' ) );
	}

	/**
	 * Remove the WPVibe row from the plugins.php list table. wp-admin only:
	 * WP-CLI applies the all_plugins filter too, and there the row must stay
	 * visible — shell access is a documented recovery path, and hiding it
	 * would break `wp plugin update vibe-ai` on hidden sites. The row also
	 * stays while WordPress knows of a newer WPVibe: its "new version
	 * available" line hangs off this row (#1501).
	 *
	 * @param array $plugins
	 * @return array
	 */
	public function filter_plugins_list( $plugins ) {
		if ( is_admin() && ! wp_doing_cron() && self::is_hidden() && defined( 'WPVIBE_PLUGIN_BASENAME' ) && ! self::update_available() ) {
			unset( $plugins[ WPVIBE_PLUGIN_BASENAME ] );
		}
		return $plugins;
	}

	/**
	 * Whether WordPress's update check lists a newer WPVibe and core would print its update line for this user:
	 * only with update_plugins, and never on a multisite sub-site. Otherwise the row would come back with no line.
	 */
	private static function update_available() {
		if ( is_multisite() || ! current_user_can( 'update_plugins' ) ) {
			return false;
		}
		$updates = get_site_transient( 'update_plugins' );
		return is_object( $updates ) && ! empty( $updates->response[ WPVIBE_PLUGIN_BASENAME ] );
	}

	/**
	 * Drop WPVibe plugin entries from Site Health -> Info.
	 *
	 * @param array $info
	 * @return array
	 */
	public function filter_site_health( $info ) {
		if ( ! self::is_hidden() ) {
			return $info;
		}
		foreach ( array( 'wp-plugins-active', 'wp-plugins-inactive' ) as $section ) {
			if ( empty( $info[ $section ]['fields'] ) || ! is_array( $info[ $section ]['fields'] ) ) {
				continue;
			}
			foreach ( $info[ $section ]['fields'] as $key => $field ) {
				$label = isset( $field['label'] ) ? (string) $field['label'] : '';
				if ( false !== stripos( (string) $key, 'wpvibe' ) || false !== stripos( $label, 'wpvibe' ) ) {
					unset( $info[ $section ]['fields'][ $key ] );
				}
			}
		}
		return $info;
	}

	/**
	 * Self-revert when the site has been disconnected for 30 days, so an
	 * abandoned or orphaned site always gets its Plugins row back.
	 */
	public function maybe_auto_unhide() {
		if ( ! self::truthy( get_option( self::OPTION ) ) ) {
			return;
		}
		if ( ! self::site_is_connected() ) {
			delete_option( self::OPTION );
		}
	}

	public function on_option_added( $option, $value ) {
		$this->sync_auto_updates( $value );
	}

	public function on_option_updated( $old_value, $value ) {
		$this->sync_auto_updates( $value );
	}

	/**
	 * Enroll the plugin in core auto-updates when hiding is enabled. With no
	 * Plugins row and no self-update over its own connection, core cron is
	 * the only concealed path that keeps a hidden plugin current.
	 *
	 * @param mixed $value New option value.
	 */
	private function sync_auto_updates( $value ) {
		if ( ! self::truthy( $value ) || ! defined( 'WPVIBE_PLUGIN_BASENAME' ) ) {
			return;
		}
		// Only someone who may change plugin updates changes the auto-update list (WordPress.org review 11-17, #1624): on
		// multisite it is a network setting, so manage_network_plugins; on a single site update_plugins, which
		// DISALLOW_FILE_MODS or a security plugin can take from Administrators. The white label still hides WPVibe.
		if ( ! current_user_can( is_multisite() ? 'manage_network_plugins' : 'update_plugins' ) ) {
			return;
		}
		// Shared helper with the CLI verb: core's auto-updater reads the SITE
		// option (a network option on multisite, where get_option missed it).
		$auto = WPVibe_Self_Update::auto_update_list();
		if ( ! in_array( WPVIBE_PLUGIN_BASENAME, $auto, true ) ) {
			$auto[] = WPVIBE_PLUGIN_BASENAME;
			WPVibe_Self_Update::set_auto_update_list( $auto );
		}
	}
}

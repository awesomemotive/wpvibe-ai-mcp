<?php
/**
 * Opt-in: allow WordPress Application Passwords for WPVibe requests only, even when a
 * security plugin turns them off site-wide. Scoped to the approval flow started from a
 * WPVibe connect link and to REST requests that carry the WPVibe header.
 *
 * @package WPVibe
 */

defined( 'ABSPATH' ) || exit;

class WPVibe_App_Password_Policy {

	const OPTION = 'wpvibe_allow_app_passwords';
	// Set by the site owner on the WPVibe page: WP 2FA's API-login block then applies to WPVibe's passwords too.
	const WP2FA_OFF = 'wpvibe_wp2fa_exception_off';

	// When a WPVibe REST request found Application Passwords off, though wp-admin may see them on (#1602). Refreshed at most
	// daily while they stay off, so a site that stays blocked keeps the note.
	const REST_OFF = 'wpvibe_rest_app_passwords_off';

	// A note older than this no longer decides the admin card: the site may have changed with no WPVibe request since.
	const REST_OFF_TTL = 7 * DAY_IN_SECONDS;

	private static $forced = false;

	// True once allow() turned the site-level answer from false to true for this request:
	// from then on every per-user and per-password answer is ours to check (#901).
	private static $opened = false;

	// Accounts allow_for_user() opened past a per-user block, by user id: their other passwords are ours to refuse too (#2411).
	private static $opened_users = array();

	// The user whose WPVibe password is being checked on this WPVibe request, for WP 2FA's API-login question (#1431).
	private static $wp2fa_wpvibe_user = 0;

	// The account an application password logged in before the REST request was named, for WP 2FA 4.4 (#2457).
	private static $early_login = 0;

	/** Runs when the plugin file loads and again on plugins_loaded. */
	public static function init() {
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'note_rest_availability' ), 10, 1 );
		if ( ! self::enabled() ) {
			return;
		}
		// Removed first: added again in place, a filter would stay ahead of one another plugin added at PHP_INT_MAX in between.
		remove_filter( 'wp_is_application_passwords_available', array( __CLASS__, 'allow' ), PHP_INT_MAX );
		remove_filter( 'wp_is_application_passwords_available_for_user', array( __CLASS__, 'allow_for_user' ), PHP_INT_MAX );
		add_filter( 'wp_is_application_passwords_available', array( __CLASS__, 'allow' ), PHP_INT_MAX );
		add_filter( 'wp_is_application_passwords_available_for_user', array( __CLASS__, 'allow_for_user' ), PHP_INT_MAX, 2 );
		add_action( 'wp_authenticate_application_password_errors', array( __CLASS__, 'refuse_other_passwords' ), PHP_INT_MAX, 3 );
	}

	public static function enabled() {
		return (bool) get_option( self::OPTION, false );
	}

	public static function allow( $available ) {
		if ( $available || ! self::enabled() ) {
			return $available;
		}
		if ( is_ssl() && self::wpvibe_request() ) {
			self::$opened = true;
			return true;
		}
		return $available;
	}

	// The header alone is public; the account must also hold a password WPVibe minted, or be the one approving one on our authorize page.
	public static function allow_for_user( $available, $user ) {
		$user_id = $user instanceof WP_User ? $user->ID : (int) $user;
		// When the site allowed it on its own, nothing here changes. When allow() opened it,
		// core hands us `true` as the starting value, so it cannot short-circuit the checks below.
		if ( $available && ! self::$opened ) {
			unset( self::$opened_users[ $user_id ] );
			return $available;
		}
		if ( ! self::enabled() || ! is_ssl() || ! self::wpvibe_request() ) {
			return self::$opened ? false : $available;
		}
		if ( self::$forced ) {
			return true;
		}
		if ( self::on_wpvibe_authorize_page() ) {
			self::$opened_users[ $user_id ] = true;
			return true;
		}
		if ( ! $user_id || ! class_exists( 'WP_Application_Passwords' ) ) {
			return $available;
		}
		// The authorize link carries a fixed app_id the approver cannot edit; the name prefix covers passwords minted before it was recorded.
		foreach ( (array) WP_Application_Passwords::get_user_application_passwords( $user_id ) as $item ) {
			if ( self::is_wpvibe_password( $item ) ) {
				self::$opened_users[ $user_id ] = true;
				return true;
			}
		}
		return self::$opened ? false : $available;
	}

	// The account may hold other application passwords; only the WPVibe one gets through the site owner's block.
	public static function refuse_other_passwords( $error, $user, $item ) {
		$user_id = is_object( $user ) && isset( $user->ID ) ? (int) $user->ID : (int) $user;
		if ( ( self::$opened || isset( self::$opened_users[ $user_id ] ) ) && ! self::$forced && ! self::is_wpvibe_password( $item ) && $error instanceof WP_Error ) {
			// Not translated: this can run before translations may load, and with _locale=user would look up this same user again.
			$error->add( 'wpvibe_app_password_not_wpvibe', 'Application passwords are turned off on this site except for WPVibe, and this is not a WPVibe password.' );
		}
		return $error;
	}

	/**
	 * WP 2FA 4.3.0 refuses Application Password logins for every user with 2FA set up ("API login for user disabled",
	 * #1431) unless two_factor_user_api_login_enable says yes. Before its check (priority 10) this notes whether the
	 * password being checked is WPVibe's, on a WPVibe request over HTTPS; allow_wp2fa_api_login() then says yes for
	 * that user only. Nothing is removed: WP 2FA's lockout, other passwords and other plugins' refusals stand.
	 * WP 2FA 4.4.0 dropped that filter and allows these logins unless its own policy blocks them (#2412).
	 */
	public static function note_wpvibe_password( $error, $user, $item ) {
		$user_id                  = is_object( $user ) && isset( $user->ID ) ? (int) $user->ID : (int) $user;
		self::$wp2fa_wpvibe_user = ( is_ssl() && self::wpvibe_request() && is_array( $item ) && self::is_wpvibe_password( $item ) ) ? $user_id : 0;
		if ( $error instanceof WP_Error && ! $error->has_errors() && self::wp2fa_check_pending( $user_id ) && self::wp2fa_refuses( $user_id ) ) {
			// Not translated: with _locale=user, translating here would look up this same user again.
			$error->add( 'invalid_application_credentials', 'Error: API login for user disabled.' );
		}
	}

	/** An early user lookup can log a password in before WP 2FA registers its check, so its block is applied here until then. */
	private static function wp2fa_check_pending( $user_id ) {
		// WP 2FA registers it during plugins_loaded, so after that a missing check was removed on purpose.
		if ( did_action( 'plugins_loaded' ) && ! doing_action( 'plugins_loaded' ) ) {
			return false;
		}
		if ( ! $user_id || ! get_user_meta( $user_id, 'wp_2fa_enabled_methods', true ) ) {
			return false;
		}
		// 4.3's check, then 4.4's.
		if ( has_action( 'wp_authenticate_application_password_errors', array( 'WP2FA\\Authenticator\\Login', 'check_application_password_errors' ) )
			|| has_action( 'wp_authenticate_application_password_errors', array( 'WP2FA\\Authenticator\\Application_Passwords', 'check_application_password' ) ) ) {
			return false;
		}
		return true;
	}

	/** What WP 2FA's own check would answer for a user with 2FA set up. */
	private static function wp2fa_refuses( $user_id ) {
		$version = self::wp2fa_version();
		if ( version_compare( $version, '4.4.0', '<' ) ) {
			return version_compare( $version, '4.3.0', '>=' ) && ! apply_filters( 'two_factor_user_api_login_enable', false, $user_id );
		}
		// The free edition ignores a policy left over from Premium.
		if ( 'wp-2fa/wp-2fa.php' === self::wp2fa_file() ) {
			return false;
		}
		// Read from the stored settings: WP 2FA itself loads them during plugins_loaded.
		$settings = get_site_option( 'wp_2fa_settings' );
		$policy   = is_array( $settings ) && isset( $settings['application_passwords'] ) ? $settings['application_passwords'] : '';
		return in_array( $policy, array( 'block-with-2fa', 'block-all' ), true );
	}

	/** WP 2FA's version, from its plugin header when a lookup runs before its file has loaded. */
	private static function wp2fa_version() {
		if ( defined( 'WP_2FA_VERSION' ) ) {
			return WP_2FA_VERSION;
		}
		$file = self::wp2fa_file();
		return '' === $file ? '' : (string) get_file_data( WP_PLUGIN_DIR . '/' . $file, array( 'Version' => 'Version' ) )['Version'];
	}

	/** WP 2FA's main file, relative to the plugins folder; its folder tells the free edition from Premium. */
	private static function wp2fa_file() {
		if ( defined( 'WP_2FA_BASE' ) ) {
			return WP_2FA_BASE;
		}
		$active = array_merge( (array) get_option( 'active_plugins', array() ), array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		foreach ( $active as $plugin ) {
			if ( 'wp-2fa.php' === basename( $plugin ) ) {
				return $plugin;
			}
		}
		return '';
	}

	/** Notes the account an application password logged in before WordPress named the REST request. */
	public static function note_early_login( $user ) {
		if ( doing_filter( 'determine_current_user' ) && ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) ) {
			self::$early_login = (int) $user->ID;
		}
	}

	/**
	 * WP 2FA 4.4 lets an account that still has to set up 2FA use an application password only when it saw the login on the
	 * named REST request (#2457). An earlier login is forgotten here, so WordPress checks the password again where WP 2FA
	 * sees it. WP 2FA still decides: an account it locked stays refused.
	 */
	public static function repeat_early_login( $result ) {
		global $current_user;
		if ( self::$early_login && defined( 'REST_REQUEST' ) && REST_REQUEST
			&& is_object( $current_user ) && self::$early_login === (int) $current_user->ID
			&& has_action( 'application_password_did_authenticate', array( 'WP2FA\\Authenticator\\Integration_Access', 'record_application_password' ) ) ) {
			self::$early_login = 0;
			$current_user      = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- as core does for an early user 0.
			wp_get_current_user(); // Now, so a refusal reaches core's own check later on this filter.
		}
		return $result;
	}

	public static function allow_wp2fa_api_login( $enabled, $user_id ) {
		if ( get_option( self::WP2FA_OFF ) ) {
			return $enabled;
		}
		// Only while that password's check runs: a later login in the same request (XML-RPC multicall) gets no yes.
		return $enabled || ( self::$wp2fa_wpvibe_user > 0 && (int) $user_id === self::$wp2fa_wpvibe_user
			&& doing_action( 'wp_authenticate_application_password_errors' ) );
	}

	/** Whether this site runs a WP 2FA that blocks API logins and asks allow_wp2fa_api_login() about it: 4.3 only. */
	public static function wp2fa_blocks_api_logins() {
		return defined( 'WP_2FA_VERSION' ) && version_compare( WP_2FA_VERSION, '4.3.0', '>=' ) && version_compare( WP_2FA_VERSION, '4.4.0', '<' );
	}

	/** What the WPVibe page tells the site owner about that exception. */
	public static function wp2fa_exception_note() {
		$note = get_option( self::WP2FA_OFF )
			? __( 'WP 2FA is on and applies to WPVibe\'s Application Passwords too, so your AI usually can\'t connect with an account that has 2FA set up.', 'vibe-ai' )
			: __( 'WP 2FA is on. So your AI can work here, this site lets WPVibe\'s Application Passwords log in without a second factor. WPVibe recognizes one by its WPVibe app ID or a name starting with WPVibe, on an HTTPS request marked as WPVibe\'s. Anyone who can add an Application Password to an account can set both, so a signed-in user or a stolen session could use this. Turn it off to apply WP 2FA to these passwords too. Your AI then usually can\'t connect with an account that has 2FA set up.', 'vibe-ai' );
		if ( ! is_multisite() ) {
			return $note;
		}
		if ( self::can_restore_wp2fa_exception() ) {
			return $note . ' ' . __( 'This switch covers this site only, and accounts are shared across the network.', 'vibe-ai' );
		}
		// A subsite administrator: turning WP 2FA on for WPVibe is one-way for them, so say so before they click (#1918).
		return $note . ' ' . ( get_option( self::WP2FA_OFF )
			? __( 'Only a network administrator can let WPVibe past WP 2FA again here. Accounts are shared across the network.', 'vibe-ai' )
			: __( 'This switch covers this site only, and accounts are shared across the network. Once WP 2FA applies to WPVibe here, only a network administrator can turn that back.', 'vibe-ai' ) );
	}

	/**
	 * Whether this account may let WPVibe past WP 2FA again: on a network, only a super admin (#1918). is_super_admin() reads
	 * the network's own list, which no role or user capability changes; manage_network_options can be granted on a site.
	 */
	public static function can_restore_wp2fa_exception() {
		return ! is_multisite() || is_super_admin();
	}

	/** Whether the account holds a password allow_for_user() lets through the site owner's block; the admin card names it when not (#909). */
	public static function holds_wpvibe_password( $user_id ) {
		if ( ! $user_id || ! class_exists( 'WP_Application_Passwords' ) ) {
			return false;
		}
		foreach ( (array) WP_Application_Passwords::get_user_application_passwords( (int) $user_id ) as $item ) {
			if ( self::is_wpvibe_password( $item ) ) {
				return true;
			}
		}
		return false;
	}

	private static function is_wpvibe_password( $item ) {
		$app_id = class_exists( 'WPVibe_Authorize_Notice' ) ? WPVibe_Authorize_Notice::APP_ID : '';
		if ( '' !== $app_id && isset( $item['app_id'] ) && $app_id === (string) $item['app_id'] ) {
			return true;
		}
		return isset( $item['name'] ) && 0 === strpos( (string) $item['name'], 'WPVibe' );
	}

	private static function on_wpvibe_authorize_page() {
		$script = isset( $_SERVER['SCRIPT_NAME'] ) ? basename( wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) : '';
		$app    = isset( $_REQUEST['app_name'] ) ? wp_unslash( $_REQUEST['app_name'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only match against our own app name
		return 'authorize-application.php' === $script && is_string( $app ) && 0 === strpos( $app, 'WPVibe' );
	}

	/**
	 * Some blocks apply to REST requests only, so wp-admin sees Application Passwords on while every WPVibe request gets
	 * application_passwords_disabled (#1602). On a WPVibe REST request over HTTPS (core turns them off over plain HTTP
	 * anyway), note what WordPress answers that very request, as its REST index will. Written when the answer changes, and
	 * at most daily while it stays off. The header is public, so only a request that shows it is WPVibe's writes (#1681).
	 * Passes the result through.
	 */
	public static function note_rest_availability( $result ) {
		if ( ! isset( $_SERVER['HTTP_X_WPVIBE'] ) || '1' !== $_SERVER['HTTP_X_WPVIBE'] || ! is_ssl() || ! function_exists( 'wp_is_application_passwords_available' ) ) {
			return $result;
		}
		$noted = (int) get_option( self::REST_OFF, 0 );
		$off   = ! wp_is_application_passwords_available();
		if ( ( $off ? time() - $noted < DAY_IN_SECONDS : ! $noted ) || ! self::request_is_wpvibes() ) {
			return $result;
		}
		if ( $off ) {
			update_option( self::REST_OFF, time(), false );
		} else {
			delete_option( self::REST_OFF );
		}
		return $result;
	}

	/**
	 * Whether this REST request is WPVibe's own, not a stranger's with the public header (#1681): signed in, or carrying
	 * one of the account's WPVibe Application Passwords (checked against its stored hash here, since WordPress checks none
	 * while it turns them off), or the connection check's own loopback with its one-time token.
	 */
	private static function request_is_wpvibes() {
		if ( is_user_logged_in() ) {
			return true;
		}
		$probe = isset( $_SERVER['HTTP_X_WPVIBE_LOOPBACK_PROBE'] ) ? (string) wp_unslash( $_SERVER['HTTP_X_WPVIBE_LOOPBACK_PROBE'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared with hash_equals only
		if ( '' !== $probe && class_exists( 'WPVibe_Connection_Check' ) && WPVibe_Connection_Check::probe_token_valid( $probe ) ) {
			return true;
		}
		return self::carries_wpvibe_password();
	}

	private static function carries_wpvibe_password() {
		if ( ! isset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] ) || ! class_exists( 'WP_Application_Passwords' ) ) {
			return false;
		}
		$login = (string) wp_unslash( $_SERVER['PHP_AUTH_USER'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a login looked up as is, as core does
		// As core does: generated passwords are alphanumeric, and the groupings' spaces are optional.
		$pass = preg_replace( '/[^a-z\d]/i', '', (string) wp_unslash( $_SERVER['PHP_AUTH_PW'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a password, only hashed
		$user = get_user_by( 'login', $login );
		if ( ! $user && is_email( $login ) ) {
			$user = get_user_by( 'email', $login );
		}
		if ( ! $user || '' === $pass ) {
			return false;
		}
		foreach ( (array) WP_Application_Passwords::get_user_application_passwords( (int) $user->ID ) as $item ) {
			if ( ! self::is_wpvibe_password( $item ) || empty( $item['password'] ) ) {
				continue;
			}
			$match = method_exists( 'WP_Application_Passwords', 'check_password' )
				? WP_Application_Passwords::check_password( $pass, $item['password'] )
				: wp_check_password( $pass, $item['password'], (int) $user->ID );
			if ( $match ) {
				return true;
			}
		}
		return false;
	}

	/** A WPVibe REST request found Application Passwords off within the last week. */
	public static function rest_reported_off() {
		$at = (int) get_option( self::REST_OFF, 0 );
		return $at > 0 && time() - $at < self::REST_OFF_TTL;
	}

	/** The connection check's and the admin card's words when a WPVibe REST request found them off but wp-admin sees them on. */
	public static function rest_off_text() {
		return array(
			'summary' => __( 'Application Passwords are on for this wp-admin page, but WordPress turns them off for WPVibe\'s REST requests: a plugin or setting turns them off for the REST API only.', 'vibe-ai' ),
			'next'    => self::enabled()
				? __( 'Allow for WPVibe is already on and does not get through this block. Turn off the setting that disables Application Passwords for the REST API (usually in a security plugin\'s login or REST API options), then run the check again.', 'vibe-ai' )
				: __( 'Use Allow for WPVibe below to permit Application Passwords for WPVibe requests only, or turn off the setting that disables them for the REST API (usually in a security plugin\'s login or REST API options). Then run the check again.', 'vibe-ai' ),
		);
	}

	/** Whether WPVibe can use Application Passwords: this request's answer, and what its REST requests were told (#1602). */
	public static function usable_for_wpvibe( $user ) {
		return self::available_for_wpvibe( $user ) && ! self::rest_reported_off();
	}

	// The browser approval routes (cookie + nonce, never an app password) carry no WPVibe header, so they evaluate here too.
	public static function available_for_wpvibe( $user ) {
		self::$forced = true;
		try {
			return function_exists( 'wp_is_application_passwords_available_for_user' ) && wp_is_application_passwords_available_for_user( $user );
		} finally {
			self::$forced = false;
		}
	}

	private static function wpvibe_request() {
		if ( self::$forced ) {
			return true;
		}
		if ( isset( $_SERVER['HTTP_X_WPVIBE'] ) && '1' === $_SERVER['HTTP_X_WPVIBE'] ) {
			return true;
		}
		if ( isset( $_SERVER['HTTP_X_WPVIBE_AUTHORIZATION'] ) ) {
			return true;
		}
		$script = isset( $_SERVER['SCRIPT_NAME'] ) ? basename( wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) : '';
		if ( 'authorize-application.php' === $script ) {
			$app = isset( $_REQUEST['app_name'] ) ? wp_unslash( $_REQUEST['app_name'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only match against our own app name
			if ( is_string( $app ) && 0 === strpos( $app, 'WPVibe' ) ) {
				return true;
			}
		}
		return false;
	}

	/** Name the plugin whose filter turns Application Passwords off, when one can be identified. */
	public static function blocker() {
		$known = self::known_blocker();
		if ( $known ) {
			return $known;
		}
		return self::plugin_hooking( array( 'wp_is_application_passwords_available', 'wp_is_application_passwords_available_for_user' ) );
	}

	/** First third-party plugin with a callback on any of the given hooks. */
	public static function plugin_hooking( $hooks ) {
		global $wp_filter;
		foreach ( $hooks as $hook ) {
			if ( empty( $wp_filter[ $hook ] ) || ! ( $wp_filter[ $hook ] instanceof WP_Hook ) ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$file = self::callback_file( $callback['function'] );
					if ( ! $file || false === strpos( $file, WP_PLUGIN_DIR ) || false !== strpos( $file, WPVIBE_PLUGIN_DIR ) ) {
						continue;
					}
					$plugin = self::plugin_for_file( $file );
					if ( $plugin ) {
						return $plugin;
					}
				}
			}
		}
		return null;
	}

	// Plugins that disable with core's __return_false leave no file to attribute, so check their settings directly.
	private static function known_blocker() {
		if ( class_exists( 'wfConfig' ) && method_exists( 'wfConfig', 'get' ) && wfConfig::get( 'loginSec_disableApplicationPasswords' ) ) {
			return array( 'name' => 'Wordfence', 'basename' => 'wordfence/wordfence.php', 'setting' => __( 'All Options > Brute Force Protection > Disable WordPress application passwords', 'vibe-ai' ) );
		}
		if ( class_exists( 'ITSEC_Modules' ) && method_exists( 'ITSEC_Modules', 'get_setting' ) && ITSEC_Modules::get_setting( 'wordpress-tweaks', 'disable_application_passwords' ) ) {
			return array( 'name' => 'Solid Security', 'basename' => 'better-wp-security/better-wp-security.php', 'setting' => __( 'Settings > WordPress Tweaks > Disable Application Passwords', 'vibe-ai' ) );
		}
		return null;
	}

	private static function callback_file( $function ) {
		try {
			if ( is_string( $function ) && function_exists( $function ) ) {
				$ref = new ReflectionFunction( $function );
			} elseif ( $function instanceof Closure ) {
				$ref = new ReflectionFunction( $function );
			} elseif ( is_array( $function ) && 2 === count( $function ) ) {
				$ref = new ReflectionMethod( $function[0], $function[1] );
			} else {
				return null;
			}
			return $ref->getFileName() ?: null;
		} catch ( Throwable $e ) {
			return null;
		}
	}

	private static function plugin_for_file( $file ) {
		$relative = ltrim( str_replace( WP_PLUGIN_DIR, '', $file ), '/\\' );
		$dir      = strtok( $relative, '/\\' );
		if ( ! $dir ) {
			return null;
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( get_plugins() as $basename => $data ) {
			if ( 0 === strpos( $basename, $dir . '/' ) ) {
				return array( 'name' => $data['Name'], 'basename' => $basename );
			}
		}
		return null;
	}
}

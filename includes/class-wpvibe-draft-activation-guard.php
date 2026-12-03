<?php
/**
 * A WPVibe draft theme is a working copy, never a theme to activate (#878): once active, every draft tool refuses
 * with a 409 and the site runs on the copy. The WP-CLI path already refuses activating one (1.19.2); this covers
 * wp-admin: no Activate or Live Preview on the Themes screens, and a switch to a draft from anywhere else goes
 * straight back to the theme the site was on, with a notice saying how to preview and publish it instead.
 *
 * @package WPVibe
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPVibe_Draft_Activation_Guard {

	const NOTICE_TRANSIENT = 'wpvibe_draft_activation_';

	/** The drafts the last themes_for_js() call listed. On themes.php it runs before the admin header. */
	private static $listed_drafts = array();

	public static function register() {
		add_filter( 'wp_prepare_themes_for_js', array( __CLASS__, 'themes_for_js' ) );
		add_filter( 'theme_action_links', array( __CLASS__, 'theme_action_links' ), 10, 2 );
		add_action( 'switch_theme', array( __CLASS__, 'on_switch_theme' ), 10, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
		add_action( 'admin_head-themes.php', array( __CLASS__, 'themes_screen_style' ) );
		add_action( 'admin_notices', array( __CLASS__, 'themes_screen_notice' ) );
	}

	/** The registered draft, or any '<source>-wpvibe-draft' folder, as the WP-CLI guard decides. */
	public static function is_draft( $stylesheet ) {
		$slug  = strtolower( rtrim( trim( (string) $stylesheet ), '/\\' ) );
		$draft = strtolower( (string) get_option( 'wpvibe_draft_theme', '' ) );
		return '' !== $slug && ( ( '' !== $draft && $draft === $slug ) || '-wpvibe-draft' === substr( $slug, -13 ) );
	}

	/**
	 * Themes screen (themes.php): a draft keeps its other actions, but not Activate or Live Preview, and its description
	 * leads with what it is and how to see or publish it, since the switch-back notice is never reached from here (#1368).
	 */
	public static function themes_for_js( $themes ) {
		$note                = esc_html__( 'This is a WPVibe working copy. To see it, ask your AI for a preview link; to put it live, ask your AI to publish the draft theme.', 'vibe-ai' );
		self::$listed_drafts = array();
		foreach ( (array) $themes as $slug => $theme ) {
			if ( ! is_array( $theme ) || ! self::is_draft( $theme['id'] ?? $slug ) ) {
				continue;
			}
			self::$listed_drafts[] = (string) ( $theme['id'] ?? $slug );
			if ( isset( $theme['actions'] ) && is_array( $theme['actions'] ) ) {
				unset( $themes[ $slug ]['actions']['activate'], $themes[ $slug ]['actions']['customize'] );
			}
			$own = isset( $theme['description'] ) ? (string) $theme['description'] : '';
			// Core passes the description through wp_kses and prints it as HTML; the note is escaped text ahead of it.
			$themes[ $slug ]['description'] = '' === $own ? $note : $note . ' ' . $own;
		}
		return $themes;
	}

	/**
	 * Themes screen with a draft listed (#1718). Core's card (tmpl-theme and the no-JS card) and overlay
	 * (tmpl-theme-single) templates draw `a.activate` and `a.load-customize` without checking the actions removed above,
	 * so a draft's render with href="" and lead nowhere. Hide every such empty link: one with no URL never works.
	 */
	public static function themes_screen_style() {
		if ( self::$listed_drafts ) {
			echo '<style>.themes-php .theme-actions a.activate[href=""], .themes-php .theme-actions a.load-customize[href=""] { display: none; }</style>';
		}
	}

	/** The grid shows no description, so one notice above it names the drafts and says what to do instead. */
	public static function themes_screen_notice() {
		if ( 'themes.php' !== ( $GLOBALS['pagenow'] ?? '' ) || ! self::$listed_drafts ) {
			return;
		}
		$text = sprintf(
			/* translators: %s: quoted draft theme folders, comma-separated */
			_n(
				'%s is a WPVibe working copy, not a theme to activate or preview here. To see it, ask your AI for a preview link; to put it live, ask your AI to publish the draft theme.',
				'%s are WPVibe working copies, not themes to activate or preview here. To see one, ask your AI for a preview link; to put it live, ask your AI to publish the draft theme.',
				count( self::$listed_drafts ),
				'vibe-ai'
			),
			'"' . implode( '", "', self::$listed_drafts ) . '"'
		);
		echo '<div class="notice notice-info"><p>' . esc_html( $text ) . '</p></div>';
	}

	/** WP_Themes_List_Table's links (core no longer renders that table, but plugins and older admin screens can). */
	public static function theme_action_links( $actions, $theme ) {
		if ( is_array( $actions ) && is_object( $theme ) && method_exists( $theme, 'get_stylesheet' ) && self::is_draft( $theme->get_stylesheet() ) ) {
			unset( $actions['activate'], $actions['preview'] );
		}
		return $actions;
	}

	/**
	 * switch_theme fires after the switch. WPVibe itself only ever switches to a source or the previous theme, so a
	 * draft here came from outside WPVibe: put the previous theme back.
	 */
	public static function on_switch_theme( $new_name, $new_theme, $old_theme = null ) {
		if ( ! is_object( $new_theme ) || ! method_exists( $new_theme, 'get_stylesheet' ) || ! self::is_draft( $new_theme->get_stylesheet() ) ) {
			return;
		}
		$previous = is_object( $old_theme ) && method_exists( $old_theme, 'get_stylesheet' ) ? (string) $old_theme->get_stylesheet() : '';
		// Never back to another draft, or to a theme whose folder is gone.
		if ( '' === $previous || self::is_draft( $previous ) || ( method_exists( $old_theme, 'exists' ) && ! $old_theme->exists() ) ) {
			return;
		}
		switch_theme( $previous );
		// Net, nothing switched: without this, the next load fires after_switch_theme as if the previous theme were new.
		delete_option( 'theme_switched' );
		$user = get_current_user_id();
		if ( $user > 0 ) {
			set_transient( self::NOTICE_TRANSIENT . $user, array( 'draft' => (string) $new_theme->get_stylesheet(), 'previous' => $previous ), 300 );
		}
	}

	public static function admin_notice() {
		$user = get_current_user_id();
		if ( $user <= 0 ) {
			return;
		}
		$note = get_transient( self::NOTICE_TRANSIENT . $user );
		if ( ! is_array( $note ) || empty( $note['draft'] ) || empty( $note['previous'] ) ) {
			return;
		}
		delete_transient( self::NOTICE_TRANSIENT . $user );
		$text = sprintf(
			/* translators: 1: draft theme folder, 2: the theme the site is back on */
			__( '"%1$s" is a WPVibe draft, a working copy rather than a theme, so it cannot be activated: an active draft is served without its compiled CSS and blocks every draft change. The site is back on "%2$s". To see the draft, ask your AI for a preview link (get_preview_url); to put it live, ask it to publish the draft (publish_draft_theme).', 'vibe-ai' ),
			$note['draft'],
			$note['previous']
		);
		echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}
}

<?php
/**
 * Plugin Name: Vibe AI – MCP Server for WordPress, works with Claude, ChatGPT & other AI MCP agents
 * Description: Connect any AI assistant to your WordPress site. Manage content, edit themes, and automate site tasks with Claude, ChatGPT, Cursor & more via MCP.
 * Version: 1.28.1
 * Author: SeedProd
 * Author URI: https://wpvibe.ai
 * License: GPL-2.0-or-later
 * Text Domain: vibe-ai
 * Domain Path: /languages/
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

defined( 'ABSPATH' ) || exit;

define( 'WPVIBE_VERSION', '1.28.1' );
define( 'WPVIBE_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPVIBE_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'WPVIBE_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

// Core includes.
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-error-contract.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-auth-fallback.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-auth-diagnostics.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-authorize-notice.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-app-password-policy.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/trait-wpvibe-request-detach.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-self-update.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-detached-ops.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-white-label.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-rest.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-elementor.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-elementor-validator.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-beaver.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-breakdance.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-bricks.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-svg-sanitizer.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-file-ops.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-content-files.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-content-ops.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-draft-lock.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-draft-theme.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-theme-backup.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-preview.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-cli.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-code-snippet.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-change-tracker.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-revision-guard.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-draft-activation-guard.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-live-reload.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-cache-autopurge-setting.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-classic-theme.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-admin.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-dashboard-widget.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-ping.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-review-notice.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-uninstall-notice.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-audit-log.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-audit-log-erase.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-op-receipts.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-op-proof.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-approval-bypass.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-standing-approvals.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-rest-path.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-ask-published.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-abilities.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-connection-status.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-connection-check.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-diagnostics.php';
WPVibe_Connection_Check::register();
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-php-guard.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-builder-login.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-timing.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/class-wpvibe-output-guard.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/fields/class-wpvibe-fields.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/fields/class-wpvibe-field-renderers.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/fields/class-wpvibe-meta-boxes.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/fields/class-wpvibe-settings.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/fields/class-wpvibe-edit-affordance.php';
require_once WPVIBE_PLUGIN_DIR . 'includes/fields/class-wpvibe-post-sidebar.php';

/**
 * Initialize and return the WP_Filesystem instance.
 *
 * Wraps the standard bootstrap so callers can use get_contents / put_contents
 * instead of direct PHP file functions. Returns false if initialization fails.
 *
 * @return WP_Filesystem_Base|false
 */
function wpvibe_fs() {
	global $wp_filesystem;
	if ( ! empty( $wp_filesystem ) ) {
		return $wp_filesystem;
	}
	if ( ! function_exists( 'WP_Filesystem' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	if ( ! WP_Filesystem() ) {
		return false;
	}
	return $wp_filesystem;
}

/**
 * Validate PHP source syntax without executing it.
 *
 * Uses the tokenizer with TOKEN_PARSE so PHP throws ParseError/CompileError
 * on invalid syntax. Runs in-process — no shell exec or temp binaries.
 *
 * @param string $source PHP source code.
 * @param string $label  Label for the error message (e.g. basename).
 * @return true|WP_Error
 */
function wpvibe_check_php_syntax( $source, $label = '' ) {
	try {
		// phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- Suppress E_COMPILE_WARNING; we rely on the thrown ParseError below.
		@token_get_all( $source, TOKEN_PARSE );
	} catch ( \Error $e ) {
		return new WP_Error(
			'php_syntax',
			sprintf(
				/* translators: 1: file label, 2: error details */
				__( 'Syntax error in %1$s: %2$s', 'vibe-ai' ),
				'' !== $label ? $label : __( 'file', 'vibe-ai' ),
				$e->getMessage()
			),
			WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 422 ) )
		);
	}
	return true;
}

// Runs before the first determine_current_user so core sees the restored
// credential; see the class for why this cannot weaken anything.
WPVibe_Auth_Fallback::apply();

// Keeps the last PHP fatals, with whose code was running, from as early as the plugin loads (#1337).
WPVibe_Diagnostics::register();

// Elementor reads its MCP switch on init; WPVibe's abilities routes need its abilities registered (#1341).
WPVibe_Elementor::serve_mcp_abilities();

// Names why core refused an app password (never stored vs. mismatch) in the 401 the Worker reads.
WPVibe_Auth_Diagnostics::register();

// A real error (and a warn-only pre-flight) on our authorize page when Approve cannot reach REST (#108).
WPVibe_Authorize_Notice::register();

// Registered at file scope so it precedes the first determine_current_user run.
add_filter( 'application_password_is_api_request', array( 'WPVibe_REST', 'application_password_is_api_request' ) );
add_filter( 'application_password_is_api_request', array( 'WPVibe_Error_Contract', 'record_api_request' ), PHP_INT_MAX );

// File scope: WPCode asks for the user early on plugins_loaded, which fixes it for the request. wpvibe_init runs this again.
WPVibe_App_Password_Policy::init();

// File scope: WP 2FA calls current_user_can() on plugins_loaded, which authenticates the request (#1431).
add_action( 'wp_authenticate_application_password_errors', array( 'WPVibe_App_Password_Policy', 'note_wpvibe_password' ), 5, 3 );
add_filter( 'two_factor_user_api_login_enable', array( 'WPVibe_App_Password_Policy', 'allow_wp2fa_api_login' ), 10, 2 );
add_action( 'application_password_did_authenticate', array( 'WPVibe_App_Password_Policy', 'note_early_login' ) );
add_filter( 'rest_authentication_errors', array( 'WPVibe_App_Password_Policy', 'repeat_early_login' ), PHP_INT_MIN );

// File scope: SeedProd Pro reads this on plugins_loaded, ahead of wpvibe_init.
add_filter( 'seedprod_allow_theme_display', array( 'WPVibe_Preview', 'allow_seedprod_theme' ) );

/**
 * Register the "WPVibe" custom theme header on every request — wp_get_theme()->get( 'WPVibe' )
 * only surfaces headers this filter registered. It used to register in the admin-only
 * post-sidebar class, so REST requests (site_info's wpvibe_authored check) never saw it.
 */
function wpvibe_register_theme_header( $headers ) {
	$headers['WPVibe'] = 'WPVibe';
	return $headers;
}
add_filter( 'extra_theme_headers', 'wpvibe_register_theme_header' );

/**
 * Bootstrap the plugin.
 */
function wpvibe_init() {
	WPVibe_Self_Update::instance();
	WPVibe_Detached_Ops::instance()->maybe_purge_legacy_handoffs();
	WPVibe_App_Password_Policy::init();
	WPVibe_Revision_Guard::register();
	WPVibe_Draft_Activation_Guard::register();
	WPVibe_White_Label::instance();
	WPVibe_Code_Snippet::load_wpcode_file_cache();
	WPVibe_REST::instance();
	WPVibe_Elementor::instance();
	WPVibe_Beaver::instance();
	WPVibe_Breakdance::instance();
	WPVibe_Bricks::instance();
	WPVibe_Ping::instance();
	WPVibe_Preview::instance();
	WPVibe_Live_Reload::instance();
	WPVibe_Cache_Autopurge_Setting::instance();
	WPVibe_Audit_Log::maybe_install();
	WPVibe_Op_Receipts::maybe_install();
	WPVibe_Theme_Backup::register();
	WPVibe_Op_Receipts::instance();
	WPVibe_Builder_Login::instance();
	WPVibe_Timing::instance();
	WPVibe_Approval_Bypass::instance();
	WPVibe_Standing_Approvals::instance();
	WPVibe_Rest_Path::instance();
	WPVibe_Ask_Published::instance();
	WPVibe_Abilities::instance();
	WPVibe_Output_Guard::instance();
	WPVibe_Fields::instance();
	WPVibe_Edit_Affordance::instance();
	if ( is_admin() ) {
		WPVibe_Admin::instance();
		WPVibe_Dashboard_Widget::instance();
		WPVibe_Meta_Boxes::instance();
		WPVibe_Settings::instance();
		WPVibe_Post_Sidebar::instance();
		WPVibe_Uninstall_Notice::instance();
		// Review-request nudge is paused for now — feature lives in the MCP layer instead.
		// Uncomment to re-enable the in-plugin admin notice; class + assets remain intact.
		// WPVibe_Review_Notice::instance();
	}
}
add_action( 'plugins_loaded', 'wpvibe_init' );
register_deactivation_hook( __FILE__, array( 'WPVibe_Preview', 'deactivate' ) );
add_action( 'rest_api_init', array( 'WPVibe_Content_Ops', 'register_divi_rest_hooks' ) );

/**
 * Enqueue the Tailwind browser CDN + plugin-served presets.css when the draft
 * being previewed is a Tailwind theme. See WPVibe_Preview::enqueue_draft_assets().
 */
function wpvibe_enqueue_draft_assets() {
	WPVibe_Preview::enqueue_draft_assets();
}
add_action( 'wp_enqueue_scripts', 'wpvibe_enqueue_draft_assets' );

/**
 * Register an editable field on a post type.
 *
 * Theme authors call this from functions.php to declare which custom fields
 * exist for a given post type. The WPVibe plugin handles the admin UI
 * (meta box rendering, save handling, sanitization) and REST exposure.
 *
 * Wrap in if ( function_exists( 'wpvibe_field_register' ) ) so the theme
 * degrades gracefully when the plugin is deactivated.
 *
 * @param string $post_type Post type slug (e.g. 'page', 'book').
 * @param string $key       Meta key.
 * @param array  $config    See WPVibe_Fields::register_field().
 * @return true|WP_Error
 */
function wpvibe_field_register( $post_type, $key, $config ) {
	return WPVibe_Fields::instance()->register_field( $post_type, $key, $config );
}

/**
 * Register a global editable site setting.
 *
 * Renders on Settings -> WPVibe. Stored in wp_options; readable via
 * get_option( $key ) anywhere in templates.
 *
 * @param string $key
 * @param array  $config See WPVibe_Fields::register_setting().
 * @return true|WP_Error
 */
function wpvibe_setting_register( $key, $config ) {
	return WPVibe_Fields::instance()->register_setting( $key, $config );
}

/**
 * Register a meta-box group on a post type.
 *
 * Optional. Fields whose 'group' config matches $group_id render inside
 * this meta box; fields without a group land in a single default box.
 *
 * @param string $post_type
 * @param string $group_id
 * @param array  $config Title, context (normal|side|advanced), priority.
 * @return true|WP_Error
 */
function wpvibe_field_group_register( $post_type, $group_id, $config ) {
	return WPVibe_Fields::instance()->register_group( $post_type, $group_id, $config );
}

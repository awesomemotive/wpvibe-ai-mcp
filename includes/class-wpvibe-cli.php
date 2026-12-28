<?php
/**
 * WP-CLI-compatible command interface backed by native WordPress PHP APIs.
 *
 * Accepts WP-CLI command syntax (e.g., "plugin list --status=active") and
 * dispatches to native WordPress functions. No proc_open, no wp-cli binary needed.
 *
 * Security model:
 * - Commands must have a registered handler in HANDLERS (no arbitrary shell).
 * - Per-command WordPress capability checks.
 * - Respects DISALLOW_FILE_MODS for commands that modify files.
 * - BLOCKED_OPTIONS are HARD-BLOCKED (never approval-gated) — siteurl,
 *   active_plugins, auth_key, etc. No legitimate AI workflow needs to delete those.
 * - Destructive operations (db query with mutating SQL, plugin uninstall,
 *   user delete, --force bypassing trash) return WP_Error('approval_required')
 *   with a dry-run preview. The Worker surfaces an approval URL and re-invokes
 *   via run_approved() after the user confirms in their browser.
 * - DB SELECT queries restricted with LIMIT enforcement.
 * - Dangerous flags are stripped before dispatch.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/cli/trait-wpvibe-cli-parse.php';
require_once __DIR__ . '/cli/trait-wpvibe-cli-helpers.php';
require_once __DIR__ . '/cli/trait-wpvibe-cli-security.php';
require_once __DIR__ . '/cli/trait-wpvibe-cli-plugin.php';
require_once __DIR__ . '/cli/trait-wpvibe-cli-theme.php';
require_once __DIR__ . '/cli/trait-wpvibe-cli-post.php';
require_once __DIR__ . '/cli/trait-wpvibe-cli-comment.php';
require_once __DIR__ . '/cli/trait-wpvibe-cli-option.php';
require_once __DIR__ . '/cli/trait-wpvibe-cli-db.php';
require_once __DIR__ . '/cli/trait-wpvibe-cli-cache.php';
require_once __DIR__ . '/cli/trait-wpvibe-cli-roles.php';
require_once __DIR__ . '/cli/trait-wpvibe-cli-core.php';
require_once __DIR__ . '/cli/trait-wpvibe-cli-misc.php';


class WPVibe_CLI {

	use WPVibe_CLI_Parse;
	use WPVibe_CLI_Helpers;
	use WPVibe_CLI_Security;
	use WPVibe_CLI_Plugin;
	use WPVibe_CLI_Theme;
	use WPVibe_CLI_Post;
	use WPVibe_CLI_Comment;
	use WPVibe_CLI_Option;
	use WPVibe_CLI_Db;
	use WPVibe_CLI_Cache;
	use WPVibe_CLI_Roles;
	use WPVibe_CLI_Core;
	use WPVibe_CLI_Misc;


	/** Set when the Worker calls run_approved(); allows handlers to proceed past destructive gates. */
	private $skip_destructive = false;
	private $approved_state   = null;
	/** Raw `db query` statement captured by execute() before tokenizing (#397); null for every other command. */
	private $db_query_raw = null;
	/** Approved SQL running under a remembered session approval, not a per-statement one. */
	private $db_query_session = false;
	private $code_storage_transactional = null;
	private $non_transactional_tables = null;
	/** --limit=N the model glued inside the closing quote of a read (`"SELECT ... --limit=5"`). */
	private $db_query_glued_limit = null;
	/** False when the command's quoting never closed (the tokenizer still ran it): its Approval Log entry is a placeholder. */
	private $command_quotes_closed = null;

	// Approval Log redaction (#1050), used by WPVibe_CLI_Helpers::redact_command_secrets (traits cannot hold constants on PHP 7.4).
	const REDACTED_VALUE   = '<redacted>';
	const UNPARSED_COMMAND = '<unparsed command redacted>';
	const UNPARSED_SQL     = '<unparsed sql redacted>';
	// Commands with a `<key> <value>` pair: the key's index among the positionals, command words included.
	const KEY_VALUE_COMMANDS = array(
		'option add'          => 2,
		'option update'       => 2,
		'config set'          => 2,
		'transient set'       => 2,
		'cache add'           => 2,
		'cache set'           => 2,
		'site option add'     => 3,
		'site option update'  => 3,
		'post meta add'       => 4,
		'post meta update'    => 4,
		'user meta add'       => 4,
		'user meta update'    => 4,
		'term meta add'       => 4,
		'term meta update'    => 4,
		'comment meta add'    => 4,
		'comment meta update' => 4,
		'network meta add'    => 4,
		'network meta update' => 4,
	);
	/** Running out of band (WPVibe_Detached_Ops): no request deadline applies. */
	private $detached = false;

	public function set_detached( $on ) {
		$this->detached = (bool) $on;
	}

	/** Resolved allowlist key of the command being dispatched (for handlers shared across aliases). */
	private $current_command = '';

	const ALLOWLIST = array(
		// Read tier
		'plugin list'      => array( 'tier' => 'read', 'cap' => 'activate_plugins' ),
		'plugin status'    => array( 'tier' => 'read', 'cap' => 'activate_plugins' ),
		'plugin search'    => array( 'tier' => 'read', 'cap' => 'install_plugins' ),
		'theme list'       => array( 'tier' => 'read', 'cap' => 'switch_themes' ),
		'theme status'     => array( 'tier' => 'read', 'cap' => 'switch_themes' ),
		'option get'       => array( 'tier' => 'read', 'cap' => 'manage_options' ),
		'option pluck'     => array( 'tier' => 'read', 'cap' => 'manage_options' ),
		'option list'      => array( 'tier' => 'read', 'cap' => 'manage_options' ),
		'user list'        => array( 'tier' => 'read', 'cap' => 'list_users' ),
		'post list'        => array( 'tier' => 'read', 'cap' => 'edit_posts' ),
		'post get'         => array( 'tier' => 'read', 'cap' => 'edit_posts' ),
		'post meta get'    => array( 'tier' => 'read', 'cap' => 'edit_posts' ),
		'post meta list'   => array( 'tier' => 'read', 'cap' => 'edit_posts' ),
		'taxonomy list'    => array( 'tier' => 'read', 'cap' => 'edit_posts' ),
		'term list'        => array( 'tier' => 'read', 'cap' => 'manage_categories' ),
		'term get'         => array( 'tier' => 'read', 'cap' => 'manage_categories' ),
		'post term list'   => array( 'tier' => 'read', 'cap' => 'edit_posts' ),
		'term meta get'    => array( 'tier' => 'read', 'cap' => 'manage_categories' ),
		'term meta list'   => array( 'tier' => 'read', 'cap' => 'manage_categories' ),
		'media list'       => array( 'tier' => 'read', 'cap' => 'upload_files' ),
		'comment list'     => array( 'tier' => 'read', 'cap' => 'moderate_comments' ),
		'comment count'    => array( 'tier' => 'read', 'cap' => 'moderate_comments' ),
		'comment create'   => array( 'tier' => 'write', 'cap' => 'moderate_comments' ),
		'comment approve'  => array( 'tier' => 'write', 'cap' => 'moderate_comments' ),
		'comment unapprove' => array( 'tier' => 'write', 'cap' => 'moderate_comments' ),
		'comment spam'     => array( 'tier' => 'write', 'cap' => 'moderate_comments' ),
		'comment unspam'   => array( 'tier' => 'write', 'cap' => 'moderate_comments' ),
		'comment trash'    => array( 'tier' => 'write', 'cap' => 'moderate_comments' ),
		'comment untrash'  => array( 'tier' => 'write', 'cap' => 'moderate_comments' ),
		'comment delete'   => array( 'tier' => 'write', 'cap' => 'moderate_comments', 'bulk' => array( 'label' => 'comment' ) ),
		'menu list'        => array( 'tier' => 'read', 'cap' => 'edit_theme_options' ),
		'widget list'      => array( 'tier' => 'read', 'cap' => 'edit_theme_options' ),
		'sidebar list'     => array( 'tier' => 'read', 'cap' => 'edit_theme_options' ),
		'rewrite list'     => array( 'tier' => 'read', 'cap' => 'manage_options' ),
		'cache type'       => array( 'tier' => 'read', 'cap' => 'manage_options' ),
		'cron event list'  => array( 'tier' => 'read', 'cap' => 'manage_options' ),
		'db query'         => array( 'tier' => 'read', 'cap' => 'manage_options' ),
		'db tables'        => array( 'tier' => 'read', 'cap' => 'manage_options' ),
		'db prefix'        => array( 'tier' => 'read', 'cap' => 'manage_options' ),
		'core version'     => array( 'tier' => 'read', 'cap' => 'manage_options' ),
		'core check-update' => array( 'tier' => 'read', 'cap' => 'update_core' ),
		// Auto-update enrollment is the same toggle wp-admin's Plugins screen
		// offers; auto_update_plugins itself stays hard-blocked, this verb is
		// the narrow door. Upstream requires update_plugins for all three.
		'plugin auto-updates enable'  => array( 'tier' => 'write', 'cap' => 'update_plugins' ),
		'plugin auto-updates disable' => array( 'tier' => 'write', 'cap' => 'update_plugins' ),
		'plugin auto-updates status'  => array( 'tier' => 'read', 'cap' => 'update_plugins' ),
		// Resolve before the blocked "core" base check, same as verify-checksums;
		// core download/install/etc. stay refused via the base list.
		'core update'    => array( 'tier' => 'write', 'cap' => 'update_core', 'check_file_mods' => true ),
		'core update-db' => array( 'tier' => 'write', 'cap' => 'update_core' ),
		// Checksum verification is read-only; listed here so it resolves before
		// the blocked "core" base-command check in resolve_command().
		'core verify-checksums'   => array( 'tier' => 'read', 'cap' => 'manage_options' ),
		'plugin verify-checksums' => array( 'tier' => 'read', 'cap' => 'activate_plugins' ),
		'plugin get'       => array( 'tier' => 'read', 'cap' => 'activate_plugins' ),
		// Both spellings arrive from AIs in the wild.
		'post-type list'   => array( 'tier' => 'read', 'cap' => 'edit_posts' ),
		'post type list'   => array( 'tier' => 'read', 'cap' => 'edit_posts' ),
		'menu location list' => array( 'tier' => 'read', 'cap' => 'edit_theme_options' ),
		'theme mod list'   => array( 'tier' => 'read', 'cap' => 'edit_theme_options' ),
		'theme mod get'    => array( 'tier' => 'read', 'cap' => 'edit_theme_options' ),
		// Discoverability: pure metadata, lowest-privilege cap. `help` turns
		// failed command guessing into discovery; `cli version`/`cli info`
		// answer the "what environment is this?" probe with emulator identity.
		'help'             => array( 'tier' => 'read', 'cap' => 'read' ),
		'cli version'      => array( 'tier' => 'read', 'cap' => 'read' ),
		'cli info'         => array( 'tier' => 'read', 'cap' => 'read' ),
		// Resolves before the blocked "config" base check, same as checksums.
		'config get'       => array( 'tier' => 'read', 'cap' => 'manage_options' ),
		// Role/cap definitions are code-level metadata, not user data — the
		// subscriber-level cap makes permission diagnostics work exactly when
		// the connected account is the one missing capabilities.
		'cap list'         => array( 'tier' => 'read', 'cap' => 'read' ),
		'role list'        => array( 'tier' => 'read', 'cap' => 'read' ),
		'maintenance-mode status' => array( 'tier' => 'read', 'cap' => 'manage_options' ),
		'media image-size' => array( 'tier' => 'read', 'cap' => 'upload_files' ),
		'transient get'    => array( 'tier' => 'read', 'cap' => 'manage_options' ),
		'menu item list'   => array( 'tier' => 'read', 'cap' => 'edit_theme_options' ),
		'user get'         => array( 'tier' => 'read', 'cap' => 'list_users' ),
		'theme get'        => array( 'tier' => 'read', 'cap' => 'switch_themes' ),
		'cron test'        => array( 'tier' => 'read', 'cap' => 'manage_options' ),

		// Write tier
		'theme activate'       => array( 'tier' => 'write', 'cap' => 'switch_themes' ),
		'plugin activate'      => array( 'tier' => 'write', 'cap' => 'activate_plugins' ),
		'plugin deactivate'    => array( 'tier' => 'write', 'cap' => 'activate_plugins' ),
		'plugin install'       => array( 'tier' => 'write', 'cap' => 'install_plugins', 'check_file_mods' => true ),
		'plugin update'        => array( 'tier' => 'write', 'cap' => 'update_plugins', 'check_file_mods' => true ),
		'plugin uninstall'     => array( 'tier' => 'write', 'cap' => 'delete_plugins', 'check_file_mods' => true, 'destructive' => true, 'bulk' => array( 'label' => 'plugin' ) ),
		'option update'        => array( 'tier' => 'write', 'cap' => 'manage_options' ),
		'option add'           => array( 'tier' => 'write', 'cap' => 'manage_options' ),
		'option delete'        => array( 'tier' => 'write', 'cap' => 'manage_options' ),
		'transient delete'     => array( 'tier' => 'write', 'cap' => 'manage_options' ),
		'transient list'       => array( 'tier' => 'read',  'cap' => 'manage_options' ),
		'user delete'          => array( 'tier' => 'write', 'cap' => 'delete_users', 'destructive' => true, 'bulk' => array( 'label' => 'user' ) ),
		'post create'          => array( 'tier' => 'write', 'cap' => 'edit_posts' ),
		'post update'          => array( 'tier' => 'write', 'cap' => 'edit_posts' ),
		'post delete'          => array( 'tier' => 'write', 'cap' => 'delete_posts', 'bulk' => array( 'label' => 'post' ) ),
		'post meta update'     => array( 'tier' => 'write', 'cap' => 'edit_posts' ),
		'post meta add'        => array( 'tier' => 'write', 'cap' => 'edit_posts' ),
		'post meta delete'     => array( 'tier' => 'write', 'cap' => 'edit_posts' ),
		'post term set'        => array( 'tier' => 'write', 'cap' => 'edit_posts' ),
		'post term add'        => array( 'tier' => 'write', 'cap' => 'edit_posts' ),
		'post term remove'     => array( 'tier' => 'write', 'cap' => 'edit_posts' ),
		'cache flush'          => array( 'tier' => 'write', 'cap' => 'manage_options' ),
		'cache purge'          => array( 'tier' => 'write', 'cap' => 'manage_options' ),
		// Third-party cache verbs AIs guess first — aliases of `cache purge`
		// scoped to the named plugin (the largest rejected-command cluster).
		'litespeed-purge'      => array( 'tier' => 'write', 'cap' => 'manage_options' ),
		'elementor flush-css'  => array( 'tier' => 'write', 'cap' => 'manage_options' ),
		'elementor flush_css'  => array( 'tier' => 'write', 'cap' => 'manage_options' ),
		'rocket clean'         => array( 'tier' => 'write', 'cap' => 'manage_options' ),
		'sg purge'             => array( 'tier' => 'write', 'cap' => 'manage_options' ),
		'super-cache flush'    => array( 'tier' => 'write', 'cap' => 'manage_options' ),
		'w3-total-cache flush' => array( 'tier' => 'write', 'cap' => 'manage_options' ),
		'breeze purge'         => array( 'tier' => 'write', 'cap' => 'manage_options' ),
		'option patch'         => array( 'tier' => 'write', 'cap' => 'manage_options' ),
		'rewrite flush'        => array( 'tier' => 'write', 'cap' => 'manage_options' ),
		'search-replace'       => array( 'tier' => 'write', 'cap' => 'manage_options' ),
		// Navigation, terms, theme mods, permalinks — thin wrappers over the same
		// core functions WP-CLI calls (wp_create_nav_menu, wp_update_nav_menu_item,
		// wp_insert_term, set_theme_mod, $wp_rewrite). The coarse cap here is the
		// entry gate; term create additionally checks the taxonomy's own edit cap
		// in its handler. rewrite structure is approval-gated in classify_destructive.
		'menu create'          => array( 'tier' => 'write', 'cap' => 'edit_theme_options' ),
		'menu item add-custom' => array( 'tier' => 'write', 'cap' => 'edit_theme_options' ),
		'menu item add-post'   => array( 'tier' => 'write', 'cap' => 'edit_theme_options' ),
		'menu item add-term'   => array( 'tier' => 'write', 'cap' => 'edit_theme_options' ),
		'menu location assign' => array( 'tier' => 'write', 'cap' => 'edit_theme_options' ),
		'term create'          => array( 'tier' => 'write', 'cap' => 'manage_categories' ),
		'term update'          => array( 'tier' => 'write', 'cap' => 'manage_categories' ),
		// term delete is approval-gated via a dedicated classify_destructive
		// branch (terms have no trash), so no generic destructive meta here.
		'term delete'          => array( 'tier' => 'write', 'cap' => 'manage_categories' ),
		'term meta update'     => array( 'tier' => 'write', 'cap' => 'manage_categories' ),
		'term meta set'        => array( 'tier' => 'write', 'cap' => 'manage_categories' ),
		'term meta add'        => array( 'tier' => 'write', 'cap' => 'manage_categories' ),
		'term meta delete'     => array( 'tier' => 'write', 'cap' => 'manage_categories' ),
		'menu item update'     => array( 'tier' => 'write', 'cap' => 'edit_theme_options' ),
		// Deliberately ungated (2026-08 adversarial plan review) despite the
		// permanent delete: one nav row, type-guarded to nav_menu_item in the
		// handler, Change Tracker mark. Not an oversight vs post delete --force.
		'menu item delete'     => array( 'tier' => 'write', 'cap' => 'edit_theme_options' ),
		'theme mod set'        => array( 'tier' => 'write', 'cap' => 'edit_theme_options' ),
		'rewrite structure'    => array( 'tier' => 'write', 'cap' => 'manage_options' ),
		// Gate-era writes (2026-07: the 1.5.0 approval gate makes these safe).
		'cron event run'    => array( 'tier' => 'write', 'cap' => 'manage_options', 'destructive' => true, 'bulk' => array( 'label' => 'cron_hook' ) ),
		'cron event delete' => array( 'tier' => 'write', 'cap' => 'manage_options', 'destructive' => true, 'bulk' => array( 'label' => 'cron_hook' ) ),
		'theme install'     => array( 'tier' => 'write', 'cap' => 'install_themes', 'check_file_mods' => true ),
		'theme restore-backup' => array( 'tier' => 'write', 'cap' => 'edit_themes', 'check_file_mods' => true ),
		'theme update'      => array( 'tier' => 'write', 'cap' => 'update_themes', 'check_file_mods' => true ),
		'theme delete'      => array( 'tier' => 'write', 'cap' => 'delete_themes', 'check_file_mods' => true, 'destructive' => true, 'bulk' => array( 'label' => 'theme' ) ),
		// Role & capability definitions: core REST has no endpoint for these
		// (the gap role-editor plugins fill). All gated + lockout-protected.
		'cap add'           => array( 'tier' => 'write', 'cap' => 'manage_options', 'destructive' => true ),
		'cap remove'        => array( 'tier' => 'write', 'cap' => 'manage_options', 'destructive' => true ),
		'role create'       => array( 'tier' => 'write', 'cap' => 'manage_options', 'destructive' => true ),
		'role delete'       => array( 'tier' => 'write', 'cap' => 'manage_options', 'destructive' => true ),
		'role reset'        => array( 'tier' => 'write', 'cap' => 'manage_options', 'destructive' => true ),
		'user add-cap'      => array( 'tier' => 'write', 'cap' => 'promote_users', 'destructive' => true ),
		'user remove-cap'   => array( 'tier' => 'write', 'cap' => 'promote_users', 'destructive' => true ),
		// User account & meta writes (issue #37). Approval for password/email/role
		// elevation comes from a dedicated classify_destructive branch (conditional
		// on the field/role), NOT the generic destructive meta flag — gating every
		// user write would recreate approval fatigue. Role assignment additionally
		// checks promote_users inside the handler (term-create precedent).
		'user create'       => array( 'tier' => 'write', 'cap' => 'create_users' ),
		'user update'       => array( 'tier' => 'write', 'cap' => 'edit_users' ),
		'user set-role'     => array( 'tier' => 'write', 'cap' => 'promote_users' ),
		'user add-role'     => array( 'tier' => 'write', 'cap' => 'promote_users' ),
		'user remove-role'  => array( 'tier' => 'write', 'cap' => 'promote_users' ),
		'user meta get'     => array( 'tier' => 'read',  'cap' => 'list_users' ),
		'user meta list'    => array( 'tier' => 'read',  'cap' => 'list_users' ),
		'user meta add'     => array( 'tier' => 'write', 'cap' => 'edit_users' ),
		'user meta update'  => array( 'tier' => 'write', 'cap' => 'edit_users' ),
		'user meta delete'  => array( 'tier' => 'write', 'cap' => 'edit_users' ),
	);

	/** Administrator-equivalent power: allowed, but the approval preview flags them. */
	const HIGH_RISK_CAPS = array(
		'manage_options',
		'edit_users',
		'promote_users',
		'delete_users',
		'activate_plugins',
		'edit_files',
		'edit_plugins',
		'edit_themes',
		'unfiltered_html',
		'unfiltered_upload',
		'update_core',
	);

	/**
	 * HIGH_RISK_CAPS members excluded from the user-write approval GATE (they
	 * still drive the preview's high_risk_capabilities warning): Editor holds
	 * these on single-site, so gating on them would turn routine editor creation
	 * into an approval click. The gate predicate is derived as HIGH_RISK_CAPS
	 * minus this list (admin_equivalent_caps()), so a cap added to
	 * HIGH_RISK_CAPS automatically gates unless deliberately listed here.
	 */
	const UNGATED_EDITOR_CAPS = array(
		'unfiltered_html',
		'unfiltered_upload',
	);

	/**
	 * User-meta keys that ARE the capability/session system's storage. Writing
	 * them via `user meta` would grant roles or forge sessions around every cap
	 * check, so they are refused unconditionally — no --force escape, refused
	 * even on the approved path. Matching is case-insensitive (wp_usermeta
	 * meta_key collation is _ci) and by suffix so cross-blog/custom-prefix
	 * variants (wp_5_capabilities, customprefix_user_level) are all caught.
	 */
	const USER_META_HARD_DENY_PATTERNS = array(
		'/(^|_)capabilities$/',
		'/(^|_)user_level$/',
	);
	/**
	 * Credential-bearing user-meta keys: writes hard-denied AND values withheld
	 * on read. One constant feeds both checks so the deny and withhold lists
	 * cannot drift apart.
	 */
	const USER_META_CREDENTIAL_KEYS = array(
		'session_tokens',
		'_application_passwords',
	);
	/**
	 * Key patterns whose VALUES are withheld on read (write stays allowed):
	 * plugin-stored secrets — 2FA/TOTP seeds, backup codes, API keys — must not
	 * enter the model transcript. Best-effort by naming convention. A false
	 * positive only hides a value the user can still see in wp-admin, so patterns
	 * lean broad. SQL LIKE patterns: `_` is any one character, so `two_factor`
	 * also covers two-factor. Read through user_meta_secret_likes().
	 */
	const USER_META_SECRET_LIKE = array(
		'%secret%', '%totp%', '%two_factor%', '%twofactor%', '%2fa%', '%backup_codes%', '%backupcodes%',
		'%api_key%', '%apikey%', '%api_token%', '%apitoken%', '%private_key%', '%privatekey%', '%password%',
	);

	/** WP core default capabilities (populate_roles). Never removable from the administrator role. */
	const CORE_ADMIN_CAPS = array(
		'activate_plugins', 'create_users', 'customize', 'delete_others_pages', 'delete_others_posts',
		'delete_pages', 'delete_plugins', 'delete_posts', 'delete_private_pages', 'delete_private_posts',
		'delete_published_pages', 'delete_published_posts', 'delete_site', 'delete_themes', 'delete_users',
		'edit_dashboard', 'edit_files', 'edit_others_pages', 'edit_others_posts', 'edit_pages',
		'edit_plugins', 'edit_posts', 'edit_private_pages', 'edit_private_posts', 'edit_published_pages',
		'edit_published_posts', 'edit_theme_options', 'edit_themes', 'edit_users', 'export', 'import',
		'install_plugins', 'install_themes', 'list_users', 'manage_categories', 'manage_links',
		'manage_options', 'moderate_comments', 'promote_users', 'publish_pages', 'publish_posts',
		'read', 'read_private_pages', 'read_private_posts', 'remove_users', 'switch_themes',
		'unfiltered_html', 'unfiltered_upload', 'update_core', 'update_plugins', 'update_themes',
		'upload_files',
	);

	const DEFAULT_ROLES = array( 'administrator', 'editor', 'author', 'contributor', 'subscriber' );

	/**
	 * Options no AI tool may write (hard-blocked, never approval-gated). Reads are a separate rule: only
	 * SECRET_OPTIONS are unreadable (#1683), so site identity, roles, cron and the update transients stay readable.
	 */
	const BLOCKED_OPTIONS = array(
		'wpvibe_op_proof_key',
		'wpvibe_op_proof_required',
		'wpvibe_op_proof_minter',
		'wpvibe_op_proof_pending_minter',
		'wpvibe_connection_status',
		'wpvibe_authorization_pending_at',
		'wpvibe_allow_app_passwords',
		// Only the wp-admin form turns approval bypass on (WPVibe_Approval_Bypass).
		'wpvibe_bypass_approvals',
		// Only the wp-admin form changes the always allowed kinds of task (WPVibe_Standing_Approvals).
		'wpvibe_standing_approvals',
		// It protects while on, so no AI path may turn it off either (WPVibe_Ask_Published).
		'wpvibe_ask_published_content',
		// Loopback hand-off state: the public run routes trust it, so a seeded row would run as the stored admin.
		'wpvibe_self_update_state',
		'wpvibe_detached_*',
		// WPCode executes these directly; a write skips the code_snippet approval panel (#664).
		'wpcode_snippets',
		'ihaf_insert_*',
		'siteurl',
		'home',
		'admin_email',
		'users_can_register',
		'default_role',
		'active_plugins',
		'template',
		'stylesheet',
		'db_version',
		'initial_db_version',
		'wp_user_roles',
		'cron',
		'recently_activated',
		'uninstall_plugins',
		'auto_update_plugins',
		'auto_update_themes',
		// Core's upgrader reads each update's download URL (`package`) out of these rows, so a
		// write chooses what `plugin update` installs (security audit 10-20, #4). Trailing `*`
		// covers plugins, themes, core and their timeout rows.
		'_site_transient_update_*',
		'_site_transient_timeout_update_*',
		'_transient_update_*',
		'_transient_timeout_update_*',
		// Every file route measures containment against the draft this names, so a write
		// chooses where file/write may put PHP (security audit 10-20, #5). Not
		// wpvibe_draft_source: draft recovery tells the AI to delete it, and valid_draft()
		// refuses any pair that isn't <source>-wpvibe-draft.
		'wpvibe_draft_theme',
		// Theme backups are sealed with this key (#1651): a write would make every backup unrecoverable, a read would open them.
		'wpvibe_theme_backup_key',
		// The theme swap record and the sweep's state (#1691 review): the record names folders the sweep moves and an archive
		// it deletes, so no command may write it.
		'wpvibe_theme_swap',
		// The site owner's choice to apply WP 2FA to WPVibe: option commands must not undo it.
		'wpvibe_wp2fa_exception_off',
		// Only the wp-admin card switches WPVibe's automatic cache purge (WPVibe_Cache_Autopurge_Setting, #2312).
		'wpvibe_cache_autopurge_off',
		'_transient_wpvibe_theme_sweep_*',
		'_transient_timeout_wpvibe_theme_sweep_*',
		'_site_transient_wpvibe_theme_sweep_*',
		'_site_transient_timeout_wpvibe_theme_sweep_*',
		// The Approval Log and the op-receipt replay guard trust these schema flags and their retry transients (#1688):
		// a write would turn audit logging or the 409 replay check off silently. Not secrets, so still readable.
		'wpvibe_audit_log_schema',
		'wpvibe_op_receipts_schema',
		'_transient_wpvibe_audit_log_schema_retry',
		'_transient_timeout_wpvibe_audit_log_schema_retry',
		'_transient_wpvibe_op_receipts_schema_retry',
		'_transient_timeout_wpvibe_op_receipts_schema_retry',
		'auth_key',
		'secure_auth_key',
		'logged_in_key',
		'nonce_key',
		'auth_salt',
		'secure_auth_salt',
		'logged_in_salt',
		'nonce_salt',
		// API keys and credentials (WordPress.org review 11-17, #1624): WordPress's Connectors keep each AI provider core
		// discovers in connectors_ai_<provider>_api_key; a connector a plugin registers names its own option, which
		// match_option_name() adds from wp_get_connectors() (connector_secret_options). Akismet keeps its key here.
		'connectors_*',
		'wordpress_api_key',
	);

	/**
	 * Options whose whole value is a secret (#1624, #1683). BLOCKED_OPTIONS means "no writes"; this list means "no
	 * reads": option get, option pluck, transient get and content/search refuse these, option list leaves them out
	 * and db query masks them. Every other write-blocked option (cron, wp_user_roles, auto_update_plugins, the update
	 * transients) is readable, with mask_secrets() hiding any secret field inside it. connector_secret_options() adds
	 * the option each registered WordPress connector keeps its credentials in.
	 */
	const SECRET_OPTIONS = array(
		'wpvibe_op_proof_key',
		'wpvibe_op_proof_minter',
		'wpvibe_op_proof_pending_minter',
		'wpvibe_theme_backup_key',
		'auth_key',
		'secure_auth_key',
		'logged_in_key',
		'nonce_key',
		'auth_salt',
		'secure_auth_salt',
		'logged_in_salt',
		'nonce_salt',
		'connectors_*',
		'wordpress_api_key',
	);

	/**
	 * Parts of a name that mark its value as a secret, for an option's own name and for every key inside its value
	 * (wp_mail_smtp's smtp.pass, woocommerce_stripe_settings' secret_key, woocommerce_paypal_settings' api_password).
	 * Matched lowercased with `-` read as `_`, anywhere in the name, plus a name ending in `pass` (`smtp_pass`,
	 * camelCase `smtpPass`) that isn't a word like bypass (NOT_SECRET_PASS_WORDS).
	 * Never a bare `key`: cache_key, meta_key and publishable_key are not secrets.
	 */
	const SECRET_NAME_PARTS = array(
		'password', 'passwd', 'passphrase', 'pwd', 'secret', 'token', 'api_key', 'apikey', 'private_key', 'privatekey',
		'access_key', 'accesskey', 'api_signature', 'license_key', 'licence_key', 'licensekey', 'licencekey',
		'credential', 'auth_code', 'authcode', 'server_key', 'serverkey', 'service_key', 'servicekey',
	);

	/** Words that end in `pass` without naming a password (#1749). */
	const NOT_SECRET_PASS_WORDS = array( 'bypass', 'compass', 'surpass', 'trespass', 'overpass', 'underpass' );

	/** Names that describe a secret's setting rather than hold it (see is_secret_field). */
	const SECRET_FIELD_SETTING = '/^(max|min)_|_(endpoint|page|page_id|slug|url|uri|label|text|title|type|mode|method|field|length|len|strength|policy|ttl|expires|expiry|expiration|lifetime|timeout|interval|count|limit|id|enabled|required|min|max|at|time|issued|reset|rule|rules|placeholder|message|hint)$/';

	/** How every masked value starts; a write carrying it is refused, so a read's mask is never stored over the secret. */
	const SECRET_MASK_MARK = '[wpvibe-masked';

	/** What db query shows for a masked row's value (a secret option, a credential user-meta key). */
	const SECRET_ROW_MASK = '[wpvibe-masked: credential]';

	/**
	 * Builder-critical options: writes are approval-gated, not hard-blocked.
	 * Divi stores its theme options and global presets in these blobs; a
	 * malformed direct write bypasses the builder's validation and corrupts
	 * every page at once, and options have no revisions. EXACT names only —
	 * a prefix/family match would gate flows the skills teach approval-free
	 * (theme_mods_kadence, generate_settings) and repair writes on derived
	 * caches, turning the gate into a dead-end. The Worker's
	 * BUILDER_CRITICAL_OPTIONS (src/lib/wp-cli-gate.ts) is the advisory
	 * mirror of this list; this one is the enforcement.
	 */
	const GATED_OPTIONS = array(
		'et_divi',
		'et_divi_builder',
		'et_divi_builder_global_presets',
		'et_divi_builder_global_presets_d5',
	);

	/**
	 * Text constants `config get` returns: diagnostics only (debug, paths,
	 * URLs, cookies, cache, cron, memory, environment, multisite). Any other
	 * text constant, including a secret under a name nobody anticipated, is
	 * refused by default; unlisted switches and numbers are returned.
	 */
	const CONFIG_GET_READABLE = array(
		'ABSPATH', 'WP_CONTENT_DIR', 'WP_CONTENT_URL', 'WP_PLUGIN_DIR', 'WP_PLUGIN_URL', 'WPMU_PLUGIN_DIR', 'WPMU_PLUGIN_URL',
		'WP_LANG_DIR', 'UPLOADS', 'WP_TEMP_DIR', 'WP_HOME', 'WP_SITEURL', 'WP_DEFAULT_THEME',
		'WP_DEBUG', 'WP_DEBUG_LOG', 'WP_DEBUG_DISPLAY', 'SCRIPT_DEBUG', 'SAVEQUERIES', 'WP_DISABLE_FATAL_ERROR_HANDLER',
		'WP_ENVIRONMENT_TYPE', 'WP_DEVELOPMENT_MODE', 'WP_CACHE', 'CONCATENATE_SCRIPTS', 'COMPRESS_SCRIPTS', 'COMPRESS_CSS', 'ENFORCE_GZIP',
		'DISABLE_WP_CRON', 'ALTERNATE_WP_CRON', 'WP_CRON_LOCK_TIMEOUT', 'WP_MEMORY_LIMIT', 'WP_MAX_MEMORY_LIMIT',
		'WP_POST_REVISIONS', 'AUTOSAVE_INTERVAL', 'EMPTY_TRASH_DAYS', 'MEDIA_TRASH', 'IMAGE_EDIT_OVERWRITE',
		'WP_AUTO_UPDATE_CORE', 'AUTOMATIC_UPDATER_DISABLED', 'DISALLOW_FILE_EDIT', 'DISALLOW_FILE_MODS', 'FS_METHOD',
		'FORCE_SSL_ADMIN', 'WP_HTTP_BLOCK_EXTERNAL',
		'WP_ALLOW_MULTISITE', 'MULTISITE', 'SUBDOMAIN_INSTALL', 'DOMAIN_CURRENT_SITE', 'PATH_CURRENT_SITE', 'SITE_ID_CURRENT_SITE', 'BLOG_ID_CURRENT_SITE',
		'COOKIE_DOMAIN', 'COOKIEPATH', 'SITECOOKIEPATH', 'ADMIN_COOKIE_PATH', 'PLUGINS_COOKIE_PATH',
		'WPCACHEHOME', 'WP_ACCESSIBLE_HOSTS', 'WPLANG', 'DISALLOW_UNFILTERED_HTML', 'PHP_VERSION',
		// SELECT DATABASE() returns it ungated.
		'DB_NAME', 'DB_CHARSET', 'DB_COLLATE',
	);

	const BLOCKED_FLAGS = array( '--require', '--exec', '--ssh', '--http', '--url', '--path', '--skip-plugins', '--skip-themes' );
	const SHELL_CHARS   = array( ';', '&&', '||', '|', '`', '$(', '>', '<', "\n", "\r" );

	/** Handler map: command key → method name. */
	const HANDLERS = array(
		'plugin list'       => 'handle_plugin_list',
		'plugin status'     => 'handle_plugin_status',
		'plugin search'     => 'handle_plugin_search',
		'theme list'        => 'handle_theme_list',
		'theme status'      => 'handle_theme_status',
		'option get'        => 'handle_option_get',
		'option pluck'      => 'handle_option_pluck',
		'option list'       => 'handle_option_list',
		'option update'     => 'handle_option_update',
		'user list'         => 'handle_user_list',
		'post list'         => 'handle_post_list',
		'post get'          => 'handle_post_get',
		'post create'       => 'handle_post_create',
		'post update'       => 'handle_post_update',
		'post delete'       => 'handle_post_delete',
		'post meta get'     => 'handle_post_meta_get',
		'post meta list'    => 'handle_post_meta_get',
		'post meta update'  => 'handle_post_meta_update',
		'post meta add'     => 'handle_post_meta_add',
		'post meta delete'  => 'handle_post_meta_delete',
		'post term set'     => 'handle_post_term_set',
		'post term add'     => 'handle_post_term_add',
		'post term remove'  => 'handle_post_term_remove',
		'taxonomy list'     => 'handle_taxonomy_list',
		'term list'         => 'handle_term_list',
		'term get'          => 'handle_term_get',
		'post term list'    => 'handle_post_term_list',
		'term meta get'     => 'handle_term_meta_get',
		'term meta list'    => 'handle_term_meta_list',
		'media list'        => 'handle_media_list',
		'comment list'      => 'handle_comment_list',
		'comment count'     => 'handle_comment_count',
		'comment create'    => 'handle_comment_create',
		'comment approve'   => 'handle_comment_approve',
		'comment unapprove' => 'handle_comment_unapprove',
		'comment spam'      => 'handle_comment_spam',
		'comment unspam'    => 'handle_comment_unspam',
		'comment trash'     => 'handle_comment_trash',
		'comment untrash'   => 'handle_comment_untrash',
		'comment delete'    => 'handle_comment_delete',
		'menu list'         => 'handle_menu_list',
		'widget list'       => 'handle_widget_list',
		'sidebar list'      => 'handle_sidebar_list',
		'rewrite list'      => 'handle_rewrite_list',
		'rewrite flush'     => 'handle_rewrite_flush',
		'cache type'        => 'handle_cache_type',
		'cache flush'       => 'handle_cache_flush',
		'cron event list'   => 'handle_cron_event_list',
		'db query'          => 'handle_db_query',
		'theme activate'    => 'handle_theme_activate',
		'plugin activate'   => 'handle_plugin_activate',
		'plugin deactivate' => 'handle_plugin_deactivate',
		'plugin install'    => 'handle_plugin_install',
		'plugin update'     => 'handle_plugin_update',
		'plugin uninstall'  => 'handle_plugin_uninstall',
		'option add'        => 'handle_option_add',
		'option delete'     => 'handle_option_delete',
		'transient delete'  => 'handle_transient_delete',
		'transient list'    => 'handle_transient_list',
		'user delete'       => 'handle_user_delete',
		'search-replace'    => 'handle_search_replace',
		'db tables'         => 'handle_db_tables',
		'db prefix'         => 'handle_db_prefix',
		'core version'      => 'handle_core_version',
		'core check-update' => 'handle_core_check_update',
		'core update'       => 'handle_core_update',
		'core update-db'    => 'handle_core_update_db',
		'plugin auto-updates enable'  => 'handle_plugin_auto_updates_enable',
		'plugin auto-updates disable' => 'handle_plugin_auto_updates_disable',
		'plugin auto-updates status'  => 'handle_plugin_auto_updates_status',
		'core verify-checksums'   => 'handle_core_verify_checksums',
		'plugin verify-checksums' => 'handle_plugin_verify_checksums',
		'plugin get'        => 'handle_plugin_status',
		'post-type list'    => 'handle_post_type_list',
		'post type list'    => 'handle_post_type_list',
		'menu location list' => 'handle_menu_location_list',
		'theme mod list'    => 'handle_theme_mod_list',
		'theme mod get'     => 'handle_theme_mod_get',
		'help'              => 'handle_help',
		'cli version'       => 'handle_cli_version',
		'cli info'          => 'handle_cli_version',
		'cap list'          => 'handle_cap_list',
		'role list'         => 'handle_role_list',
		'maintenance-mode status' => 'handle_maintenance_mode_status',
		'media image-size'  => 'handle_media_image_size',
		'transient get'     => 'handle_transient_get',
		'menu item list'    => 'handle_menu_item_list',
		'user get'          => 'handle_user_get',
		'theme get'         => 'handle_theme_get',
		'cron test'         => 'handle_cron_test',
		'cron event run'    => 'handle_cron_event_run',
		'cron event delete' => 'handle_cron_event_delete',
		'theme install'     => 'handle_theme_install',
		'theme restore-backup' => 'handle_theme_restore_backup',
		'theme update'      => 'handle_theme_update',
		'theme delete'      => 'handle_theme_delete',
		'config get'        => 'handle_config_get',
		'option patch'      => 'handle_option_patch',
		'cache purge'       => 'handle_cache_purge',
		'litespeed-purge'      => 'handle_cache_purge',
		'elementor flush-css'  => 'handle_cache_purge',
		'elementor flush_css'  => 'handle_cache_purge',
		'rocket clean'         => 'handle_cache_purge',
		'sg purge'             => 'handle_cache_purge',
		'super-cache flush'    => 'handle_cache_purge',
		'w3-total-cache flush' => 'handle_cache_purge',
		'breeze purge'         => 'handle_cache_purge',
		'cap add'           => 'handle_cap_add',
		'cap remove'        => 'handle_cap_remove',
		'role create'       => 'handle_role_create',
		'role delete'       => 'handle_role_delete',
		'role reset'        => 'handle_role_reset',
		'user add-cap'      => 'handle_user_add_cap',
		'user remove-cap'   => 'handle_user_remove_cap',
		'user create'       => 'handle_user_create',
		'user update'       => 'handle_user_update',
		'user set-role'     => 'handle_user_set_role',
		'user add-role'     => 'handle_user_add_role',
		'user remove-role'  => 'handle_user_remove_role',
		'user meta get'     => 'handle_user_meta_get',
		'user meta list'    => 'handle_user_meta_list',
		'user meta add'     => 'handle_user_meta_add',
		'user meta update'  => 'handle_user_meta_update',
		'user meta delete'  => 'handle_user_meta_delete',
		'menu create'          => 'handle_menu_create',
		'menu item add-custom' => 'handle_menu_item_add',
		'menu item add-post'   => 'handle_menu_item_add',
		'menu item add-term'   => 'handle_menu_item_add',
		'menu location assign' => 'handle_menu_location_assign',
		'term create'          => 'handle_term_create',
		'term update'          => 'handle_term_update',
		'term delete'          => 'handle_term_delete',
		'term meta update'     => 'handle_term_meta_update',
		'term meta set'        => 'handle_term_meta_update',
		'term meta add'        => 'handle_term_meta_add',
		'term meta delete'     => 'handle_term_meta_delete',
		'menu item update'     => 'handle_menu_item_update',
		'menu item delete'     => 'handle_menu_item_delete',
		'theme mod set'        => 'handle_theme_mod_set',
		'rewrite structure'    => 'handle_rewrite_structure',
	);

	/**
	 * Theme mods safe to set via AI: scalar values a theme reads as data, never
	 * as markup echoed into the page. Anything not here is refused — a general
	 * set_theme_mod() is a stored-XSS sink because many themes print mods (header
	 * scripts, footer HTML) unescaped, and the CLI gate passes quoted markup as
	 * data. Script/HTML slots must go through code_snippet's approval panel.
	 */
	const THEME_MOD_SET_ALLOWED = array(
		'custom_logo',            // attachment ID (int)
		'background_color',       // hex, no #
		'header_textcolor',       // hex, or 'blank' to hide header text
		'background_image',       // URL (esc_url_raw'd)
		'header_image',           // URL
		'custom_css_post_id',     // post ID (int)
	);

	// Keys AIs guess as theme mods that are actually core OPTIONS: set_theme_mod
	// would write where nothing reads (exit-0 no-op). Redirected to option update.
	const THEME_MOD_OPTION_KEYS = array( 'page_for_posts', 'page_on_front', 'show_on_front' );

	const EMULATOR_NAME = 'WPVibe CLI emulation (vibe-ai plugin)';

	/** One-line usage per allowlisted command; the `help` catalog is generated from this. */
	const USAGE = array(
		'plugin list'             => 'plugin list [--status=<active|inactive>] [--update=available] [--fields=<fields>]',
		'plugin status'           => 'plugin status <slug>',
		'plugin search'           => 'plugin search <term> [--per_page=<n>] [--page=<n>]',
		'plugin get'              => 'plugin get <slug>',
		'plugin verify-checksums' => 'plugin verify-checksums [<slug>...] [--all] [--strict]',
		'theme list'              => 'theme list [--status=<active|inactive>] [--update=available] [--fields=<fields>]',
		'theme status'            => 'theme status <slug>',
		'theme mod list'          => 'theme mod list',
		'theme mod get'           => 'theme mod get <mod>... | --all [--field=key|value] (missing mods return null; values keep their stored JSON types)',
		'option get'              => 'option get <key> (passwords, keys and tokens inside the value are shown as [wpvibe-masked: ...]; never write that placeholder back)',
		'option pluck'            => 'option pluck <option> <key-path>... [--format=json|plaintext] (read one nested key without fetching the whole option; --format=json keeps its type)',
		'option list'             => 'option list [--search=<pattern>] [--autoload=<on|off>] [--transients] [--format=json|ids|count] (transients are excluded unless --transients; capped at 100 rows)',
		'user list'               => 'user list [--role=<role>] [--number=<n>] [--paged=<n>|--offset=<n>] [--format=json|ids|count] (defaults to 100 rows, max 1000; page with --paged)',
		'post list'               => 'post list [--post_type=<type>] [--post_status=<status>] [--posts_per_page=<n>] [--paged=<n>|--offset=<n>] [--s=<search>] [--author=<id>] [--year=<yyyy>] [--monthnum=<1-12>] [--format=json|ids|count] (defaults to 20 rows, max 100; page with --paged)',
		'post get'                => 'post get <id> [--fields=<fields>]',
		'post meta get'           => 'post meta get <id> [<key>] [--all]',
		'post meta list'          => 'post meta list <id> [--all]',
		'post term set'           => 'post term set <id> <taxonomy> <term>... [--by=slug|id] (replaces all terms in the taxonomy; terms must already exist)',
		'post term add'           => 'post term add <id> <taxonomy> <term>... [--by=slug|id] (appends; terms must already exist)',
		'post term remove'        => 'post term remove <id> <taxonomy> <term>... [--by=slug|id] | --all',
		'taxonomy list'           => 'taxonomy list [--public=<bool>]',
		'term list'               => 'term list <taxonomy> [--number=<n>] [--search=<term>]',
		'term get'                => 'term get <taxonomy> <term> [--by=id|slug] [--field=<field>] [--fields=<fields>]',
		'post term list'          => 'post term list <id> <taxonomy>... [--field=<field>] [--fields=<fields>] [--format=json|ids|count]',
		'term meta get'           => 'term meta get <term-id> [<key>] [--format=json] (without <key>: same as term meta list)',
		'term meta list'          => 'term meta list <term-id> [--keys=<key,key>] [--fields=<fields>] [--format=json|count] [--unserialize]',
		'media list'              => 'media list [--post_mime_type=<type>] [--posts_per_page=<n>]',
		'comment list'            => 'comment list [--status=approve|hold|spam|trash|all] [--post_id=<id>] [--number=<n>] [--offset=<n>] [--orderby=comment_date_gmt|comment_ID] [--order=ASC|DESC] [--comment__in=<ids>] [--format=json|ids|count] [--fields=<list>] (max 100 rows per call; use comment count for totals)',
		'comment count'           => 'comment count [<post-id>]',
		'comment create'          => 'comment create --comment_post_ID=<id> --comment_content=<text> [--comment_content_base64=<b64>] [--comment_parent=<id>] [--comment_author=<name>] [--comment_author_email=<email>] [--comment_approved=1|0] [--porcelain] (a reply is a create with --comment_parent; author defaults to the connected user; use base64 when content mixes quote types)',
		'comment approve'         => 'comment approve <id> [<id>...]',
		'comment unapprove'       => 'comment unapprove <id> [<id>...]',
		'comment spam'            => 'comment spam <id> [<id>...]',
		'comment unspam'          => 'comment unspam <id> [<id>...]',
		'comment trash'           => 'comment trash <id> [<id>...]',
		'comment untrash'         => 'comment untrash <id> [<id>...]',
		'comment delete'          => 'comment delete <id> [<id>...] [--force] (without --force moves to trash; --force permanently deletes and needs approval; for more than ~25 comments, or to clear all spam, use start_fleet_job)',
		'menu list'               => 'menu list',
		'menu location list'      => 'menu location list',
		'widget list'             => 'widget list',
		'sidebar list'            => 'sidebar list',
		'rewrite list'            => 'rewrite list',
		'cache type'              => 'cache type',
		'cron event list'         => 'cron event list',
		'db query'                => 'db query "<sql>" [--limit=<n>] (SELECT runs directly, with passwords, keys and tokens shown as [wpvibe-masked: ...]; writes need approval; writes to the users, usermeta and options tables are refused, use the user and option commands)',
		'db tables'               => 'db tables',
		'db prefix'               => 'db prefix',
		'core version'            => 'core version [--extra]',
		'core check-update'       => 'core check-update',
		'core update'             => 'core update [--minor] [--version=<version>] (updates WordPress core; pauses for browser approval; downgrades and locales are not supported, use wp-admin > Updates for those)',
		'core update-db'          => 'core update-db (runs the database upgrade routine after a core update)',
		'core verify-checksums'   => 'core verify-checksums [--include-root] [--exclude=<files>] [--version=<version>] [--locale=<locale>]',
		'post-type list'          => 'post-type list [--fields=<fields>]',
		'post type list'          => 'post type list [--fields=<fields>]',
		'transient list'          => 'transient list [--search=<pattern>]',
		'help'                    => 'help [<command>]',
		'cli version'             => 'cli version',
		'cli info'                => 'cli info',
		'cap list'                => 'cap list <role> [--show-grant]',
		'role list'               => 'role list',
		'maintenance-mode status' => 'maintenance-mode status',
		'media image-size'        => 'media image-size',
		'transient get'           => 'transient get <key> [--network] (--network reads a site transient; on multisite that needs a Super Admin account)',
		'menu item list'          => 'menu item list <menu>',
		'user get'                => 'user get <id|login|email> [--fields=<fields>]',
		'theme get'               => 'theme get <slug> [--fields=<fields>]',
		'cron test'               => 'cron test',
		'theme activate'          => 'theme activate <slug> (turns the theme on and needs approval)',
		'theme restore-backup'    => 'theme restore-backup <slug> (puts back the theme WPVibe backed up when a draft was published over it; the version it replaces becomes the backup, so running it again undoes it)',
		'plugin activate'         => 'plugin activate <slug> (turns the plugin on and needs approval)',
		'plugin deactivate'       => 'plugin deactivate <slug>',
		'plugin install'          => 'plugin install <slug> [--version=<version>] [--activate] [--force] (--activate turns the new plugin on and needs approval; --force replaces an existing install, e.g. rollback to an older version, and needs approval)',
		'plugin update'           => 'plugin update <slug>... | --all [--exclude=<slugs>] [--dry-run] [--expect-version=<version>] (expect-version is a WPVibe extension, single slug only: refuses if the available update is a different version; updating vibe-ai itself is scheduled out-of-band and reported as status: scheduled)',
		'plugin auto-updates enable'  => 'plugin auto-updates enable <slug>... | --all [--disabled-only]',
		'plugin auto-updates disable' => 'plugin auto-updates disable <slug>... | --all [--enabled-only]',
		'plugin auto-updates status'  => 'plugin auto-updates status <slug>... | --all [--enabled-only] [--disabled-only] [--fields=<fields>] [--format=json]',
		'plugin uninstall'        => 'plugin uninstall <slug> [<slug>...]',
		'option update'           => 'option update <key> <value> [--format=json|plaintext] (values are plain strings; pass --format=json for arrays/objects)',
		'option add'              => 'option add <key> <value> [--format=json|plaintext] [--autoload=<yes|no>]',
		'option delete'           => 'option delete <key> [<key>...]',
		'transient delete'        => 'transient delete <name> | --all | --expired',
		'user delete'             => 'user delete <id|login|email> [<id>...] [--reassign=<user>]',
		'post create'             => 'post create --post_title=<title> [--post_content=<content>] [--post_content_base64=<b64>] [--post_status=<status>] [--post_type=<type>] [--post_date=<Y-m-d H:i:s>] [--meta_input=<json>] [--porcelain] (use base64 when content mixes single AND double quotes; plain --post_content silently drops colliding quotes; --porcelain returns just the new post ID)',
		'post update'             => 'post update <id> [<id>...] [--post_title=<title>] [--post_content=<content>] [--post_content_base64=<b64>] [--post_status=<status>] [--meta_input=<json>] (use base64 when content mixes single AND double quotes)',
		'post delete'             => 'post delete <id> [<id>...] [--force]',
		'post meta update'        => 'post meta update <id> <key> <value> [--format=plaintext|json] [--force] (replaces all rows of the key; a {...}/[...] value with no --format keeps the stored shape: array, or JSON text when the current value is text)',
		'post meta add'           => 'post meta add <id> <key> <value> [--format=plaintext|json] [--force] (appends a row; use for multi-value metas; a {...}/[...] value with no --format keeps the stored shape: array, or JSON text when the current value is text)',
		'post meta delete'        => 'post meta delete <id> <key> [<value>] [--force] (with <value>: removes only the matching row)',
		'cache flush'             => 'cache flush',
		'cache purge'             => 'cache purge [--url=<url>[,<url>...]] [--skip=<target>[,...]] (detects the installed cache plugin and purges it, plus the object cache; --url purges just those URLs on engines with a URL API, others flush fully; --skip omits named targets, e.g. cloudflare,object)',
		'litespeed-purge'         => 'litespeed-purge [all] (alias of cache purge, scoped to LiteSpeed Cache)',
		'elementor flush-css'     => 'elementor flush-css [--regenerate] (purges the Elementor CSS cache; --regenerate rebuilds all CSS files immediately)',
		'elementor flush_css'     => 'elementor flush_css (alias of cache purge, scoped to the Elementor CSS cache)',
		'rocket clean'            => 'rocket clean (alias of cache purge, scoped to WP Rocket)',
		'sg purge'                => 'sg purge (alias of cache purge, scoped to SG Optimizer)',
		'super-cache flush'       => 'super-cache flush (alias of cache purge, scoped to WP Super Cache)',
		'w3-total-cache flush'    => 'w3-total-cache flush [all] (alias of cache purge, scoped to W3 Total Cache)',
		'breeze purge'            => 'breeze purge (alias of cache purge, scoped to Breeze)',
		'config get'              => 'config get <constant> (diagnostic constants: debug, paths, URLs, cookies, cache, cron, memory, environment, multisite, plus any switch or number; other text constants are refused; table_prefix supported)',
		'option patch'            => 'option patch <insert|update|delete> <option> <key-path>... [<value>] [--format=json|plaintext]',
		'rewrite flush'           => 'rewrite flush',
		'cron event run'          => 'cron event run <hook> [<hook>...]',
		'cron event delete'       => 'cron event delete <hook> [<hook>...]',
		'theme install'           => 'theme install <slug> [--version=<version>] [--activate] (--activate turns the new theme on and needs approval)',
		'theme update'            => 'theme update <slug>... | --all [--exclude=<slugs>] [--dry-run] [--expect-version=<version>] (expect-version is a WPVibe extension, single slug only: refuses if the available update is a different version)',
		'theme delete'            => 'theme delete <slug> [<slug>...]',
		'cap add'                 => 'cap add <role> <cap>... [--grant=<true|false>]',
		'cap remove'              => 'cap remove <role> <cap>...',
		'role create'             => 'role create <role-key> <role-name> [--clone=<role>]',
		'role delete'             => 'role delete <role-key>',
		'role reset'              => 'role reset <role-key>... | --all',
		'user add-cap'            => 'user add-cap <id|login|email> <cap>',
		'user remove-cap'         => 'user remove-cap <id|login|email> <cap>',
		'user create'             => 'user create <user-login> <user-email> [--role=<role>] [--user_pass=<password>] [--display_name=<name>] [--first_name=<name>] [--last_name=<name>] [--user_url=<url>] [--send-email] [--porcelain] (omit --user_pass to auto-generate a hidden password and use --send-email to send the user a set-password link; --user_pass=<pw> is a last resort since it enters the raw command; creating an admin-capable role needs approval)',
		'user update'             => 'user update <id|login|email>... [--user_email=<email>] [--role=<role>] [--display_name=<name>] [--first_name=<name>] [--last_name=<name>] [--user_url=<url>] [--user_pass=<password>] [--skip-email] (password, email, and admin role changes need approval; prefer letting the user reset their own password over --user_pass)',
		'user set-role'           => 'user set-role <id|login|email> [<role>] (replaces all roles; granting or removing admin access needs approval)',
		'user add-role'           => 'user add-role <id|login|email> <role> [<role>...] (adds roles; granting an admin-capable role needs approval)',
		'user remove-role'        => 'user remove-role <id|login|email> <role> [<role>...] (removing admin access needs approval; the last admin is protected)',
		'user meta get'           => 'user meta get <id|login|email> <key>',
		'user meta list'          => 'user meta list <id|login|email> [--keys=<key,key>]',
		'user meta add'           => 'user meta add <id|login|email> <key> <value> [--format=plaintext|json] [--force] (appends a row; --force overrides protected _-prefixed keys)',
		'user meta update'        => 'user meta update <id|login|email> <key> <value> [--format=plaintext|json] [--force] (replaces the key; capability/session keys are never writable)',
		'user meta delete'        => 'user meta delete <id|login|email> <key> [<value>] [--force] (with <value>: removes only the matching row)',
		'search-replace'          => 'search-replace <old> <new> [<table>...] [--dry-run] [--skip-tables=<tables>] [--skip-columns=<cols>] [--include-guids] [--all-tables]',
		'menu create'             => 'menu create <menu-name> [--porcelain]',
		'menu item add-custom'    => 'menu item add-custom <menu> <title> <link> [--description=<text>] [--target=<_blank>] [--classes=<classes>] [--parent-id=<id>] [--position=<n>] [--porcelain]',
		'menu item add-post'      => 'menu item add-post <menu> <post-id> [--title=<title>] [--description=<text>] [--parent-id=<id>] [--position=<n>] [--porcelain]',
		'menu item add-term'      => 'menu item add-term <menu> <taxonomy> <term-id> [--title=<title>] [--description=<text>] [--parent-id=<id>] [--position=<n>] [--porcelain]',
		'menu location assign'    => 'menu location assign <menu> <location> (location must be registered by the active theme; see `menu location list`)',
		'term create'             => 'term create <taxonomy> <term> [--slug=<slug>] [--description=<text>] [--parent=<term-id>] [--porcelain]',
		'term update'             => 'term update <taxonomy> <term> [--by=<id|slug>] [--name=<name>] [--slug=<slug>] [--description=<text>] [--parent=<term-id>]',
		'term delete'             => 'term delete <taxonomy> <term>... [--by=<id|slug>] (permanent, no trash; requires approval)',
		'term meta update'        => 'term meta update <term-id> <key> <value> [--format=plaintext|json] [--force] (replaces all rows of the key; JSON objects/arrays are decoded)',
		'term meta set'           => 'term meta set <term-id> <key> <value> [--format=plaintext|json] [--force] (alias of term meta update)',
		'term meta add'           => 'term meta add <term-id> <key> <value> [--format=plaintext|json] [--force] (appends a row)',
		'term meta delete'        => 'term meta delete <term-id> <key> [<value>] [--force] (with <value>: removes only the matching row)',
		'menu item update'        => 'menu item update <db-id> [--title=<title>] [--link=<url>] [--description=<text>] [--target=<_blank>] [--classes=<classes>] [--parent-id=<id>] [--position=<n>]',
		'menu item delete'        => 'menu item delete <db-id> [<db-id>...]',
		'theme mod set'           => 'theme mod set <mod> <value> (scalar mods only: custom_logo, background_color, header_textcolor, background_image, header_image, custom_css_post_id; HTML/script mods must use the code_snippet tool; homepage settings are options, use `option update page_on_front <id>` etc.)',
		'rewrite structure'       => 'rewrite structure <permastruct> [--category-base=<base>] [--tag-base=<base>] [--hard] (changes every URL on the site; requires approval)',
	);

	const CACHE_PURGE_ALIASES = array(
		'litespeed-purge'      => 'litespeed',
		'elementor flush-css'  => 'elementor',
		'elementor flush_css'  => 'elementor',
		'rocket clean'         => 'wp-rocket',
		'sg purge'             => 'sg-optimizer',
		'super-cache flush'    => 'wp-super-cache',
		'w3-total-cache flush' => 'w3-total-cache',
		'breeze purge'         => 'breeze',
	);


	/**
	 * Match an option name against a list the way WordPress actually resolves
	 * it. Core trim()s the name and wp_options.option_name uses a
	 * case-insensitive collation whose equality class is far larger than ASCII
	 * whitespace + case — a trailing NBSP/ZWSP/BOM/ideographic-space resolves
	 * to the real row under utf8mb4 collations, and which characters collapse
	 * DIFFERS per collation, so stripping a hand-picked set is unwinnable.
	 * Correct-by-construction: for the common pure-ASCII case, trim + case
	 * fold; for anything carrying a non-ASCII byte, ask the DB which row the
	 * name actually resolves to and match THAT canonical name. Returns the
	 * canonical list entry, or null.
	 */
	public static function match_option_name( $name, $list ) {
		$name = trim( (string) $name );
		if ( self::BLOCKED_OPTIONS === $list ) {
			$list = array_merge( $list, self::connector_secret_options() );
		}
		if ( self::is_role_map_name( $name, $list ) ) {
			return 'wp_user_roles';
		}
		foreach ( $list as $candidate ) {
			if ( self::option_name_is( $name, $candidate ) ) {
				return $candidate;
			}
		}
		// Pure printable ASCII: the collation can only differ by case (already
		// folded above), so it is genuinely not in the list.
		if ( '' === $name || preg_match( '/^[\x21-\x7E]+$/', $name ) ) {
			return null;
		}
		// Non-ASCII bytes present. Ask the DB which row MySQL's collation binds
		// this name to, then gate on that canonical row name.
		$canonical = self::resolve_option_row_name( $name );
		if ( null === $canonical ) {
			return null;
		}
		if ( self::is_role_map_name( (string) $canonical, $list ) ) {
			return 'wp_user_roles';
		}
		foreach ( $list as $candidate ) {
			if ( self::option_name_is( (string) $canonical, $candidate ) ) {
				return $candidate;
			}
		}
		return null;
	}

	/**
	 * The `wp_user_roles` entry stands for this site's real role-map row, which WordPress
	 * keeps at get_blog_prefix() . 'user_roles' (vp_user_roles, wp_2_user_roles, ...), not the
	 * literal (security audit 10-20, #1). Resolved per call: switch_to_blog() changes it.
	 */
	private static function is_role_map_name( $name, $list ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! in_array( 'wp_user_roles', (array) $list, true ) ) {
			return false;
		}
		$prefix = method_exists( $wpdb, 'get_blog_prefix' ) ? $wpdb->get_blog_prefix() : (string) ( $wpdb->prefix ?? '' );
		return '' !== $prefix && self::option_name_is( $name, $prefix . 'user_roles' );
	}

	/** The prefix a list entry ending in `*` stands for, or null for an exact name (a bare `*` is not a wildcard). */
	public static function option_list_prefix( $candidate ) {
		$candidate = (string) $candidate;
		if ( strlen( $candidate ) < 2 || '*' !== substr( $candidate, -1 ) ) {
			return null;
		}
		return substr( $candidate, 0, -1 );
	}

	/**
	 * The option each registered WordPress connector keeps its API key or credentials in (WordPress 7.0+), whatever
	 * name its plugin chose: secrets, so blocked like the list above (#1624). Empty before WordPress 7.0.
	 *
	 * @return string[]
	 */
	public static function connector_secret_options() {
		if ( ! function_exists( 'wp_get_connectors' ) ) {
			return array();
		}
		$names = array();
		foreach ( (array) wp_get_connectors() as $connector ) {
			$setting = is_array( $connector ) ? ( $connector['authentication']['setting_name'] ?? '' ) : '';
			if ( is_string( $setting ) && '' !== $setting ) {
				$names[] = $setting;
			}
		}
		return array_values( array_unique( $names ) );
	}

	/** The one rule for which user-meta keys hold a secret, as lowercase SQL LIKE patterns: user meta get, user meta list and db query all use it. */
	public static function user_meta_secret_likes() {
		$likes = self::USER_META_SECRET_LIKE;
		foreach ( self::SECRET_NAME_PARTS as $part ) {
			$likes[] = '%' . $part . '%';
		}
		$likes[] = '%pass';
		return array_values( array_unique( $likes ) );
	}

	/**
	 * Whether a user-meta key matches user_meta_secret_likes(), as MySQL's LIKE would: `_` is one character, not one
	 * byte, so `api–key` matches. A key that isn't valid UTF-8 can't be matched, so it counts as a secret.
	 */
	public static function is_user_meta_secret_name( $key ) {
		$key = strtolower( (string) $key );
		foreach ( self::user_meta_secret_likes() as $like ) {
			$hit = preg_match( '/^' . strtr( preg_quote( $like, '/' ), array( '%' => '.*', '_' => '.' ) ) . '$/Dsu', $key );
			if ( 0 !== $hit ) {
				return true;
			}
		}
		return false;
	}

	/** Whether $name is an option whose whole value is a secret (SECRET_OPTIONS, a connector's option): reads refuse it. */
	public static function is_secret_option( $name ) {
		return null !== self::match_option_name( $name, array_merge( self::SECRET_OPTIONS, self::connector_secret_options() ) );
	}

	/**
	 * Whether a name (an option's, or a key inside a value) marks a secret: SECRET_NAME_PARTS. Narrower than
	 * is_secret_name(), the audit-log rule for command flags: a stored setting named auth, cookie or salt is not a secret.
	 */
	public static function is_secret_field( $name ) {
		$name = str_replace( '-', '_', strtolower( trim( (string) $name ) ) );
		if ( 'pass' === substr( $name, -4 ) ) {
			// A word like bypass rules out only this rule: api_token_bypass is still a secret by its other parts (#1889).
			$pass_word = false;
			foreach ( self::NOT_SECRET_PASS_WORDS as $word ) {
				if ( substr( $name, -strlen( $word ) ) === $word ) {
					$pass_word = true;
					break;
				}
			}
			if ( ! $pass_word ) {
				return true;
			}
		}
		// A name that ends in what it describes names a setting about the secret, not the secret:
		// lost_password_endpoint, max_tokens, token_ttl, password_reset_page, secret_key_length.
		if ( preg_match( self::SECRET_FIELD_SETTING, $name ) ) {
			return false;
		}
		foreach ( self::SECRET_NAME_PARTS as $part ) {
			if ( false !== strpos( $name, $part ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The value as an AI may read it (#1624). Under a secret name (is_secret_field) the whole value is masked;
	 * otherwise each value under a secret-named key inside it is, in arrays, objects, JSON text and PHP-serialized
	 * text, at any depth. Numbers, booleans and flag words (yes, no, on, off, true, false, 0, 1) stay readable. Every
	 * read path (option get, pluck, list, transient get, content/search, db query) goes through this one function.
	 *
	 * @param string $name   Option (or transient) name.
	 * @param mixed  $value  The value as stored.
	 * @param int    $masked Set to the number of values masked.
	 * @return mixed The value unchanged when nothing matched.
	 */
	public static function mask_secrets( $name, $value, &$masked = 0 ) {
		$masked = 0;
		if ( self::$mask_deadline > 0 ) {
			return self::mask_walk( $value, self::secret_kind( $name ), 0, $masked );
		}
		// No caller set a deadline (#1760): option get, the options list, content-ops and search-replace share one budget
		// per request, so a command that masks many rows stops as one that masks one does.
		$start = microtime( true );
		self::mask_deadline( $start + max( 0.0, (float) apply_filters( 'wpvibe_mask_secrets_seconds', 5.0 ) - self::$mask_spent ) );
		try {
			return self::mask_walk( $value, self::secret_kind( $name ), 0, $masked );
		} finally {
			self::$mask_spent += microtime( true ) - $start;
			self::mask_deadline( 0 );
		}
	}

	/**
	 * What kind of secret a name holds: 'password' (pass, passphrase, pwd: its mask shows no tail, #1749), true for
	 * any other secret, false for none.
	 */
	private static function secret_kind( $name ) {
		if ( ! self::is_secret_field( $name ) ) {
			return false;
		}
		$name = strtolower( (string) $name );
		return false !== strpos( $name, 'pass' ) || false !== strpos( $name, 'pwd' ) ? 'password' : true;
	}

	/** Seconds this request's mask_secrets() calls have walked under their own deadline (#1760). */
	private static $mask_spent = 0.0;

	/** While set, the microtime after which mask_walk() masks whatever it has not reached yet (#1752). */
	private static $mask_deadline = 0.0;

	/** mask_walk() calls since mask_deadline() was set, and whether the deadline has passed. */
	private static $mask_steps   = 0;
	private static $mask_tripped = false;

	/**
	 * Bound mask_walk()'s work by a time (#1752): a serialized value whose objects point back to their parent is walked
	 * again at every level up to depth 32, so one 570-byte option could run until PHP's time limit. Past the deadline
	 * every value not yet walked is masked, so the call fails closed. 0 hands it back to mask_secrets()' own budget.
	 */
	public static function mask_deadline( $deadline ) {
		self::$mask_deadline = (float) $deadline;
		self::$mask_steps    = 0;
		self::$mask_tripped  = false;
	}

	/** Whether mask_walk() hit the deadline mask_deadline() set. */
	public static function mask_tripped() {
		return self::$mask_tripped;
	}

	private static function mask_walk( $value, $secret, $depth, &$masked ) {
		if ( self::$mask_deadline > 0 && ! self::$mask_tripped && 0 === ( ++self::$mask_steps & 63 ) && microtime( true ) > self::$mask_deadline ) {
			self::$mask_tripped = true;
		}
		if ( self::$mask_tripped ) {
			$masked++;
			return self::secret_mask( is_scalar( $value ) ? (string) $value : '', true );
		}
		if ( $depth > 32 ) {
			if ( $secret ) {
				$masked++;
				return self::secret_mask( is_scalar( $value ) ? (string) $value : '', 'password' === $secret );
			}
			return $value;
		}
		if ( is_array( $value ) ) {
			$out = $value;
			foreach ( $value as $key => $item ) {
				$before = $masked;
				$kind   = is_string( $key ) ? self::secret_kind( $key ) : false;
				// A password's kind holds for everything under it; otherwise the nearer name decides.
				$walked = self::mask_walk( $item, 'password' === $secret ? 'password' : ( $kind ? $kind : $secret ), $depth + 1, $masked );
				if ( $masked > $before ) {
					$out[ $key ] = $walked;
				}
			}
			return $out;
		}
		if ( is_object( $value ) ) {
			// An object unserialized without its class (allowed_classes false) only reads through an array cast.
			$incomplete = $value instanceof __PHP_Incomplete_Class;
			$vars       = $incomplete ? (array) $value : get_object_vars( $value );
			$before     = $masked;
			$walked     = self::mask_walk( $vars, $secret, $depth, $masked );
			if ( $masked === $before ) {
				return $value;
			}
			if ( ! is_array( $walked ) ) {
				return $walked; // The walk's deadline passed: the whole object is masked.
			}
			unset( $walked['__PHP_Incomplete_Class_Name'] );
			return $value instanceof stdClass ? (object) $walked : $walked;
		}
		if ( ! is_string( $value ) ) {
			// A number under a secret name (a numeric PIN or key) is masked too; booleans, null, 0 and 1 are flags.
			if ( $secret && ( is_int( $value ) || is_float( $value ) ) && 0 !== $value && 1 !== $value ) {
				$masked++;
				return self::secret_mask( (string) $value, 'password' === $secret );
			}
			return $value;
		}
		if ( $secret ) {
			if ( in_array( strtolower( trim( $value ) ), array( '', 'yes', 'no', 'on', 'off', 'true', 'false', '0', '1' ), true ) ) {
				return $value;
			}
			$masked++;
			return self::secret_mask( $value, 'password' === $secret );
		}
		$text = trim( $value );
		if ( '' !== $text && ( '{' === $text[0] || '[' === $text[0] ) ) {
			$decoded = json_decode( $text, true );
			if ( is_array( $decoded ) ) {
				$before = $masked;
				$walked = self::mask_walk( $decoded, false, $depth + 1, $masked );
				if ( $masked > $before ) {
					return (string) wp_json_encode( $walked, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
				}
			}
			return $value;
		}
		if ( is_serialized( $text ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- no classes are instantiated; a malformed string is handled below.
			$decoded = @unserialize( $text, array( 'allowed_classes' => false ) );
			if ( false === $decoded && 'b:0;' !== $text ) {
				// Text that will not unserialize cannot be checked field by field, so none of it is shown.
				$masked++;
				return self::secret_mask( $value, true );
			}
			$before = $masked;
			$walked = self::mask_walk( $decoded, false, $depth + 1, $masked );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- re-encodes the masked copy for display only.
			return $masked > $before ? serialize( $walked ) : $value;
		}
		return $value;
	}

	/**
	 * The text shown instead of a secret: its length, and the last four characters of a long API-key-like token (24 or
	 * more characters with no spaces), so two keys can be told apart. Never a password's (#1749).
	 */
	public static function secret_mask( $value, $password = false ) {
		$value = (string) $value;
		$len   = strlen( $value );
		$tail  = substr( $value, -4 );
		if ( ! $password && $len >= 24 && preg_match( '/^[\x21-\x5C\x5E-\x7E]+$/', $value ) ) {
			return sprintf( '%s: %d characters, ending %s]', self::SECRET_MASK_MARK, $len, $tail );
		}
		return sprintf( '%s: %d characters]', self::SECRET_MASK_MARK, $len );
	}

	/** Whether $value (raw text, or a decoded structure) carries a mask a read put there. */
	public static function holds_secret_mask( $value, $depth = 0 ) {
		if ( is_string( $value ) ) {
			return false !== stripos( $value, self::SECRET_MASK_MARK ) || false !== stripos( $value, '[masked: protected option]' );
		}
		if ( ( is_array( $value ) || is_object( $value ) ) && $depth < 64 ) {
			foreach ( (array) $value as $item ) {
				if ( self::holds_secret_mask( $item, $depth + 1 ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Why a write carrying a mask is refused, and what to run instead. */
	public static function secret_mask_write_refusal( $name ) {
		return sprintf(
			/* translators: %1$s: option name */
			__( 'Not written: the value contains "[wpvibe-masked: ...]", the placeholder WPVibe shows in place of a password, API key or token when it reads option \'%1$s\'. Writing it would replace the real secret with that placeholder. Change only the fields you mean to change, one at a time: `option patch update %1$s <key-path> <value>`. To change the secret itself, write the real new value. If the option is stored as JSON text, the user changes it in wp-admin.', 'vibe-ai' ),
			$name
		);
	}

	/** The same refusal for post, term and user meta: the mask comes from a db query read of a credential key. */
	public static function secret_mask_meta_refusal( $key ) {
		return sprintf(
			/* translators: %s: meta key */
			__( 'Not written: the value for \'%s\' contains "[wpvibe-masked: ...]", the placeholder WPVibe shows in place of a password, API key or token. Writing it would replace the real value with that placeholder. Write the real new value, or leave this key alone.', 'vibe-ai' ),
			$key
		);
	}

	private static function option_name_is( $name, $candidate ) {
		$prefix = self::option_list_prefix( $candidate );
		if ( null !== $prefix ) {
			return 0 === strncasecmp( $name, $prefix, strlen( $prefix ) );
		}
		return 0 === strcasecmp( $name, (string) $candidate );
	}

	/** Ask the DB which stored option_name a given name resolves to under the live collation, or null. */
	private static function resolve_option_row_name( $name ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
		return ( is_string( $found ) && '' !== $found ) ? $found : null;
	}

	/**
	 * Boundary rule for option-name write/read arguments: real WordPress option
	 * names are printable-ASCII slugs with no spaces, so any byte outside
	 * [\x21-\x7E] (which also excludes the space 0x20 and every invisible/
	 * non-ASCII char) is an evasion attempt or a typo. Refusing it is
	 * collation-independent and cannot hit a legitimate option — the backstop
	 * for the class match_option_name's DB canonicalization recognizes. Returns
	 * the verdict only: true = refuse.
	 */
	public static function option_name_not_printable_ascii( $name ) {
		return (bool) preg_match( '/[^\x21-\x7E]/', trim( (string) $name ) );
	}

	/**
	 * Run a WP-CLI-style command via native PHP dispatch.
	 *
	 * AI-facing entry point. Destructive commands (db query mutations, user
	 * delete, plugin uninstall, --force bypassing trash) return approval_required
	 * with a dry-run preview. The Worker handles the browser approval flow and
	 * re-invokes via run_approved() once the user confirms.
	 */
	public function run( $command, $confirm_write = false ) {
		return $this->execute( $command, $confirm_write, false );
	}

	/**
	 * Run a WP-CLI-style command, skipping the destructive check.
	 *
	 * Worker-facing entry point. Called from the /cli/run-approved REST endpoint
	 * after browser-side session verification. Trust comes from App Password
	 * auth — the AI cannot reach this endpoint via the MCP tool surface
	 * (run_wp_cli's schema does not expose an "approved" flag, and the Worker
	 * controls all plugin API calls).
	 */
	public function run_approved( $command, $confirm_write = false, $approved_state = null ) {
		// Snapshot of what the human approved (operation + dry_run), sent by
		// Workers that support the drift check. Only genuinely absent fails
		// open (older worker); present-but-unreadable refuses, or a worker
		// serialization bug would silently disable the check fleet-wide.
		if ( is_string( $approved_state ) && '' !== $approved_state ) {
			$decoded = json_decode( $approved_state, true );
			if ( ! is_array( $decoded ) ) {
				return new WP_Error(
					'approved_state_unreadable',
					__( 'Not run: the approval snapshot attached to this command could not be read, so the safety check comparing the site against what the user approved cannot run. This indicates a WPVibe server fault, not a problem with the site. Re-run the command; report it if this repeats.', 'vibe-ai' ),
					WPVibe_Error_Contract::data( 'approval_flow', false, array( 'status' => 400 ) )
				);
			}
			$this->approved_state = $decoded;
		}
		return $this->execute( $command, $confirm_write, true );
	}

	private function approval_required_error( $destructive, $command_key ) {
		return new WP_Error(
			'approval_required',
			$destructive['reason'],
			WPVibe_Error_Contract::data( 'approval_flow', true, array(
				'status'    => 409,
				'operation' => $destructive['operation'],
				'dry_run'   => $destructive['dry_run'],
				'command'   => 'wp ' . $command_key,
			) )
		);
	}

	private function execute( $command, $confirm_write, $skip_destructive ) {
		$this->skip_destructive    = (bool) $skip_destructive;
		$this->other_install_kinds = array(); // A table can be created or renamed between two commands.
		$command = trim( $command );
		if ( strpos( $command, 'wp ' ) === 0 ) {
			$command = substr( $command, 3 );
		}

		// db query needs < and > for SQL comparisons — skip those chars for that command.
		$is_db_query = ( strpos( $command, 'db query' ) === 0 );
		// The SQL is taken from the raw text, not the quote-stripped tokens:
		// the tokenizer would turn `SELECT 1 "UNION SELECT SLEEP(1)"` into live SQL.
		$this->db_query_glued_limit = null;
		$this->db_query_raw         = $is_db_query ? $this->db_query_raw_statement( substr( $command, 8 ) ) : null;
		$blocked_char = $this->find_unquoted_shell_char( $command, $is_db_query );
		if ( null !== $blocked_char ) {
			$hint = ( '<' === $blocked_char || '>' === $blocked_char )
				? ' ' . __( 'To write values containing HTML or scripts, use the content editing tools instead of a CLI command.', 'vibe-ai' )
				: '';
			/* translators: %s: the blocked character */
			return new WP_Error( 'shell_chars', sprintf( __( 'Command contains disallowed character: %s', 'vibe-ai' ), $blocked_char ) . $hint, WPVibe_Error_Contract::data( 'security_gate', false, array( 'status' => 400 ) ) );
		}

		$tokens = $this->tokenize( $command, $this->command_quotes_closed );
		if ( empty( $tokens ) ) {
			return new WP_Error( 'empty_command', __( 'No command provided.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
		}

		$resolved = $this->resolve_command( $tokens );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		$meta       = $resolved['meta'];
		$key_length = $resolved['key_length'];

		if ( ! current_user_can( $meta['cap'] ) ) {
			/* translators: %s: WordPress capability name */
			return new WP_Error( 'insufficient_cap', sprintf( __( 'You do not have the required capability (%s).', 'vibe-ai' ), $meta['cap'] ), WPVibe_Error_Contract::data( 'capability_role', false, array( 'status' => 403, 'capability' => $meta['cap'] ) ) );
		}

		if ( ! empty( $meta['check_file_mods'] ) && defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) {
			return new WP_Error( 'file_mods_disabled', __( 'File modifications are disabled (DISALLOW_FILE_MODS).', 'vibe-ai' ), WPVibe_Error_Contract::data( 'host_environment', false, array( 'status' => 403 ) ) );
		}

		// Core's upgrader/delete functions assume wp-admin's filesystem bootstrap, which wp-admin pre-loads but the REST context does not.
		if ( ! empty( $meta['check_file_mods'] ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}

		// command_key from original tokens (flags are not positionals). Cache
		// purge family keeps --url= as a *command-local* flag; global --url
		// (WP-CLI site selection) stays blocked for every other command.
		$command_key = implode( ' ', array_slice( $this->get_positional( $tokens ), 0, $key_length ) );
		$keep_flags  = (
			isset( self::HANDLERS[ $command_key ] )
			&& 'handle_cache_purge' === self::HANDLERS[ $command_key ]
		) ? array( '--url' ) : array();
		$args        = $this->strip_blocked_flags( $tokens, $keep_flags );

		// Classify destructive on every path. When !skip_destructive, the
		// classification triggers approval_required. When skip_destructive
		// (post-approval execution), we keep the classification so the audit
		// log can record the dry-run preview alongside the result.
		$destructive = $this->classify_destructive( $command_key, $meta, $args, $key_length );
		// An unapprovable target (identity tables via raw SQL) is refused here on
		// both paths; minting an approval the executor would refuse only hands a
		// human an approve button for something that can never run.
		$refusal = $destructive && ! empty( $destructive['refuse'] ) ? $destructive['refuse'] : null;
		if ( $destructive && ! $refusal && ! $skip_destructive ) {
			return $this->approval_required_error( $destructive, $command_key );
		}

		// Approve-to-execute drift check (issue #30): the approval was granted
		// against a state snapshot; refuse if the site no longer matches it.
		// Reuses the classification computed above — never classify twice, the
		// dry-run builders run preview SQL.
		if ( $skip_destructive && ! $refusal ) {
			$always_ask = $destructive && class_exists( 'WPVibe_Approval_Bypass' ) ? WPVibe_Approval_Bypass::allows( $destructive['operation'] ) : true;
			if ( ! is_wp_error( $always_ask ) && class_exists( 'WPVibe_Standing_Approvals' ) ) {
				// A command this run doesn't classify has no kind, so a standing claim never covers it.
				$always_ask = WPVibe_Standing_Approvals::allows( $destructive ? $destructive['operation'] : '' );
			}
			if ( is_wp_error( $always_ask ) ) {
				return $always_ask;
			}
			$published = $destructive ? $this->published_content_bypass_refusal( $command_key, $args, $key_length ) : null;
			if ( $published ) {
				return $published;
			}
			$drift = $this->check_approved_state_drift( $destructive );
			if ( is_wp_error( $drift ) ) {
				return $drift;
			}
			$scope = $this->db_query_approval_scope( $destructive );
			if ( is_wp_error( $scope ) ) {
				return $scope;
			}
		}

		// Dispatch to native handler.
		$start  = microtime( true );
		$result  = $refusal ? $refusal : $this->dispatch( $args, $key_length, $command_key, $confirm_write );
		$elapsed = (int) ( ( microtime( true ) - $start ) * 1000 );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Append-only audit log for destructive operations. Only writes on the
		// run_approved path so the audit log records actually-executed destructive
		// ops, not every command. Refusals of unapprovable targets are logged
		// too: a repeated attempt to write wp_users through the approved
		// endpoint is exactly the trail an operator needs, and leaving it out
		// would make an escalation attempt invisible. Failures are swallowed
		// inside log_execution.
		if ( $this->skip_destructive && $destructive && empty( $result['requires_confirmation'] ) ) {
			// The log keeps the command's shape, never its secret values (#1050): flags, SQL literals, positional
			// passwords; the dry run and the result are scrubbed of every value that was removed.
			$secrets = array();
			$logged  = $this->redact_command_secrets( $args, $secrets );
			WPVibe_Audit_Log::log_execution( array(
				'operation'      => $destructive['operation'],
				'command'        => 'wp ' . $command_key,
				'params'         => array( 'positional' => $logged, 'key_length' => $key_length ),
				'dry_run'        => self::redact_stored_value( $destructive['dry_run'], $secrets ),
				// A failed run logs its error: the stdout of a failure is empty, which left the log blank exactly when someone
				// came looking (#756).
				'result_summary' => self::redact_stored_value( $refusal
					? 'REFUSED: ' . mb_substr( (string) ( $result['stderr'] ?? '' ), 0, 480 )
					: ( 0 !== (int) ( $result['exit_code'] ?? 0 ) && '' !== trim( (string) ( $result['stderr'] ?? '' ) )
						? 'FAILED: ' . mb_substr( (string) $result['stderr'], 0, 480 )
						: ( isset( $result['stdout'] ) ? mb_substr( (string) $result['stdout'], 0, 500 ) : '' ) ), $secrets ),
			) );
		}

		$response = array(
			'command'           => 'wp ' . $command_key,
			// Handler may override the tier when the actual semantics differ from
			// the static COMMAND_META — e.g. db query is "read"-tiered by default
			// but flips to "write" when run_approved executes a mutating SQL.
			'tier'              => $result['tier'] ?? $meta['tier'],
			'exit_code'         => $result['exit_code'],
			'stdout'            => $result['stdout'],
			'stderr'            => $result['stderr'],
			'execution_time_ms' => $elapsed,
		);

		// option pluck --format=json marks typed output, so the Worker can tell it from an older plugin's plain text.
		if ( isset( $result['format'] ) ) {
			$response['format'] = $result['format'];
		}

		if ( ! empty( $result['requires_confirmation'] ) ) {
			$response['requires_confirmation'] = true;
			$response['message']               = $result['message'];
		}

		return rest_ensure_response( $response );
	}

	/**
	 * Always available — native PHP, no external dependencies.
	 */
	public function check_availability() {
		return array(
			'available' => true,
			'method'    => 'native',
		);
	}

	private function dispatch( $tokens, $key_length, $command_key, $confirm_write = false ) {
		if ( ! isset( self::HANDLERS[ $command_key ] ) ) {
			/* translators: %s: command key */
			return $this->error_result( sprintf( __( 'No handler for: %s', 'vibe-ai' ), $command_key ) );
		}

		list( $positional, $flags ) = $this->split_tokens( $tokens, $key_length );

		$this->current_command = $command_key;
		$handler               = self::HANDLERS[ $command_key ];
		return $this->{$handler}( $positional, $flags, $confirm_write );
	}
}

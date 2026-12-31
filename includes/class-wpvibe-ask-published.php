<?php
/**
 * "Ask before changing published content": a per-site opt-in, off by default. While it is on, WPVibe's changes to
 * published posts, pages and products are refused until the change is approved. It protects the site while on, so
 * turning it off is the unsafe direction: only an administrator's own wp-admin form, in a cookie-authenticated browser
 * session, changes it, either way. Every WPVibe path is refused the write (BLOCKED_OPTIONS), every other PHP writer
 * is held to the stored value (guard_value), and a delete the form did not make is put back (restore_after_delete).
 *
 * The guard (#2102): while it is on, a WPVibe request (WPVibe_Auth_Diagnostics::is_wpvibe_request) is refused every
 * change to a post, page or product that was already published when the request began, where its writes end in core: the
 * post row, its meta, and trash or delete. A post the request creates or publishes is its own to finish. SeedProd's
 * save-page ability writes its page data with $wpdb, past every hook, so a call naming a published page is refused before
 * it runs. The compile box's builder session is not guarded: its Save renders the page data already stored. There is no
 * approved-operation exception yet (#2090), so every such write is refused and the outermost REST answer names the
 * setting.
 *
 * @package WPVibe
 */

defined( 'ABSPATH' ) || exit;

class WPVibe_Ask_Published {

	const OPTION = 'wpvibe_ask_published_content';
	const HEADER = 'X-WPVibe-Ask-Published-Content';
	const ACTION = 'wpvibe_ask_published_content';
	/** Whether the wp-admin page shows the checkbox: on since the guard that acts on the setting is built (#2102). */
	const FORM_SHOWN = true;
	/** Published content the guard covers; WooCommerce keeps prices in product and variation meta. */
	const GUARDED_TYPES = array( 'post', 'page', 'product', 'product_variation' );
	/**
	 * The post row's fields a change to counts, by the name the refusal gives them. The excerpt is a product's short
	 * description, post_content_filtered is SeedProd's page data, and a future date would unpublish the post (core turns
	 * publish into future after this filter runs).
	 */
	const GUARDED_FIELDS = array(
		'post_content'          => 'content',
		'post_content_filtered' => 'content',
		'post_excerpt'          => 'excerpt',
		'post_title'            => 'title',
		'post_status'           => 'status',
		'post_name'             => 'slug',
		'post_date'             => 'date',
		'post_date_gmt'         => 'date',
		'post_type'             => 'type',
		'post_password'         => 'password',
		'post_parent'           => 'parent',
		'menu_order'            => 'menu order',
		'post_author'           => 'author',
		'comment_status'        => 'comments',
		'ping_status'           => 'pings',
	);
	/** Abilities that write a published page past core's hooks, by the input field naming the post. */
	const ABILITIES_BY_ID = array( 'seedprod/save-page' => 'id' );
	/** The two routes an ability runs through: core's, and the plugin's for abilities core REST hides (#748). Any letter case, as WordPress matches routes (#2147). */
	const ABILITY_RUN_ROUTE = '#^/(?:wp-abilities|wpvibe)/v1/abilities/(?P<name>[a-z0-9-]+/[a-z0-9-]+)/run/?$#i';
	/**
	 * Meta that is never the content: core's edit bookkeeping, and the marks its _publish_post_hook() leaves for do_pings() on
	 * every save of a published post (#2324).
	 */
	const UNGUARDED_META = array( '_edit_lock', '_edit_last', '_pingme', '_encloseme', '_trackbackme' );
	/**
	 * Elementor's caches, which it rebuilds from the content (it deletes its CSS files before it deletes _elementor_css, and
	 * writes it again on a page view; it recomputes its index of the global classes a page uses from the page on every save,
	 * a staged one too). Any delete is let through, but only Elementor's own write: visitors are served what they hold (#2427).
	 */
	const ELEMENTOR_CACHES = array( '_elementor_css', '_elementor_element_cache', '_elementor_page_assets', '_elementor_inline_svg', '_elementor_used_global_class', '_elementor_used_global_class_preview', '_elementor_global_class_usage_indexed', '_elementor_global_class_usage_indexed_preview' );
	/**
	 * Elementor's cache of a page's animations. Visitors' pages read it, and saving a staged edit writes the staged ones to
	 * it (Elementor 4.4.3), so it can't be let through like the caches above.
	 */
	const ELEMENTOR_ANIMATIONS = 'elementor-interactions-cache';
	/**
	 * Core's marks on a trashed post. Deleting a revision deletes them, and delete_post_meta() then acts on the published
	 * post it belongs to, where they mean nothing. Only the delete is let through: a written time could have core delete the
	 * post early once it is trashed.
	 */
	const TRASH_MARKS = array( '_wp_trash_meta_status', '_wp_trash_meta_time' );
	/**
	 * Elementor's cache of a page's text for /llms-full.txt (Agent Ready). Deleting a revision deletes it from the published
	 * post in the same way (#2415), and Elementor rebuilds it from the page. Only the delete is let through: the file serves
	 * what is written here.
	 */
	const ELEMENTOR_AGENTS_CACHE = '_elementor_agents_inline_cache';
	/**
	 * A param that names a post a request writes: any name ending in "id" (core's and WooCommerce's id, content/edit's
	 * post_id, Rank Math's objectID, AIOSEO's postId), and these. Naming too many only keeps the guard on a post.
	 */
	const NAMING_PARAMS = array( 'parent', 'post', 'page', 'product' );
	const CLI_ROUTE     = '#^/wpvibe/v1/cli/run(?:-approved)?/?$#i';

	private static $instance   = null;
	private static $admin_save = false;
	/** The value a delete is about to remove, kept so restore_after_delete can put it back. */
	private static $before_delete = null;
	/** @var string[] what the guard refused in this request, for its REST answer. */
	private static $refused = array();
	/** @var bool[][] blog ID => post ID => whether it was published when this request began, from the guard's first sight. */
	private static $published_at_start = array();
	/**
	 * @var int[] blog ID => the highest post ID before the request's insert under way there: a higher one, first seen while it
	 * is, is the post it creates. Once its inserts are done a higher one is someone else's, judged by its status (#2207).
	 */
	private static $max_id_before = array();
	/** @var int[] blog ID => how many of this request's inserts are under way there, one inside another. */
	private static $inserting = array();
	/** @var bool[][] blog ID => post ID => true: the posts this request inserted, its own to finish or take back (#2310). */
	private static $created = array();
	/** @var bool[][] blog ID => post ID => true: the posts whose autosave wp_insert_post is updating now. */
	private static $autosaving = array();
	/** The outermost REST request: nested dispatches (Elementor's own, for one) leave the refusal to it. */
	private static $outer_request = null;
	/** @var bool[][] blog ID => post ID => true: the posts this request's REST requests name, the only ones whose meta is guarded (#2174). */
	private static $named = array();
	/** Whether a REST request was seen: without one, nothing is named, and every guarded post's meta stays guarded. */
	private static $saw_request = false;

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
		// wp_insert_post_data and pre_post_update can't stop a write; this filter returns before anything is written.
		add_filter( 'wp_insert_post_empty_content', array( __CLASS__, 'guard_post_row' ), PHP_INT_MAX, 2 );
		// First, not last: a plugin that keeps post meta in its own table (Meta Box custom tables, JetEngine, Pods) writes it
		// from these filters at the default priority and returns non-null, so a later guard would never see the write (#2206).
		add_filter( 'update_post_metadata', array( __CLASS__, 'first_meta_update' ), PHP_INT_MIN, 4 );
		add_filter( 'add_post_metadata', array( __CLASS__, 'first_meta_change' ), PHP_INT_MIN, 3 );
		add_filter( 'delete_post_metadata', array( __CLASS__, 'first_meta_delete' ), PHP_INT_MIN, 5 );
		// And last: a filter after the guard that answers null would turn its refusal back into a write.
		add_filter( 'update_post_metadata', array( __CLASS__, 'keep_meta_refusal' ), PHP_INT_MAX, 3 );
		add_filter( 'add_post_metadata', array( __CLASS__, 'keep_meta_refusal' ), PHP_INT_MAX, 3 );
		add_filter( 'delete_post_metadata', array( __CLASS__, 'keep_meta_refusal' ), PHP_INT_MAX, 3 );
		// WooCommerce writes a product's existing meta by row ID (update_metadata_by_mid, delete_metadata_by_mid) (#2308).
		add_filter( 'update_post_metadata_by_mid', array( __CLASS__, 'first_meta_update_by_mid' ), PHP_INT_MIN, 4 );
		add_filter( 'delete_post_metadata_by_mid', array( __CLASS__, 'first_meta_delete_by_mid' ), PHP_INT_MIN, 2 );
		add_filter( 'update_post_metadata_by_mid', array( __CLASS__, 'keep_meta_refusal_by_mid' ), PHP_INT_MAX, 2 );
		add_filter( 'delete_post_metadata_by_mid', array( __CLASS__, 'keep_meta_refusal_by_mid' ), PHP_INT_MAX, 2 );
		// Pods' table storage writes from its priority-10 meta filters whatever an earlier filter answered; its own
		// pre-filter, inside that callback, is the one place to stop the write.
		add_filter( 'pods_meta_update_post_meta', array( __CLASS__, 'stop_pods_write' ), 10, 2 );
		add_filter( 'pods_meta_add_post_meta', array( __CLASS__, 'stop_pods_write' ), 10, 2 );
		add_filter( 'pods_meta_delete_post_meta', array( __CLASS__, 'stop_pods_write' ), 10, 2 );
		add_filter( 'pre_trash_post', array( __CLASS__, 'guard_trash' ), PHP_INT_MAX, 2 );
		add_filter( 'pre_delete_post', array( __CLASS__, 'guard_delete' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_save_post_revision_revisions_before_deletion', array( __CLASS__, 'keep_revisions' ), PHP_INT_MAX, 2 );
		add_filter( 'pre_delete_attachment', array( __CLASS__, 'guard_featured_image_delete' ), PHP_INT_MAX, 2 );
		add_action( 'transition_post_status', array( __CLASS__, 'published_here' ), 10, 3 );
		add_action( 'pre_post_update', array( __CLASS__, 'autosave_update_starts' ), 10, 1 );
		add_action( 'transition_post_status', array( __CLASS__, 'autosave_update_ends' ), 10, 3 );
		add_action( 'wp_insert_post', array( __CLASS__, 'after_insert' ), 10, 3 );
		add_action( 'add_attachment', array( __CLASS__, 'after_insert' ), 10, 1 );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'note_outer_request' ), 0, 3 );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'note_named_posts' ), 0, 3 );
		// After WPVibe_Op_Receipts::record_started (10), which skips a request already answered, so the receipt records it.
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'guard_ability' ), 20, 3 );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'guard_user_delete' ), 20, 3 );
		// Before WPVibe_Op_Receipts::record_completed (10), so an operation's receipt records the refusal, not "Updated".
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'refusal_answer' ), 5, 3 );
	}

	/** The published post the guard covers, while the setting is on and only for a WPVibe request; null otherwise. */
	private static function guarded_post( $post_id ) {
		// get_post( 0 ) is the global post, never the one a write names.
		if ( (int) $post_id < 1 || ! self::guarding() ) {
			return null;
		}
		$post = get_post( (int) $post_id );
		if ( ! is_object( $post ) || ! in_array( $post->post_type, self::GUARDED_TYPES, true ) ) {
			return null;
		}
		$id   = (int) $post->ID;
		$blog = get_current_blog_id();
		if ( ! isset( self::$published_at_start[ $blog ][ $id ] ) ) {
			// The first sight is before any write the hooks let through. A post created here is seen first after its
			// insert (meta_input runs before transition_post_status), so its ID, while the insert is under way, tells it apart.
			self::$published_at_start[ $blog ][ $id ] = 'publish' === $post->post_status && ( ! isset( self::$max_id_before[ $blog ] ) || $id <= self::$max_id_before[ $blog ] );
		}
		return self::$published_at_start[ $blog ][ $id ] ? $post : null;
	}

	/**
	 * transition_post_status: a post this request publishes (a new one, or a draft) was not published when it began. One
	 * already seen published stays guarded, whatever moved its status in between.
	 */
	public static function published_here( $new_status, $old_status, $post ) {
		if ( 'publish' !== $new_status || 'publish' === $old_status || ! is_object( $post ) || ! isset( $post->ID ) ) {
			return;
		}
		$blog = get_current_blog_id();
		if ( empty( self::$published_at_start[ $blog ][ (int) $post->ID ] ) ) {
			self::$published_at_start[ $blog ][ (int) $post->ID ] = false;
		}
	}

	/** pre_post_update to transition_post_status: where wp_insert_post writes the template of the autosave it updates. */
	public static function autosave_update_starts( $post_id ) {
		$parent = wp_is_post_autosave( (int) $post_id );
		if ( $parent ) {
			self::$autosaving[ get_current_blog_id() ][ (int) $parent ] = true;
		}
	}

	public static function autosave_update_ends( $new_status, $old_status, $post ) {
		if ( is_object( $post ) && ! empty( $post->post_parent ) ) {
			unset( self::$autosaving[ get_current_blog_id() ][ (int) $post->post_parent ] );
		}
	}

	/** A WPVibe request, or a run WPVibe handed off: the site's own loopback POST that starts one carries no X-WPVibe (#2232). */
	private static function guarding() {
		return ( WPVibe_Auth_Diagnostics::is_wpvibe_request() || WPVibe_Detached_Ops::$approved_run_here ) && self::is_on();
	}

	public static function note_outer_request( $response, $handler, $request ) {
		if ( null === self::$outer_request ) {
			self::$outer_request = $request;
		}
		return $response;
	}

	/** An ability that writes a published page past every hook here is refused before it runs. */
	public static function guard_ability( $response, $handler, $request ) {
		// Core's run controller runs the ability its name param names, where the body and the query come before the URL,
		// on a route that takes any name of letters, digits, dashes and slashes (#2160).
		if ( null !== $response || ! is_object( $request ) || ! method_exists( $request, 'get_route' ) || ! preg_match( '#^/(?:wp-abilities|wpvibe)/v1/abilities/[a-z0-9/-]+?/run/?$#i', (string) $request->get_route() ) ) {
			return $response;
		}
		$param = $request->get_param( 'name' );
		if ( is_string( $param ) && array_key_exists( $param, self::ABILITIES_BY_ID ) ) {
			$name = $param;
		} elseif ( preg_match( self::ABILITY_RUN_ROUTE, (string) $request->get_route(), $m ) && array_key_exists( $m['name'], self::ABILITIES_BY_ID ) ) {
			$name = $m['name'];
		} else {
			return $response;
		}
		$input = $request->get_param( 'input' );
		$field = self::ABILITIES_BY_ID[ $name ];
		// The ability saves absint() of the ID, so -12 is page 12 to it (#2205).
		$post  = is_array( $input ) && isset( $input[ $field ] ) && is_numeric( $input[ $field ] ) ? self::guarded_post( absint( $input[ $field ] ) ) : null;
		if ( ! $post ) {
			return $response;
		}
		self::refuse( $post, $name );
		return new WP_Error( 'wpvibe_ask_published_ability', __( 'Refused before it ran.', 'vibe-ai' ), array( 'status' => 403 ) );
	}

	private static function refuse( $post, $what ) {
		self::$refused[] = sprintf( '%s #%d (%s)', $post->post_type, (int) $post->ID, $what );
	}

	/** An update whose row changes a guarded field stops here, as an empty post would: wp_insert_post writes nothing. */
	public static function guard_post_row( $maybe_empty, $postarr ) {
		if ( ! is_array( $postarr ) ) {
			return $maybe_empty;
		}
		if ( empty( $postarr['ID'] ) ) {
			if ( ! $maybe_empty ) {
				self::before_insert();
			}
			return $maybe_empty;
		}
		$post  = self::guarded_post( $postarr['ID'] );
		$owner = $post;
		if ( ! $post ) {
			// get_post( 0 ) is the global post, never the one a write names.
			$post  = (int) $postarr['ID'] > 0 ? get_post( (int) $postarr['ID'] ) : null;
			$owner = self::guarded_revision_owner( $post );
		}
		if ( ! $owner ) {
			return $maybe_empty;
		}
		$changed = array();
		foreach ( self::GUARDED_FIELDS as $field => $name ) {
			if ( array_key_exists( $field, $postarr ) && isset( $post->$field ) && (string) wp_unslash( $postarr[ $field ] ) !== (string) $post->$field ) {
				$changed[ $name ] = $name;
			}
		}
		// An autosave holds staged edits, not undo history: core and Elementor save to the same one again and again (#2325).
		if ( $owner !== $post && wp_is_post_autosave( $post ) ) {
			$changed = array_intersect_key( $changed, array_flip( array( 'type', 'status', 'parent', 'slug' ) ) );
		}
		if ( ! $changed ) {
			return $maybe_empty;
		}
		self::refuse( $owner, ( $owner === $post ? '' : sprintf( 'revision #%d: ', (int) $post->ID ) ) . implode( ', ', $changed ) );
		return true;
	}

	/** Remembers the highest post ID before a post this request creates, while guarding; an insert inside it keeps it. */
	private static function before_insert() {
		global $wpdb;
		$blog = get_current_blog_id();
		if ( ! self::guarding() || ! is_object( $wpdb ) ) {
			return;
		}
		if ( empty( self::$inserting[ $blog ] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one read, before an insert.
			self::$max_id_before[ $blog ] = (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" );
		}
		self::$inserting[ $blog ] = ( self::$inserting[ $blog ] ?? 0 ) + 1;
	}

	/**
	 * wp_insert_post, core's last hook of an insert (add_attachment for an attachment, which returns before it): once the
	 * request's inserts are done, a higher ID is not its own. An insert core gives up on after its empty-content filter (an
	 * invalid date, a database error) keeps the snapshot for the rest of the request, as before #2207.
	 */
	public static function after_insert( $post_id, $post = null, $update = false ) {
		$blog = get_current_blog_id();
		if ( $update || empty( self::$inserting[ $blog ] ) ) {
			return;
		}
		self::$created[ $blog ][ (int) $post_id ] = true;
		if ( 0 === --self::$inserting[ $blog ] ) {
			unset( self::$max_id_before[ $blog ] );
		}
	}

	/** update_post_meta: refused unless it writes the value already there, or is core's edit bookkeeping. */
	public static function guard_meta_update( $check, $post_id, $meta_key, $meta_value ) {
		$post = self::guarded_meta_post( $check, $post_id, $meta_key );
		if ( ! $post ) {
			return $check;
		}
		$current = get_post_meta( (int) $post_id, (string) $meta_key );
		if ( is_array( $current ) && 1 === count( $current ) && self::same_value( $current[0], $meta_value ) ) {
			return null;
		}
		// Core's own write while it updates the page's autosave: a revision has no templates, so core resets it to "default",
		// and update_post_meta() turns that into a write on the published page, which keeps its template.
		if ( '_wp_page_template' === (string) $meta_key && 'default' === $meta_value && ! empty( self::$autosaving[ get_current_blog_id() ][ (int) $post->ID ] ) ) {
			return false;
		}
		return self::refuse_meta( $post, $meta_key );
	}

	/**
	 * Refuses a meta write. Elementor's own write of the animations while it saves is left out without a refusal: the edit
	 * itself was staged, and the published page keeps the animations it has.
	 */
	private static function refuse_meta( $post, $meta_key ) {
		if ( self::ELEMENTOR_ANIMATIONS !== (string) $meta_key || ! doing_action( 'elementor/document/after_save' ) ) {
			self::refuse( $post, 'meta ' . $meta_key );
		}
		return false;
	}

	/** add_post_meta and delete_post_meta always change the post's meta. */
	public static function guard_meta_change( $check, $post_id, $meta_key ) {
		$post = self::guarded_meta_post( $check, $post_id, $meta_key );
		if ( ! $post ) {
			return $check;
		}
		return self::refuse_meta( $post, $meta_key );
	}

	/**
	 * delete_post_meta_by_key() and wp_delete_attachment() delete a key from every post at once: refused while a published
	 * post the guard covers holds it, with that value when one is given.
	 */
	public static function guard_meta_delete( $check, $post_id, $meta_key, $meta_value = '', $delete_all = false ) {
		if ( in_array( (string) $meta_key, self::ELEMENTOR_CACHES, true ) ) {
			return $check;
		}
		if ( $delete_all && null === $check && ! in_array( (string) $meta_key, self::UNGUARDED_META, true ) && self::named_holder( $meta_key, $meta_value ) ) {
			self::$refused[] = sprintf( 'every post (meta %s)', $meta_key );
			return false;
		}
		if ( ! $delete_all && ( in_array( (string) $meta_key, self::TRASH_MARKS, true ) || self::ELEMENTOR_AGENTS_CACHE === (string) $meta_key ) ) {
			return $check;
		}
		return self::guard_meta_change( $check, $post_id, $meta_key );
	}

	/** The guard's answer to each meta call still running, innermost last, per site, post and key: true where it refused. */
	private static $meta_answers = array();

	private static function meta_call( $post_id, $meta_key ) {
		return get_current_blog_id() . '|' . (int) $post_id . '|' . $meta_key;
	}

	private static function note_meta_answer( $check, $post_id, $meta_key, $answer ) {
		self::$meta_answers[ self::meta_call( $post_id, $meta_key ) ][] = null === $check && false === $answer;
		return $answer;
	}

	public static function first_meta_update( $check, $post_id, $meta_key, $meta_value ) {
		$answer = self::keeps_embed( $check, $post_id, $meta_key ) ? false : self::guard_meta_update( $check, $post_id, $meta_key, $meta_value );
		return self::note_meta_answer( $check, $post_id, $meta_key, $answer );
	}

	public static function first_meta_change( $check, $post_id, $meta_key ) {
		return self::note_meta_answer( $check, $post_id, $meta_key, self::guard_meta_change( $check, $post_id, $meta_key ) );
	}

	public static function first_meta_delete( $check, $post_id, $meta_key, $meta_value = '', $delete_all = false ) {
		return self::note_meta_answer( $check, $post_id, $meta_key, self::guard_meta_delete( $check, $post_id, $meta_key, $meta_value, $delete_all ) );
	}

	/** The last filter on each meta call: one the guard refused stays refused, whatever a filter after it answered. */
	public static function keep_meta_refusal( $check, $post_id, $meta_key ) {
		$call = self::meta_call( $post_id, $meta_key );
		if ( empty( self::$meta_answers[ $call ] ) ) {
			return $check;
		}
		$refused = array_pop( self::$meta_answers[ $call ] );
		if ( ! self::$meta_answers[ $call ] ) {
			unset( self::$meta_answers[ $call ] );
		}
		return $refused ? false : $check;
	}

	/** The meta row a by-ID write names, while guarding and before another filter decided; null otherwise. */
	private static function meta_row( $check, $meta_id ) {
		$row = null === $check && self::guarding() ? get_metadata_by_mid( 'post', (int) $meta_id ) : false;
		return is_object( $row ) && isset( $row->post_id, $row->meta_key ) ? $row : null;
	}

	/** update_metadata_by_mid: refused unless it writes the row's own key and value again. A new key changes both keys. */
	public static function first_meta_update_by_mid( $check, $meta_id, $meta_value, $meta_key = false ) {
		$row    = self::meta_row( $check, $meta_id );
		$answer = $check;
		if ( $row ) {
			// Core refuses a key that is neither false nor a string.
			$same_key = false === $meta_key || $meta_key === (string) $row->meta_key;
			$post     = self::guarded_meta_post( $check, $row->post_id, $row->meta_key );
			$key      = (string) $row->meta_key;
			if ( ! $post && ! $same_key && is_string( $meta_key ) ) {
				$post = self::guarded_meta_post( $check, $row->post_id, $meta_key );
				$key  = $meta_key;
			}
			if ( $post && ! ( $same_key && self::same_value( $row->meta_value, $meta_value ) ) ) {
				self::refuse( $post, 'meta ' . $key );
				$answer = false;
			}
		}
		return self::note_meta_answer( $check, 0, 'mid ' . (int) $meta_id, $answer );
	}

	/** delete_metadata_by_mid always changes the post's meta. */
	public static function first_meta_delete_by_mid( $check, $meta_id ) {
		$row    = self::meta_row( $check, $meta_id );
		$post   = $row && ! in_array( (string) $row->meta_key, self::ELEMENTOR_CACHES, true ) ? self::guarded_meta_post( $check, $row->post_id, $row->meta_key ) : null;
		$answer = $check;
		if ( $post ) {
			self::refuse( $post, 'meta ' . $row->meta_key );
			$answer = false;
		}
		return self::note_meta_answer( $check, 0, 'mid ' . (int) $meta_id, $answer );
	}

	public static function keep_meta_refusal_by_mid( $check, $meta_id ) {
		return self::keep_meta_refusal( $check, 0, 'mid ' . (int) $meta_id );
	}

	/** Pods' pre-filter ($args: the object type, the earlier answer, the id, the key, ...): a call the guard refused writes nothing. */
	public static function stop_pods_write( $check, $args ) {
		$args = (array) $args;
		if ( null !== $check || 'post_type' !== ( $args[0] ?? '' ) ) {
			return $check;
		}
		$answers = self::$meta_answers[ self::meta_call( $args[2] ?? 0, (string) ( $args[3] ?? '' ) ) ] ?? array();
		return $answers && end( $answers ) ? false : $check;
	}

	/**
	 * wp_delete_attachment() deletes the file whatever its _thumbnail_id sweep answers, so an image a published post the
	 * guard covers shows as its featured image is refused before the delete starts.
	 */
	public static function guard_featured_image_delete( $check, $post ) {
		if ( null !== $check || ! is_object( $post ) || empty( $post->ID ) ) {
			return $check;
		}
		$holders = self::guarded_holders( '_thumbnail_id', (int) $post->ID, true );
		foreach ( $holders as $holder ) {
			self::refuse( $holder, sprintf( 'featured image #%d', (int) $post->ID ) );
		}
		return $holders ? false : $check;
	}

	/**
	 * The published posts the guard covers that hold $meta_key, with $meta_value when one is given (delete_metadata()'s
	 * match): all of them, or only the first one found.
	 *
	 * @return WP_Post[]
	 */
	private static function guarded_holders( $meta_key, $meta_value, $all ) {
		global $wpdb;
		if ( ! self::guarding() || ! is_object( $wpdb ) ) {
			return array();
		}
		$types = implode( ', ', array_fill( 0, count( self::GUARDED_TYPES ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $types is only the placeholders built above.
		$sql = $wpdb->prepare( "SELECT DISTINCT m.post_id FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_status = 'publish' AND p.post_type IN ($types)", (string) $meta_key, ...self::GUARDED_TYPES );
		if ( '' !== $meta_value && null !== $meta_value && false !== $meta_value ) {
			$sql .= $wpdb->prepare( ' AND m.meta_value = %s', maybe_serialize( $meta_value ) );
		}
		$posts = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above; one read, before a delete.
		foreach ( (array) $wpdb->get_col( $sql ) as $id ) {
			$post = self::guarded_post( (int) $id );
			if ( $post ) {
				$posts[] = $post;
				if ( ! $all ) {
					break;
				}
			}
		}
		return $posts;
	}

	/**
	 * The guarded post a meta write would change, unless another filter already decided, the key is never content, or no
	 * request here names the post: then the write is another plugin's side effect (WooCommerce's stock status after an
	 * order, a rating, a builder's cache), not a change the request asked for (#2174).
	 */
	private static function guarded_meta_post( $check, $post_id, $meta_key ) {
		$post = null === $check && ! in_array( (string) $meta_key, self::UNGUARDED_META, true ) && ! self::embed_cache_write( $meta_key ) && self::named( $post_id ) ? self::guarded_post( $post_id ) : null;
		return $post && in_array( (string) $meta_key, self::ELEMENTOR_CACHES, true ) && self::elementor_writes() ? null : $post;
	}

	/**
	 * Whether one of Elementor's classes made the meta call this filter runs in: the first caller outside this class and
	 * core's own functions. The request's text can't tell: a quoted or JSON-escaped key doesn't read as the key.
	 */
	private static function elementor_writes() {
		$core = array( 'apply_filters', 'call_user_func_array', 'update_metadata', 'add_metadata', 'update_post_meta', 'add_post_meta' );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- reads who called, prints nothing.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			$class = $frame['class'] ?? '';
			if ( __CLASS__ !== $class && 'WP_Hook' !== $class && ( '' !== $class || ! in_array( $frame['function'], $core, true ) ) ) {
				return 0 === strpos( $class, 'Elementor\\' );
			}
		}
		return false;
	}

	/**
	 * Core's own write of an embed's fetched HTML, made while it renders the content, as it does for the answer to a save
	 * (#2331). Visitors are served that HTML, so any other write of it stays guarded.
	 */
	private static function embed_cache_write( $meta_key ) {
		return 0 === strpos( (string) $meta_key, '_oembed_' ) && doing_filter( 'the_content' );
	}

	/**
	 * Whether that write would replace HTML a published post already has. Core fetches an embed again when it renders the
	 * post's autosave or revision, and stores the result on the post itself, a plain link when the provider doesn't answer.
	 * The post keeps what it has, without a refusal: the request didn't ask for this write.
	 */
	private static function keeps_embed( $check, $post_id, $meta_key ) {
		return null === $check && self::embed_cache_write( $meta_key ) && self::named( $post_id ) && ! empty( get_post_meta( (int) $post_id, (string) $meta_key, true ) ) && self::guarded_post( $post_id );
	}

	private static function named( $post_id ) {
		return ! self::$saw_request || ! empty( self::$named[ get_current_blog_id() ][ (int) $post_id ] );
	}

	/** Whether a guarded post holding $meta_key (with $meta_value) is one a request here names. */
	private static function named_holder( $meta_key, $meta_value ) {
		if ( ! self::$saw_request ) {
			return (bool) self::guarded_holders( $meta_key, $meta_value, false );
		}
		foreach ( self::guarded_holders( $meta_key, $meta_value, true ) as $post ) {
			if ( self::named( $post->ID ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * rest_request_before_callbacks, for every request (the outer one, a nested dispatch, each of a batch's): the posts it
	 * names. A read names none: what it writes is a cache (core's oEmbed cache while it renders a post). A WooCommerce batch
	 * names each in its lists, and an ability anywhere in its input. An emulator command names its posts by number, so every
	 * number in it counts: a value can only keep a post guarded, never free one the command names.
	 */
	public static function note_named_posts( $response, $handler, $request ) {
		if ( ! is_object( $request ) || ! method_exists( $request, 'get_params' ) ) {
			return $response;
		}
		self::$saw_request = true;
		if ( method_exists( $request, 'get_method' ) && in_array( strtoupper( (string) $request->get_method() ), array( 'GET', 'HEAD' ), true ) ) {
			return $response;
		}
		$params = (array) $request->get_params();
		$ids    = self::naming_values( $params );
		foreach ( array( 'update', 'delete' ) as $list ) {
			foreach ( isset( $params[ $list ] ) && is_array( $params[ $list ] ) ? $params[ $list ] : array() as $item ) {
				$ids = array_merge( $ids, is_array( $item ) ? self::naming_values( $item ) : ( is_numeric( $item ) ? array( (int) $item ) : array() ) );
			}
		}
		if ( isset( $params['input'] ) ) {
			$ids = array_merge( $ids, is_numeric( $params['input'] ) ? array( (int) $params['input'] ) : self::naming_values( $params['input'], 3 ) );
		}
		if ( method_exists( $request, 'get_route' ) && preg_match( self::CLI_ROUTE, (string) $request->get_route() ) && isset( $params['command'] ) && preg_match_all( '/\b\d+\b/', (string) $params['command'], $m ) ) {
			$ids = array_merge( $ids, array_map( 'intval', $m[0] ) );
		}
		foreach ( $ids as $id ) {
			self::name_post( $id );
		}
		return $response;
	}

	/** A post a request writes, named here by the code that resolved it (the CLI handlers, #2309) or by its params. */
	public static function name_post( $id ) {
		$blog = get_current_blog_id();
		$id   = (int) $id;
		self::$named[ $blog ][ $id ] = true;
		// Core writes a revision's meta to its post, so naming a revision names the post.
		$post = $id > 0 ? get_post( $id ) : null;
		if ( is_object( $post ) && 'revision' === $post->post_type && ! empty( $post->post_parent ) ) {
			self::$named[ $blog ][ (int) $post->post_parent ] = true;
		}
	}

	/** @return int[] the numbers in $set under a naming param, $depth levels deep. */
	private static function naming_values( $set, $depth = 1 ) {
		$ids = array();
		if ( ! is_array( $set ) || $depth < 1 ) {
			return $ids;
		}
		foreach ( $set as $key => $value ) {
			if ( is_array( $value ) ) {
				$ids = array_merge( $ids, self::naming_values( $value, $depth - 1 ) );
				// Under a naming param (ids, post_ids, posts), its numbers and a map's numeric keys name posts too (#2234).
				if ( self::naming_param( $key, true ) ) {
					$is_list = array_values( $value ) === $value;
					foreach ( $value as $item_key => $item ) {
						// A list of objects ({"posts":[{"id":12}]}) names the posts their own params name.
						$ids = array_merge( $ids, is_array( $item ) ? self::naming_values( $item ) : self::named_numbers( $item ) );
						if ( ! $is_list && is_int( $item_key ) ) {
							$ids[] = $item_key;
						}
					}
				}
			} elseif ( self::naming_param( $key, true ) ) {
				$ids = array_merge( $ids, self::named_numbers( $value ) );
			}
		}
		return $ids;
	}

	/**
	 * The posts a value under a naming param names: absint() of a number, as the handlers read -12 as post 12, and each ID
	 * of a list of them ("12,10", as wp_parse_id_list() splits it). Any other string, a date or a transaction ID, names none.
	 */
	private static function named_numbers( $value ) {
		if ( is_numeric( $value ) ) {
			return array( absint( $value ) );
		}
		if ( ! is_string( $value ) || ! preg_match( '/^[\s,]*-?\d+(?:[\s,]+-?\d+)*[\s,]*$/', $value ) ) {
			return array();
		}
		return array_map( 'absint', preg_split( '/[\s,]+/', trim( $value, " \t\n\r\0\x0B," ) ) );
	}

	/** Whether $key names posts: one ending in id, or parent, post, page or product; with $plural, ids, posts, pages, products too. */
	private static function naming_param( $key, $plural ) {
		if ( ! is_string( $key ) ) {
			return false;
		}
		$key = strtolower( $plural ? preg_replace( '/s$/i', '', $key ) : $key );
		return (bool) preg_match( '/id$/', $key ) || in_array( $key, self::NAMING_PARAMS, true );
	}

	private static function same_value( $a, $b ) {
		return is_scalar( $a ) && is_scalar( $b ) ? (string) $a === (string) $b : serialize( $a ) === serialize( $b ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- compares, never stored.
	}

	/**
	 * wp_delete_user() has no filter that can stop it: it deletes the user, then each of their posts (the guard refuses
	 * those one by one, after the user is gone), or reassigns them with direct SQL, past the author check. So the paths
	 * WPVibe deletes users through ask here first, and a user who wrote published content the guard covers is refused (#2175).
	 */
	public static function refuses_user_delete( $user_id ) {
		global $wpdb;
		if ( (int) $user_id < 1 || ! self::guarding() || ! is_object( $wpdb ) ) {
			return false;
		}
		$types = implode( ', ', array_fill( 0, count( self::GUARDED_TYPES ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $types is only the placeholders built above.
		$sql = $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_author = %d AND post_status = 'publish' AND post_type IN ($types) LIMIT 1", (int) $user_id, ...self::GUARDED_TYPES );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above; one read, before a delete.
		$post_id = (int) $wpdb->get_var( $sql );
		// get_post( 0 ) is the global post, never one this user wrote.
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! is_object( $post ) || empty( $post->ID ) ) {
			return false;
		}
		self::$refused[] = sprintf( 'user #%d (author of %s #%d)', (int) $user_id, $post->post_type, (int) $post->ID );
		return true;
	}

	/** DELETE /wp/v2/users/<id> (or me): refused before core runs wp_delete_user, when the user wrote published content. */
	public static function guard_user_delete( $response, $handler, $request ) {
		if ( null !== $response || ! is_object( $request ) || ! method_exists( $request, 'get_method' ) || 'DELETE' !== strtoupper( (string) $request->get_method() ) || ! preg_match( '#^/wp/v2/users/(\d+|me)/?$#i', (string) $request->get_route(), $m ) ) {
			return $response;
		}
		// Core deletes $request['id'], where the query string and the body come before the route's own id; /me is always the caller.
		$named   = method_exists( $request, 'get_param' ) ? $request->get_param( 'id' ) : null;
		$user_id = 'me' === strtolower( $m[1] ) ? get_current_user_id() : (int) ( null !== $named ? $named : $m[1] );
		if ( ! self::refuses_user_delete( $user_id ) ) {
			return $response;
		}
		return new WP_Error( 'wpvibe_ask_published_user_delete', __( 'Refused before it ran.', 'vibe-ai' ), array( 'status' => 403 ) );
	}

	public static function guard_trash( $check, $post ) {
		return self::guard_removal( $check, $post, 'trash' );
	}

	public static function guard_delete( $check, $post ) {
		return self::guard_removal( $check, $post, 'delete' );
	}

	/**
	 * A revision is its post's undo history (#2310, #2325): the published post the guard covers that $post is a revision of,
	 * unless this request made it (content edit's copy of a layout, taken back when the guard refuses the write).
	 */
	private static function guarded_revision_owner( $post ) {
		if ( ! is_object( $post ) || 'revision' !== ( $post->post_type ?? '' ) || empty( $post->post_parent ) || ! empty( self::$created[ get_current_blog_id() ][ (int) $post->ID ] ) ) {
			return null;
		}
		return self::guarded_post( $post->post_parent );
	}

	/**
	 * The revisions core is about to trim to the site's limit after saving a new one: none for a post the guard covers, so
	 * its undo history stays and the trim is not refused as a delete the request asked for (#2326). The next revision saved
	 * outside WPVibe trims them. Core has the filter since WordPress 6.2; before that the trim is still refused.
	 */
	public static function keep_revisions( $revisions, $post_id ) {
		return self::guarded_post( $post_id ) ? array() : $revisions;
	}

	private static function guard_removal( $check, $post, $what ) {
		$guarded = null === $check && is_object( $post ) ? self::guarded_post( $post->ID ) : null;
		if ( ! $guarded && null === $check ) {
			$guarded = self::guarded_revision_owner( $post );
			$what   .= $guarded ? sprintf( ' revision #%d', (int) $post->ID ) : '';
		}
		if ( ! $guarded ) {
			return $check;
		}
		self::refuse( $guarded, $what );
		return false;
	}

	/**
	 * A request the guard refused anything in answers with one error naming the setting. What its handler answered stays
	 * in the error's data as result, since the rest of the request may have gone through (a draft in a bulk update, an
	 * undo_revision_id). Only the outermost request answers: a nested dispatch's refusals are the outer request's.
	 */
	public static function refusal_answer( $response, $handler = null, $request = null ) {
		if ( null !== self::$outer_request && $request !== self::$outer_request ) {
			return $response;
		}
		self::$outer_request = null;
		return self::take_refusal( $response );
	}

	/**
	 * $response wrapped in the error that names the setting when the guard refused anything since the last answer, else
	 * $response. Also for a detached run, whose outcome goes to its receipt rather than a REST answer (#2232).
	 */
	public static function take_refusal( $response ) {
		if ( ! self::$refused ) {
			return $response;
		}
		$refused       = array_values( array_unique( self::$refused ) );
		self::$refused = array();
		if ( is_wp_error( $response ) ) {
			$result = array( 'code' => $response->get_error_code(), 'message' => $response->get_error_message() );
		} elseif ( is_object( $response ) && method_exists( $response, 'get_data' ) ) {
			$result = $response->get_data();
		} else {
			$result = $response;
		}
		return new WP_Error(
			self::OPTION,
			sprintf(
				/* translators: %s: what was refused, such as "page #12 (content, title)". */
				__( 'WPVibe did not change published content: "Ask before changing published content" is on for this site. Refused: %s. A site administrator can turn the setting off on the WPVibe page in wp-admin.', 'vibe-ai' ),
				implode( '; ', $refused )
			),
			array( 'status' => 403, 'setting' => self::OPTION, 'refused' => $refused, 'result' => $result )
		);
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

	/** Reported beside X-WPVibe-Bypass-Approvals, to the same requests, so the Worker learns the state from the calls it already makes. */
	public static function emit_header( $response ) {
		if ( is_object( $response ) && method_exists( $response, 'header' ) && WPVibe_Approval_Bypass::reports_approval_headers() ) {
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
				<p><?php esc_html_e( 'When this is on, WPVibe can\'t change a published post, page or product (its content, title, status, date, slug, parent, order, author, custom fields, moving it to the trash or deleting it): it stops and says this setting is on. Drafts and new posts are not affected. Not covered yet: categories, tags and other terms; synced patterns, templates and template parts, and navigation menus; page builder library items such as Elementor Theme Builder headers and footers; the media library, except that deleting a published post\'s featured image is stopped; which posts are sticky; and activating a plugin or switching the theme. Only you can turn this on or off, here.', 'vibe-ai' ); ?></p>
				<button type="submit" class="wpvibe-btn wpvibe-btn--secondary"><?php esc_html_e( 'Save', 'vibe-ai' ); ?></button>
			</form>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}

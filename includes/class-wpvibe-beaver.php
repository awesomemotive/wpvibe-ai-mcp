<?php
/**
 * Beaver Builder REST endpoints.
 *
 * BB stores a layout as postmeta `_fl_builder_data`: a map of node_id => stdClass
 * (row -> column-group -> column -> module). No generic write path can produce
 * that object format (JSON meta writes store associative arrays, which BB's
 * clean_layout_data() drops, rendering an empty page), and BB exposes no layout
 * REST API of its own — so this endpoint is the only way an AI caller can build
 * a BB layout.
 *
 * The layout write is composed from FLBuilderModel's own methods rather than raw
 * update_post_meta, so we follow BB's serialize/slash/normalize pipeline instead
 * of freezing to today's meta format:
 *   verify_settings (kses gate) -> update_layout_data(draft) -> save_layout(publish)
 *
 * Callbacks gate on BB being active and return not_supported (404) otherwise.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPVibe_Beaver {

	private static $instance = null;

	private $created_id = 0;

	private $merging = false;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		$ns = 'wpvibe/v1';

		register_rest_route( $ns, '/beaver/save-page', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'save_page' ),
			'permission_callback' => array( $this, 'can_save_page' ),
			'args'                => array(
				'id'                   => array( 'type' => 'integer', 'required' => false, 'sanitize_callback' => 'absint' ),
				'title'                => array( 'type' => 'string',  'required' => false, 'sanitize_callback' => 'sanitize_text_field' ),
				'post_type'            => array( 'type' => 'string',  'default'  => 'page', 'sanitize_callback' => 'sanitize_key' ),
				'status'               => array( 'type' => 'string',  'default'  => 'publish', 'sanitize_callback' => 'sanitize_key' ),
				'data'                 => array( 'type' => 'object',  'required' => true ),
				'theme_layout_type'    => array( 'type' => 'string',  'required' => false, 'sanitize_callback' => 'sanitize_key' ),
				'theme_layout_locations' => array( 'type' => 'array', 'required' => false ),
				'theme_layout_settings' => array( 'type' => 'object', 'required' => false ),
			),
		) );

		// Its own route, so a plugin that predates it answers 404 instead of saving a partial tree as the whole layout.
		register_rest_route( $ns, '/beaver/merge-page', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'merge_page' ),
			'permission_callback' => array( $this, 'can_merge_page' ),
			'args'                => array(
				'id'     => array( 'type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint' ),
				'title'  => array( 'type' => 'string',  'required' => false, 'sanitize_callback' => 'sanitize_text_field' ),
				'status' => array( 'type' => 'string',  'required' => false, 'sanitize_callback' => 'sanitize_key' ),
				'data'   => array( 'type' => 'object',  'default'  => array() ),
				'delete' => array( 'type' => 'array',   'default'  => array(), 'items' => array( 'type' => 'string' ) ),
			),
		) );

		register_rest_route( $ns, '/beaver/restore-revision', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'restore_revision' ),
			'permission_callback' => array( $this, 'can_restore_revision' ),
			'args'                => array(
				'id'          => array( 'type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint' ),
				'revision_id' => array( 'type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint' ),
			),
		) );

		register_rest_route( $ns, '/beaver/get-page', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_page' ),
			'permission_callback' => array( $this, 'can_read_page' ),
			'args'                => array(
				'id' => array( 'type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint' ),
			),
		) );

		register_rest_route( $ns, '/beaver/modules', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'list_modules' ),
			'permission_callback' => array( $this, 'can_edit_posts' ),
			'args'                => array(),
		) );

		register_rest_route( $ns, '/beaver/schema', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_schema' ),
			'permission_callback' => array( $this, 'can_edit_posts' ),
			'args'                => array(
				'slug' => array( 'type' => 'string', 'required' => false, 'sanitize_callback' => 'sanitize_key' ),
			),
		) );
	}

	public function can_edit_posts() {
		return current_user_can( 'edit_posts' ) ? true : new WP_Error(
			'wpvibe_missing_capability',
			__( 'This action requires the WordPress capability "edit_posts", which the connected account does not have. Administrators have it by default; reconnect with an account that has this capability for full access.', 'vibe-ai' ),
			WPVibe_Error_Contract::data( 'capability_role', false, array( 'status' => rest_authorization_required_code(), 'capability' => 'edit_posts' ) )
		);
	}

	/**
	 * The save routes check the post they write in their permission_callback, not only edit_posts (WordPress.org review
	 * 11-17, #1624): edit_post on an existing post plus the publish capability when the save publishes; on a new post,
	 * the post type's create and publish capabilities. The handler checks the same again before it writes.
	 */
	public function can_save_page( $request ) {
		$base = $this->can_edit_posts();
		if ( true !== $base ) {
			return $base;
		}
		$id     = (int) $request->get_param( 'id' );
		$status = (string) $request->get_param( 'status' );
		$status = '' !== $status ? $status : 'publish';
		if ( $id ) {
			$post = get_post( $id );
			return $post ? $this->check_post_caps( $post->post_type, 'update', $id, $status ) : self::post_not_found( $id );
		}
		$post_type = (string) $request->get_param( 'post_type' );
		return $this->check_post_caps( '' !== $post_type ? $post_type : 'page', 'create', null, $status );
	}

	/** merge-page edits an existing post, keeping it published when it is unless the request sets a status, as do_save_page() does. */
	public function can_merge_page( $request ) {
		$base = $this->can_edit_posts();
		if ( true !== $base ) {
			return $base;
		}
		$id   = (int) $request->get_param( 'id' );
		$post = $id ? get_post( $id ) : null;
		if ( ! $post ) {
			return self::post_not_found( $id );
		}
		$status = (string) $request->get_param( 'status' );
		$status = '' !== $status ? $status : ( 'publish' === $post->post_status ? 'publish' : 'draft' );
		return $this->check_post_caps( $post->post_type, 'update', $id, $status );
	}

	/** restore-revision writes the post's layout, keeping its status: edit_post, and the publish capability on a published post. */
	public function can_restore_revision( $request ) {
		$base = $this->can_edit_posts();
		if ( true !== $base ) {
			return $base;
		}
		$id   = (int) $request->get_param( 'id' );
		$post = $id ? get_post( $id ) : null;
		return $post ? $this->check_post_caps( $post->post_type, 'update', $id, $post->post_status ) : self::post_not_found( $id );
	}

	/** get-page reads one post's layout: edit_post on it. */
	public function can_read_page( $request ) {
		$base = $this->can_edit_posts();
		if ( true !== $base ) {
			return $base;
		}
		$id   = (int) $request->get_param( 'id' );
		$post = $id ? get_post( $id ) : null;
		return $post ? $this->check_post_caps( $post->post_type, 'update', $id ) : self::post_not_found( $id );
	}

	private static function post_not_found( $id ) {
		/* translators: %d: post ID */
		return new WP_Error( 'not_found', sprintf( __( 'Post #%d does not exist on this site.', 'vibe-ai' ), (int) $id ), WPVibe_Error_Contract::data( 'not_found', false, array( 'status' => 404 ) ) );
	}

	// ------------------------------------------------------------------
	// save-page
	// ------------------------------------------------------------------

	public function save_page( WP_REST_Request $request ) {
		add_filter( 'wp_php_error_message', array( $this, 'fatal_detail' ), 10, 2 );
		$this->created_id = 0;
		try {
			return $this->do_save_page( $request );
		} catch ( \Throwable $e ) {
			if ( $this->created_id > 0 ) {
				wp_delete_post( $this->created_id, true );
			}
			return new WP_Error( 'beaver_save_fatal', sprintf(
				/* translators: %s: error detail or a generic note */
				__( 'The save stopped with a PHP error: %s', 'vibe-ai' ),
				$this->error_detail( $e )
			), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
		} finally {
			remove_filter( 'wp_php_error_message', array( $this, 'fatal_detail' ), 10 );
		}
	}

	public function merge_page( WP_REST_Request $request ) {
		$this->merging = true;
		try {
			return $this->save_page( $request );
		} finally {
			$this->merging = false;
		}
	}

	private function error_detail( \Throwable $e ) {
		$where = WPVibe_Error_Contract::php_error_location( $e->getMessage(), $e->getFile(), $e->getLine(), $e->getTrace() );
		return '' !== $where ? $where : __( 'details are shown to administrators only', 'vibe-ai' );
	}

	// An uncatchable fatal (memory, time limit) during a save: administrators get the cause in the REST error body.
	public function fatal_detail( $message, $error ) {
		return WPVibe_Error_Contract::fatal_message( $message, $error, 'Beaver save fatal' );
	}

	private function do_save_page( WP_REST_Request $request ) {
		$check = $this->fl_builder_check();
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$post_type = $request->get_param( 'post_type' );
		$status    = $request->get_param( 'status' );
		$id        = $request->get_param( 'id' );
		$data      = $request->get_param( 'data' );
		$merge     = $this->merging;
		$delete    = $merge ? array_values( array_unique( array_map( 'strval', (array) $request->get_param( 'delete' ) ) ) ) : array();

		if ( ! $merge && ( (bool) $request->get_param( 'merge' ) || ! empty( $request->get_param( 'delete' ) ) ) ) {
			return new WP_Error( 'invalid_input', __( 'save-page replaces the whole layout and takes no `merge` or `delete`. To change only some nodes, send them to POST /wpvibe/v1/beaver/merge-page (WPVibe plugin 1.21.1 or later). Nothing was saved.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
		}
		if ( $merge ) {
			$post = $id ? get_post( $id ) : null;
			if ( ! $post ) {
				return new WP_Error( 'invalid_input', __( 'merge-page edits an existing page: send the `id` of a page that has a Beaver Builder layout.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'not_found', false, array( 'status' => 404 ) ) );
			}
			$post_type = $post->post_type;
			$status    = $status ? $status : ( 'publish' === $post->post_status ? 'publish' : 'draft' );
		}
		if ( ! is_array( $data ) || ( empty( $data ) && ! $delete ) ) {
			return new WP_Error( 'invalid_input', __( 'The `data` node map is required and must be an object.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
		}
		$code_post = WPVibe_Code_Snippet::code_post_write_error( $post_type, (int) $id );
		if ( $code_post ) {
			return $code_post;
		}

		// post_type says what the caller thinks the id is. A revision's is an undo copy (undo_revision_id): saved over, the page
		// could no longer be put back, and the page itself would not change (#2339).
		$target = $id ? get_post( $id ) : null;
		if ( $target && 'revision' === $target->post_type ) {
			return new WP_Error( 'invalid_input', sprintf(
				/* translators: 1: revision ID, 2: post ID */
				__( 'Post #%1$d is a revision of post #%2$d, a saved copy of it, so nothing was saved. To change the page, send its own ID, %2$d. An undo copy (undo_revision_id) is put back with POST /wpvibe/v1/beaver/restore-revision.', 'vibe-ai' ),
				$id,
				$target->post_parent
			), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
		}

		// BB only renders layouts for post types enabled in its settings; writing to
		// a disabled type "succeeds" but renders a blank page. Fail loudly instead.
		$enabled = FLBuilderModel::get_post_types();
		if ( ! in_array( $post_type, $enabled, true ) ) {
			return new WP_Error( 'beaver_post_type_disabled', sprintf(
				/* translators: 1: post type slug 2: comma-separated enabled types */
				__( 'Beaver Builder is not enabled for the "%1$s" post type, so a layout saved to it would not render. Enable it under Beaver Builder → Settings → Post Types, or target one of: %2$s.', 'vibe-ai' ),
				$post_type,
				implode( ', ', $enabled )
			), WPVibe_Error_Contract::data( 'not_supported', false, array( 'status' => 400 ) ) );
		}

		$action    = $id ? 'update' : 'create';
		$caps      = $this->check_post_caps( $post_type, $action, $id, $status );
		if ( is_wp_error( $caps ) ) {
			return $caps;
		}

		// get-page masks secret settings; a mask sent back would be stored over the secret (#2399).
		if ( WPVibe_CLI::holds_secret_mask( $data ) ) {
			return new WP_Error( 'secret_masked', __( 'Nothing was saved: `data` contains "[wpvibe-masked: ...]", the placeholder WPVibe shows in place of a password, API key or token, and saving it would replace the real value. Use POST /wpvibe/v1/beaver/merge-page and leave that setting out: it keeps the stored value. If the secret is inside a list or group you need to change, the user changes that setting in the Beaver Builder editor.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'security_gate', false, array( 'status' => 403 ) ) );
		}

		// Security gate: replicate BB's own save_settings() kses behavior. Users
		// without unfiltered_html get every node's settings verified; a save that
		// would introduce unsafe HTML is rejected rather than sanitized silently,
		// because the html module renders its `html` setting with a raw echo.
		// (The code-field strip runs below, on the decoded object tree.)
		$restricted = ! $this->user_has_unfiltered_html();
		if ( $restricted ) {
			$unsafe = $this->find_unsafe_node( $data );
			if ( null !== $unsafe ) {
				return new WP_Error( 'forbidden_html', sprintf(
					/* translators: %s: node id */
					__( 'Node %s contains HTML your account is not permitted to save (missing the unfiltered_html capability). Remove scripts/unsafe markup, or have an administrator save it.', 'vibe-ai' ),
					$unsafe
				), WPVibe_Error_Contract::data( 'capability_role', false, array( 'status' => 403 ) ) );
			}
		}

		// BB's native shape is stdClass ONLY at the node and settings levels;
		// compound fields inside settings (typography, border, radius, repeaters)
		// must stay associative arrays or BB's CSS generator fatals on
		// "Cannot use object of type stdClass as array". So: decode fully
		// associative, then objectify exactly the two levels BB expects
		// (component_objects adds a global component's).
		$json  = wp_json_encode( $data );
		$draft = json_decode( $json, true );
		if ( ! is_array( $draft ) || JSON_ERROR_NONE !== json_last_error() ) {
			return new WP_Error( 'invalid_input', __( 'The `data` node map is not valid JSON.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
		}
		foreach ( $draft as $key => $node ) {
			// A null, false or string node replaces the stored one and Beaver then drops it, with its children.
			if ( ! is_array( $node ) ) {
				return new WP_Error( 'invalid_input', sprintf(
					/* translators: %s: node id */
					__( 'Node %s in `data` must be an object of node keys (for an edit, only the keys that change). To remove a node, list its id in `delete`. Nothing was saved.', 'vibe-ai' ),
					$key
				), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
			}
			$obj           = (object) $node;
			$obj->settings = (object) ( is_array( $node['settings'] ?? null ) ? $node['settings'] : array() );
			$draft[ $key ] = $obj;
		}
		// A merge can also carry a Themer layout's type, locations and settings (apply_theme_layout_meta), which are not a module's.
		$themer  = null !== ( $request->get_param( 'theme_layout_type' ) ?? $request->get_param( 'theme_layout_locations' ) ?? $request->get_param( 'theme_layout_settings' ) );
		$limited = $this->user_access_error( $merge && ! $themer ? (int) $id : 0, $draft, $delete );
		if ( $limited ) {
			return $limited;
		}
		$warnings = array();

		// Strip executable code fields (bb_js_code/code/js/css) for users without
		// unfiltered_html: they render as live front-end JS/CSS (stored-XSS vector).
		// Runs on the decoded object tree because $data arrives as associative arrays.
		if ( $restricted ) {
			$this->strip_code_fields( $draft, $warnings );
		}

		$deleted = array();
		$sent    = null;
		$added   = array();
		if ( $merge ) {
			$sent  = array_map( 'strval', array_keys( $draft ) );
			$draft = $this->merge_layout( (int) $id, $draft, $delete, $deleted, $post_type, $added );
			if ( is_wp_error( $draft ) ) {
				return $draft;
			}
		}

		// A typo'd module slug or dangling parent id saves cleanly through BB's
		// pipeline and then renders as silent blank space — fail loudly instead.
		$valid = $this->validate_tree( $draft, $warnings, $post_type, $sent, $added );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		// Before the title change below, so the copy is the page as it was.
		$undo_id    = $id ? $this->snapshot_layout( get_post( $id ), $warnings ) : null;
		$before     = $id ? self::page_state( $id ) : null;
		$created_id = 0;
		if ( ! $id ) {
			$id = wp_insert_post( array(
				'post_type'   => $post_type,
				'post_status' => 'draft',
				'post_title'  => $request->get_param( 'title' ) ?: __( 'Untitled', 'vibe-ai' ),
			), true );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			$created_id       = $id;
			$this->created_id = $id;
		} elseif ( $request->get_param( 'title' ) ) {
			wp_update_post( WPVibe_Content_Ops::keep_page_template( array( 'ID' => $id, 'post_title' => $request->get_param( 'title' ) ) ) );
		}

		$result = $this->write_layout( $id, $draft, $status, $created_id, $before );
		if ( is_wp_error( $result ) ) {
			return self::with_undo_id( $result, $undo_id );
		}

		// Themer layout metadata (fl-theme-layout CPT reuses _fl_builder_data).
		if ( 'fl-theme-layout' === $post_type ) {
			$this->apply_theme_layout_meta( $id, $request, $warnings );
		}

		$response = array(
			'id'       => $id,
			'url'      => get_permalink( $id ),
			'edit_url' => admin_url( 'post.php?post=' . $id . '&action=edit' ),
			'warnings' => $warnings,
		);
		if ( $merge ) {
			$response['merged']  = true;
			$response['deleted'] = $deleted;
		}
		return rest_ensure_response( self::with_undo_result( $response, $undo_id ) );
	}

	/** Beaver's layout and its settings, published and draft: WordPress revisions carry none of them. */
	const LAYOUT_KEYS = array( '_fl_builder_data', '_fl_builder_data_settings', '_fl_builder_draft', '_fl_builder_draft_settings' );
	/** A Themer layout's type, locations and settings, which save-page can change with the layout. */
	const THEMER_KEYS = array( '_fl_theme_layout_type', '_fl_theme_builder_locations', '_fl_theme_layout_settings' );

	/**
	 * Before a save overwrites a Beaver layout (#1293): keep the post as a revision holding a copy of its layout, which
	 * restore-revision puts back. The revision id, or null: none when there is no layout to keep, and a warning when
	 * revisions are off for the post. As Bricks' save does (#1672).
	 */
	private function snapshot_layout( $post, array &$warnings ) {
		if ( ! $post || ! $this->holds_layout( $post->ID ) ) {
			return null;
		}
		$revision_id = WPVibe_Revision_Guard::snapshot( $post, 'fl-theme-layout' === $post->post_type ? array_merge( self::LAYOUT_KEYS, self::THEMER_KEYS ) : self::LAYOUT_KEYS );
		if ( ! $revision_id || ! $this->holds_layout( $revision_id ) ) {
			$warnings[] = __( 'WordPress kept no copy of this layout as it was before the save (revisions are off for this post type, or WordPress refused the revision or its layout), so this save cannot be undone with beaver/restore-revision.', 'vibe-ai' );
			return null;
		}
		return $revision_id;
	}

	private function holds_layout( $post_id ) {
		foreach ( array( '_fl_builder_data', '_fl_builder_draft' ) as $key ) {
			$value = get_post_meta( $post_id, $key, true );
			if ( ! empty( $value ) && is_array( $value ) ) {
				return true;
			}
		}
		return false;
	}

	/** An error after the snapshot still hands back the way to undo what was written before it. */
	private static function with_undo_id( $error, $undo_id ) {
		// A revision limit of 1 can already have pruned the copy by the time the save fails.
		if ( $undo_id && get_post( $undo_id ) ) {
			$data = $error->get_error_data();
			$error->add_data( array_merge( is_array( $data ) ? $data : array(), array( 'undo_revision_id' => (int) $undo_id ) ) );
		}
		return $error;
	}

	private static function with_undo_result( array $out, $undo_id ) {
		// A low revision limit can prune the copy as soon as the save's own revision lands.
		if ( $undo_id && get_post( $undo_id ) ) {
			$out['undo_revision_id'] = (int) $undo_id;
		} elseif ( $undo_id ) {
			$out['warnings'][] = __( 'The copy of this layout from before the save was removed by the site\'s revision limit, so this save cannot be undone with beaver/restore-revision.', 'vibe-ai' );
		}
		return $out;
	}

	public function restore_revision( WP_REST_Request $request ) {
		$result = $this->do_restore( (int) $request->get_param( 'id' ), (int) $request->get_param( 'revision_id' ) );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	/**
	 * Puts back the layout a revision holds, through the same gate and write as save-page: Beaver's kses check and the
	 * code-field strip for an account without unfiltered_html, then save_layout. The layout it replaces is kept as a
	 * revision too, so a restore can be undone.
	 */
	public function do_restore( $id, $revision_id ) {
		$check = $this->fl_builder_check();
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$post = get_post( $id );
		if ( ! $post ) {
			return self::post_not_found( $id );
		}
		$code_post = WPVibe_Code_Snippet::code_post_write_error( $post->post_type, $id );
		if ( $code_post ) {
			return $code_post;
		}
		$caps = $this->check_post_caps( $post->post_type, 'update', $id, $post->post_status );
		if ( is_wp_error( $caps ) ) {
			return $caps;
		}
		$limited = $this->user_access_error();
		if ( $limited ) {
			return $limited;
		}
		$revision = get_post( $revision_id );
		// An autosave is the editor's unsaved draft, not a version of the page.
		if ( ! $revision || 'revision' !== $revision->post_type || (int) $revision->post_parent !== (int) $id || wp_is_post_autosave( $revision ) ) {
			/* translators: 1: revision ID, 2: post ID */
			return new WP_Error( 'revision_not_found', sprintf( __( 'Revision %1$d is not a revision of post %2$d.', 'vibe-ai' ), $revision_id, $id ), WPVibe_Error_Contract::data( 'not_found', false, array( 'status' => 404 ) ) );
		}
		$layout = get_post_meta( $revision_id, '_fl_builder_data', true );
		if ( empty( $layout ) || ! is_array( $layout ) ) {
			$layout = get_post_meta( $revision_id, '_fl_builder_draft', true );
		}
		if ( empty( $layout ) || ! is_array( $layout ) ) {
			/* translators: %d: revision ID */
			return new WP_Error( 'no_beaver_data', sprintf( __( 'Revision %d holds no Beaver Builder layout, so it cannot restore the page. Nothing was changed.', 'vibe-ai' ), $revision_id ), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
		}
		// A copy: the code-field strip changes nodes in place, and the revision keeps what it holds.
		$draft = unserialize( serialize( $layout ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- a deep copy of our own stored meta.
		$warnings = array();
		if ( ! $this->user_has_unfiltered_html() ) {
			$unsafe = $this->find_unsafe_node( $draft );
			if ( null !== $unsafe ) {
				return new WP_Error( 'forbidden_html', sprintf(
					/* translators: %s: node id */
					__( 'Node %s contains HTML your account is not permitted to save (missing the unfiltered_html capability). Remove scripts/unsafe markup, or have an administrator save it.', 'vibe-ai' ),
					$unsafe
				), WPVibe_Error_Contract::data( 'capability_role', false, array( 'status' => 403 ) ) );
			}
			$this->strip_code_fields( $draft, $warnings );
		}
		// Read before the snapshot and save below, which can let the site's revision limit prune this revision.
		$may_save_code = $this->user_has_unfiltered_html();
		$rest          = array();
		if ( $may_save_code ) {
			foreach ( array_merge( array( '_fl_builder_draft', '_fl_builder_data_settings', '_fl_builder_draft_settings' ), 'fl-theme-layout' === $post->post_type ? self::THEMER_KEYS : array() ) as $key ) {
				$rest[ $key ] = get_post_meta( $revision_id, $key, true );
			}
		}
		$undo_id = $this->snapshot_layout( $post, $warnings );
		$result  = $this->write_layout( $id, $draft, $post->post_status, 0, self::page_state( $id ) );
		if ( is_wp_error( $result ) ) {
			return self::with_undo_id( $result, $undo_id );
		}
		// The rest of the page as it was: its unpublished editor draft, its layout settings, and a Themer layout's type,
		// locations and settings, which save_layout or the save replaced. They can hold custom JS and CSS unchecked by the
		// gate above, so only for an account that may save code; anyone else gets the published layout back alone.
		if ( $may_save_code ) {
			foreach ( $rest as $key => $value ) {
				if ( '' !== $value && array() !== $value ) {
					if ( '_fl_builder_draft' === $key && is_array( $value ) ) {
						self::layout_objects( $value );
					}
					WPVibe_Revision_Guard::put_meta( $id, $key, $value );
				}
			}
		} else {
			$warnings[] = __( 'The published layout was restored. Its unpublished draft and layout settings (which can hold custom CSS and JS) were left as they are, because the connected account lacks the capability to save code.', 'vibe-ai' );
		}
		return self::with_undo_result( array(
			'id'                   => $id,
			'restored_revision_id' => (int) $revision_id,
			'url'                  => get_permalink( $id ),
			'edit_url'             => admin_url( 'post.php?post=' . $id . '&action=edit' ),
			'warnings'             => $warnings,
		), $undo_id );
	}

	/** The saved layout with the sent nodes laid over it (settings merge by key) and `delete` removed with descendants. */
	private function merge_layout( $id, array $draft, array $delete, array &$deleted, $post_type, array &$added ) {
		$base = FLBuilderModel::get_layout_data( 'published', $id );
		if ( empty( $base ) || ! is_array( $base ) ) {
			return new WP_Error( 'invalid_input', sprintf(
				/* translators: %d: post id */
				__( 'Page %d has no saved Beaver Builder layout to merge into. Send the whole layout to POST /wpvibe/v1/beaver/save-page.', 'vibe-ai' ),
				$id
			), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
		}
		// Beaver clones each node but shares the cached settings object, so both are copied.
		$merged = array();
		foreach ( $base as $node_id => $node ) {
			if ( is_object( $node ) ) {
				$node           = clone $node;
				$node->settings = isset( $node->settings ) && is_object( $node->settings ) ? clone $node->settings : new stdClass();
			}
			$merged[ (string) $node_id ] = $node;
		}

		foreach ( $delete as $node_id ) {
			if ( ! isset( $merged[ $node_id ] ) ) {
				return new WP_Error( 'invalid_input', sprintf(
					/* translators: %s: node id */
					__( 'Node %s is not in this page\'s layout, so it cannot be deleted. Nothing was saved.', 'vibe-ai' ),
					$node_id
				), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
			}
		}
		$removed = array_fill_keys( $delete, true );
		do {
			$found = false;
			foreach ( $merged as $node_id => $node ) {
				// A sent parent wins, so a node moved out of a deleted subtree stays.
				$sent   = $draft[ $node_id ] ?? null;
				$from   = is_object( $sent ) && property_exists( $sent, 'parent' ) ? $sent : $node;
				$parent = is_object( $from ) ? (string) ( $from->parent ?? '' ) : '';
				if ( ! isset( $removed[ $node_id ] ) && '' !== $parent && isset( $removed[ $parent ] ) ) {
					$removed[ $node_id ] = true;
					$found               = true;
				}
			}
		} while ( $found );
		foreach ( array_keys( $draft ) as $node_id ) {
			if ( isset( $removed[ (string) $node_id ] ) ) {
				return new WP_Error( 'invalid_input', sprintf(
					/* translators: %s: node id */
					__( 'Node %s is in `data` and is also deleted (itself or through a parent in `delete`). Send it in one of the two. Nothing was saved.', 'vibe-ai' ),
					$node_id
				), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
			}
		}
		$merged  = array_diff_key( $merged, $removed );
		$deleted = array_map( 'strval', array_keys( $removed ) );

		foreach ( $draft as $node_id => $node ) {
			$into = $merged[ (string) $node_id ] ?? null;
			if ( ! is_object( $into ) || ! is_object( $node ) ) {
				$merged[ (string) $node_id ] = $node;
				$added[]                     = (string) $node_id;
				continue;
			}
			$was_placed = ! in_array( $into->parent ?? null, array( null, '' ), true );
			foreach ( get_object_vars( $node ) as $key => $value ) {
				if ( 'settings' !== $key ) {
					$into->$key = $value;
				}
			}
			if ( isset( $node->settings->dynamic_node_settings ) && ! $this->user_has_unfiltered_html() ) {
				self::component_objects( $into );
				self::keep_override_code( $into->settings, $node->settings );
			}
			foreach ( get_object_vars( $node->settings ) as $key => $value ) {
				$into->settings->$key = $value;
			}
			if ( $was_placed && in_array( $into->parent ?? null, array( null, '' ), true ) && ! $this->can_be_root( $into, $post_type ) ) {
				return new WP_Error( 'invalid_input', sprintf(
					/* translators: %s: node id */
					__( 'Node %s cannot sit at the top level of the layout: only rows and container modules (such as Box) can. To move it, send another parent id; to remove it, list it in `delete`. Nothing was saved.', 'vibe-ai' ),
					$node_id
				), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
			}
		}
		return $merged;
	}

	/**
	 * A global component's settings that Beaver reads as objects, put back after JSON made them arrays (#2438): the
	 * overrides a page keeps in dynamic_node_settings, with each entry of its `root` and `child`, and a component's own
	 * dynamic_fields. The settings inside an entry stay arrays, as on a node, except the items of a list such as a button
	 * group's buttons: Beaver rebuilds a node's own, but lays the overrides over them as stored. True when something changed.
	 */
	private static function component_objects( $node ) {
		$settings = $node->settings;
		$changed  = false;
		$inside   = null;
		if ( is_array( $settings->dynamic_fields ?? null ) ) {
			$settings->dynamic_fields = (object) $settings->dynamic_fields;
			$changed                  = true;
		}
		$stored = $settings->dynamic_node_settings ?? null;
		if ( ! is_array( $stored ) && ! is_object( $stored ) ) {
			return $changed;
		}
		$dynamic = (object) (array) $stored;
		foreach ( array( 'root', 'child' ) as $scope ) {
			if ( ! is_array( $dynamic->$scope ?? null ) && ! is_object( $dynamic->$scope ?? null ) ) {
				continue;
			}
			$entries = array();
			foreach ( (array) $dynamic->$scope as $node_id => $entry ) {
				if ( is_array( $entry ) || is_object( $entry ) ) {
					$entry = (object) (array) $entry;
					if ( array_filter( (array) $entry, 'is_array' ) ) {
						if ( 'child' === $scope && null === $inside ) {
							$inside = self::component_nodes( $node );
						}
						self::list_item_objects( 'root' === $scope ? $node : ( $inside[ $node_id ] ?? null ), $entry );
					}
				}
				$entries[ $node_id ] = $entry;
			}
			$dynamic->$scope = (object) $entries;
		}
		// An array never equals an object, at any depth.
		if ( $dynamic == $stored ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- compares objects by value.
			return $changed;
		}
		$settings->dynamic_node_settings = $dynamic;
		return true;
	}

	/** The nodes of a component's template, and of the components inside it: a child override is keyed by their ids. */
	private static function component_nodes( $node ) {
		$nodes = array();
		$seen  = array();
		$queue = array( $node );
		while ( $queue ) {
			$template = (int) FLBuilderModel::is_node_global( array_shift( $queue ) );
			if ( ! $template || isset( $seen[ $template ] ) ) {
				continue;
			}
			$seen[ $template ] = true;
			foreach ( FLBuilderModel::get_layout_data( 'published', $template ) as $id => $inner ) {
				if ( is_object( $inner ) ) {
					$nodes[ $id ] = $inner;
					$queue[]      = $inner;
				}
			}
		}
		return $nodes;
	}

	/** The nested forms among $node's fields, made objects in $entry as Beaver's merge_nested_form_defaults() does on a node. */
	private static function list_item_objects( $node, $entry ) {
		$type = is_object( $node ) ? ( $node->type ?? '' ) : '';
		if ( 'module' === $type ) {
			$module = FLBuilderModel::$modules[ (string) ( $node->settings->type ?? '' ) ] ?? null;
			$fields = isset( $module->form ) ? FLBuilderModel::get_settings_form_fields( $module->form ) : array();
		} elseif ( 'row' === $type || 'column' === $type ) {
			$fields = FLBuilderModel::get_settings_form_fields( 'row' === $type ? 'row' : 'col', 'general' );
		} else {
			return;
		}
		// A query's custom field filters: Beaver declares them in its loop settings file, not in the module's form.
		$fields += array( 'custom_field' => array( 'form' => 'custom_fields_form', 'multiple' => true ) );
		foreach ( get_object_vars( $entry ) as $key => $value ) {
			if ( ! is_array( $value ) || ! isset( $fields[ $key ]['form'] ) ) {
				continue;
			}
			if ( empty( $fields[ $key ]['multiple'] ) ) {
				$entry->$key = (object) $value;
				continue;
			}
			foreach ( $value as $at => $item ) {
				$value[ $at ] = is_array( $item ) ? (object) $item : $item;
			}
			$entry->$key = $value;
		}
	}

	/**
	 * strip_code_fields took the code out of the overrides an account that may not save code sent. They replace the stored
	 * ones whole, so the code stored in the same entries is put in them: it stays, as a node's own does in a merge.
	 */
	private static function keep_override_code( $stored, $sent ) {
		foreach ( array( 'root', 'child' ) as $scope ) {
			foreach ( (array) ( $sent->dynamic_node_settings->$scope ?? null ) as $node_id => $entry ) {
				$was = $stored->dynamic_node_settings->$scope->$node_id ?? null;
				foreach ( array( 'bb_js_code', 'code', 'js', 'css' ) as $field ) {
					if ( is_object( $entry ) && isset( $was->$field ) ) {
						$entry->$field = $was->$field;
					}
				}
			}
		}
	}

	/** component_objects() on every node of a layout. */
	private static function layout_objects( array $layout ) {
		$changed = false;
		foreach ( $layout as $node ) {
			if ( is_object( $node ) && is_object( $node->settings ?? null ) && self::component_objects( $node ) ) {
				$changed = true;
			}
		}
		return $changed;
	}

	/** What a save changes on a post: its layout meta (null for a key it doesn't have) and these fields of its row. */
	private static function page_state( $id ) {
		$meta = array();
		foreach ( array_merge( self::LAYOUT_KEYS, array( '_fl_builder_enabled' ) ) as $key ) {
			$meta[ $key ] = metadata_exists( 'post', $id, $key ) ? get_post_meta( $id, $key, true ) : null;
		}
		$fields = array( 'post_title', 'post_content', 'post_status', 'post_name', 'post_date', 'post_date_gmt' );
		return array( 'meta' => $meta, 'row' => array_intersect_key( get_object_vars( get_post( $id ) ), array_flip( $fields ) ) );
	}

	/** Puts a post back to its page_state() after a failed save. Whether it is now as it was. */
	private static function put_page_back( $id, array $before ) {
		global $wpdb;
		try {
			foreach ( $before['meta'] as $key => $value ) {
				if ( null === $value ) {
					delete_post_meta( $id, $key );
				} else {
					WPVibe_Revision_Guard::put_meta( $id, $key, $value );
				}
			}
			// Directly: wp_update_post would run the old content through the connected account's kses filter.
			$wpdb->update( $wpdb->posts, $before['row'], array( 'ID' => $id ) );
			clean_post_cache( $id );
			if ( is_callable( array( 'FLBuilderModel', 'delete_all_asset_cache' ) ) ) {
				FLBuilderModel::delete_all_asset_cache( $id );
			}
			return self::page_state( $id ) == $before; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- the layout's objects are compared by value.
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * The verified save composition. Wrapped so a fatal anywhere in BB's pipeline
	 * cleans up a just-created orphan post, or puts an existing page back, instead
	 * of leaving a broken page: save_layout publishes before it renders the CSS.
	 */
	private function write_layout( $id, array $draft, $status, $created_id, $before ) {
		try {
			self::layout_objects( $draft );
			// save_layout renders the stored layout before it replaces it, so one an earlier version published with arrays
			// would stop every save and restore of the page.
			$live = ! empty( $before['meta']['_fl_builder_data'] ) ? FLBuilderModel::get_layout_data( 'published', $id ) : array();
			if ( self::layout_objects( $live ) ) {
				FLBuilderModel::update_layout_data( $live, 'published', $id );
			}
			FLBuilderModel::update_layout_data( $draft, 'draft', $id );
			FLBuilderModel::set_post_id( $id );
			FLBuilderModel::save_layout( 'publish' === $status );
			FLBuilderModel::reset_post_id();
			return true;
		} catch ( \Throwable $e ) {
			FLBuilderModel::reset_post_id();
			if ( $created_id > 0 ) {
				$this->created_id = 0;
				wp_delete_post( $created_id, true );
				$outcome = __( 'The partially created page was deleted; fix the data and retry.', 'vibe-ai' );
			} elseif ( self::put_page_back( $id, $before ) ) {
				$outcome = __( 'The page has its previous title, layout and content again.', 'vibe-ai' );
			} else {
				$outcome = __( 'The page may have changed and could not be put back in full: check it, and if this error carries an undo_revision_id, restore that with POST /wpvibe/v1/beaver/restore-revision.', 'vibe-ai' );
			}
			return new WP_Error( 'beaver_save_fatal', sprintf(
				/* translators: 1: exception message 2: cleanup note */
				__( 'Beaver Builder threw during save: %1$s. %2$s', 'vibe-ai' ),
				$this->error_detail( $e ),
				$outcome
			), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
		}
	}

	/** First node whose settings BB's kses gate would reject, or null if all safe. */
	private function find_unsafe_node( array $data ) {
		foreach ( $data as $node_id => $node ) {
			$settings = is_object( $node ) ? ( $node->settings ?? null ) : ( $node['settings'] ?? null );
			if ( null === $settings ) {
				continue;
			}
			if ( true !== FLBuilderModel::verify_settings( (object) $settings ) ) {
				return (string) $node_id;
			}
		}
		return null;
	}

	/**
	 * Strip executable code fields for users without unfiltered_html. Every
	 * such field is gated on unfiltered_html, matching BB core's own save path
	 * (save_settings strips bb_js_code, save_global_settings strips js, both on
	 * unfiltered_html, never on delete_others_posts). A multisite Editor has
	 * delete_others_posts but NOT unfiltered_html, so gating any of these on the
	 * former would let them persist executable JS/CSS past the multisite gate.
	 * Operates on the decoded object tree ($draft): every node is a stdClass with
	 * a stdClass `settings` (guaranteed by the coercion above), so mutating
	 * $node->settings mutates the tree in place.
	 */
	private function strip_code_fields( array $draft, array &$warnings ) {
		$stripped = array();
		foreach ( $draft as $node_id => $node ) {
			if ( ! is_object( $node ) || ! isset( $node->settings ) || ! is_object( $node->settings ) ) {
				continue;
			}
			// A component's overrides become the settings of the nodes inside it, so code in one runs too.
			self::component_objects( $node );
			$dynamic = $node->settings->dynamic_node_settings ?? null;
			$holders = array_merge( array( $node->settings ), array_values( (array) ( $dynamic->root ?? null ) ), array_values( (array) ( $dynamic->child ?? null ) ) );
			foreach ( array_filter( $holders, 'is_object' ) as $holder ) {
				if ( isset( $holder->bb_js_code ) || isset( $holder->code ) || isset( $holder->js ) || isset( $holder->css ) ) {
					unset( $holder->bb_js_code, $holder->code, $holder->js, $holder->css );
					$stripped[] = (string) $node_id;
				}
			}
		}
		if ( $stripped ) {
			$warnings[] = sprintf(
				/* translators: %s: comma-separated node ids */
				__( 'Executable code fields (custom JS/CSS) sent for node(s) %s were not saved because the connected account lacks the capability to save code.', 'vibe-ai' ),
				implode( ', ', array_unique( $stripped ) )
			);
		}
	}

	/** A module that holds other modules (Beaver's accepts_children, e.g. Box). */
	private function is_container( $node ) {
		$module = 'module' === ( $node->type ?? '' ) ? ( FLBuilderModel::$modules[ (string) ( $node->settings->type ?? '' ) ] ?? null ) : null;
		return is_object( $module ) && method_exists( $module, 'accepts_children' ) && $module->accepts_children();
	}

	/** Beaver's own rule (FLBuilderModule::can_be_top_level); a saved template keeps its root node at the top. */
	private function can_be_root( $node, $post_type ) {
		if ( 'fl-builder-template' === $post_type || 'row' === ( $node->type ?? '' ) ) {
			return true;
		}
		if ( 'module' !== ( $node->type ?? '' ) ) {
			return false;
		}
		$module = FLBuilderModel::$modules[ (string) ( $node->settings->type ?? '' ) ] ?? null;
		return is_object( $module ) && method_exists( $module, 'can_be_top_level' ) && $module->can_be_top_level();
	}

	/**
	 * Reject nodes BB's pipeline would accept and then silently never render:
	 * dangling parent ids and unregistered module slugs. Non-column module
	 * parents render blank too, but BB tolerates some nesting, so only warn.
	 * $sent is null on save-page (every node was sent); on merge-page only sent and added nodes are judged.
	 */
	private function validate_tree( array $draft, array &$warnings, $post_type, $sent = null, array $added = array() ) {
		FLBuilderModel::load_modules();
		foreach ( null === $sent ? array_keys( $draft ) : $sent as $start ) {
			$seen = array();
			for ( $at = (string) $start; isset( $draft[ $at ] ) && is_object( $draft[ $at ] ); $at = (string) $draft[ $at ]->parent ) {
				if ( isset( $seen[ $at ] ) ) {
					return new WP_Error( 'invalid_input', sprintf(
						/* translators: %s: node id */
						__( 'Node %s is its own ancestor through its `parent` chain, so Beaver Builder cannot render it. Fix the parent ids. Nothing was saved.', 'vibe-ai' ),
						$start
					), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
				}
				$seen[ $at ] = true;
				if ( in_array( $draft[ $at ]->parent ?? null, array( null, '' ), true ) ) {
					break;
				}
			}
		}
		foreach ( $draft as $node_id => $node ) {
			if ( ! is_object( $node ) ) {
				continue;
			}
			// Beaver keys its layout by each node's `node` and drops a node without one.
			if ( ! isset( $node->node ) || (string) $node->node !== (string) $node_id ) {
				return new WP_Error( 'invalid_input', sprintf(
					/* translators: %s: node id */
					__( 'Node %s needs a `node` key equal to its id in `data`; Beaver Builder drops or renames a node without it. Nothing was saved.', 'vibe-ai' ),
					$node_id
				), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
			}
			$parent = $node->parent ?? null;
			if ( null !== $parent && '' !== $parent && ! isset( $draft[ $parent ] ) ) {
				return new WP_Error( 'invalid_input', sprintf(
					/* translators: 1: node id 2: missing parent id */
					__( 'Node %1$s references parent "%2$s", which is not in the layout being saved — Beaver Builder would drop it from the layout silently. Fix the parent id or add the missing node.', 'vibe-ai' ),
					$node_id,
					$parent
				), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
			}
			if ( in_array( $parent, array( null, '' ), true ) && ! $this->can_be_root( $node, $post_type ) ) {
				$text = sprintf(
					/* translators: 1: node id 2: node type */
					__( 'Node %1$s (a %2$s) has no parent; Beaver Builder renders only rows and container modules (such as Box) at the top level. Set `parent` to the right row, column group or column.', 'vibe-ai' ),
					$node_id,
					(string) ( $node->type ?? 'node' )
				);
				if ( null === $sent ) {
					$warnings[] = $text;
				} elseif ( in_array( (string) $node_id, $added, true ) ) {
					return new WP_Error( 'invalid_input', $text . ' ' . __( 'Nothing was saved.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
				}
			}
			if ( 'module' === ( $node->type ?? '' ) ) {
				$slug = isset( $node->settings->type ) ? (string) $node->settings->type : '';
				if ( ! isset( FLBuilderModel::$modules[ $slug ] ) ) {
					return new WP_Error( 'unknown_module', sprintf(
						/* translators: 1: node id 2: module slug */
						__( 'Node %1$s uses module type "%2$s", which is not registered on this site — it would render as empty space. GET /wpvibe/v1/beaver/modules lists the valid slugs.', 'vibe-ai' ),
						$node_id,
						$slug
					), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
				}
				if ( null !== $parent && isset( $draft[ $parent ] ) && 'column' !== ( $draft[ $parent ]->type ?? '' ) && ! $this->is_container( $draft[ $parent ] ) ) {
					$warnings[] = sprintf(
						/* translators: 1: module node id 2: parent node type */
						__( 'Module %1$s is parented to a %2$s node; Beaver Builder only renders modules inside columns.', 'vibe-ai' ),
						$node_id,
						(string) ( $draft[ $parent ]->type ?? 'unknown' )
					);
				}
			}
		}
		return true;
	}

	private function apply_theme_layout_meta( $id, WP_REST_Request $request, array &$warnings ) {
		$type = $request->get_param( 'theme_layout_type' );
		if ( $type ) {
			update_post_meta( $id, '_fl_theme_layout_type', sanitize_key( $type ) );
		}

		// Location rules decide WHERE a Themer layout renders. BB matches the
		// current page against postmeta `_fl_theme_builder_locations` — an array
		// of location strings (e.g. "general:site" site-wide, "archive:post",
		// "general:404"). NOT `_fl_theme_layout_settings` (that is display config).
		// The value MUST be a real array: a scalar/serialized string fatals BB's
		// in_array() on every front-end request.
		$locations = $request->get_param( 'theme_layout_locations' );
		$clean     = array();
		if ( is_array( $locations ) ) {
			foreach ( $locations as $loc ) {
				if ( is_string( $loc ) && '' !== $loc ) {
					$clean[] = sanitize_text_field( $loc );
				}
			}
			if ( $clean ) {
				// Prefer BB's own setter over a raw meta write so we track its
				// storage format; fall back to the meta key it currently uses.
				if ( class_exists( 'FLThemeBuilderRulesLocation' ) && method_exists( 'FLThemeBuilderRulesLocation', 'update_saved' ) ) {
					FLThemeBuilderRulesLocation::update_saved( $id, $clean );
				} else {
					update_post_meta( $id, '_fl_theme_builder_locations', $clean );
				}
			}
		}

		$has_locations = ! empty( $clean );
		if ( ! $has_locations && in_array( $type, array( 'header', 'footer', 'singular', 'archive', '404', 'part' ), true ) ) {
			$warnings[] = __( 'No theme_layout_locations were provided, so this Themer layout will not render anywhere until location rules are set. For a site-wide header/footer pass ["general:site"]; set finer rules in Beaver Themer.', 'vibe-ai' );
		}

		// A theme that does not declare Themer header/footer support silently drops
		// the layout regardless of location rules — surface that instead of a blank.
		if ( in_array( $type, array( 'header', 'footer' ), true ) ) {
			$support_key = 'header' === $type ? 'fl-theme-builder-headers' : 'fl-theme-builder-footers';
			if ( ! current_theme_supports( $support_key ) ) {
				$warnings[] = sprintf(
					/* translators: 1: theme support flag 2: layout type */
					__( 'The active theme does not declare "%1$s" support, so this %2$s will not render on the front end. Use a Themer-compatible theme (Beaver Builder Theme, Astra, GeneratePress, Kadence, etc.).', 'vibe-ai' ),
					$support_key,
					$type
				);
			}
		}

		// Optional display config (width/spacing) — distinct from location rules.
		$settings = $request->get_param( 'theme_layout_settings' );
		if ( is_array( $settings ) || is_object( $settings ) ) {
			update_post_meta( $id, '_fl_theme_layout_settings', (object) $settings );
		}
	}

	// ------------------------------------------------------------------
	// get-page
	// ------------------------------------------------------------------

	/** The saved layout merge-page edits, with secret module settings masked (#2399). */
	public function get_page( WP_REST_Request $request ) {
		$check = $this->fl_builder_check();
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$allowed = $this->can_read_page( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$id     = (int) $request->get_param( 'id' );
		$layout = FLBuilderModel::get_layout_data( 'published', $id );
		if ( empty( $layout ) || ! is_array( $layout ) ) {
			// A live page first edited in Beaver and saved as a draft there has only a draft, which save-page would overwrite.
			return new WP_Error( 'beaver_no_layout', sprintf(
				$this->holds_layout( $id )
					/* translators: %d: post ID */
					? __( 'Post #%d has only an unpublished Beaver Builder draft, which this route does not read. Ask the user to publish it in the Beaver Builder editor first: beaver/save-page would replace that draft.', 'vibe-ai' )
					/* translators: %d: post ID */
					: __( 'Post #%d has no saved Beaver Builder layout. Build one with POST /wpvibe/v1/beaver/save-page.', 'vibe-ai' ),
				$id
			), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 404 ) ) );
		}

		// Node by node: a generated node id can look like a secret's name, which would mask the whole node.
		$data   = array();
		$hidden = array();
		foreach ( $layout as $node_id => $node ) {
			$masked           = 0;
			$data[ $node_id ] = WPVibe_CLI::mask_secrets( '', $node, $masked );
			if ( $masked ) {
				$hidden[] = (string) $node_id;
			}
		}
		$warnings = array();
		if ( $hidden ) {
			$warnings[] = sprintf(
				/* translators: %s: comma-separated node ids */
				__( 'Secret settings are shown as "[wpvibe-masked: ...]" in these nodes: %s. Never send a masked value back: leave the setting out of merge-page, which keeps the stored value.', 'vibe-ai' ),
				implode( ', ', $hidden )
			);
		}
		$post = get_post( $id );
		return rest_ensure_response( array(
			'id'       => $id,
			'title'    => $post->post_title,
			'status'   => $post->post_status,
			'data'     => (object) $data,
			'edit_url' => admin_url( 'post.php?post=' . $id . '&action=edit' ),
			'warnings' => $warnings,
		) );
	}

	// ------------------------------------------------------------------
	// Discovery
	// ------------------------------------------------------------------

	public function list_modules() {
		$check = $this->fl_builder_check();
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		FLBuilderModel::load_modules();
		$out = array();
		foreach ( FLBuilderModel::$modules as $slug => $module ) {
			$out[] = array( 'slug' => $slug, 'name' => $module->name ?? $slug );
		}
		return rest_ensure_response( array( 'modules' => $out ) );
	}

	public function get_schema( WP_REST_Request $request ) {
		$check = $this->fl_builder_check();
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$slug = (string) $request->get_param( 'slug' );
		if ( '' === $slug ) {
			return $this->list_modules();
		}
		if ( in_array( $slug, array( 'row', 'column-group', 'column' ), true ) ) {
			return rest_ensure_response( array(
				'slug'        => $slug,
				'layout_node' => true,
				'note'        => __( 'This is a layout node, not a module: its settings are optional and {} is valid. A column sets its width with settings.size (a percentage). Module slugs come from GET /wpvibe/v1/beaver/modules.', 'vibe-ai' ),
			) );
		}
		FLBuilderModel::load_modules();
		if ( ! isset( FLBuilderModel::$modules[ $slug ] ) ) {
			return new WP_Error( 'unknown_module', sprintf(
				/* translators: %s: module slug */
				__( 'Unknown Beaver Builder module: %s', 'vibe-ai' ),
				$slug
			), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 404 ) ) );
		}
		return rest_ensure_response( array(
			'slug'     => $slug,
			'defaults' => FLBuilderModel::get_module_defaults( $slug ),
		) );
	}

	// ------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------

	/**
	 * Per-post-type create/edit/publish caps, so a Contributor can't create a
	 * published page through the endpoint. The routes' permission_callback and
	 * the handler both run it.
	 */
	private function check_post_caps( $post_type, $action, $post_id = null, $new_status = null ) {
		$pt_obj = get_post_type_object( $post_type );
		if ( ! $pt_obj ) {
			return new WP_Error( 'invalid_post_type', sprintf(
				/* translators: %s: post type slug */
				__( 'Unknown post type: %s', 'vibe-ai' ),
				$post_type
			), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
		}
		if ( 'create' === $action ) {
			if ( ! current_user_can( $pt_obj->cap->create_posts ) ) {
				return new WP_Error( 'forbidden', sprintf(
					/* translators: %s: post type label */
					__( 'You do not have permission to create %s.', 'vibe-ai' ),
					$pt_obj->labels->name
				), WPVibe_Error_Contract::data( 'capability_role', false, array( 'status' => 403 ) ) );
			}
		} elseif ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'forbidden', sprintf(
				/* translators: %d: post ID */
				__( 'You do not have permission to edit post #%d.', 'vibe-ai' ),
				$post_id
			), WPVibe_Error_Contract::data( 'capability_cpt_mapping', false, array( 'status' => 403 ) ) );
		}
		if ( in_array( $new_status, array( 'publish', 'private', 'future' ), true ) && ! current_user_can( $pt_obj->cap->publish_posts ) ) {
			return new WP_Error( 'forbidden_publish', sprintf(
				/* translators: %s: post type label */
				__( 'You do not have permission to publish %s.', 'vibe-ai' ),
				$pt_obj->labels->name
			), WPVibe_Error_Contract::data( 'capability_role', false, array( 'status' => 403 ) ) );
		}
		return true;
	}

	/**
	 * Beaver's User Access settings (#2400), which Beaver checks in its editor and not in the save functions used here.
	 * Without builder_access nothing is saved; without unrestricted_editing only a merge into page $merge_id that changes
	 * the settings of modules already there. The cause is `not_supported`: with `capability_role` the Worker would suggest an Administrator login.
	 *
	 * @return WP_Error|null
	 */
	private function user_access_error( $merge_id = 0, array $draft = array(), array $delete = array() ) {
		if ( ! self::user_access_allows( 'builder_access' ) ) {
			$message = __( 'Nothing was saved: this site\'s Beaver Builder User Access settings do not give the connected account\'s role "Builder Access", so it cannot edit Beaver Builder layouts. An administrator can change that in Settings > Beaver Builder > User Access.', 'vibe-ai' );
		} elseif ( self::user_access_allows( 'unrestricted_editing' ) || ( $merge_id && ! $delete && $this->only_module_settings( $merge_id, $draft ) ) ) {
			return null;
		} else {
			$message = __( 'Nothing was saved: this site\'s Beaver Builder User Access settings do not give the connected account\'s role "Unrestricted Editing", so it can only change the settings of modules already on a page. Send just those to POST /wpvibe/v1/beaver/merge-page, without adding, moving or deleting nodes, changing a row or column, or restoring a revision. An administrator can change that in Settings > Beaver Builder > User Access.', 'vibe-ai' );
		}
		return new WP_Error( 'beaver_user_access', $message, WPVibe_Error_Contract::data( 'not_supported', false, array( 'status' => 403 ) ) );
	}

	/** Beaver answers false for a setting its version doesn't have (builder_access before 2.1), so only a registered one limits. */
	private static function user_access_allows( $key ) {
		if ( ! is_callable( array( 'FLBuilderUserAccess', 'get_registered_settings' ) ) ) {
			return true;
		}
		$settings = FLBuilderUserAccess::get_registered_settings();
		return ! isset( $settings[ $key ] ) || FLBuilderUserAccess::current_user_can( $key );
	}

	/** Whether every sent node is a module on the page that differs from the stored one in its settings alone. */
	private function only_module_settings( $id, array $draft ) {
		$base = FLBuilderModel::get_layout_data( 'published', $id );
		foreach ( $draft as $node_id => $node ) {
			$stored = $base[ $node_id ] ?? null;
			if ( ! is_object( $stored ) || 'module' !== ( $stored->type ?? '' ) ) {
				return false;
			}
			if ( isset( $node->settings->type ) && $node->settings->type !== ( $stored->settings->type ?? '' ) ) {
				return false;
			}
			foreach ( get_object_vars( $node ) as $key => $value ) {
				$was = $stored->$key ?? null;
				// A position read as 0 can come back as "0".
				if ( 'settings' !== $key && ( is_scalar( $value ) && is_scalar( $was ) ? (string) $value !== (string) $was : $value !== $was ) ) {
					return false;
				}
			}
		}
		return true;
	}

	// FLBuilderModel::user_has_unfiltered_html() exists only from Beaver 2.6; older Beaver checks nothing, so use the capability.
	private function user_has_unfiltered_html() {
		return is_callable( array( 'FLBuilderModel', 'user_has_unfiltered_html' ) ) ? FLBuilderModel::user_has_unfiltered_html() : current_user_can( 'unfiltered_html' );
	}

	private function fl_builder_check() {
		if ( ! class_exists( 'FLBuilderModel' ) ) {
			return new WP_Error( 'fl_builder_inactive', __( 'Beaver Builder is not active on this site.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'not_supported', false, array( 'status' => 404 ) ) );
		}
		return true;
	}
}

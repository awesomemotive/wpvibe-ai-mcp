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
		// associative, then objectify exactly the two levels BB expects.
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

		$result = $this->write_layout( $id, $draft, $status, $created_id, $warnings );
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
		$result  = $this->write_layout( $id, $draft, $post->post_status, 0, $warnings );
		if ( is_wp_error( $result ) ) {
			return self::with_undo_id( $result, $undo_id );
		}
		// The rest of the page as it was: its unpublished editor draft, its layout settings, and a Themer layout's type,
		// locations and settings, which save_layout or the save replaced. They can hold custom JS and CSS unchecked by the
		// gate above, so only for an account that may save code; anyone else gets the published layout back alone.
		if ( $may_save_code ) {
			foreach ( $rest as $key => $value ) {
				if ( '' !== $value && array() !== $value ) {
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
	 * The verified save composition. Wrapped so a fatal anywhere in BB's pipeline
	 * cleans up a just-created orphan post instead of leaving a broken page.
	 */
	private function write_layout( $id, array $draft, $status, $created_id, array &$warnings ) {
		try {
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
			}
			return new WP_Error( 'beaver_save_fatal', sprintf(
				/* translators: 1: exception message 2: cleanup note */
				__( 'Beaver Builder threw during save: %1$s. %2$s', 'vibe-ai' ),
				$this->error_detail( $e ),
				$created_id > 0 ? __( 'The partially created page was deleted; fix the data and retry.', 'vibe-ai' ) : __( 'The existing page kept its previous saved data.', 'vibe-ai' )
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
			$has_code = isset( $node->settings->bb_js_code ) || isset( $node->settings->code )
				|| isset( $node->settings->js ) || isset( $node->settings->css );
			if ( $has_code ) {
				unset( $node->settings->bb_js_code, $node->settings->code, $node->settings->js, $node->settings->css );
				$stripped[] = (string) $node_id;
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

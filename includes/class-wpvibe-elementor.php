<?php
/**
 * Elementor REST endpoints.
 *
 * Read endpoints (schema discovery) and write endpoints (atomic page + template
 * save). All callbacks gate on Elementor being active; we load this file
 * unconditionally because the file load is cheap, but no route does anything
 * if Elementor isn't available — it returns 404 with elementor_inactive.
 *
 * Where possible we route through Elementor's own higher-level APIs
 * (Documents_Manager, Conditions_Manager) instead of touching post meta
 * directly, so we follow along when Elementor's internals evolve.
 *
 * Non-fatal failures (CSS regen, conditions cache regen) are collected into a
 * `warnings` array on the response rather than swallowed silently, so the AI
 * caller has a feedback loop.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPVibe_Elementor {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'wp_after_execute_ability', array( __CLASS__, 'refresh_published_animations' ), 10, 3 );
	}

	/**
	 * elementor/publish-document copies a staged edit to the page without a full save, so Elementor (4.4.3) leaves its cache of
	 * the page's animations as it was, and visitors keep the old ones when the published-content guard kept the staged ones
	 * out of it (#2352). Rebuilt here, as a full save does, not emptied: the next view fills an empty cache from what it
	 * renders, and a preview renders the next staged edit.
	 */
	public static function refresh_published_animations( $name, $input, $result ) {
		if ( 'elementor/publish-document' !== $name || ! is_array( $result ) || empty( $result['post_id'] ) || ! class_exists( '\Elementor\Modules\Interactions\Cache\Interactions_Postmeta' ) ) {
			return;
		}
		$id = (int) $result['post_id'];
		// The guard refuses this write too, and would turn publishing a page with nothing staged from a success into a 403.
		if ( 'publish' === ( $result['previous_status'] ?? '' ) && WPVibe_Ask_Published::is_on() && WPVibe_Auth_Diagnostics::is_wpvibe_request() && in_array( get_post_type( $id ), WPVibe_Ask_Published::GUARDED_TYPES, true ) ) {
			return;
		}
		$elements = json_decode( (string) get_post_meta( $id, '_elementor_data', true ), true );
		if ( is_array( $elements ) ) {
			( new \Elementor\Modules\Interactions\Cache\Interactions_Postmeta() )->process_content( $id, array( 'elements' => $elements ) );
		}
	}

	/**
	 * Elementor 4.3 registers its abilities only while its MCP switch is on (elementor_mcp_enabled, off by default; it also
	 * opens Elementor's own MCP connector to other agents). A request to WPVibe's abilities routes reads the switch as on, so
	 * Elementor registers them through its own code (schemas, annotations, its V4 gate and guards) for that request alone;
	 * every other request, Elementor's connector included, keeps the site owner's setting (#1341). Called at file load,
	 * since Elementor reads the switch on init. The route is the one WordPress will serve: POST, then query string, then path.
	 */
	public static function serve_mcp_abilities() {
		// Only the front controller serves REST: wp-admin, AJAX, cron, XML-RPC and WP-CLI keep the setting whatever their URL says.
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || defined( 'XMLRPC_REQUEST' ) || defined( 'WP_CLI' ) ) {
			return;
		}
		// Reads which route WordPress will serve, as WordPress does; no form is submitted and nothing is saved, so no nonce.
		// A non-string rest_route (an array) is not a route WordPress serves: it reads as none.
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
		if ( isset( $_POST['rest_route'] ) ) {
			$route = is_string( $_POST['rest_route'] ) ? sanitize_text_field( wp_unslash( $_POST['rest_route'] ) ) : '';
		} elseif ( isset( $_GET['rest_route'] ) ) {
			$route = is_string( $_GET['rest_route'] ) ? sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ) : '';
		} else {
			$path  = (string) wp_parse_url( esc_url_raw( wp_unslash( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) ) ), PHP_URL_PATH );
			$home  = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
			$route = preg_match( '#^' . preg_quote( $home . '/', '#' ) . '(?:index\.php/)?' . preg_quote( rest_get_url_prefix(), '#' ) . '(/.*)$#', $path, $m ) ? $m[1] : '';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
		if ( is_string( $route ) && preg_match( '#^/wpvibe/v1/abilities(?:/|$)#', $route ) ) {
			add_filter( 'pre_option_elementor_mcp_enabled', array( __CLASS__, 'mcp_switch_on' ) );
		}
	}

	public static function mcp_switch_on() {
		return '1';
	}

	public function register_routes() {
		$ns = 'wpvibe/v1';

		register_rest_route( $ns, '/elementor/widgets', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'list_widgets' ),
			'permission_callback' => array( $this, 'can_edit_posts' ),
			'args'                => array(),
		) );

		register_rest_route( $ns, '/elementor/schema', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_schema' ),
			'permission_callback' => array( $this, 'can_edit_posts' ),
			'args'                => array(
				'slug'   => array( 'type' => 'string', 'required' => true,  'sanitize_callback' => 'sanitize_key' ),
				'names'  => array( 'type' => 'string', 'required' => false, 'sanitize_callback' => 'sanitize_text_field' ),
				'prefix' => array( 'type' => 'string', 'required' => false, 'sanitize_callback' => 'sanitize_text_field' ),
			),
		) );

		register_rest_route( $ns, '/elementor/style-schema', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_style_schema' ),
			'permission_callback' => array( $this, 'can_edit_posts' ),
			'args'                => array(
				'names'  => array( 'type' => 'string', 'required' => false, 'sanitize_callback' => 'sanitize_text_field' ),
				'prefix' => array( 'type' => 'string', 'required' => false, 'sanitize_callback' => 'sanitize_text_field' ),
			),
		) );

		register_rest_route( $ns, '/elementor/save-page', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'save_page' ),
			'permission_callback' => array( $this, 'can_save_page' ),
			'args'                => array(
				'id'            => array( 'type' => 'integer', 'required' => false, 'sanitize_callback' => 'absint' ),
				'title'         => array( 'type' => 'string',  'required' => false, 'sanitize_callback' => 'sanitize_text_field' ),
				'post_type'     => array( 'type' => 'string',  'default'  => 'page', 'sanitize_callback' => 'sanitize_key' ),
				'status'        => array( 'type' => 'string',  'required' => false, 'sanitize_callback' => 'sanitize_key' ),
				'template_type' => array( 'type' => 'string',  'required' => false, 'sanitize_callback' => 'sanitize_key' ),
				'page_template' => array( 'type' => 'string',  'required' => false, 'sanitize_callback' => 'sanitize_text_field' ),
				'data'          => array( 'type' => 'array',   'required' => true ),
				'dry_run'       => array( 'type' => 'boolean', 'default'  => false ),
			),
		) );

		register_rest_route( $ns, '/elementor/restore-revision', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'restore_revision' ),
			'permission_callback' => array( $this, 'can_restore_revision' ),
			'args'                => array(
				'id'          => array( 'type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint' ),
				'revision_id' => array( 'type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint' ),
			),
		) );

		register_rest_route( $ns, '/elementor/save-template', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'save_template' ),
			'permission_callback' => array( $this, 'can_save_template' ),
			'args'                => array(
				'id'         => array( 'type' => 'integer', 'required' => false, 'sanitize_callback' => 'absint' ),
				'title'      => array( 'type' => 'string',  'required' => false, 'sanitize_callback' => 'sanitize_text_field' ),
				'type'       => array( 'type' => 'string',  'required' => true,  'sanitize_callback' => 'sanitize_key' ),
				'status'     => array( 'type' => 'string',  'required' => false, 'sanitize_callback' => 'sanitize_key' ),
				'data'       => array( 'type' => 'array',   'required' => true ),
				'conditions' => array(
					'type'              => 'array',
					'default'           => array( 'include/general' ),
					'sanitize_callback' => array( $this, 'sanitize_conditions' ),
				),
			),
		) );
	}

	// ------------------------------------------------------------------
	// Permission callbacks
	// ------------------------------------------------------------------

	public function can_edit_posts() {
		return current_user_can( 'edit_posts' ) ? true : $this->missing_capability_error( 'edit_posts' );
	}

	public function can_manage_options() {
		return current_user_can( 'manage_options' ) ? true : $this->missing_capability_error( 'manage_options' );
	}

	/**
	 * save-page checks the post it writes, not only edit_posts (WordPress.org review 11-17, #1624): edit_post on an
	 * existing post, and the publish capability when the request sets a published status; on a new post, the post type's
	 * create capability, and publish since a new page publishes by default. save_page() checks the same again.
	 */
	public function can_save_page( $request ) {
		$base = $this->can_edit_posts();
		if ( true !== $base ) {
			return $base;
		}
		$id     = (int) $request->get_param( 'id' );
		$status = (string) $request->get_param( 'status' );
		if ( $id ) {
			$post = get_post( $id );
			return $post ? $this->check_post_caps( $post->post_type, 'update', $id, '' !== $status ? $status : null ) : self::post_not_found( $id );
		}
		$post_type = (string) $request->get_param( 'post_type' );
		return $this->check_post_caps( '' !== $post_type ? $post_type : 'page', 'create', null, '' !== $status ? $status : 'publish' );
	}

	/** restore-revision rewrites the post the revision belongs to: edit_post on it, as restore_revision() checks again. */
	public function can_restore_revision( $request ) {
		$base = $this->can_edit_posts();
		if ( true !== $base ) {
			return $base;
		}
		$id   = (int) $request->get_param( 'id' );
		$post = get_post( $id );
		return $post ? $this->check_post_caps( $post->post_type, 'update', $id ) : self::post_not_found( $id );
	}

	private static function post_not_found( $id ) {
		/* translators: %d: post ID */
		return new WP_Error( 'not_found', sprintf( __( 'Post #%d does not exist on this site.', 'vibe-ai' ), (int) $id ), WPVibe_Error_Contract::data( 'not_found', false, array( 'status' => 404 ) ) );
	}

	/**
	 * save-template writes a site-wide Theme Builder template, so it needs manage_options, and the template's own
	 * capabilities too: edit_post on an existing one, create on a new one, and publish when it publishes (a new
	 * template does by default). WordPress.org review 11-17 (#1624). An id that isn't a template gets the callback's 404.
	 */
	public function can_save_template( $request ) {
		$admin = $this->can_manage_options();
		if ( true !== $admin ) {
			return $admin;
		}
		$id     = (int) $request->get_param( 'id' );
		$status = (string) $request->get_param( 'status' );
		if ( $id ) {
			$post = get_post( $id );
			if ( ! $post || 'elementor_library' !== $post->post_type ) {
				return true;
			}
			return $this->check_post_caps( 'elementor_library', 'update', $id, '' !== $status ? $status : null );
		}
		return get_post_type_object( 'elementor_library' )
			? $this->check_post_caps( 'elementor_library', 'create', null, '' !== $status ? $status : 'publish' )
			: true;
	}

	/**
	 * Build a WP_Error naming the missing capability, instead of returning a
	 * bare `false` (WordPress's generic "Sorry, you are not allowed to do
	 * that" 403/401 tells the AI nothing it can act on).
	 */
	private function missing_capability_error( $capability ) {
		return new WP_Error(
			'wpvibe_missing_capability',
			sprintf(
				/* translators: %s: WordPress capability name, e.g. edit_posts */
				__( 'This action requires the WordPress capability "%s", which the connected account does not have. Administrators have it by default — reconnect with an account that has this capability for full access.', 'vibe-ai' ),
				$capability
			),
			WPVibe_Error_Contract::data( 'capability_role', false, array( 'status' => rest_authorization_required_code(), 'capability' => $capability ) )
		);
	}

	/**
	 * Per-post-type capability check.
	 *
	 * Each write route's permission_callback runs it, and the handler runs it
	 * again: `documents->create()`, `wp_insert_post`, and `wp_update_post` do
	 * not enforce caps on their own. Without this guard a Contributor could
	 * create a published `page` despite lacking `edit_pages` / `publish_pages`.
	 *
	 * @param string      $post_type  Slug.
	 * @param string      $action     'create' | 'update'.
	 * @param int|null    $post_id    Required for update.
	 * @param string|null $new_status Status the request is moving toward; 'publish' triggers the publish-cap check.
	 * @return true|WP_Error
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
		} else {
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				return new WP_Error( 'forbidden', sprintf(
					/* translators: %d: post ID */
					__( 'You do not have permission to edit post #%d.', 'vibe-ai' ),
					$post_id
				), WPVibe_Error_Contract::data( 'capability_cpt_mapping', false, array( 'status' => 403 ) ) );
			}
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

	// ------------------------------------------------------------------
	// Input sanitizers
	// ------------------------------------------------------------------

	/**
	 * Conditions are slash-joined strings: include/general, include/singular/post/in/12.
	 * Reject anything that doesn't match include|exclude/<scope>[/<sub_name>][/<sub_id>].
	 */
	public function sanitize_conditions( $value ) {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $entry ) {
			$entry = sanitize_text_field( (string) $entry );
			if ( preg_match( '#^(include|exclude)/[a-z0-9_-]+(/[a-z0-9_-]+){0,3}$#', $entry ) ) {
				$out[] = $entry;
			}
		}
		return $out;
	}

	// ------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------

	/**
	 * Run $fn; on exception push a warning onto $warnings. Returns $fn's value or null on failure.
	 * Used so the response always tells the AI WHICH non-fatal sub-step failed instead of swallowing it.
	 */
	/**
	 * Document::save with fatal containment. Elementor's save pipeline compiles
	 * atomic CSS inline (after_save hook); malformed v4 props (e.g. a bare number
	 * where a {$$type:"number"} transformable is required) throw a PHP Error there,
	 * AFTER the post row exists — without cleanup every failed save orphans a
	 * broken page. $created_id > 0 means this request created the post and it
	 * should be removed on failure.
	 */
	/**
	 * Pure decision: given what was asked and what is stored on the post and
	 * on its newest autosave/revision, is the save real? Empty stored data for
	 * a non-empty request is the #95 wrong-success; an empty autosave beside
	 * good post data is what makes the editor open blank.
	 */
	public static function saved_elements_verdict( array $requested, $post_meta, $autosave_meta ) {
		if ( empty( $requested ) ) {
			return 'ok';
		}
		$post_empty     = self::elements_meta_is_empty( $post_meta );
		$autosave_empty = null !== $autosave_meta && self::elements_meta_is_empty( $autosave_meta );
		if ( $post_empty ) {
			return 'post_empty';
		}
		return $autosave_empty ? 'autosave_empty' : 'ok';
	}

	public static function elements_meta_is_empty( $meta ) {
		if ( is_array( $meta ) ) {
			return empty( $meta );
		}
		$raw = trim( (string) $meta );
		if ( '' === $raw ) {
			return true;
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? empty( $decoded ) : false;
	}

	/**
	 * Re-read after Document::save; repair the two known shapes, then refuse
	 * to report success on anything still empty.
	 */
	private function verify_saved_elements( $id, array $data, array &$warnings ) {
		$post_meta = get_post_meta( $id, '_elementor_data', true );
		$autosave  = function_exists( 'wp_get_post_autosave' ) ? wp_get_post_autosave( $id ) : false;
		$auto_meta = $autosave ? get_post_meta( $autosave->ID, '_elementor_data', true ) : null;
		$verdict   = self::saved_elements_verdict( $data, $post_meta, $auto_meta );

		if ( 'post_empty' === $verdict ) {
			// Write the structure the request carried straight onto the post;
			// Elementor expects the JSON text with slashes preserved.
			update_post_meta( $id, '_elementor_data', wp_slash( wp_json_encode( $data ) ) );
			$post_meta = get_post_meta( $id, '_elementor_data', true );
			$warnings[] = array( 'code' => 'elementor_data_repaired', 'message' => __( 'Elementor saved empty element data; the page structure was written directly.', 'vibe-ai' ), 'context' => "post_id={$id}" );
			$verdict = self::saved_elements_verdict( $data, $post_meta, $auto_meta );
		}
		if ( 'autosave_empty' === $verdict && $autosave ) {
			wp_delete_post_revision( $autosave->ID );
			$warnings[] = array( 'code' => 'elementor_empty_autosave_removed', 'message' => __( 'An empty Elementor autosave was removed so the editor loads the saved page instead of a blank one.', 'vibe-ai' ), 'context' => "autosave_id={$autosave->ID}" );
			$verdict = 'ok';
		}
		if ( 'ok' !== $verdict ) {
			return new WP_Error(
				'elementor_data_empty',
				__( 'Elementor reported the save but the page has no element data afterwards, even after writing it directly. The page was not saved as requested; check the Elementor version and the site error log before retrying.', 'vibe-ai' ),
				WPVibe_Error_Contract::data( 'wp_core', false, array( 'status' => 500, 'post_id' => (int) $id ) )
			);
		}
		return true;
	}

	private function save_document( $document, array $data, int $created_id ) {
		try {
			$saved = $document->save( array( 'elements' => $data ) );
			// Document::save() returns false, having saved nothing, when Elementor won't let the current user edit the post.
			if ( false === $saved ) {
				if ( $created_id > 0 ) {
					wp_delete_post( $created_id, true );
				}
				return self::save_refused( $created_id > 0 ? __( 'The post it created has been deleted.', 'vibe-ai' ) : __( 'The existing post kept its previous layout.', 'vibe-ai' ) );
			}
			return $saved;
		} catch ( \Throwable $e ) {
			if ( $created_id > 0 ) {
				wp_delete_post( $created_id, true );
			}
			return new WP_Error(
				'elementor_save_fatal',
				sprintf(
					/* translators: 1: exception message, 2: what happened to the page. */
					__( 'Elementor threw a fatal during save (usually while compiling CSS from the element data): %1$s. Common cause on Elementor 4.x: an atomic style/settings value missing its {"$$type": ...} transformable wrapper (numbers inside the flex prop, for example, must be {"$$type":"number","value":N}). %2$s', 'vibe-ai' ),
					$e->getMessage(),
					$created_id > 0 ? __( 'The partially created page has been deleted; fix the data and retry.', 'vibe-ai' ) : __( 'The existing page kept its previous saved data.', 'vibe-ai' )
				),
				WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) )
			);
		}
	}

	/**
	 * Elementor's own edit check, the one Document::save() runs (Role Manager, post type, trash). An update asks it
	 * before writing anything, so a refusal leaves the title, status and document type as they were.
	 */
	private static function elementor_refuses_edit( $post_id ) {
		return is_callable( array( '\Elementor\User', 'is_current_user_can_edit' ) ) && ! \Elementor\User::is_current_user_can_edit( $post_id );
	}

	private static function save_refused( $outcome ) {
		return new WP_Error(
			'elementor_save_refused',
			sprintf(
				/* translators: %s: what happened to the post. */
				__( 'Elementor refused to save this layout for the connected user, so it was not saved. Elementor does this when the user\'s role is excluded under Elementor > Role Manager, when Elementor is not enabled for this post type (Elementor > Settings), or when the post is in the trash. %s', 'vibe-ai' ),
				$outcome
			),
			WPVibe_Error_Contract::data( 'capability_role', false, array( 'status' => 403 ) )
		);
	}

	private function try_step( array &$warnings, callable $fn, string $code, string $context = '' ) {
		try {
			return $fn();
		} catch ( \Throwable $e ) {
			$warnings[] = array(
				'code'    => $code,
				'message' => $e->getMessage(),
				'context' => $context,
			);
			return null;
		}
	}

	private static function invalid_elements( array $errors ) {
		$lines = array();
		foreach ( array_slice( $errors, 0, 5 ) as $error ) {
			$lines[] = $error['path'] . ( null !== $error['id'] ? ' (id ' . $error['id'] . ')' : '' ) . ': ' . $error['message'];
		}
		/* translators: 1: number of problems, 2: the first few, one per line */
		$message = sprintf( __( 'Nothing was saved: %1$d problem(s) in data. Fix them and send the whole call again (dry_run: true checks without saving).%2$s', 'vibe-ai' ), count( $errors ), "\n- " . implode( "\n- ", $lines ) );
		return new WP_Error( 'invalid_elements', $message, WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400, 'errors' => $errors ) ) );
	}

	private function elementor_check() {
		if ( ! class_exists( '\Elementor\Plugin' ) ) {
			return new WP_Error( 'elementor_inactive', __( 'Elementor is not active on this site.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'not_supported', false, array( 'status' => 404 ) ) );
		}
		return true;
	}

	private function theme_builder_check() {
		if ( ! class_exists( '\ElementorPro\Modules\ThemeBuilder\Module' ) ) {
			return new WP_Error( 'theme_builder_inactive', __( 'Elementor Pro theme builder is not active on this site.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'not_supported', false, array( 'status' => 404 ) ) );
		}
		return true;
	}

	/**
	 * Convert API-friendly slash-strings ("include/general") into the array shape
	 * Elementor's Conditions_Manager::save_conditions expects.
	 */
	private function parse_conditions( array $strings ): array {
		$out = array();
		foreach ( $strings as $s ) {
			$parts = explode( '/', $s );
			$out[] = array(
				'type'     => $parts[0] ?? 'include',
				'name'     => $parts[1] ?? 'general',
				'sub_name' => $parts[2] ?? '',
				'sub_id'   => $parts[3] ?? '',
			);
		}
		return $out;
	}

	// ------------------------------------------------------------------
	// GET /elementor/widgets
	// ------------------------------------------------------------------

	public function list_widgets() {
		$check = $this->elementor_check();
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$out = array();

		foreach ( \Elementor\Plugin::$instance->widgets_manager->get_widget_types() as $slug => $widget ) {
			$out[] = array(
				'slug'       => $slug,
				'title'      => $widget->get_title(),
				'categories' => $widget->get_categories(),
				'is_pro'     => 0 === strpos( get_class( $widget ), 'ElementorPro\\' ),
				'kind'       => 'widget',
				'atomic'     => $this->is_atomic( $widget ),
			);
		}

		foreach ( \Elementor\Plugin::$instance->elements_manager->get_element_types() as $slug => $element ) {
			$atomic = $this->is_atomic( $element );
			if ( ! $atomic && ! in_array( $slug, array( 'container', 'section', 'column' ), true ) ) {
				continue;
			}
			$out[] = array(
				'slug'       => $slug,
				'title'      => $element->get_title(),
				'categories' => $atomic ? array( 'v4-elements', 'structural' ) : array( 'structural' ),
				'is_pro'     => false,
				'kind'       => 'element',
				'atomic'     => $atomic,
			);
		}

		return rest_ensure_response( array(
			'elementor_version' => defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : null,
			'count'             => count( $out ),
			'items'             => $out,
		) );
	}

	// ------------------------------------------------------------------
	// GET /elementor/schema
	// ------------------------------------------------------------------

	public function get_schema( $request ) {
		$check = $this->elementor_check();
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$slug    = $request->get_param( 'slug' );
		$element = \Elementor\Plugin::$instance->widgets_manager->get_widget_types( $slug );
		$kind    = 'widget';
		if ( ! $element ) {
			$element = \Elementor\Plugin::$instance->elements_manager->get_element_types( $slug );
			$kind    = 'element';
		}
		if ( ! $element ) {
			/* translators: %s: widget or element slug. */
			return new WP_Error( 'unknown_slug', sprintf( __( 'No widget or element registered for slug "%s".', 'vibe-ai' ), $slug ), WPVibe_Error_Contract::data( 'not_found', false, array( 'status' => 404 ) ) );
		}

		$ui_only_types = array( 'section', 'tab', 'heading', 'notice', 'raw_html', 'deprecated_notice', 'alert' );

		$names_param  = (string) $request->get_param( 'names' );
		$prefix_param = (string) $request->get_param( 'prefix' );

		$names = '' !== $names_param ? array_filter( array_map( 'trim', explode( ',', $names_param ) ) ) : array();
		$mode  = ! empty( $names ) ? 'targeted' : ( '' !== $prefix_param ? 'prefix' : 'discovery' );

		if ( $this->is_atomic( $element ) ) {
			$props = $this->serialize_prop_schema( $element::get_props_schema(), $mode, $names, $prefix_param );
			return rest_ensure_response( array(
				'slug'              => $slug,
				'kind'              => $kind,
				'title'             => $element->get_title(),
				'is_pro'            => 0 === strpos( get_class( $element ), 'ElementorPro\\' ),
				'atomic'            => true,
				'elementor_version' => defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : null,
				'mode'              => $mode,
				'count'             => count( $props ),
				'props'             => $props,
				'note'              => 'Atomic (v4) element. Settings values are transformable: {"$$type":"<type>","value":...} where <type> is each prop\'s type key. Visual styling does NOT go in settings — it goes in the element\'s `styles` local classes (see /elementor/style-schema for valid style props) referenced from the `classes` setting. See the elementor skill.',
			) );
		}

		$controls = array();
		foreach ( $element->get_controls() as $control ) {
			if ( empty( $control['name'] ) || empty( $control['type'] ) ) {
				continue;
			}
			if ( in_array( $control['type'], $ui_only_types, true ) ) {
				continue;
			}
			if ( 'targeted' === $mode && ! in_array( $control['name'], $names, true ) ) {
				continue;
			}
			if ( 'prefix' === $mode && 0 !== strpos( $control['name'], $prefix_param ) ) {
				continue;
			}

			$entry = array(
				'name' => $control['name'],
				'type' => $control['type'],
			);

			if ( 'discovery' !== $mode ) {
				if ( isset( $control['default'] ) && '' !== $control['default'] && array() !== $control['default'] ) {
					$entry['default'] = $control['default'];
				}
				if ( ! empty( $control['responsive'] ) ) {
					$entry['responsive'] = true;
				}
				if ( ! empty( $control['condition'] ) ) {
					$entry['condition'] = $control['condition'];
				}
				if ( ! empty( $control['conditions'] ) ) {
					$entry['conditions'] = $control['conditions'];
				}
				if ( ! empty( $control['options'] ) && is_array( $control['options'] ) ) {
					$entry['options'] = array_values( array_filter( array_keys( $control['options'] ), 'strlen' ) );
				}
				if ( ! empty( $control['groupPrefix'] ) ) {
					$entry['group_prefix'] = $control['groupPrefix'];
				} elseif ( ! empty( $control['group_prefix'] ) ) {
					$entry['group_prefix'] = $control['group_prefix'];
				}
			}

			$controls[] = $entry;
		}

		return rest_ensure_response( array(
			'slug'              => $slug,
			'kind'              => $kind,
			'title'             => $element->get_title(),
			'is_pro'            => 0 === strpos( get_class( $element ), 'ElementorPro\\' ),
			'elementor_version' => defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : null,
			'mode'              => $mode,
			'count'             => count( $controls ),
			'controls'          => $controls,
			'note'              => 'Returns atomic controls registered on the widget/element. Group-control sub-fields (typography_*, background_overlay_*, border_*, box_shadow_*, text_shadow_*) are NOT included — they are platform-level conventions; see the elementor skill for the activator pattern and field names.',
		) );
	}

	// ------------------------------------------------------------------
	// GET /elementor/style-schema
	// ------------------------------------------------------------------

	public function get_style_schema( $request ) {
		$check = $this->elementor_check();
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		if ( ! class_exists( '\Elementor\Modules\AtomicWidgets\Styles\Style_Schema' ) ) {
			return new WP_Error( 'atomic_unavailable', __( 'This Elementor version has no atomic style schema (requires Elementor 4.x).', 'vibe-ai' ), WPVibe_Error_Contract::data( 'not_supported', false, array( 'status' => 404 ) ) );
		}

		$names_param  = (string) $request->get_param( 'names' );
		$prefix_param = (string) $request->get_param( 'prefix' );
		$names        = '' !== $names_param ? array_filter( array_map( 'trim', explode( ',', $names_param ) ) ) : array();
		$mode         = ! empty( $names ) ? 'targeted' : ( '' !== $prefix_param ? 'prefix' : 'discovery' );

		$props = $this->serialize_prop_schema( \Elementor\Modules\AtomicWidgets\Styles\Style_Schema::get(), $mode, $names, $prefix_param );

		return rest_ensure_response( array(
			'elementor_version' => defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : null,
			'mode'              => $mode,
			'count'             => count( $props ),
			'props'             => $props,
			'note'              => 'Props allowed inside a style variant\'s `props` (local element styles and global classes). Values are transformable: {"$$type":"<type>","value":...}. Variants carry meta {breakpoint: desktop|tablet|mobile|..., state: null|hover|focus|active}.',
		) );
	}

	// ------------------------------------------------------------------
	// Atomic (v4) prop schema serialization
	// ------------------------------------------------------------------

	private function is_atomic( $element ) {
		return method_exists( $element, 'get_props_schema' );
	}

	private function serialize_prop_schema( array $schema, $mode, array $names, $prefix ) {
		$out = array();

		foreach ( $schema as $name => $prop ) {
			if ( 'targeted' === $mode && ! in_array( $name, $names, true ) ) {
				continue;
			}
			if ( 'prefix' === $mode && 0 !== strpos( $name, $prefix ) ) {
				continue;
			}

			$entry = array(
				'name' => $name,
				'type' => $prop::get_key(),
			);

			// Unions wrap the real prop types (e.g. string|dynamic); surface the members.
			if ( method_exists( $prop, 'get_prop_types' ) ) {
				$members            = $prop->get_prop_types();
				$entry['types']     = array_keys( $members );
				$primary            = reset( $members );
				if ( $primary ) {
					$prop = $primary;
				}
			}

			if ( 'discovery' !== $mode ) {
				$serialized = $prop->jsonSerialize();
				if ( isset( $serialized['kind'] ) ) {
					$entry['kind'] = $serialized['kind'];
				}
				if ( isset( $serialized['default'] ) && null !== $serialized['default'] ) {
					$entry['default'] = $serialized['default'];
				}
				$settings = isset( $serialized['settings'] ) ? (array) $serialized['settings'] : array();
				if ( ! empty( $settings['enum'] ) ) {
					$entry['options'] = array_values( $settings['enum'] );
				}
				if ( ! empty( $settings['required'] ) ) {
					$entry['required'] = true;
				}
				$meta = isset( $serialized['meta'] ) ? (array) $serialized['meta'] : array();
				if ( ! empty( $meta['description'] ) ) {
					$entry['description'] = $meta['description'];
				}
				if ( method_exists( $prop, 'get_shape' ) ) {
					$shape = array();
					foreach ( $prop->get_shape() as $key => $sub ) {
						$shape[ $key ] = $sub::get_key();
					}
					$entry['shape'] = $shape;
				}
			}

			$out[] = $entry;
		}

		return $out;
	}

	// ------------------------------------------------------------------
	// POST /elementor/save-page
	// ------------------------------------------------------------------

	/**
	 * Another user has this post open in the editor (#1488): refuse rather than overwrite their unsaved work.
	 * Core's post lock names who holds it; Elementor's own MCP guard (where present) also sees unsaved editor changes.
	 */
	public static function post_lock_conflict( $post_id ) {
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		$holder = wp_check_post_lock( $post_id );
		if ( $holder ) {
			$user = get_userdata( $holder );
			$name = $user && ! empty( $user->display_name ) ? $user->display_name : __( 'Another user', 'vibe-ai' );
			/* translators: %s: the display name of the user editing the post. */
			$message = sprintf( __( '%s is editing this page in WordPress right now. Nothing was saved, so their unsaved changes are safe. Try again once they have saved their changes or left the editor.', 'vibe-ai' ), $name );
			return new WP_Error( 'post_locked', $message, WPVibe_Error_Contract::data( 'wp_core', true, array( 'status' => 409, 'locked_by' => (int) $holder ) ) );
		}
		$guard = apply_filters( 'elementor/mcp/pre_execute_guard', null, array( 'post_id' => $post_id ) );
		if ( is_wp_error( $guard ) ) {
			$message = __( 'Someone has unsaved changes to this page open in the Elementor editor. Nothing was saved. Try again once they have saved or discarded their changes.', 'vibe-ai' );
			return new WP_Error( 'post_locked', $message, WPVibe_Error_Contract::data( 'wp_core', true, array( 'status' => 409, 'elementor_guard' => $guard->get_error_code() ) ) );
		}
		return null;
	}

	/**
	 * Before save-page overwrites a published page (#1489): keep it as a WordPress revision with its Elementor data and
	 * page settings, as Elementor's History > Revisions does, so restore-revision (or Elementor's editor) can put it back.
	 * Returns the revision id, or null (with a warning when revisions are off).
	 */
	public static function snapshot_published_page( $post, array &$warnings ) {
		// A page with no Elementor layout yet has none to put back; core's revisions keep its content.
		if ( 'publish' !== $post->post_status || self::elements_meta_is_empty( get_post_meta( $post->ID, '_elementor_data', true ) ) ) {
			return null;
		}
		// Elementor copies its meta onto a new revision of a page built with it; the snapshot copies it as well, either way.
		$revision_id = WPVibe_Revision_Guard::snapshot( $post, array( '_elementor_data', '_elementor_page_settings', '_wp_page_template' ) );
		if ( ! $revision_id ) {
			$warnings[] = array(
				'code'    => 'undo_unavailable',
				'message' => __( 'WordPress kept no copy of this page as it was before the save (revisions are off for it, or WordPress refused the revision), so this save cannot be undone with restore-revision.', 'vibe-ai' ),
				'context' => 'post_id=' . (int) $post->ID,
			);
		}
		return $revision_id;
	}

	/** An error after the snapshot still hands back the way to undo what was written before it (#1489). */
	private static function with_undo_id( $error, $undo_id ) {
		// A revision limit of 1 can already have pruned the copy by the time the save fails.
		if ( $undo_id && get_post( $undo_id ) ) {
			$data = $error->get_error_data();
			$error->add_data( array_merge( is_array( $data ) ? $data : array(), array( 'undo_revision_id' => (int) $undo_id ) ) );
		}
		return $error;
	}

	public function save_page( $request ) {
		$check = $this->elementor_check();
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$id            = $request->get_param( 'id' );
		$title         = $request->get_param( 'title' );
		$post_type     = $request->get_param( 'post_type' );
		$status        = $request->get_param( 'status' );
		$template_type = $request->get_param( 'template_type' );
		$page_template = $request->get_param( 'page_template' );
		$data          = $request->get_param( 'data' );

		if ( ! is_array( $data ) ) {
			return new WP_Error( 'invalid_data', __( 'The `data` parameter must be an array of root Elementor elements.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
		}

		$code_post = WPVibe_Code_Snippet::code_post_write_error( $post_type, (int) $id );
		if ( $code_post ) {
			return $code_post;
		}

		// Checked before anything is written: a bad tree used to surface as a fatal after the post existed.
		$invalid = WPVibe_Elementor_Validator::validate( $data, $template_type ?: ( $id ? (string) get_post_meta( $id, '_elementor_template_type', true ) : '' ) );
		if ( $invalid ) {
			return self::invalid_elements( $invalid );
		}
		if ( $request->get_param( 'dry_run' ) ) {
			return rest_ensure_response( array( 'dry_run' => true, 'valid' => true, 'errors' => array(), 'message' => __( 'The elements are valid. Nothing was saved. Only the elements and your permissions were checked: the post itself and a new page\'s title are checked when you send the call without dry_run.', 'vibe-ai' ) ) );
		}

		$warnings = array();
		$document = null;
		$undo_id  = null;
		// Defaults belong to creates; an update keeps the post's status and document type unless the caller sets them.
		if ( ! $id ) {
			$status        = $status ?: 'publish';
			$template_type = $template_type ?: 'wp-page';
		} elseif ( ! $template_type ) {
			$template_type = (string) get_post_meta( $id, '_elementor_template_type', true ) ?: 'wp-page';
		}

		if ( $id ) {
			$post = get_post( $id );
			if ( ! $post ) {
				return new WP_Error( 'not_found', __( 'Post not found.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'not_found', false, array( 'status' => 404 ) ) );
			}
			$cap_check = $this->check_post_caps( $post->post_type, 'update', $id, $status );
			if ( is_wp_error( $cap_check ) ) {
				return $cap_check;
			}
			$locked = self::post_lock_conflict( (int) $id );
			if ( $locked ) {
				return $locked;
			}
			if ( self::elementor_refuses_edit( (int) $id ) ) {
				return self::save_refused( __( 'Nothing on the post was changed.', 'vibe-ai' ) );
			}
			$undo_id = self::snapshot_published_page( $post, $warnings );
			$update  = array( 'ID' => $id );
			if ( $title ) {
				$update['post_title'] = $title;
			}
			if ( $status ) {
				$update['post_status'] = $status;
			}
			if ( count( $update ) > 1 ) {
				wp_update_post( WPVibe_Content_Ops::keep_page_template( $update ) );
			}
			// Ensure mode is set in case caller is upgrading a non-Elementor post.
			update_post_meta( $id, '_elementor_edit_mode', 'builder' );
			update_post_meta( $id, '_elementor_template_type', $template_type );
			$document = \Elementor\Plugin::$instance->documents->get( $id, false );
		} else {
			if ( ! $title ) {
				return new WP_Error( 'missing_title', __( 'A `title` is required when creating a new page.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
			}
			$cap_check = $this->check_post_caps( $post_type, 'create', null, $status );
			if ( is_wp_error( $cap_check ) ) {
				return $cap_check;
			}
			// Elementor's documents->create() picks the right Document subclass for $template_type AND
			// sets up the post type + meta envelope in one call. Cleaner than wp_insert_post + meta.
			$document = \Elementor\Plugin::$instance->documents->create(
				$template_type,
				array(
					'post_title'  => $title,
					'post_status' => $status,
					'post_type'   => $post_type,
				)
			);
			if ( is_wp_error( $document ) ) {
				return $document;
			}
			if ( ! $document ) {
				return new WP_Error( 'document_create_failed', __( 'documents->create() returned null.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'wp_core', false, array( 'status' => 500 ) ) );
			}
			$id = $document->get_main_id();
		}

		if ( ! $document ) {
			return self::with_undo_id( new WP_Error( 'document_init_failed', __( 'Could not initialize Elementor document.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'not_supported', false, array( 'status' => 500 ) ) ), $undo_id );
		}

		// Document::save handles _elementor_data write, version stamp,
		// _elementor_element_cache invalidation, and CSS regen.
		$saved = $this->save_document( $document, $data, empty( $request['id'] ) ? $id : 0 );
		if ( is_wp_error( $saved ) ) {
			return self::with_undo_id( $saved, $undo_id );
		}
		// Elementor 4.2 can answer success while the document's data lands
		// empty (and an empty autosave/revision then wins in the editor).
		$verified = $this->verify_saved_elements( $id, $data, $warnings );
		if ( is_wp_error( $verified ) ) {
			return self::with_undo_id( $verified, $undo_id );
		}

		// Direct meta write, not Document::save(['settings'=>...]) — save_settings()
		// replaces _elementor_page_settings wholesale, wiping existing page settings on update.
		if ( $page_template ) {
			update_post_meta( $id, '_wp_page_template', $page_template );
			$known = array_unique( array_merge(
				array( 'default', 'elementor_header_footer', 'elementor_canvas' ),
				array_keys( wp_get_theme()->get_page_templates( get_post( $id ) ) )
			) );
			if ( ! in_array( $page_template, $known, true ) ) {
				$warnings[] = array(
					'code'    => 'unknown_page_template',
					/* translators: %s: page template file name. */
					'message' => sprintf( __( 'Page template "%s" is not registered by the active theme or Elementor; WordPress will render the default template instead.', 'vibe-ai' ), $page_template ),
					'context' => 'known: ' . implode( ', ', $known ),
				);
			}
		}

		// Explicit per-post CSS regen — Document::save sometimes loses the CSS
		// write in PHP-WASM environments. Cheap belt-and-suspenders that won't hurt elsewhere.
		$this->try_step(
			$warnings,
			function() use ( $id ) {
				\Elementor\Core\Files\CSS\Post::create( $id )->update();
			},
			'css_regen_failed',
			"post_id={$id}"
		);

		$response = array(
			'id'       => $id,
			'view_url' => get_permalink( $id ),
			'edit_url' => admin_url( 'post.php?post=' . $id . '&action=elementor' ),
			'warnings' => $warnings,
		);
		// A low revision limit can prune the copy as soon as the save's own revision lands.
		if ( ! empty( $undo_id ) && get_post( $undo_id ) ) {
			$response['undo_revision_id'] = $undo_id;
		} elseif ( ! empty( $undo_id ) ) {
			$response['warnings'][] = array(
				'code'    => 'undo_unavailable',
				'message' => __( 'The copy of this page from before the save was removed by the site\'s revision limit, so this save cannot be undone with restore-revision.', 'vibe-ai' ),
				'context' => 'post_id=' . (int) $id,
			);
		}
		return rest_ensure_response( $response );
	}

	// ------------------------------------------------------------------
	// POST /elementor/restore-revision
	// ------------------------------------------------------------------

	/** Puts a page's title, content, _elementor_data and page settings back as one of its revisions holds them (#1489). */
	public function restore_revision( $request ) {
		$check = $this->elementor_check();
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$id          = (int) $request->get_param( 'id' );
		$revision_id = (int) $request->get_param( 'revision_id' );
		$post        = get_post( $id );
		if ( ! $post ) {
			return new WP_Error( 'not_found', __( 'Post not found.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'not_found', false, array( 'status' => 404 ) ) );
		}
		$code_post = WPVibe_Code_Snippet::code_post_write_error( $post->post_type, $id );
		if ( $code_post ) {
			return $code_post;
		}
		$cap_check = $this->check_post_caps( $post->post_type, 'update', $id );
		if ( is_wp_error( $cap_check ) ) {
			return $cap_check;
		}
		$revision = get_post( $revision_id );
		// An autosave is the editor's unsaved draft, not a version of the page.
		if ( ! $revision || 'revision' !== $revision->post_type || (int) $revision->post_parent !== $id || wp_is_post_autosave( $revision ) ) {
			/* translators: 1: revision ID, 2: post ID */
			return new WP_Error( 'revision_not_found', sprintf( __( 'Revision %1$d is not a revision of post %2$d.', 'vibe-ai' ), $revision_id, $id ), WPVibe_Error_Contract::data( 'not_found', false, array( 'status' => 404 ) ) );
		}
		$elements = get_post_meta( $revision_id, '_elementor_data', true );
		// An empty layout (Elementor 4.2 can save one) would wipe the page.
		if ( ! is_string( $elements ) || self::elements_meta_is_empty( $elements ) ) {
			/* translators: %d: revision ID */
			return new WP_Error( 'no_elementor_data', sprintf( __( 'Revision %d holds no Elementor data, so it cannot restore the page layout. Nothing was changed.', 'vibe-ai' ), $revision_id ), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
		}
		$locked = self::post_lock_conflict( $id );
		if ( $locked ) {
			return $locked;
		}
		$settings = get_post_meta( $revision_id, '_elementor_page_settings', true );
		$template = get_post_meta( $revision_id, '_wp_page_template', true );
		// The restore saves a revision of its own, and a revision limit would prune the oldest: the one being restored.
		$keep_all = function () {
			return -1;
		};
		$limits   = array( 'wp_revisions_to_keep', "wp_{$post->post_type}_revisions_to_keep" );
		foreach ( $limits as $limit ) {
			add_filter( $limit, $keep_all, PHP_INT_MAX );
		}
		// Title, content and excerpt; Elementor's own wp_restore_post_revision hook also copies its meta back.
		$restored = wp_restore_post_revision( $revision_id );
		foreach ( $limits as $limit ) {
			remove_filter( $limit, $keep_all, PHP_INT_MAX );
		}
		if ( ! $restored ) {
			return new WP_Error( 'restore_failed', __( 'WordPress could not restore the revision. Nothing was changed.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'wp_core', true, array( 'status' => 500 ) ) );
		}
		update_post_meta( $id, '_elementor_data', wp_slash( $elements ) );
		if ( is_array( $settings ) && $settings ) {
			update_post_meta( $id, '_elementor_page_settings', wp_slash( $settings ) );
		} else {
			delete_post_meta( $id, '_elementor_page_settings' );
		}
		if ( is_string( $template ) && '' !== $template ) {
			update_post_meta( $id, '_wp_page_template', $template );
		}
		// Elementor renders from this cache until it is cleared, as Document::save does.
		delete_post_meta( $id, '_elementor_element_cache' );
		$warnings = array();
		$this->try_step(
			$warnings,
			function() use ( $id ) {
				\Elementor\Core\Files\CSS\Post::create( $id )->update();
			},
			'css_regen_failed',
			"post_id={$id}"
		);
		return rest_ensure_response( array(
			'id'                   => $id,
			'restored_revision_id' => $revision_id,
			'view_url'             => get_permalink( $id ),
			'edit_url'             => admin_url( 'post.php?post=' . $id . '&action=elementor' ),
			'warnings'             => $warnings,
		) );
	}

	// ------------------------------------------------------------------
	// POST /elementor/save-template
	// ------------------------------------------------------------------

	public function save_template( $request ) {
		$check = $this->elementor_check();
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$check = $this->theme_builder_check();
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$id         = $request->get_param( 'id' );
		$title      = $request->get_param( 'title' );
		$type       = $request->get_param( 'type' );
		$status     = $request->get_param( 'status' );
		$data       = $request->get_param( 'data' );
		$conditions = $request->get_param( 'conditions' );

		$valid_types = array( 'header', 'footer', 'single', 'single-page', 'single-post', 'archive', 'search-results', 'error-404', 'section', 'popup' );
		if ( ! in_array( $type, $valid_types, true ) ) {
			return new WP_Error(
				'invalid_type',
				/* translators: %s: comma-separated list of template types. */
				sprintf( __( 'Template `type` must be one of: %s', 'vibe-ai' ), implode( ', ', $valid_types ) ),
				WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) )
			);
		}
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'invalid_data', __( 'The `data` parameter must be an array of root Elementor elements.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
		}

		$warnings = array();
		$document = null;
		if ( ! $id ) {
			$status = $status ?: 'publish';
		}

		if ( $id ) {
			$post = get_post( $id );
			if ( ! $post || 'elementor_library' !== $post->post_type ) {
				return new WP_Error( 'not_found', __( 'Template not found.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'not_found', false, array( 'status' => 404 ) ) );
			}
			if ( self::elementor_refuses_edit( (int) $id ) ) {
				return self::save_refused( __( 'Nothing on the template was changed.', 'vibe-ai' ) );
			}
			$update = array( 'ID' => $id );
			if ( $title ) {
				$update['post_title'] = $title;
			}
			if ( $status ) {
				$update['post_status'] = $status;
			}
			if ( count( $update ) > 1 ) {
				wp_update_post( WPVibe_Content_Ops::keep_page_template( $update ) );
			}
			update_post_meta( $id, '_elementor_edit_mode', 'builder' );
			update_post_meta( $id, '_elementor_template_type', $type );
			wp_set_object_terms( $id, $type, 'elementor_library_type' );
			$document = \Elementor\Plugin::$instance->documents->get( $id, false );
		} else {
			if ( ! $title ) {
				return new WP_Error( 'missing_title', __( 'A `title` is required when creating a new template.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
			}
			$document = \Elementor\Plugin::$instance->documents->create(
				$type,
				array(
					'post_title'  => $title,
					'post_status' => $status,
				)
			);
			if ( is_wp_error( $document ) ) {
				return $document;
			}
			if ( ! $document ) {
				return new WP_Error( 'document_create_failed', __( 'documents->create() returned null.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'wp_core', false, array( 'status' => 500 ) ) );
			}
			$id = $document->get_main_id();
		}

		if ( ! $document ) {
			return new WP_Error( 'document_init_failed', __( 'Could not initialize Elementor document.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'not_supported', false, array( 'status' => 500 ) ) );
		}

		$saved = $this->save_document( $document, $data, empty( $request['id'] ) ? $id : 0 );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		// Belt-and-suspenders CSS regen.
		$this->try_step(
			$warnings,
			function() use ( $id ) {
				\Elementor\Core\Files\CSS\Post::create( $id )->update();
			},
			'css_regen_failed',
			"post_id={$id}"
		);

		// Use Conditions_Manager::save_conditions — handles meta write AND cache regen
		// in one call. Falls back to manual path if for some reason it isn't available.
		$this->try_step(
			$warnings,
			function() use ( $id, $conditions ) {
				$manager = \ElementorPro\Modules\ThemeBuilder\Module::instance()->get_conditions_manager();
				$manager->save_conditions( $id, $this->parse_conditions( $conditions ) );
			},
			'conditions_save_failed',
			"post_id={$id}"
		);

		return rest_ensure_response( array(
			'id'         => $id,
			'type'       => $type,
			'conditions' => $conditions,
			'edit_url'   => admin_url( 'post.php?post=' . $id . '&action=elementor' ),
			'warnings'   => $warnings,
		) );
	}
}

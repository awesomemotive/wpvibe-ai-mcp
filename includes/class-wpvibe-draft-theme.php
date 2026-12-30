<?php
/**
 * Draft theme lifecycle management.
 *
 * Handles cloning the active theme into a sandboxed draft,
 * publishing the draft back to live, and cleanup.
 */

defined( 'ABSPATH' ) || exit;

class WPVibe_Draft_Theme {

	/**
	 * Commercial builder themes, by directory slug (lowercased on compare;
	 * Divi ships as wp-content/themes/Divi). Draft creation refuses these:
	 * publish overwrites the live theme directory in place, and the vendor's
	 * next theme update replaces that directory wholesale, silently wiping
	 * every edit. Child themes (divi-child etc.) never match and stay
	 * draftable — the vendor never updates them.
	 */
	const BUILDER_THEMES = array( 'divi', 'extra', 'avada', 'enfold', 'flatsome', 'betheme', 'bridge', 'salient', 'the7', 'x' );

	// Saved Site Editor rows are keyed to a theme slug, not to its files, so a publish leaves them behind.
	const SITE_EDITOR_TYPES = array( 'wp_template', 'wp_template_part', 'wp_global_styles' );

	// The live theme's files as the draft was copied from them (#1732); publish compares the live theme against it.
	const SOURCE_FILES_OPTION = 'wpvibe_draft_source_files';
	// Above this many files only the overall hash is kept, so the option stays small; the refusal then names no files.
	const SOURCE_FILES_LISTED = 3000;

	/**
	 * A theme folder's files: 'hash' over every file's path and contents, and 'files' (path => md5), or null past
	 * SOURCE_FILES_LISTED. Symbolic links to folders are not followed. Null when the folder can't be read.
	 */
	private static function theme_files( $dir ) {
		$files = array();
		try {
			$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $items as $item ) {
				if ( $item->isFile() ) {
					// An unreadable file counts by its path alone.
					$files[ str_replace( '\\', '/', substr( $item->getPathname(), strlen( $dir ) + 1 ) ) ] = (string) @md5_file( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				}
			}
		} catch ( \Throwable $e ) {
			return null;
		}
		ksort( $files, SORT_STRING );
		return array(
			'hash'  => md5( serialize( $files ) ),
			'files' => count( $files ) <= self::SOURCE_FILES_LISTED ? $files : null,
		);
	}

	/** Records the live theme's files as they are now, as what the draft is measured against. */
	private static function record_source_files( $live_dir ) {
		$files = self::theme_files( $live_dir );
		if ( null !== $files ) {
			update_option( self::SOURCE_FILES_OPTION, $files, false );
		}
	}

	/**
	 * The live theme's changes since the draft was copied from it, as sorted paths (empty when there are too many files
	 * to list), or null when it is unchanged or the draft has no record of it (made before this check, or a new theme).
	 * A change is reported once: the record moves to the live theme as it is now, so publishing again goes ahead.
	 */
	private static function live_changes_since_draft( $live_dir ) {
		$before = get_option( self::SOURCE_FILES_OPTION );
		if ( ! is_array( $before ) || empty( $before['hash'] ) || ! is_dir( $live_dir ) ) {
			return null;
		}
		$now = self::theme_files( $live_dir );
		if ( null === $now || $now['hash'] === $before['hash'] ) {
			return null;
		}
		update_option( self::SOURCE_FILES_OPTION, $now, false );
		$changed = array();
		if ( is_array( $before['files'] ?? null ) && is_array( $now['files'] ) ) {
			foreach ( array_keys( $now['files'] + $before['files'] ) as $path ) {
				if ( ( $before['files'][ $path ] ?? null ) !== ( $now['files'][ $path ] ?? null ) ) {
					$changed[] = (string) $path;
				}
			}
			sort( $changed, SORT_STRING );
		}
		return $changed;
	}

	/** @return array[] Published Site Editor rows saved for a theme slug. */
	public static function saved_customizations( $slug ) {
		$posts = get_posts( array(
			'post_type'      => self::SITE_EDITOR_TYPES,
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'no_found_rows'  => true,
			'tax_query'      => array( array( 'taxonomy' => 'wp_theme', 'field' => 'name', 'terms' => $slug ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- a handful of rows per theme.
		) );
		return array_map( function ( $p ) {
			return array( 'id' => (int) $p->ID, 'type' => $p->post_type, 'name' => $p->post_name, 'title' => $p->post_title );
		}, $posts );
	}

	// Written into every draft WPVibe makes, so a lost record is taken back only for a folder WPVibe made (#1085). Publish removes it.
	const DRAFT_MARKER = '.wpvibe-draft';

	public static function mark_draft( $dir ) {
		// A failed write only loses the marker; the Theme Name suffix create writes still proves the folder.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		@file_put_contents( $dir . '/' . self::DRAFT_MARKER, "WPVibe draft working copy. Publishing the draft removes this file.\n" );
	}

	private static function unmark_draft( $dir ) {
		$marker = $dir . '/' . self::DRAFT_MARKER;
		if ( is_file( $marker ) || is_link( $marker ) ) {
			wp_delete_file( $marker );
		}
	}

	/** A folder WPVibe made as a draft: the marker, or for drafts from older versions the Theme Name suffix create writes. */
	public static function is_wpvibe_draft( $dir ) {
		$marker = $dir . '/' . self::DRAFT_MARKER;
		if ( is_file( $marker ) && ! is_link( $marker ) ) {
			return true;
		}
		$style = $dir . '/style.css';
		if ( ! is_file( $style ) || is_link( $style ) ) {
			return false;
		}
		$header = get_file_data( $style, array( 'Name' => 'Theme Name' ) );
		return 1 === preg_match( '/\((?:WPVibe )?Draft\)$/', trim( (string) ( $header['Name'] ?? '' ) ) );
	}

	public static function set_aside_slug( $slug ) {
		return $slug . '-wpvibe-set-aside';
	}

	/** Live rows that override what the draft provides (a file or a row saved during the preview), so the preview shows something else. */
	public static function clashing_customizations( $live_slug, $draft_slug ) {
		$draft_rows = self::saved_customizations( $draft_slug );
		$dirs       = self::template_dirs( $draft_slug );
		$shown      = self::shown_styles_row( $live_slug );
		return array_values( array_filter( self::saved_customizations( $live_slug ), function ( $row ) use ( $draft_rows, $dirs, $shown ) {
			// An older styles row shows nothing, so only the one core shows can override the draft.
			if ( 'wp_global_styles' === $row['type'] ) {
				return $row['id'] === $shown && self::has_styles( $row['id'] );
			}
			foreach ( $dirs[ $row['type'] ] as $dir ) {
				if ( is_file( $dir . '/' . $row['name'] . '.html' ) ) {
					return true;
				}
			}
			foreach ( $draft_rows as $draft_row ) {
				if ( $draft_row['type'] === $row['type'] && $draft_row['name'] === $row['name'] ) {
					return true;
				}
			}
			return false;
		} ) );
	}

	/** Core creates an empty published global-styles row whenever the editor or the active-theme REST query runs; only real styles clash. */
	private static function has_styles( $id ) {
		$post = get_post( $id );
		$data = $post ? json_decode( (string) $post->post_content, true ) : null;
		return is_array( $data ) && ( ! empty( $data['styles'] ) || ! empty( $data['settings'] ) );
	}

	/** Template folders of the draft and, for a child draft, of its parent; old folder names included. */
	private static function template_dirs( $draft_slug ) {
		$roots  = array( get_theme_root() . '/' . $draft_slug );
		$header = is_readable( $roots[0] . '/style.css' ) ? get_file_data( $roots[0] . '/style.css', array( 'Template' => 'Template' ) ) : array();
		$parent = trim( (string) ( $header['Template'] ?? '' ) );
		if ( '' !== $parent && $parent === basename( $parent ) && $parent !== $draft_slug ) {
			$roots[] = get_theme_root( $parent ) . '/' . $parent;
		}
		$dirs = array( 'wp_template' => array(), 'wp_template_part' => array() );
		foreach ( $roots as $root ) {
			array_push( $dirs['wp_template'], $root . '/templates', $root . '/block-templates' );
			array_push( $dirs['wp_template_part'], $root . '/parts', $root . '/block-template-parts' );
		}
		return $dirs;
	}

	private static function describe_rows( array $rows ) {
		$labels = array( 'wp_template' => 'template', 'wp_template_part' => 'template part' );
		$names  = array_map( function ( $row ) use ( $labels ) {
			return ( 'wp_global_styles' === $row['type'] ? 'global styles' : $row['name'] . ' ' . $labels[ $row['type'] ] ) . ' #' . $row['id'];
		}, array_slice( $rows, 0, 10 ) );
		return implode( ', ', $names ) . ( count( $rows ) > 10 ? sprintf( ', and %d more', count( $rows ) - 10 ) : '' );
	}

	/** WordPress.org offers its release to any folder of the same name unless Update URI points elsewhere. */
	public static function wporg_update_warning( $slug, $dir, $published = false ) {
		// No refresh when the transient is missing (a publish deletes it): that is a blocking request to api.wordpress.org.
		$updates = get_site_transient( 'update_themes' );
		if ( ! is_object( $updates ) || ! ( isset( $updates->response[ $slug ] ) || isset( $updates->no_update[ $slug ] ) ) ) {
			return null;
		}
		$header = is_readable( $dir . '/style.css' ) ? get_file_data( $dir . '/style.css', array( 'UpdateURI' => 'Update URI' ) ) : array();
		$uri    = trim( (string) ( $header['UpdateURI'] ?? '' ) );
		if ( '' !== $uri && ! preg_match( '#^(?:https?://)?(?:www\.)?(?:wordpress\.org|w\.org)(?:/|$)#i', $uri ) ) {
			return null;
		}
		return sprintf(
			$published
				/* translators: %s: theme folder name */
				? __( 'The folder name \'%s\' matches a theme that WordPress.org updates, so a WordPress.org update for that theme can replace these files. If this is now your own design, add the line "Update URI: false" to the style.css header in a new draft and publish it.', 'vibe-ai' )
				/* translators: %s: theme folder name */
				: __( 'The folder name \'%s\' matches a theme that WordPress.org updates, so after publish a WordPress.org update for that theme can replace these files. If this is now your own design, add the line "Update URI: false" to the draft\'s style.css header before you publish.', 'vibe-ai' ),
			$slug
		);
	}

	/**
	 * Create a draft theme by cloning the active theme.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function create() {
		return WPVibe_Draft_Lock::run( function () {
			return $this->create_locked();
		} );
	}

	private function create_locked() {
		$existing = get_option( 'wpvibe_draft_theme' );
		if ( $existing && ! WPVibe_Draft_Lock::valid_draft() ) {
			return WPVibe_Draft_Lock::conflict();
		}
		if ( $existing && is_dir( get_theme_root() . '/' . $existing ) ) {
			return rest_ensure_response( array(
				'status'     => 'exists',
				'draft_slug' => $existing,
				'message'    => __( 'A draft theme already exists. Continue editing it; creating a draft does not replace existing work.', 'vibe-ai' ),
			) );
		}

		$stale = '';
		if ( $existing || get_option( 'wpvibe_draft_source' ) ) {
			$stale = self::stale_record();
			if ( '' === $stale ) {
				$untracked = self::untracked_dir();
				if ( '' === $untracked ) {
					return WPVibe_Draft_Lock::conflict();
				}
				return self::adoptable( $untracked ) ? $this->adopt( $untracked ) : self::untracked_error( $untracked );
			}
		}

		$active_slug = (string) get_option( 'stylesheet' );
		if ( false !== strpos( $active_slug, '/' ) ) {
			return new WP_Error(
				'theme_in_subfolder',
				sprintf(
					/* translators: %s: theme folder path inside wp-content/themes */
					__( 'The active theme \'%s\' is in a subfolder of wp-content/themes, and WPVibe can only make a draft copy of a theme that sits directly in wp-content/themes. Nothing was changed.', 'vibe-ai' ),
					$active_slug
				) . ' ' . ( '' === $stale
					? __( 'There is no earlier draft in the way. To build a theme WPVibe can edit, use create_classic_theme instead.', 'vibe-ai' )
					// create_classic_theme refuses while a draft record exists, even one whose folder is gone.
					: __( 'To build a theme WPVibe can edit, first run delete_draft_theme (it clears the record of an earlier draft whose folder is already gone, and deletes no files), then use create_classic_theme.', 'vibe-ai' ) ),
				WPVibe_Error_Contract::data( 'not_supported', false, array( 'status' => 409 ) )
			);
		}
		if ( ! WPVibe_Draft_Lock::valid_slug( $active_slug ) ) {
			return WPVibe_Draft_Lock::conflict();
		}
		if ( is_link( get_theme_root() . '/' . $active_slug ) ) {
			return WPVibe_Draft_Lock::conflict_because(
				'active_theme_symlink',
				sprintf(
					/* translators: %s: theme folder */
					__( 'The active theme \'%s\' is a symbolic link to a folder the host manages (WordPress.com themes and some hosts work this way), so WPVibe cannot make a draft copy of it. Nothing was changed. To build a theme WPVibe can edit, use create_classic_theme instead.', 'vibe-ai' ),
					$active_slug
				),
				'not_supported'
			);
		}
		if ( in_array( strtolower( $active_slug ), self::BUILDER_THEMES, true ) ) {
			return new WP_Error(
				'builder_theme',
				sprintf(
					/* translators: %s: theme slug */
					__( 'Refused: the active theme \'%s\' is a commercial builder theme. Publishing a draft overwrites the live theme directory in place, and the theme\'s next vendor update replaces that directory wholesale, silently wiping every edit made this way. Make design changes in the builder\'s own settings UI; for custom CSS or template overrides, install and activate the vendor\'s child theme (then a draft of the child is safe), or build a separate theme with create_classic_theme.', 'vibe-ai' ),
					$active_slug
				),
				WPVibe_Error_Contract::data( 'not_supported', false, array( 'status' => 409 ) )
			);
		}
		$draft_slug  = $active_slug . '-wpvibe-draft';
		$theme_root  = get_theme_root();
		$source      = $theme_root . '/' . $active_slug;
		$dest        = $theme_root . '/' . $draft_slug;

		if ( ! is_dir( $source ) ) {
			return new WP_Error( 'no_theme', __( 'Active theme directory not found.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'not_found', false, array( 'status' => 404 ) ) );
		}

		if ( '' !== $stale ) {
			if ( ! self::clear_draft_records() ) {
				return WPVibe_Draft_Lock::conflict();
			}
			self::record_draft_event( 'stale_cleared' );
		}

		// Reserve exclusively; an orphan with content of its own belongs to the user.
		if ( ( file_exists( $dest ) || is_link( $dest ) ) && ! $this->clear_partial_copy( $source, $dest, $draft_slug ) ) {
			return $this->orphan_error( $draft_slug );
		}
		error_clear_last();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		if ( ! @mkdir( $dest, 0755 ) ) {
			$php_error = error_get_last();
			return WPVibe_Draft_Lock::conflict_because(
				'draft_dir_create_failed',
				sprintf(
					/* translators: 1: folder path, 2: PHP error message */
					__( 'WPVibe could not create the draft folder %1$s (%2$s). Usually wp-content/themes is not writable by PHP on this host, or the disk is full. Nothing was changed. Ask the host to let PHP write to wp-content/themes, then retry create_draft_theme.', 'vibe-ai' ),
					self::site_relative( $dest ),
					is_array( $php_error ) && '' !== (string) $php_error['message'] ? self::site_relative( (string) $php_error['message'] ) : __( 'no reason given', 'vibe-ai' )
				),
				'host_environment'
			);
		}

		$source_files = self::theme_files( $source );
		try {
			$result = $this->copy_directory( $source, $dest );
		} catch ( \Throwable $e ) {
			// A site error handler that turns warnings into exceptions must not skip the cleanup.
			$result = new WP_Error(
				'copy_failed',
				sprintf(
					/* translators: %s: PHP error message */
					__( 'Copying the theme into the draft failed: %s', 'vibe-ai' ),
					self::site_relative( $e->getMessage() )
				),
				WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 500 ) )
			);
		}
		if ( is_wp_error( $result ) ) {
			return $this->abandon_partial_dir( $dest, $result );
		}

		// Update the theme name in style.css so WP recognizes it.
		$style_path = $dest . '/style.css';
		$fs         = wpvibe_fs();
		if ( $fs && $fs->exists( $style_path ) ) {
			$style = $fs->get_contents( $style_path );
			if ( false !== $style ) {
				// Strip any pre-existing draft suffix so it doesn't accumulate across cycles.
				$source_name = preg_replace( '/(\s*\((?:WPVibe )?Draft\))+$/', '', wp_get_theme( $active_slug )->get( 'Name' ) );
				$suffix = WPVibe_White_Label::is_hidden() ? ' (Draft)' : ' (WPVibe Draft)';
				$style = preg_replace( '/^Theme Name:\s*.+$/m', 'Theme Name: ' . $source_name . $suffix, $style );
				$fs->put_contents( $style_path, $style, FS_CHMOD_FILE );
			}
		}
		self::mark_draft( $dest );

		// Store the draft theme slug and original theme for rollback.
		$registered = WPVibe_Draft_Lock::register( $draft_slug, $active_slug );
		if ( is_wp_error( $registered ) ) {
			// The copy is whole but unrecorded: left in place, the retry the error suggests would stop at it (#1370).
			return $this->abandon_partial_dir( $dest, $registered );
		}
		// Read before the copy: a change landing during it then shows as a live change at publish, never as one the draft has.
		if ( null !== $source_files ) {
			update_option( self::SOURCE_FILES_OPTION, $source_files, false );
		}

		list( $parked, $stuck ) = self::park_draft_rows( $draft_slug, $active_slug );

		WPVibe_Change_Tracker::mark( array(
			'summary'      => 'Draft theme created',
			'action_label' => 'Preview Theme',
		) );

		$message = __( 'Draft theme created. File operations are now scoped to the draft.', 'vibe-ai' );
		if ( '' !== $stale ) {
			$message = sprintf(
				/* translators: %s: theme directory name */
				__( 'A stale draft record for \'%s\' was cleared first: its folder was already gone, so no files were deleted and earlier unpublished draft file edits are not recoverable. The new draft\'s files are a fresh copy of the live theme.', 'vibe-ai' ),
				$stale
			) . ' ' . $message;
		}
		if ( $parked || $stuck ) {
			$message .= ' ' . self::parked_note( $parked, $stuck, $active_slug );
		}
		$response = array(
			'status'      => 'created',
			'draft_slug'  => $draft_slug,
			'source_slug' => $active_slug,
			'message'     => $message,
		);
		if ( '' !== $stale ) {
			$response['stale_record_cleared'] = $stale;
		}
		return rest_ensure_response( $response );
	}

	/** The recorded draft slug when nothing exists at its path, so clearing the record cannot lose files; '' otherwise. */
	private static function stale_record() {
		$draft  = get_option( 'wpvibe_draft_theme' );
		$source = get_option( 'wpvibe_draft_source' );
		if ( $draft ) {
			if ( ! WPVibe_Draft_Lock::valid_draft() ) {
				return '';
			}
			$slug = $draft;
		} elseif ( WPVibe_Draft_Lock::valid_slug( $source ) ) {
			$slug = $source . '-wpvibe-draft';
		} else {
			return '';
		}
		$path = get_theme_root() . '/' . $slug;
		clearstatcache( true, $path );
		if ( $slug === get_option( 'stylesheet' ) || $slug === get_option( 'template' ) || file_exists( $path ) || is_link( $path ) ) {
			return '';
		}
		return $slug;
	}

	/**
	 * The value of a draft record no draft operation accepts (hand-edited to 'none', #1365) when clearing it cannot lose
	 * files: it names nothing in the themes folder and neither live theme. Null otherwise.
	 */
	private static function invalid_record() {
		$draft = get_option( 'wpvibe_draft_theme' );
		if ( ! is_scalar( $draft ) ) {
			return null;
		}
		$draft = (string) $draft;
		// Any other spelling (a slash, '..') could still reach a real folder, so it stays a conflict.
		if ( ! WPVibe_Draft_Lock::valid_slug( $draft ) || $draft === get_option( 'stylesheet' ) || $draft === get_option( 'template' ) ) {
			return null;
		}
		$path = get_theme_root() . '/' . $draft;
		clearstatcache( true, $path );
		return file_exists( $path ) || is_link( $path ) ? null : $draft;
	}

	/** '<source>-wpvibe-draft' when only the source record survives and a real directory sits at that path; '' otherwise. */
	private static function untracked_dir() {
		return get_option( 'wpvibe_draft_theme' ) ? '' : self::source_draft_dir();
	}

	/** '<source>-wpvibe-draft' when a real directory sits at that path, whatever the draft record says; '' otherwise. */
	private static function source_draft_dir() {
		$source = get_option( 'wpvibe_draft_source' );
		if ( ! WPVibe_Draft_Lock::valid_slug( $source ) ) {
			return '';
		}
		$slug = $source . '-wpvibe-draft';
		$path = get_theme_root() . '/' . $slug;
		clearstatcache( true, $path );
		if ( is_link( $path ) || ! is_dir( $path ) || $slug === get_option( 'stylesheet' ) || $slug === get_option( 'template' ) ) {
			return '';
		}
		return $slug;
	}

	/** Taken back only when the folder is exactly what create would have made and carries create's proof; the source record is AI-writable. */
	private static function adoptable( $slug ) {
		$root   = get_theme_root();
		$source = (string) get_option( 'wpvibe_draft_source' );
		return $source === get_option( 'stylesheet' )
			&& is_dir( $root . '/' . $source ) && ! is_link( $root . '/' . $source )
			&& is_file( $root . '/' . $slug . '/style.css' ) && ! is_link( $root . '/' . $slug . '/style.css' )
			&& self::is_wpvibe_draft( $root . '/' . $slug );
	}

	private function adopt( $slug ) {
		// When this folder was copied from the live theme is unknown, so it has no record of the live theme's files.
		delete_option( self::SOURCE_FILES_OPTION );
		update_option( 'wpvibe_draft_theme', $slug );
		if ( get_option( 'wpvibe_draft_theme' ) !== $slug || ! WPVibe_Draft_Lock::valid_draft() ) {
			delete_option( 'wpvibe_draft_theme' );
			return WPVibe_Draft_Lock::conflict();
		}
		return rest_ensure_response( array(
			'status'      => 'adopted',
			'draft_slug'  => $slug,
			'source_slug' => (string) get_option( 'wpvibe_draft_source' ),
			'message'     => sprintf(
				/* translators: %s: theme directory name */
				__( 'Found the folder of an earlier WPVibe draft (\'%s\') whose record had been lost, and re-registered it as the draft. No files were changed. It keeps any unpublished edits from before, and it may predate recent changes to the live theme, so check it with the user before publishing. To start over from the live theme instead, delete_draft_theme deletes this folder and its edits.', 'vibe-ai' ),
				$slug
			),
		) );
	}

	private static function untracked_error( $slug ) {
		$source = (string) get_option( 'wpvibe_draft_source' );
		$message = sprintf(
			/* translators: 1: theme directory name, 2: theme directory name */
			__( 'The folder \'wp-content/themes/%1$s\' is left from an earlier WPVibe draft of \'%2$s\', but no draft is on record for it, so WPVibe left it untouched. It may hold unpublished edits. Ask the user whether to keep it. To discard it, remove or rename the folder with the host file manager or SFTP (copy anything worth keeping first); create_draft_theme then clears the leftover record and starts a fresh draft.', 'vibe-ai' ),
			$slug,
			$source
		);
		if ( $source !== get_option( 'stylesheet' ) && is_file( get_theme_root() . '/' . $slug . '/style.css' ) && self::is_wpvibe_draft( get_theme_root() . '/' . $slug ) ) {
			$message .= ' ' . sprintf(
				/* translators: %s: theme directory name */
				__( 'To keep editing it instead, \'%s\' must be the active theme when create_draft_theme runs; it then re-registers the folder as the draft.', 'vibe-ai' ),
				$source
			);
		}
		return new WP_Error(
			'draft_conflict',
			$message,
			WPVibe_Error_Contract::data( 'invalid_input', false, array(
				'status'      => 409,
				'reason'      => 'untracked_draft_dir',
				'draft_slug'  => false,
				'source_slug' => $source,
				'draft_dir'   => $slug,
			) )
		);
	}

	private static function clear_draft_records() {
		foreach ( array( 'wpvibe_draft_theme', 'wpvibe_draft_source', 'wpvibe_preview_token', 'wpvibe_preview_token_issued', self::SOURCE_FILES_OPTION ) as $key ) {
			delete_option( $key );
		}
		if ( class_exists( 'WPVibe_Preview' ) ) {
			WPVibe_Preview::clear_cookie();
		}
		return ! get_option( 'wpvibe_draft_theme' ) && ! get_option( 'wpvibe_draft_source' );
	}

	/** A draft record whose folder is gone; the data lets the Worker name the exact recovery. */
	public static function missing_error() {
		$draft = (string) get_option( 'wpvibe_draft_theme' );
		return new WP_Error(
			'draft_missing',
			sprintf(
				/* translators: %s: theme directory name */
				__( 'Draft theme directory not found. The draft record points at \'%s\', but that folder is gone, so its unpublished edits cannot be recovered through WPVibe. Run create_draft_theme: it clears the stale record (no files are deleted) and starts a fresh draft from the live theme.', 'vibe-ai' ),
				$draft
			),
			WPVibe_Error_Contract::data( 'not_found', false, array(
				'status'      => 404,
				'reason'      => 'draft_folder_missing',
				'draft_slug'  => $draft,
				'source_slug' => (string) get_option( 'wpvibe_draft_source' ),
			) )
		);
	}

	/** Remove a leftover draft directory only when every file in it is a copy, or truncated copy, of the live theme. */
	private function clear_partial_copy( $source, $dest, $draft_slug ) {
		if ( is_link( $dest ) || ! is_dir( $dest ) || file_exists( $dest . '/style.css' ) || is_link( $dest . '/style.css' ) ) {
			return false;
		}
		$theme = wp_get_theme( $draft_slug );
		if ( $theme && $theme->exists() ) {
			return false;
		}
		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $dest, RecursiveDirectoryIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::SELF_FIRST
			);
			foreach ( $iterator as $item ) {
				$src_path = $source . '/' . $iterator->getSubPathName();
				if ( $item->isLink() || is_link( $src_path ) ) {
					return false;
				}
				if ( $item->isDir() ) {
					if ( ! is_dir( $src_path ) ) {
						return false;
					}
					continue;
				}
				if ( ! $item->isFile() || ! is_file( $src_path ) ) {
					return false;
				}
				if ( $item->getSize() > filesize( $src_path ) || ! $this->is_prefix_copy( $item->getPathname(), $src_path ) ) {
					return false;
				}
			}
		} catch ( \Exception $e ) {
			return false;
		}
		$this->delete_directory( $dest );
		clearstatcache( true, $dest );
		return ! file_exists( $dest ) && ! is_link( $dest );
	}

	private function is_prefix_copy( $copied_path, $source_path ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$copied = @fopen( $copied_path, 'rb' );
		$source = @fopen( $source_path, 'rb' );
		$same   = false !== $copied && false !== $source;
		while ( $same && ! feof( $copied ) ) {
			$chunk = fread( $copied, 65536 );
			if ( false === $chunk ) {
				$same = false;
				break;
			}
			if ( '' === $chunk ) {
				continue;
			}
			$same = fread( $source, strlen( $chunk ) ) === $chunk;
		}
		if ( false !== $copied ) {
			fclose( $copied );
		}
		if ( false !== $source ) {
			fclose( $source );
		}
		// phpcs:enable
		return $same;
	}

	private function orphan_error( $draft_slug ) {
		return new WP_Error(
			'draft_orphan',
			sprintf(
				/* translators: %s: theme directory name */
				__( 'A leftover directory \'wp-content/themes/%s\' blocks creating the draft. It is not the draft on record, and WPVibe only removes a leftover that is an unmodified partial copy of the live theme, so it was left in place. Remove or rename it with the host file manager or SFTP (copy anything you want to keep first), then create the draft again.', 'vibe-ai' ),
				$draft_slug
			),
			WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 409, 'orphan_dir' => $draft_slug ) )
		);
	}

	/**
	 * Publish the draft theme — replace live theme files with draft.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	/** First candidate slug that is actually installed, or '' when none is.
	 * switch_theme() does no validation, so an unchecked slug white-screens the
	 * site just as surely as the fatal the rollback is undoing. */
	private static function first_existing_theme( array $candidates, $was_active = '' ) {
		foreach ( $candidates as $slug ) {
			$slug = (string) $slug;
			if ( '' === $slug ) {
				continue;
			}
			$theme = wp_get_theme( $slug );
			// The theme the site was running goes back as it was; any other must be one the network allows (#1653).
			if ( $theme && $theme->exists() && ( $slug === (string) $was_active || self::network_allows( $slug ) ) ) {
				return $slug;
			}
		}
		return '';
	}

	/** On multisite, whether the network allows the theme for this site, the rule `theme activate` follows (#1624, #1653). */
	private static function network_allows( $slug ) {
		return ! is_multisite() || wp_get_theme( $slug )->is_allowed();
	}

	/**
	 * Remove the publish's rollback folder once it is no longer needed (#1624). A live theme that was a symbolic link
	 * moved here as the link itself: only the link goes, never the files it points to.
	 *
	 * @return bool Whether it is gone.
	 */
	private function drop_rollback_folder( $backup_dir ) {
		if ( is_link( $backup_dir ) ) {
			return WPVibe_Theme_Backup::fs()->delete( $backup_dir, false, 'f' ) || ! is_link( $backup_dir );
		}
		return ! is_wp_error( $this->delete_directory( $backup_dir ) ) || ! is_dir( $backup_dir );
	}

	/**
	 * Put the backup back live and the published tree back into the draft slot. Once the previous theme is live again,
	 * this publish's archive goes: it is a copy of the live theme, and as the newest it would make the next restore put
	 * the live theme over itself and prune the real previous version (#1629 review). Kept while the live theme may be
	 * damaged.
	 */
	/** A rolled-back publish puts back the source's theme mods it replaced (#2200). */
	private static function put_back_theme_mods( $source_slug, $carried, $before ) {
		if ( ! $carried ) {
			return;
		}
		if ( false === $before ) {
			delete_option( 'theme_mods_' . $source_slug );
		} else {
			update_option( 'theme_mods_' . $source_slug, $before );
		}
	}

	private function rollback_publish( $live_dir, $backup_dir, $draft_dir, $swapped_by_rename, $source_slug, $had_live = true, $previous_active = '', $archived = '' ) {
		// From here the previous theme goes back live: a rollback that stops or fails part way is finished that way, with the
		// published tree moved back into the draft slot, never kept as a finished publish (#1691 review).
		// A draft folder already there (the publish copied it rather than moving it) is whole.
		$draft_was_there = is_dir( $draft_dir );
		if ( $had_live ) {
			WPVibe_Theme_Backup::swap_phase( 'aside', true, $draft_was_there );
		}
		$draft_back = WPVibe_Theme_Backup::move( $live_dir, $draft_dir ) || ! is_wp_error( $this->copy_directory( $live_dir, $draft_dir ) );
		if ( $draft_back && $had_live ) {
			// The published tree is whole in the draft slot: what stays in the live folder is a copy that can go.
			WPVibe_Theme_Backup::swap_phase( 'aside', true, true );
		}
		if ( ! $draft_back && ! $draft_was_there ) {
			// A partial copy: the live folder still holds the whole published tree, which a later settle moves back.
			$this->delete_directory( $draft_dir );
		}
		if ( $draft_back && is_dir( $live_dir ) ) {
			$this->delete_directory( $live_dir );
		}
		if ( $draft_back ) {
			self::mark_draft( $draft_dir );
		}
		if ( ! $had_live ) {
			// A brand-new theme had no live copy to back up: the source slug's
			// directory was just moved into the draft slot, so re-activating it
			// would point the site at nothing. Go back to whatever was active
			// before the publish, and only to a theme that is really on disk.
			wp_clean_themes_cache();
			$target = self::first_existing_theme( array( $previous_active === $source_slug ? '' : $previous_active, WP_DEFAULT_THEME ), $previous_active );
			if ( '' !== $target ) {
				switch_theme( $target );
			}
			if ( class_exists( 'WPVibe_CLI' ) ) {
				try {
					( new WPVibe_CLI() )->purge_all_caches();
				} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				}
			}
			if ( '' === $target ) {
				return __( 'no installed theme the network allows could be activated in its place, so the site is still on the failed theme. Install or restore a working theme from the host file manager.', 'vibe-ai' );
			}
			return $draft_back
				? sprintf( /* translators: %s: theme slug */ __( '\'%s\' is live again and the draft is intact for editing.', 'vibe-ai' ), $target )
				: sprintf( /* translators: %s: theme slug */ __( '\'%s\' is live again, but the draft could not be restored; recreate it.', 'vibe-ai' ), $target );
		}
		// The published tree could not leave the live folder and has no other whole copy: nothing is copied over it (#1691
		// review). The swap record stays at "aside", so the next settle moves it into the draft slot, then the previous
		// theme back.
		$hold = ! $draft_back && ! $draft_was_there;
		if ( ! $draft_back && $draft_was_there ) {
			// The draft is whole in its own folder: the live copy of it goes, so the previous theme moves in cleanly.
			$this->delete_directory( $live_dir );
		}
		$live_back = ! $hold && ( WPVibe_Theme_Backup::move( $backup_dir, $live_dir ) || ! is_wp_error( $this->copy_directory( $backup_dir, $live_dir ) ) );
		// Copied back, the rollback folder is redundant, and no -wpvibe-backup theme folder may stay (#1624).
		if ( $live_back ) {
			WPVibe_Theme_Backup::swap_phase( 'archived' );
			$this->drop_rollback_folder( $backup_dir );
			WPVibe_Theme_Backup::discard( $archived );
		}
		wp_clean_themes_cache();
		// Back to the theme the site was actually running: publishing activates
		// the source, so when the site was on a different theme a failed publish
		// must not leave that switch in place.
		$restore = self::first_existing_theme( array( $previous_active, $source_slug ), $previous_active );
		if ( '' !== $restore ) {
			switch_theme( $restore );
		}
		if ( class_exists( 'WPVibe_CLI' ) ) {
			try {
				( new WPVibe_CLI() )->purge_all_caches();
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			}
		}
		if ( $live_back && $draft_back ) {
			return __( 'the previous theme is live again and the draft is intact for editing.', 'vibe-ai' );
		}
		if ( $live_back ) {
			return __( 'the previous theme is live again, but the draft could not be restored; recreate it from the live theme.', 'vibe-ai' );
		}
		if ( $hold ) {
			return sprintf(
				/* translators: 1: live dir, 2: backup dir, 3: theme slug */
				__( 'ROLLBACK FAILED: the server refused to move the published theme out of \'%1$s\', so it is still live, and the previous theme is whole at \'%2$s\'. WPVibe moves the published theme back into the draft and the previous one back to \'%1$s\' the next time an administrator opens wp-admin. To recover the site now, rename \'%1$s\' to \'%1$s-wpvibe-draft\' and \'%2$s\' to \'%1$s\' with SFTP or the host file manager; if that folder is gone, run the WP-CLI command "theme restore-backup %3$s".', 'vibe-ai' ),
				self::site_relative( $live_dir ),
				self::site_relative( $backup_dir ),
				$source_slug
			);
		}
		return sprintf(
			/* translators: 1: backup dir, 2: live dir, 3: theme slug */
			__( 'RESTORE FAILED: the previous theme is at \'%1$s\'. WPVibe moves it back to \'%2$s\' the next time an administrator opens wp-admin. To recover the site now, move it there by hand (SFTP or the host file manager); if that folder is gone, run the WP-CLI command "theme restore-backup %3$s".', 'vibe-ai' ),
			self::site_relative( $backup_dir ),
			self::site_relative( $live_dir ),
			$source_slug
		);
	}

	/** @param string|null $saved "keep" leaves clashing live Site Editor rows in place; anything else sets them aside. */
	public function publish( $saved = null ) {
		return WPVibe_Draft_Lock::run( function () use ( $saved ) {
			$result = $this->publish_locked( $saved );
			// Whatever path returned, the swap record now says where the previous theme is: a rollback that could not put it
			// back is tried once more here, and a request that dies before this line is put right by the next admin load.
			$settled = WPVibe_Theme_Backup::settle_swap();
			if ( 'healed' === $settled && is_wp_error( $result ) ) {
				$result = new WP_Error(
					$result->get_error_code(),
					$result->get_error_message() . ' ' . __( 'WPVibe then put the previous theme back in place, so the live theme is as it was before this publish.', 'vibe-ai' ),
					$result->get_error_data()
				);
			}
			return $result;
		} );
	}

	private function publish_locked( $saved = null ) {
		if ( get_option( 'wpvibe_draft_theme' ) && ! WPVibe_Draft_Lock::valid_draft() ) {
			return WPVibe_Draft_Lock::conflict();
		}
		$draft_slug  = get_option( 'wpvibe_draft_theme' );
		$source_slug = get_option( 'wpvibe_draft_source' );

		if ( ! $draft_slug || ! $source_slug ) {
			return self::no_draft_error( __( 'No draft theme to publish.', 'vibe-ai' ) );
		}

		$theme_root = get_theme_root();
		$draft_dir  = $theme_root . '/' . $draft_slug;
		$live_dir   = $theme_root . '/' . $source_slug;
		$backup_dir = $theme_root . '/' . $source_slug . '-wpvibe-backup';

		// A publish or restore that died part way left this theme's folder aside, or the live one missing: put it right
		// first. A leftover beside the live theme is kept as a backup zip before it goes; one the theme lost is moved back.
		WPVibe_Theme_Backup::settle( $source_slug );

		if ( file_exists( $live_dir ) && ! is_dir( $live_dir ) ) {
			return WPVibe_Draft_Lock::conflict();
		}
		if ( is_link( $backup_dir ) || ( file_exists( $backup_dir ) && ! is_dir( $backup_dir ) ) ) {
			return WPVibe_Draft_Lock::conflict();
		}

		if ( ! is_dir( $draft_dir ) ) {
			return self::missing_error();
		}

		// Publishing replaces the live theme with the draft, so live changes made since the draft was copied (a deploy, SFTP,
		// another tool) would leave the site with no word: the first publish after them is refused, naming them (#1732).
		$live_changes = self::live_changes_since_draft( $live_dir );
		if ( null !== $live_changes ) {
			$shown = array_slice( $live_changes, 0, 10 );
			$which = $live_changes
				? implode( ', ', $shown ) . ( count( $live_changes ) > 10 ? ' ' . sprintf( /* translators: %d: number of further files */ __( 'and %d more', 'vibe-ai' ), count( $live_changes ) - 10 ) : '' )
				: __( 'too many files to list', 'vibe-ai' );
			return WPVibe_Draft_Lock::conflict_because(
				'live_theme_changed',
				sprintf(
					/* translators: 1: theme folder, 2: comma-separated file paths, or a note that there are too many to list */
					__( 'The live theme \'%1$s\' changed after this draft was copied from it (%2$s). Publishing replaces the live theme with the draft, so those changes would be gone from the live site (the backup zip would still hold them). Nothing was changed, and the draft is kept. Tell the user which files changed. If the changes should stay, bring them into the draft first. Publishing again goes ahead and replaces them, so publish again only once the user says to.', 'vibe-ai' ),
					$source_slug,
					$which
				),
				'invalid_input',
				array( 'changed_files' => $shown ),
				true
			);
		}

		// The approved preview rendered without these rows, so setting them aside is the default; "keep" is an explicit choice.
		$clashing = self::clashing_customizations( $source_slug, $draft_slug );
		$saved    = 'keep' === $saved ? 'keep' : 'set_aside';

		// Read now: wp_clean_themes_cache() below deletes the update_themes transient this needs.
		$update_warning = self::wporg_update_warning( $source_slug, $draft_dir, true );

		// Unfiltered: WPVibe_Preview filters 'stylesheet' to the draft slug when a
		// preview token is present, and rolling back onto the draft would
		// re-activate the very theme that just fataled.
		$previous_active = (string) get_option( 'stylesheet' );
		$had_live        = is_dir( $live_dir );

		// Publishing activates the source theme, so on multisite it must be one the network allows for this site, as for
		// `theme activate` (WordPress.org review finding 3, #1653); refused before anything moves. Publishing over the active
		// theme switches nothing.
		if ( $previous_active !== $source_slug && ! self::network_allows( $source_slug ) ) {
			return new WP_Error(
				'theme_not_allowed',
				$had_live
					? sprintf(
						/* translators: %s: theme slug */
						__( 'Publishing this draft would activate the theme \'%s\', which is not enabled for this site, so nothing was changed and the draft is kept. On a multisite network, a network administrator enables it in Network Admin > Themes, or for this site in Network Admin > Sites > Edit > Themes.', 'vibe-ai' ),
						$source_slug
					)
					: sprintf(
						/* translators: %s: theme slug */
						__( 'This draft is a new theme, \'%s\', and publishing it would make it the active theme. On a multisite network a site can only activate a theme the network has enabled, and the network can\'t enable one that isn\'t installed yet, so nothing was changed and the draft is kept. A network administrator can install the theme for the network, enable it in Network Admin > Themes, and then the draft can be published over it.', 'vibe-ai' ),
						$source_slug
					),
				WPVibe_Error_Contract::data( 'capability_role', false, array( 'status' => 403 ) )
			);
		}

		// Capture the clean original name BEFORE the live dir is overwritten; strips any accumulated draft suffix.
		$original_name = preg_replace( '/(\s*\((?:WPVibe )?Draft\))+$/', '', wp_get_theme( $had_live ? $source_slug : $draft_slug )->get( 'Name' ) );

		// Backup the current live theme. Each step must succeed before the
		// next; if backup fails we abort BEFORE touching the live theme.
		if ( ! $had_live && ( file_exists( $backup_dir ) || is_link( $backup_dir ) ) ) {
			return WPVibe_Draft_Lock::conflict();
		}
		// What settle() could not keep as a zip and remove (it holds symbolic links, a site runs on it, the archive could not
		// be written) may be the only copy of a theme: never deleted here (#1624).
		if ( is_dir( $backup_dir ) ) {
			return new WP_Error(
				'cleanup_failed',
				sprintf(
					/* translators: %s: directory path */
					__( 'The folder \'%s\' from an earlier publish is still in the themes folder, and WPVibe could not keep it as a backup zip and remove it (it holds symbolic links, a site uses it as its theme, or the backup could not be written under uploads). Nothing was changed; the live theme is untouched. Move that folder out of wp-content/themes with SFTP or the host file manager (it may be the only copy of an earlier version), then publish again.', 'vibe-ai' ),
					self::site_relative( $backup_dir )
				),
				WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 500 ) )
			);
		}

		// The live theme's backup is a zip under uploads, not a theme folder (WordPress.org review 11-17, #1624). It is
		// written first, so a backup that can't be written stops the publish before the live theme is touched. The
		// -wpvibe-backup folder below only carries this request's own rollback and is gone once the publish succeeds.
		$archived = '';
		if ( $had_live && ! is_link( $live_dir ) ) {
			// Older archives are pruned only once the publish succeeds, so a failed one keeps the backup before it.
			$archived = WPVibe_Theme_Backup::archive( $live_dir, $source_slug, false );
			if ( is_wp_error( $archived ) ) {
				return new WP_Error(
					'backup_failed',
					sprintf(
						/* translators: %s: error message */
						__( 'Could not back up the live theme before publishing: %s The live theme is intact; nothing was modified. Fix the underlying filesystem issue (permissions, disk space) and retry.', 'vibe-ai' ),
						self::site_relative( $archived->get_error_message() )
					),
					WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 500 ) )
				);
			}
		}

		// If the live theme directory is missing (a prior interrupted publish or
		// a manual delete left no source on disk), there is nothing to back up
		// and nothing to delete — proceed straight to the swap.
		// Prefer rename() for both legs: it needs write permission only on the
		// themes PARENT directory, not recursive delete rights inside the live
		// theme (shared hosts with mixed file ownership fail delete_directory
		// but allow the rename), and the swap window is near-atomic.
		$swapped_by_rename = false;
		if ( is_dir( $live_dir ) ) {
			// From here until the publish returns, the record says where the previous theme is, so a request that dies part
			// way is finished or undone by the next admin load (WPVibe_Theme_Backup::settle_swap).
			WPVibe_Theme_Backup::swap_begin( 'publish', $source_slug, $archived, $draft_slug );
			if ( WPVibe_Theme_Backup::move( $live_dir, $backup_dir ) ) {
				$swapped_by_rename = true;
				WPVibe_Theme_Backup::swap_phase( 'aside' );
			} else {
				$backup_result = $this->copy_directory( $live_dir, $backup_dir );
				if ( is_wp_error( $backup_result ) ) {
					// The live theme is untouched: the archive just written would be a newer copy of it (see rollback_publish),
					// and the partial copy goes once the publish returns.
					WPVibe_Theme_Backup::discard( $archived );
					return new WP_Error(
						'backup_failed',
						sprintf(
							/* translators: %s: error message */
							__( 'Could not back up the live theme before publishing: %s The live theme is intact; nothing was modified. Fix the underlying filesystem issue (permissions, disk space) and retry.', 'vibe-ai' ),
							self::site_relative( $backup_result->get_error_message() )
						),
						WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 500 ) )
					);
				}

				// The previous theme is whole in the rollback folder now, before any of the live folder goes.
				WPVibe_Theme_Backup::swap_phase( 'aside' );
				$deleted_live = $this->delete_directory( $live_dir );
				if ( is_wp_error( $deleted_live ) ) {
					// Part of the live theme may be gone: copy the whole previous version back over it now.
					if ( ! is_wp_error( $this->copy_directory( $backup_dir, $live_dir ) ) ) {
						WPVibe_Theme_Backup::swap_phase( 'archived' );
						WPVibe_Theme_Backup::discard( $archived );
						return new WP_Error(
							'delete_live_failed',
							sprintf(
								/* translators: 1: live dir, 2: error message */
								__( 'Could not delete the live theme directory \'%1$s\' before replacing it: %2$s WPVibe copied the previous version back over it, so the live theme is as it was and nothing was published. Fix the folder permissions, then publish again.', 'vibe-ai' ),
								self::site_relative( $live_dir ),
								self::site_relative( $deleted_live->get_error_message() )
							),
							WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 500 ) )
						);
					}
					return new WP_Error(
						'delete_live_failed',
						sprintf(
							/* translators: 1: live dir, 2: error message, 3: backup dir, 4: theme slug */
							__( 'Could not delete the live theme directory \'%1$s\' before replacing it: %2$s and copying the previous version back failed too. A complete copy is at \'%3$s\', which WPVibe moves back the next time an administrator opens wp-admin. To recover now, remove \'%1$s\' and rename that folder to it with SFTP or the host file manager; if it is gone, run the WP-CLI command "theme restore-backup %4$s".', 'vibe-ai' ),
							self::site_relative( $live_dir ),
							self::site_relative( $deleted_live->get_error_message() ),
							self::site_relative( $backup_dir ),
							$source_slug
						),
						WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 500 ) )
					);
				}
			}
		}

		// Move draft to live: rename first, copy as fallback.
		$result = WPVibe_Theme_Backup::move( $draft_dir, $live_dir ) ? true : $this->copy_directory( $draft_dir, $live_dir );
		if ( ! is_wp_error( $result ) ) {
			WPVibe_Theme_Backup::swap_phase( 'live' );
		}
		if ( is_wp_error( $result ) ) {
			// Rollback. A rename-swap rolls back with the reverse rename (same
			// permission envelope as the swap that just succeeded); the copy
			// path rolls back by copying. If rollback itself fails the site is
			// in an unrecoverable state by automation; we have to tell the
			// user precisely how to fix it by hand.
			// A move never lands on an existing folder: what the failed copy made there is part of the draft, which is still whole.
			$rollback_ok = $swapped_by_rename
				? ! is_wp_error( $this->delete_directory( $live_dir ) ) && WPVibe_Theme_Backup::move( $backup_dir, $live_dir )
				: ! is_wp_error( $this->copy_directory( $backup_dir, $live_dir ) );
			if ( ! $rollback_ok ) {
				return new WP_Error(
					'publish_and_rollback_failed',
					sprintf(
						/* translators: 1: publish error, 2: rollback error, 3: backup dir, 4: live dir, 5: theme slug */
						__( 'Publish failed (%1$s) AND rollback failed (%2$s). The live theme directory may be empty or incomplete; a full copy of the previous theme is at \'%3$s\', which WPVibe moves back to \'%4$s\' the next time an administrator opens wp-admin. To recover now, move it there by hand (SFTP or the host file manager); if that folder is gone, run the WP-CLI command "theme restore-backup %5$s".', 'vibe-ai' ),
						self::site_relative( $result->get_error_message() ),
						__( 'restoring the backup also failed', 'vibe-ai' ),
						self::site_relative( $backup_dir ),
						self::site_relative( $live_dir ),
						$source_slug
					),
					WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 500 ) )
				);
			}
			WPVibe_Theme_Backup::swap_phase( 'archived' );
			if ( ! $swapped_by_rename ) {
				$this->delete_directory( $backup_dir );
			}
			WPVibe_Theme_Backup::discard( $archived );
			return $result;
		}
		self::unmark_draft( $live_dir );

		// Restore the original theme name in style.css.
		$style_path = $live_dir . '/style.css';
		$fs         = wpvibe_fs();
		if ( $fs && $fs->exists( $style_path ) ) {
			$style = $fs->get_contents( $style_path );
			if ( false !== $style ) {
				$style   = preg_replace( '/^Theme Name:\s*.+$/m', 'Theme Name: ' . $original_name, $style );
				$written = $fs->put_contents( $style_path, $style, FS_CHMOD_FILE );
				if ( ! $written ) {
					// Moved by rename, the draft folder is live now and a record left pointing at it reads as "that folder is gone" (#871).
					// Copied, the draft is still there and keeps its record.
					if ( ! is_dir( $draft_dir ) ) {
						self::clear_draft_records();
					} else {
						// The live theme holds the draft's files now: the next publish must not call them live changes (#1732).
						self::record_source_files( $live_dir );
					}
					// The draft is live; the previous version is the archive, not this folder (#1624).
					$this->drop_rollback_folder( $backup_dir );
					if ( $archived ) {
						WPVibe_Theme_Backup::prune( $source_slug, $archived );
					}
					return new WP_Error(
						'name_restore_failed',
						sprintf(
							/* translators: 1: source slug, 2: original theme name */
							__( 'Published draft to \'%1$s\', but could not write style.css to restore the original theme name. The live theme is functional but will display \'%2$s (WPVibe Draft)\' instead of its original name in wp-admin. Edit style.css manually to fix.', 'vibe-ai' ),
							$source_slug,
							$original_name
						),
						WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 500 ) )
					);
				}
			}
		}

		// Invalidate theme header cache so wp-admin shows the restored name immediately.
		wp_clean_themes_cache();

		// A draft that was the active theme holds the site's Customizer settings (logo, Additional CSS) in its own theme mods
		// (#2200). A source that had no folder before this publish takes them, over any it kept from before its folder went;
		// a live theme's own are never replaced. Core then maps menu locations on the switch, as for any theme switch.
		$source_mods_before = get_option( 'theme_mods_' . $source_slug );
		$draft_mods         = get_option( 'theme_mods_' . $draft_slug );
		$mods_carried       = is_array( $draft_mods ) && ( false === $source_mods_before || ! $had_live );
		if ( $mods_carried ) {
			update_option( 'theme_mods_' . $source_slug, $draft_mods );
		}

		// Ensure the original theme is active.
		switch_theme( $source_slug );

		// Before the purge and the health check, so both see the final rows and a failure can undo them.
		$this->settle_log = array();
		try {
			$settled = $this->settle_saved_customizations( $source_slug, $draft_slug, $clashing, $saved );
		} catch ( \Throwable $e ) {
			$unmoved = $this->unsettle();
			self::put_back_theme_mods( $source_slug, $mods_carried, $source_mods_before );
			$rolled  = $this->rollback_publish( $live_dir, $backup_dir, $draft_dir, $swapped_by_rename, $source_slug, $had_live, $previous_active, $archived );
			return new WP_Error(
				'publish_rolled_back',
				$unmoved
					/* translators: 1: error message, 2: post IDs, 3: rollback outcome */
					? sprintf( __( 'Published, then moving the saved Site Editor customizations failed (%1$s). WPVibe could not put back these rows: %2$s. The publish was rolled back: %3$s', 'vibe-ai' ), $e->getMessage(), '#' . implode( ', #', $unmoved ), $rolled )
					/* translators: 1: error message, 2: rollback outcome */
					: sprintf( __( 'Published, then moving the saved Site Editor customizations failed (%1$s), so they were put back and the publish was rolled back: %2$s', 'vibe-ai' ), $e->getMessage(), $rolled ),
				WPVibe_Error_Contract::data( 'wp_core', true, array( 'status' => 500 ) )
			);
		}

		// Publish replaced live templates in place; switch_theme's action only
		// reaches engines that hook it (LiteSpeed, WP Rocket). Flush the rest
		// too, or visitors keep the old theme's cached HTML.
		if ( class_exists( 'WPVibe_CLI' ) ) {
			try {
				( new WPVibe_CLI() )->purge_all_caches();
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- a cache-engine failure must never fail a completed publish.
			}
		}

		// A valid-but-fatal functions.php passes php -l and white-screens the
		// site; render once and put everything back if it does (#78).
		$health_note = null;
		$health      = WPVibe_PHP_Guard::render_health_check( $health_note );
		if ( is_wp_error( $health ) ) {
			$unmoved = $this->unsettle();
			self::put_back_theme_mods( $source_slug, $mods_carried, $source_mods_before );
			$rolled  = $this->rollback_publish( $live_dir, $backup_dir, $draft_dir, $swapped_by_rename, $source_slug, $had_live, $previous_active, $archived );
			if ( $unmoved ) {
				/* translators: %s: post IDs */
				$rolled .= ' ' . sprintf( __( 'WPVibe could not put back these saved Site Editor rows: %s.', 'vibe-ai' ), '#' . implode( ', #', $unmoved ) );
			}
			$health_data = $health->get_error_data();
			return new WP_Error(
				'publish_rolled_back',
				! empty( $health_data['wp_fatal'] )
					? sprintf(
						/* translators: 1: what the front page returned, 2: rollback outcome */
						__( 'Published, then the site failed to render (%1$s), so the publish was rolled back: %2$s Fix the draft (a runtime fatal in functions.php is the usual cause: an undefined function, or a function or class declared twice) and publish again.', 'vibe-ai' ),
						$health->get_error_message(),
						$rolled
					)
					: sprintf(
						/* translators: 1: what the front page returned, 2: rollback outcome */
						__( 'Published, then the site failed to render (%1$s), so the publish was rolled back: %2$s The front page did not return a WordPress error page, so the cause may be outside the theme: a firewall, a host error page, or a maintenance or coming-soon page answering logged-out visitors. Open the homepage in a private window to see what visitors get. If it is blank or a server error, check the PHP error log for a fatal from the draft. Then publish again.', 'vibe-ai' ),
						$health->get_error_message(),
						$rolled
					),
				WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 422, 'render' => $health->get_error_message() ) )
			);
		}

		// Cleanup. The previous version lives on as the archive written above.
		$this->delete_directory( $draft_dir );
		$leftover = ! $this->drop_rollback_folder( $backup_dir );
		if ( $archived ) {
			WPVibe_Theme_Backup::prune( $source_slug, $archived );
		}
		// The preview token too: an old preview link must not show the next draft before its leftover rows are parked.
		self::clear_draft_records();
		self::record_draft_event( 'published' );

		WPVibe_Change_Tracker::mark( array(
			'summary'      => 'Draft theme published',
			'action_label' => 'View Site',
			'url'          => home_url( '/' ),
			'admin_url'    => home_url( '/' ),
		) );

		if ( $had_live && $archived ) {
			/* translators: %s: theme slug */
			$message = sprintf( __( 'Draft published to \'%1$s\'. The previous version is backed up as a zip under uploads; to put it back, run the WP-CLI command "theme restore-backup %1$s".', 'vibe-ai' ), $source_slug );
		} elseif ( $had_live ) {
			/* translators: %s: theme slug */
			$message = sprintf( __( 'Draft published to \'%s\'. Its previous folder was a link or held no files, so no backup was made.', 'vibe-ai' ), $source_slug );
		} else {
			/* translators: %s: theme slug */
			$message = sprintf( __( 'New theme \'%s\' published. No existing theme directory was replaced; no theme backup was created.', 'vibe-ai' ), $source_slug );
		}
		if ( $leftover ) {
			/* translators: %s: folder */
			$message .= ' ' . sprintf( __( 'WPVibe could not delete the temporary folder \'%s\' the publish used, and tries again the next time an administrator opens wp-admin; you can also delete it with SFTP or the host file manager (the backup is the zip, not this folder).', 'vibe-ai' ), self::site_relative( $backup_dir ) );
		}
		if ( $settled['set_aside'] ) {
			$message .= ' ' . sprintf(
				/* translators: 1: list of rows, 2: parking theme slug, 3: post id, 4: live theme slug */
				__( 'Set aside the live theme\'s saved Site Editor customizations that would override this draft (saved global styles, and templates or template parts the draft also has), so they no longer override the published theme: %1$s. They are kept under the theme name \'%2$s\', which no theme uses. To bring one back, run the WP-CLI command "post term set <id> wp_theme %4$s" (for example "post term set %3$d wp_theme %4$s"). If a customization carried over from the preview has the same name, first set that one aside with "post term set <its id> wp_theme %2$s".', 'vibe-ai' ),
				self::describe_rows( $settled['set_aside'] ),
				self::set_aside_slug( $source_slug ),
				$settled['set_aside'][0]['id'],
				$source_slug
			);
		}
		if ( $settled['kept'] ) {
			/* translators: %s: list of rows */
			$message .= ' ' . sprintf( __( 'Kept the live theme\'s saved Site Editor customizations, which override the published files: %s.', 'vibe-ai' ), self::describe_rows( $settled['kept'] ) );
		}
		if ( $settled['moved'] ) {
			/* translators: %s: list of rows */
			$message .= ' ' . sprintf( __( 'Carried the customizations saved during the preview over to the live theme: %s.', 'vibe-ai' ), self::describe_rows( $settled['moved'] ) );
		}
		if ( $settled['left'] ) {
			/* translators: %s: list of rows */
			$message .= ' ' . sprintf(
				/* translators: 1: list of rows, 2: parking theme slug */
				__( 'Set aside these customizations saved during the preview, because the live theme keeps its own saved version: %1$s. They are kept under the theme name \'%2$s\'.', 'vibe-ai' ),
				self::describe_rows( $settled['left'] ),
				self::set_aside_slug( $source_slug )
			);
		}
		if ( $update_warning ) {
			$message .= ' ' . $update_warning;
		}
		if ( $health_note ) {
			$message .= ' ' . $health_note;
		}
		$seedprod_note = class_exists( 'WPVibe_Preview' ) ? WPVibe_Preview::seedprod_theme_note( true ) : '';
		if ( '' !== $seedprod_note ) {
			$message .= ' ' . $seedprod_note;
		}

		return rest_ensure_response( array_filter( array(
			'status'               => 'published',
			'message'              => $message,
			'saved_customizations' => array_filter( $settled ),
			'update_warning'       => $update_warning,
			'seedprod_theme_note'  => $seedprod_note,
			'render_check'         => $health_note,
		) ) );
	}

	/** Rows saved during the preview go live; clashing live rows are parked or kept, as asked. */
	private function settle_saved_customizations( $live_slug, $draft_slug, array $clashing, $mode ) {
		$out    = array( 'set_aside' => array(), 'kept' => array(), 'moved' => array(), 'left' => array() );
		$park   = self::set_aside_slug( $live_slug );
		$styles = function ( $row, $slug ) {
			return 'wp_global_styles' === $row['type'] ? array( 'post_name' => 'wp-global-styles-' . rawurlencode( $slug ) ) : array();
		};
		$key    = function ( $row ) {
			return 'wp_global_styles' === $row['type'] ? $row['type'] : $row['type'] . '/' . $row['name'];
		};
		$taken  = array();
		$clash_ids = array_column( $clashing, 'id' );
		// Core reads the newest global-styles row for a slug, so an empty live one could hide the styles the preview showed.
		$empty_styles = array_filter( self::saved_customizations( $live_slug ), function ( $row ) use ( $clash_ids ) {
			return 'wp_global_styles' === $row['type'] && ! in_array( $row['id'], $clash_ids, true );
		} );
		// The other live styles rows show nothing now, but one of them becomes core's pick once the shown row leaves.
		$park_live_styles = function ( $styled_only ) use ( &$empty_styles, &$out, $park, $live_slug, $styles ) {
			foreach ( $empty_styles as $i => $other ) {
				$styled = self::has_styles( $other['id'] );
				if ( $styled_only && ! $styled ) {
					continue;
				}
				$this->retag( $other, $park, $live_slug, $styles( $other, $park ) );
				if ( $styled ) {
					$out['set_aside'][] = $other;
				}
				unset( $empty_styles[ $i ] );
			}
		};
		foreach ( $clashing as $row ) {
			if ( 'set_aside' === $mode ) {
				// Not the trash: wp-admin has no trash screen for these types, and trashing renames the slug.
				$this->retag( $row, $park, $live_slug, $styles( $row, $park ) );
				$out['set_aside'][] = $row;
				if ( 'wp_global_styles' === $row['type'] ) {
					$park_live_styles( true );
				}
			} else {
				$out['kept'][]         = $row;
				$taken[ $key( $row ) ] = true;
			}
		}
		$draft_rows = self::saved_customizations( $draft_slug );
		$shown      = self::shown_styles_row( $draft_slug );
		foreach ( $draft_rows as $row ) {
			// Only the styles row core shows for the draft is what the preview showed; an empty one would also hide the real live row.
			if ( 'wp_global_styles' === $row['type'] && ( $row['id'] !== $shown || ! self::has_styles( $row['id'] ) ) ) {
				$this->retag( $row, $park, $draft_slug, $styles( $row, $park ) );
				continue;
			}
			if ( isset( $taken[ $key( $row ) ] ) ) {
				// Parked as well, or the next draft under this slug would carry it over unseen.
				$this->retag( $row, $park, $draft_slug, $styles( $row, $park ) + self::live_part_refs( $row['id'], $draft_slug, $live_slug ) );
				$out['left'][] = $row;
				continue;
			}
			if ( 'wp_global_styles' === $row['type'] ) {
				$park_live_styles( false );
			}
			$this->retag( $row, $live_slug, $draft_slug, $styles( $row, $live_slug ) + self::live_part_refs( $row['id'], $draft_slug, $live_slug ) );
			$out['moved'][] = $row;
		}
		return $out;
	}

	// The styles row core itself shows for a theme, in core's own order, so a tie resolves the way the site does.
	private static function shown_styles_row( $slug ) {
		$data = WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme( $slug ) );
		return (int) ( $data['ID'] ?? 0 );
	}

	private $settle_log = array();

	// Fields first: core's template slug filter renames a row whose new theme already has that name.
	private function retag( array $row, $slug, $from, array $fields ) {
		$undo = array( 'id' => $row['id'], 'slug' => $from, 'fields' => array() );
		if ( $fields ) {
			$post = get_post( $row['id'] );
			foreach ( array_keys( $fields ) as $field ) {
				$undo['fields'][ $field ] = $post ? $post->$field : '';
			}
			$updated = wp_update_post( wp_slash( array( 'ID' => $row['id'] ) + $fields ), true );
			// Logged only once something changed, so a rollback never names a row that did not move.
			if ( is_wp_error( $updated ) ) {
				throw new RuntimeException( esc_html( sprintf( 'post #%d: %s', $row['id'], $updated->get_error_message() ) ) );
			}
		}
		$this->settle_log[] = $undo;
		if ( ! self::set_theme_term( $row['id'], $slug ) ) {
			self::set_theme_term( $row['id'], $from );
			throw new RuntimeException( esc_html( sprintf( 'post #%d: could not move it to theme %s (its themes now: %s)', $row['id'], $slug, implode( ', ', self::theme_terms( $row['id'] ) ) ) ) );
		}
	}

	// Add, confirm, then drop the others: core does not check its relationship INSERT, so a failed write must leave the row where it was.
	private static function set_theme_term( $post_id, $slug ) {
		$added = wp_set_object_terms( $post_id, $slug, 'wp_theme', true );
		if ( is_wp_error( $added ) || ! in_array( $slug, self::theme_terms( $post_id ), true ) ) {
			return false;
		}
		$others = array_values( array_diff( self::theme_terms( $post_id ), array( $slug ) ) );
		if ( $others ) {
			$removed = wp_remove_object_terms( $post_id, $others, 'wp_theme' );
			if ( is_wp_error( $removed ) || ! $removed ) {
				return false;
			}
		}
		return array( $slug ) === self::theme_terms( $post_id );
	}

	// Rows saved under a draft slug outlive the draft; parked, so the next draft under that slug does not show them unseen.
	private static function park_draft_rows( $draft_slug, $live_slug ) {
		$park  = self::set_aside_slug( $live_slug );
		$moved = array();
		$stuck = array();
		foreach ( self::saved_customizations( $draft_slug ) as $row ) {
			$post   = get_post( $row['id'] );
			$fields = self::live_part_refs( $row['id'], $draft_slug, $live_slug );
			if ( 'wp_global_styles' === $row['type'] ) {
				$fields['post_name'] = 'wp-global-styles-' . rawurlencode( $park );
			}
			$old = array();
			foreach ( array_keys( $fields ) as $field ) {
				$old[ $field ] = $post ? $post->$field : '';
			}
			// Core's empty styles row is no customization worth naming.
			$named = 'wp_global_styles' !== $row['type'] || self::has_styles( $row['id'] );
			if ( $fields && is_wp_error( wp_update_post( wp_slash( array( 'ID' => $row['id'] ) + $fields ), true ) ) ) {
				if ( $named ) {
					$stuck[] = $row;
				}
				continue;
			}
			if ( ! self::set_theme_term( $row['id'], $park ) ) {
				self::set_theme_term( $row['id'], $draft_slug );
				if ( $old ) {
					wp_update_post( wp_slash( array( 'ID' => $row['id'] ) + $old ) );
				}
				if ( $named ) {
					$stuck[] = $row;
				}
				continue;
			}
			if ( $named ) {
				$moved[] = $row;
			}
		}
		return array( $moved, $stuck );
	}

	// Template-part blocks saved in the preview name the draft slug and render nothing once it is gone.
	private static function live_part_refs( $post_id, $draft_slug, $live_slug ) {
		$post    = get_post( $post_id );
		$content = $post ? (string) $post->post_content : '';
		// serialize_block_attributes() writes "--" as \u002d\u002d.
		$enc     = function ( $slug ) {
			return str_replace( '--', '\\u002d\\u002d', $slug );
		};
		$renamed = str_replace(
			array( '"theme":"' . $draft_slug . '"', '"theme":"' . $enc( $draft_slug ) . '"' ),
			array( '"theme":"' . $live_slug . '"', '"theme":"' . $enc( $live_slug ) . '"' ),
			$content
		);
		return $renamed !== $content ? array( 'post_content' => $renamed ) : array();
	}

	private static function parked_note( array $parked, array $stuck, $live_slug ) {
		$note = ! $parked ? '' : sprintf(
			/* translators: 1: list of rows, 2: parking theme slug, 3: live theme slug */
			__( 'Set aside the customizations saved during a draft preview: %1$s. They are kept under the theme name \'%2$s\', which no theme uses. To bring back a template or template part, run the WP-CLI command "post term set <id> wp_theme %3$s".', 'vibe-ai' ),
			self::describe_rows( $parked ),
			self::set_aside_slug( $live_slug ),
			$live_slug
		);
		if ( in_array( 'wp_global_styles', array_column( $parked, 'type' ), true ) ) {
			$note .= ' ' . __( 'A global styles row comes back the same way, and it replaces the live styles when it is newer than the live global styles row, because WordPress uses the newest one.', 'vibe-ai' );
		}
		if ( $stuck ) {
			/* translators: %s: list of rows */
			$note .= ' ' . sprintf( __( 'Could not set aside these customizations, which stay under the draft theme name, so a preview of a draft under that name shows them: %s.', 'vibe-ai' ), self::describe_rows( $stuck ) );
		}
		return trim( $note );
	}

	private static function theme_terms( $post_id ) {
		$names = wp_get_object_terms( $post_id, 'wp_theme', array( 'fields' => 'names' ) );
		return is_array( $names ) ? array_values( array_map( 'strval', $names ) ) : array();
	}

	/** @return int[] Rows that could not be put back. */
	private function unsettle() {
		$unmoved = array();
		foreach ( array_reverse( $this->settle_log ) as $undo ) {
			// Term back first, so the fields are written where the row's name is unique, as in retag().
			$ok = self::set_theme_term( $undo['id'], $undo['slug'] );
			if ( $undo['fields'] && is_wp_error( wp_update_post( wp_slash( array( 'ID' => $undo['id'] ) + $undo['fields'] ), true ) ) ) {
				$ok = false;
			}
			if ( ! $ok ) {
				$unmoved[] = (int) $undo['id'];
			}
		}
		$this->settle_log = array();
		return array_values( array_unique( $unmoved ) );
	}

	/**
	 * Remember how the last draft ended so a later no_draft error can say
	 * WHY there is no draft (agents kept asking for previews of drafts they
	 * had just published or deleted, then looped on the bare message).
	 */
	public static function record_draft_event( $action ) {
		update_option( 'wpvibe_last_draft_event', array( 'action' => $action, 'at' => time() ), false );
	}

	/**
	 * Build a no_draft WP_Error whose message explains what happened to the
	 * last draft, when the plugin knows.
	 *
	 * @param string $base Base message ending in a period.
	 * @return WP_Error
	 */
	public static function no_draft_error( $base ) {
		$event = get_option( 'wpvibe_last_draft_event' );
		$extra = array( 'status' => 400 );
		if ( is_array( $event ) && ! empty( $event['action'] ) && ! empty( $event['at'] ) ) {
			$when = human_time_diff( (int) $event['at'], time() );
			$base .= 'published' === $event['action']
				/* translators: %s: human-readable time difference */
				? ' ' . sprintf( __( 'The last draft was published %s ago; those changes are already on the live site, so no draft is needed to view them.', 'vibe-ai' ), $when )
				/* translators: %s: human-readable time difference */
				: ( 'stale_cleared' === $event['action']
					/* translators: %s: human-readable time difference */
					? ' ' . sprintf( __( 'A stale draft record was cleared %s ago because its folder was already gone; no files were deleted. Only create a new draft if new edits are wanted.', 'vibe-ai' ), $when )
					/* translators: %s: human-readable time difference */
					: ' ' . sprintf( __( 'The last draft was deleted %s ago; its unpublished edits are gone. Only create a new draft if new edits are wanted.', 'vibe-ai' ), $when ) );
			$extra['last_draft_action'] = $event['action'];
			$extra['last_draft_at']     = (int) $event['at'];
		}
		return new WP_Error( 'no_draft', $base, WPVibe_Error_Contract::data( 'not_found', false, $extra ) );
	}

	/**
	 * Generate a preview URL for the draft theme.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function preview_url() {
		return WPVibe_Draft_Lock::run( function () {
			return $this->preview_url_locked();
		} );
	}

	private function preview_url_locked() {
		if ( get_option( 'wpvibe_draft_theme' ) && ! WPVibe_Draft_Lock::valid_draft() ) {
			return WPVibe_Draft_Lock::conflict();
		}
		$draft_slug = get_option( 'wpvibe_draft_theme' );
		if ( ! $draft_slug ) {
			return self::no_draft_error( __( 'No draft theme to preview.', 'vibe-ai' ) );
		}
		if ( ! is_dir( get_theme_root() . '/' . $draft_slug ) ) {
			return self::missing_error();
		}

		// Reuse the existing token if it's still within its 24h TTL, otherwise
		// issue a fresh one. Keeps already-shared preview URLs stable until
		// they actually expire, while capping how long any leaked URL works.
		$token  = get_option( 'wpvibe_preview_token' );
		$issued = (int) get_option( 'wpvibe_preview_token_issued', 0 );
		if ( ! $token || ! $issued || ( time() - $issued ) > DAY_IN_SECONDS ) {
			$token = wp_generate_password( 32, false );
			update_option( 'wpvibe_preview_token', $token );
			update_option( 'wpvibe_preview_token_issued', time() );
		}

		$url = add_query_arg( 'wpvibe_preview', $token, home_url( '/' ) );

		$source = (string) get_option( 'wpvibe_draft_source' );
		return rest_ensure_response( array_filter( array(
			'preview_url'         => $url,
			'draft_slug'          => $draft_slug,
			'live_customizations' => '' !== $source ? self::clashing_customizations( $source, $draft_slug ) : array(),
			'update_warning'      => '' !== $source ? self::wporg_update_warning( $source, get_theme_root() . '/' . $draft_slug ) : null,
			'seedprod_theme_note' => class_exists( 'WPVibe_Preview' ) ? WPVibe_Preview::seedprod_theme_note() : '',
		) ) );
	}

	/**
	 * Delete the draft theme and clean up.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete() {
		return WPVibe_Draft_Lock::run( function () {
			return $this->delete_locked();
		} );
	}

	private function delete_locked() {
		// A bad draft record goes alone when a real draft folder exists: its source record is how that folder is found again.
		if ( get_option( 'wpvibe_draft_theme' ) && ! WPVibe_Draft_Lock::valid_draft() && null !== self::invalid_record() && '' !== self::source_draft_dir() ) {
			delete_option( 'wpvibe_draft_theme' );
			self::record_draft_event( 'stale_cleared' );
		}
		if ( get_option( 'wpvibe_draft_theme' ) && ! WPVibe_Draft_Lock::valid_draft() ) {
			$invalid = self::invalid_record();
			if ( null === $invalid || ! self::clear_draft_records() ) {
				return WPVibe_Draft_Lock::conflict();
			}
			self::record_draft_event( 'stale_cleared' );
			return rest_ensure_response( array(
				'status'                 => 'deleted',
				'invalid_record_cleared' => $invalid,
				'message'                => sprintf(
					/* translators: %s: the value the draft record held */
					__( 'Cleared WPVibe\'s draft record (\'%s\'), which every draft action refused because it does not describe a usable draft. Nothing exists at that path, so no files were deleted. create_draft_theme can start a new draft now.', 'vibe-ai' ),
					$invalid
				),
			) );
		}
		$draft_slug = get_option( 'wpvibe_draft_theme' );
		if ( ! $draft_slug ) {
			$stale = get_option( 'wpvibe_draft_source' ) ? self::stale_record() : '';
			if ( '' === $stale ) {
				$untracked = get_option( 'wpvibe_draft_source' ) ? self::untracked_dir() : '';
				return '' === $untracked
					? self::no_draft_error( __( 'No draft theme to delete.', 'vibe-ai' ) )
					: self::untracked_error( $untracked );
			}
			if ( ! self::clear_draft_records() ) {
				return WPVibe_Draft_Lock::conflict();
			}
			self::record_draft_event( 'stale_cleared' );
			return rest_ensure_response( array(
				'status'               => 'deleted',
				'stale_record_cleared' => $stale,
				'message'              => sprintf(
					/* translators: %s: theme directory name */
					__( 'Cleared a leftover draft record for \'%s\'. Its folder was already gone, so no files were deleted. create_draft_theme can start a new draft now.', 'vibe-ai' ),
					$stale
				),
			) );
		}

		$draft_dir = get_theme_root() . '/' . $draft_slug;
		$had_dir   = is_dir( $draft_dir );
		if ( $had_dir ) {
			$deleted = $this->delete_directory( $draft_dir );
			if ( is_wp_error( $deleted ) ) {
				return $deleted;
			}
		}

		$source = (string) get_option( 'wpvibe_draft_source' );
		list( $parked, $stuck ) = '' !== $source ? self::park_draft_rows( $draft_slug, $source ) : array( array(), array() );
		self::clear_draft_records();
		self::record_draft_event( 'deleted' );

		WPVibe_Change_Tracker::mark( array(
			'summary'      => 'Draft theme deleted',
			'action_label' => 'Refresh',
		) );

		$message = $had_dir
			? __( 'Draft theme removed.', 'vibe-ai' )
			: sprintf(
				/* translators: %s: theme directory name */
				__( 'Draft record cleared. Its folder \'%s\' was already gone, so no files were deleted.', 'vibe-ai' ),
				$draft_slug
			);
		if ( $parked || $stuck ) {
			$message .= ' ' . self::parked_note( $parked, $stuck, $source );
		}
		return rest_ensure_response( array(
			'status'  => 'deleted',
			'message' => $message,
		) );
	}

	/**
	 * Recursively copy a directory.
	 *
	 * @param string $src Source directory.
	 * @param string $dst Destination directory.
	 * @return true|WP_Error
	 */
	public function copy_directory_public( $src, $dst ) {
		return $this->copy_directory( $src, $dst );
	}

	/**
	 * @param string $src Source directory.
	 * @param string $dst Destination directory.
	 * @return true|WP_Error
	 */
	private function copy_directory( $src, $dst ) {
		if ( ! wp_mkdir_p( $dst ) && ! is_dir( $dst ) ) {
			// Fallback: wp_mkdir_p can fail in some environments (e.g. WordPress Studio).
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Fallback for environments where wp_mkdir_p() fails.
			if ( ! @mkdir( $dst, 0755, true ) && ! is_dir( $dst ) ) {
				/* translators: %s: directory path */
				return new WP_Error( 'copy_failed', sprintf( __( 'Could not create directory: %s', 'vibe-ai' ), $dst ), WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 500 ) ) );
			}
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $src, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $item ) {
			if ( $item->isLink() ) {
				$link = self::site_relative( $item->getPathname() );
				return WPVibe_Draft_Lock::conflict_because(
					'theme_contains_symlink',
					/* translators: %s: path of the symbolic link */
					sprintf( __( 'The theme contains a symbolic link (%s), which WPVibe will not copy; replacing it with a real file or folder lets WPVibe work on this theme.', 'vibe-ai' ), $link ),
					'not_supported',
					array( 'link' => $link )
				);
			}
			$dest_path = $dst . '/' . $iterator->getSubPathName();
			if ( $item->isDir() ) {
				wp_mkdir_p( $dest_path );
			} else {
				error_clear_last();
				if ( ! $this->copy_file( $item->getPathname(), $dest_path ) ) {
					$php_error = error_get_last();
					return self::write_error(
						'copy_failed',
						$dest_path,
						is_array( $php_error ) ? (string) $php_error['message'] : '',
						function ( $path, $contents ) {
							return $this->put_file( $path, $contents );
						}
					);
				}
			}
		}

		return true;
	}

	/**
	 * Copy one file. A seam so tests can stand in for a host that refuses some writes.
	 *
	 * @return bool
	 */
	protected function copy_file( $from, $to ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the caller reads the reason from error_get_last().
		return @copy( $from, $to );
	}

	/**
	 * Write one file; the host-policy probe in write_error() uses it.
	 *
	 * @return bool
	 */
	protected function put_file( $path, $contents ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return false !== @file_put_contents( $path, $contents );
	}

	/**
	 * Build the error for a file copy or write that failed, keeping PHP's own reason.
	 *
	 * Some managed hosts (WP Engine among them) refuse to let PHP create .php
	 * files at all, while every other file type in the same folder writes fine.
	 * That is a host security rule, and permission advice sends the user the
	 * wrong way, so it gets its own code: a .php write refused with "Permission
	 * denied" in a folder that is writable and accepts a non-PHP probe file.
	 *
	 * @param string   $code      Error code for the ordinary failure (copy_failed, write_failed).
	 * @param string   $dest_path Absolute path that could not be written.
	 * @param string   $php_error PHP's message from error_get_last(), or ''.
	 * @param callable $probe     function( $path, $contents ): bool, writes a file.
	 * @return WP_Error
	 */
	public static function write_error( $code, $dest_path, $php_error, $probe ) {
		$rel    = self::site_relative( $dest_path );
		$reason = self::site_relative( (string) $php_error );
		if ( self::php_write_blocked( $dest_path, $rel, $reason, $probe ) ) {
			return new WP_Error(
				'php_write_blocked',
				sprintf(
					/* translators: 1: file path, 2: PHP error message */
					__( 'This host does not allow WordPress to create PHP files, so draft themes cannot be created on this site. Writing \'%1$s\' was refused (PHP reported: %2$s), while the same folder is writable and accepts other file types. That is a host security rule, used by WP Engine and some other managed hosts, not a file permissions problem: changing file or folder permissions will not help, and retrying fails the same way. Edit the theme with the host\'s own tools (its file manager, SFTP or Git) instead.', 'vibe-ai' ),
					$rel,
					$reason
				),
				WPVibe_Error_Contract::data( 'host_environment', false, array(
					'status' => 500,
					'reason' => 'php_file_creation_blocked',
					'path'   => $rel,
				) )
			);
		}
		$message = sprintf(
			/* translators: %s: file path */
			'write_failed' === $code ? __( 'Could not write theme file: %s', 'vibe-ai' ) : __( 'Failed to copy file: %s', 'vibe-ai' ),
			$rel
		);
		if ( '' !== $reason ) {
			/* translators: %s: PHP error message */
			$message .= ' ' . sprintf( __( '(PHP reported: %s)', 'vibe-ai' ), $reason );
		}
		return new WP_Error( $code, $message, WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 500 ) ) );
	}

	/**
	 * A .php write refused as "Permission denied" where a non-PHP write in the same folder succeeds.
	 * PHP names the file it could not open, so a denial naming anything but the
	 * destination (an unreadable source file in copy()) is an ordinary failure.
	 */
	private static function php_write_blocked( $dest_path, $rel, $reason, $probe ) {
		if ( 'php' !== strtolower( pathinfo( $dest_path, PATHINFO_EXTENSION ) ) || false === stripos( $reason, 'permission denied' ) ) {
			return false;
		}
		if ( false === strpos( $reason, '(' . $rel . ')' ) ) {
			return false;
		}
		$dir = dirname( $dest_path );
		if ( ! is_dir( $dir ) || ! WPVibe_Theme_Backup::fs()->is_writable( $dir ) ) {
			return false;
		}
		$probe_path = $dir . '/.wpvibe-write-probe-' . substr( md5( uniqid( '', true ) ), 0, 12 ) . '.txt';
		$written    = (bool) call_user_func( $probe, $probe_path, 'wpvibe write probe' );
		if ( file_exists( $probe_path ) ) {
			wp_delete_file( $probe_path );
		}
		return $written;
	}

	/** Absolute site paths in a message, shortened to start at wp-content/ (or the WordPress root). */
	public static function site_relative( $text ) {
		$text = (string) $text;
		$map  = array();
		$root = get_theme_root();
		if ( is_string( $root ) && strlen( $root ) > 1 ) {
			$map[ rtrim( $root, '/' ) . '/' ] = 'wp-content/themes/';
		}
		if ( defined( 'WP_CONTENT_DIR' ) && strlen( WP_CONTENT_DIR ) > 1 ) {
			$map[ rtrim( WP_CONTENT_DIR, '/' ) . '/' ] = 'wp-content/';
		}
		if ( defined( 'ABSPATH' ) && strlen( ABSPATH ) > 1 ) {
			$map[ rtrim( ABSPATH, '/' ) . '/' ] = '';
		}
		foreach ( $map as $abs => $short ) {
			$real = realpath( $abs );
			if ( false !== $real && strlen( $real ) > 1 ) {
				$text = str_replace( rtrim( $real, '/' ) . '/', $short, $text );
			}
			$text = str_replace( $abs, $short, $text );
		}
		// An absolute path still here is outside the WordPress tree (an open_basedir list, say): its folders are a server
		// detail the reply never needs, so only its last part stays, which keeps a file's name (#1370). URLs and HTML
		// tags stay as they are.
		return (string) preg_replace_callback(
			'#[a-z][a-z0-9+.-]*://[^\s\'"()<>]+|(?<![\w.~<>/-])/[\w.~-][^\s:;,()\'"<>]*#i',
			function ( $m ) {
				return false !== strpos( $m[0], '://' ) ? $m[0] : '[server path]/' . basename( $m[0] );
			},
			$text
		);
	}

	/**
	 * Remove a failed copy's folder, and say in the error whether that worked.
	 *
	 * @param string   $dir   Absolute path of the partial draft folder.
	 * @param WP_Error $error The failure that stopped the copy.
	 * @return WP_Error
	 */
	public function abandon_partial_dir( $dir, $error ) {
		$deleted = $this->delete_directory( $dir );
		clearstatcache( true, $dir );
		$removed = ! file_exists( $dir ) && ! is_link( $dir );
		$data    = $error->get_error_data();
		$data    = is_array( $data ) ? $data : array();
		$message = $error->get_error_message();
		$data['partial_dir_removed'] = $removed;
		if ( ! $removed ) {
			// The same call would stop at the folder left behind (#1370).
			$data['retry_ok'] = false;
		}
		if ( $removed ) {
			$message .= ' ' . __( 'The partial draft folder was removed, and the live theme is unchanged.', 'vibe-ai' );
		} else {
			$message .= ' ' . sprintf(
				/* translators: 1: folder path, 2: reason */
				__( 'The partial draft folder \'%1$s\' could not be removed (%2$s). Remove it with the host file manager or SFTP. The live theme is unchanged.', 'vibe-ai' ),
				self::site_relative( $dir ),
				is_wp_error( $deleted ) ? self::site_relative( $deleted->get_error_message() ) : __( 'it is still there', 'vibe-ai' )
			);
		}
		return new WP_Error( $error->get_error_code(), $message, $data );
	}

	/**
	 * Public wrapper for delete_directory.
	 */
	public function delete_directory_public( $dir ) {
		return $this->delete_directory( $dir );
	}

	/**
	 * Recursively delete a directory.
	 *
	 * @param string $dir Directory to delete.
	 */
	private function delete_directory( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return true;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iterator as $item ) {
			if ( $item->isDir() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- No WP alternative for rmdir().
				if ( ! @rmdir( $item->getPathname() ) ) {
					/* translators: %s: directory path */
					return new WP_Error( 'rmdir_failed', sprintf( __( 'Failed to remove directory: %s', 'vibe-ai' ), $item->getPathname() ), WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 500 ) ) );
				}
			} else {
				wp_delete_file( $item->getPathname() );
				// wp_delete_file is void; verify by checking the file no longer exists.
				if ( file_exists( $item->getPathname() ) ) {
					/* translators: %s: file path */
					return new WP_Error( 'delete_failed', sprintf( __( 'Failed to delete file: %s', 'vibe-ai' ), $item->getPathname() ), WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 500 ) ) );
				}
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- No WP alternative for rmdir().
		if ( ! @rmdir( $dir ) ) {
			/* translators: %s: directory path */
			return new WP_Error( 'rmdir_failed', sprintf( __( 'Failed to remove directory: %s', 'vibe-ai' ), $dir ), WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 500 ) ) );
		}

		return true;
	}
}

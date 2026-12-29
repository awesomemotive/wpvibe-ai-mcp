<?php
/**
 * Sandboxed file operations for WPVibe.
 *
 * All operations are scoped to the active draft theme directory.
 * Path traversal is blocked. Only allowed extensions can be written.
 */

defined( 'ABSPATH' ) || exit;

/*
 * File system note: This plugin uses PHP's native file functions rather than
 * WP_Filesystem. WP_Filesystem is designed for admin-UI plugins needing FTP/SSH
 * fallback. This plugin operates exclusively via REST API with application
 * password auth — no admin UI context for credential prompts.
 *
 * Security is enforced via path sandboxing (realpath validation), extension
 * allowlist, PHP syntax validation, WordPress capability checks, and
 * DISALLOW_FILE_EDIT / DISALLOW_FILE_MODS respect.
 */
class WPVibe_File_Ops {

	/** Allowed file extensions for write/create operations. SVG is stored only after WPVibe_SVG_Sanitizer cleans it. */
	const ALLOWED_EXTENSIONS = array( 'php', 'css', 'js', 'json', 'html', 'txt', 'svg' );

	// Bound local traversal, memory, and the compile service's 10 MiB JSON input.
	const COMPILE_MAX_ENTRIES = 5000;
	const COMPILE_MAX_FILE_BYTES = 1048576;
	const COMPILE_MAX_BYTES = 4194304;
	const COMPILE_MAX_JSON_BYTES = 9437184;
	const COMPILE_MAX_SECONDS = 5;

	/**
	 * Collect Tailwind input in one host request, never a partial file list.
	 * Draft-only: publishing must not accidentally compile the live theme.
	 * Returns plain data so the same snapshot can guard the subsequent writes.
	 */
	public function compile_sources() {
		$dir = $this->get_draft_dir();
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		if ( ! is_readable( $dir ) ) {
			return $this->compile_source_error( 'Cannot read the draft theme directory. Check its permissions.' );
		}
		$theme = get_option( 'wpvibe_draft_theme' );
		$deadline = microtime( true ) + self::COMPILE_MAX_SECONDS;
		$data = array( 'theme' => $theme, 'css' => null, 'files' => array() );
		$css_path = $this->resolve_path( 'theme.css', $dir );
		if ( is_wp_error( $css_path ) ) {
			return $css_path;
		}

		// Only an absent root theme.css means "no compilation needed".
		if ( file_exists( $css_path ) || is_link( $css_path ) ) {
			$bytes = 0;
			$total = is_file( $css_path ) ? (int) filesize( $css_path ) : 0;
			$sizes = array( 'theme.css' => $total );
			$too_big = $total > self::COMPILE_MAX_FILE_BYTES;
			$css = $too_big ? '' : $this->read_compile_source( 'theme.css', $dir, $bytes );
			if ( is_wp_error( $css ) ) {
				return $css;
			}
			$data['css'] = $css;
			$count = 0;
			try {
				$iterator = new RecursiveIteratorIterator(
					new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS ),
					RecursiveIteratorIterator::SELF_FIRST
				);
				foreach ( $iterator as $item ) {
					if ( ++$count > self::COMPILE_MAX_ENTRIES || microtime( true ) > $deadline ) {
						return $this->compile_source_error( 'Draft source collection exceeded the file or time limit. Reduce the theme size before publishing.' );
					}
					$relative = str_replace( '\\', '/', $iterator->getSubPathName() );
					// Do not silently omit linked directories or follow links outside the sandbox.
					if ( $item->isLink() ) {
						return $this->compile_source_error( 'Draft source collection does not support symbolic links: ' . $relative );
					}
					if ( $item->isDir() || ! preg_match( '/\.(php|html|js)$/D', $relative ) || substr( $relative, -7 ) === '.min.js' ) {
						continue;
					}
					$sizes[ $relative ] = $item->getSize();
					$total += $sizes[ $relative ];
					$too_big = $too_big || $sizes[ $relative ] > self::COMPILE_MAX_FILE_BYTES || $total > self::COMPILE_MAX_BYTES;
					if ( $too_big ) {
						continue; // Refused below; the rest are only sized, so the error can give the total and the largest files.
					}
					$content = $this->read_compile_source( $relative, $dir, $bytes );
					if ( is_wp_error( $content ) ) {
						return $content;
					}
					$data['files'][ $relative ] = $content;
				}
			} catch ( RuntimeException $e ) { // UnexpectedValueException from the walk, RuntimeException from getSize().
				return $this->compile_source_error( 'Could not traverse all draft source files. Check the theme directory permissions.' );
			}
			if ( $too_big ) {
				return $this->compile_size_error( $sizes );
			}
		}
		if ( microtime( true ) > $deadline || $theme !== get_option( 'wpvibe_draft_theme' ) ) {
			return $this->compile_source_error( 'The draft changed or source collection timed out. Retry publishing.' );
		}
		ksort( $data['files'], SORT_STRING );
		$data['files'] = (object) $data['files']; // Empty templates must serialize as {}, not [].
		$json = wp_json_encode( $data );
		if ( false === $json || strlen( $json ) > self::COMPILE_MAX_JSON_BYTES ) {
			return $this->compile_source_error( 'Draft source JSON exceeds the compile payload limit.' );
		}
		$data['source_hash'] = hash( 'sha256', $json );
		return $data;
	}

	/** Recheck the source snapshot before writing CSS or publishing. */
	public function check_compile_sources( $expected_hash ) {
		if ( null === $expected_hash ) {
			return true; // Existing clients do not send a compile snapshot.
		}
		if ( ! is_string( $expected_hash ) || ! preg_match( '/^[a-f0-9]{64}$/D', $expected_hash ) ) {
			return new WP_Error( 'invalid_source_hash', 'Invalid draft source hash.', array( 'status' => 400 ) );
		}
		$data = $this->compile_sources();
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( ! hash_equals( $data['source_hash'], $expected_hash ) ) {
			return new WP_Error( 'draft_sources_changed', 'The draft sources changed during publish preparation. Preview the latest draft and retry publishing.', array( 'status' => 409 ) );
		}
		return true;
	}

	private function compile_source_error( $message ) {
		return new WP_Error( 'compile_sources_failed', $message, WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 400 ) ) );
	}

	/** Says which limit the draft is over, by how much, and which files to look at. */
	private function compile_size_error( $sizes ) {
		$kb = function ( $bytes ) {
			return number_format( ceil( $bytes / 1024 ) ) . ' KB';
		};
		$names = function ( $files ) use ( $kb ) {
			$listed = array();
			foreach ( array_slice( $files, 0, 5, true ) as $path => $bytes ) {
				$listed[] = $path . ' (' . $kb( $bytes ) . ')';
			}
			return implode( ', ', $listed ) . ( count( $files ) > 5 ? ', and more' : '' );
		};
		arsort( $sizes );
		$message = 'The draft is too big to publish.';
		if ( array_sum( $sizes ) > self::COMPILE_MAX_BYTES ) {
			$message .= ' Its theme.css, .php, .html and .js files add up to ' . $kb( array_sum( $sizes ) ) . ', over the ' . $kb( self::COMPILE_MAX_BYTES ) . ' limit. Largest: ' . $names( $sizes ) . '.';
		}
		$over = array_filter( $sizes, function ( $bytes ) {
			return $bytes > self::COMPILE_MAX_FILE_BYTES;
		} );
		if ( $over ) {
			$message .= ' Over the ' . $kb( self::COMPILE_MAX_FILE_BYTES ) . ' limit for one file: ' . $names( $over ) . '.';
		}
		return $this->compile_source_error( $message . ' Make the large files smaller, then publish again. Files ending in .min.js are not counted, but their Tailwind classes are not compiled either, so that name suits only third-party libraries.' );
	}

	/** Bounded reads also reject non-regular files (e.g. named pipes). */
	private function read_compile_source( $relative, $dir, &$bytes ) {
		$path = $this->resolve_path( $relative, $dir );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		if ( is_link( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return $this->compile_source_error( 'Cannot read draft source file: ' . $relative );
		}
		$limit = min( self::COMPILE_MAX_FILE_BYTES, self::COMPILE_MAX_BYTES - $bytes );
		$content = file_get_contents( $path, false, null, 0, $limit + 1 );
		if ( false === $content || strlen( $content ) > $limit ) {
			return $this->compile_source_error( 'Cannot collect complete draft source within the byte limits: ' . $relative );
		}
		if ( ! preg_match( '//u', $content ) || ! preg_match( '//u', $relative ) ) {
			return $this->compile_source_error( 'Draft source must be valid UTF-8: ' . $relative );
		}
		$bytes += strlen( $content );
		return $content;
	}

	/**
	 * Get the draft theme directory path.
	 *
	 * @return string|WP_Error
	 */
	private function get_draft_dir() {
		$draft_slug = get_option( 'wpvibe_draft_theme' );
		if ( ! $draft_slug ) {
			if ( class_exists( 'WPVibe_Draft_Theme' ) ) {
				return WPVibe_Draft_Theme::no_draft_error( __( 'No draft theme active. Create one first with create_draft_theme.', 'vibe-ai' ) );
			}
		return new WP_Error( 'no_draft', __( 'No draft theme active. Create one first with create_draft_theme.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'not_found', false, array( 'status' => 400 ) ) );
		}

		// The file routes' containment root: only a draft WPVibe made, never a live theme (security audit 10-20, #5).
		if ( ! WPVibe_Draft_Lock::valid_draft() ) {
			return WPVibe_Draft_Lock::conflict();
		}
		$dir = get_theme_root() . '/' . $draft_slug;
		if ( ! is_dir( $dir ) ) {
			if ( class_exists( 'WPVibe_Draft_Theme' ) ) {
				return WPVibe_Draft_Theme::missing_error();
			}
			return new WP_Error( 'draft_missing', __( 'Draft theme directory not found.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'not_found', false, array( 'status' => 404 ) ) );
		}

		return $dir;
	}

	/**
	 * Where reads come from: the draft when one exists, else the active theme.
	 *
	 * Reads never mutate, so a site with no draft (or one locked against file
	 * editing) can still be inspected before an edit is proposed.
	 *
	 * @return array{dir:string,scope:string,theme:string}
	 */
	private function get_read_dir() {
		$draft_slug = get_option( 'wpvibe_draft_theme' );
		if ( $draft_slug && is_dir( get_theme_root() . '/' . $draft_slug ) ) {
			return array( 'dir' => get_theme_root() . '/' . $draft_slug, 'scope' => 'draft', 'theme' => $draft_slug, 'editable' => $this->file_editing_allowed() );
		}
		$live = get_stylesheet_directory();
		if ( ! is_dir( $live ) ) {
			return new WP_Error( 'theme_missing', __( 'The active theme directory does not exist on disk.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'not_found', false, array( 'status' => 404 ) ) );
		}
		return array( 'dir' => $live, 'scope' => 'live', 'theme' => get_stylesheet(), 'editable' => $this->file_editing_allowed() );
	}

	/** Whether theme files can be edited here at all (the file-editor lock constants). */
	private function file_editing_allowed() {
		return ! ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) && ! ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS );
	}

	/**
	 * Resolve and validate a file path within the draft theme.
	 *
	 * @param string $relative_path Relative path within the theme.
	 * @return string|WP_Error Absolute path or error.
	 */
	private function resolve_path( $relative_path, $base_dir = null ) {
		$draft_dir = null === $base_dir ? $this->get_draft_dir() : $base_dir;
		if ( is_wp_error( $draft_dir ) ) {
			return $draft_dir;
		}

		// Block path traversal.
		if ( strpos( $relative_path, '..' ) !== false ) {
			return new WP_Error( 'path_traversal', __( 'Path traversal is not allowed.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'security_gate', false, array( 'status' => 403 ) ) );
		}

		$base = realpath( $draft_dir );
		if ( false === $base ) {
			return new WP_Error( 'path_traversal', __( 'The theme directory could not be resolved.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'security_gate', false, array( 'status' => 403 ) ) );
		}
		$full_path = $base . '/' . ltrim( $relative_path, '/' );

		// Walk up to the nearest existing ancestor; new subdirs (e.g. dist/) are
		// created later by write(), but realpath() needs an extant path here.
		$probe = dirname( $full_path );
		while ( ! is_dir( $probe ) && dirname( $probe ) !== $probe ) {
			$probe = dirname( $probe );
		}
		$real = realpath( $probe );
		if ( false === $real || ! self::is_within( $real, $base ) ) {
			return new WP_Error( 'path_traversal', __( 'Resolved path is outside the draft theme.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'security_gate', false, array( 'status' => 403 ) ) );
		}
		// The directory walk above cannot see a symlinked file; the file itself must resolve inside too.
		if ( file_exists( $full_path ) ) {
			$real_file = realpath( $full_path );
			if ( false === $real_file || ! self::is_within( $real_file, $base ) ) {
				return new WP_Error( 'path_traversal', __( 'Resolved path is outside the draft theme.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'security_gate', false, array( 'status' => 403 ) ) );
			}
		}

		return $full_path;
	}

	/**
	 * Whether a resolved path is $base itself or inside it.
	 *
	 * Both sides are normalized first: realpath() returns backslashes on
	 * Windows, which never match a forward-slash prefix. The trailing slash
	 * keeps a sibling like draft-evil out of draft.
	 *
	 * @param string $path Resolved path.
	 * @param string $base Resolved base directory.
	 * @return bool
	 */
	public static function is_within( $path, $base ) {
		if ( ! is_string( $path ) || ! is_string( $base ) || '' === $base ) {
			return false;
		}
		$path = wp_normalize_path( $path );
		$base = wp_normalize_path( $base );
		return $path === $base || 0 === strpos( $path, $base . '/' );
	}

	/**
	 * Check if a file extension is allowed for writes.
	 *
	 * @param string $path File path.
	 * @return bool
	 */
	private function is_allowed_extension( $path ) {
		$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		return in_array( $ext, self::ALLOWED_EXTENSIONS, true );
	}

	/**
	 * Whether a write target is an SVG, decided on the same extension is_allowed_extension() reads.
	 *
	 * @param string $path File path.
	 * @return bool
	 */
	private function is_svg( $path ) {
		return 'svg' === strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
	}

	/**
	 * Sanitize SVG content bound for the draft theme.
	 *
	 * @param string $full_path Target path.
	 * @param string $content   Final file content.
	 * @return array{content:string,note:string,sanitized:array|null}|WP_Error
	 */
	private function prepare_content( $full_path, $content ) {
		if ( ! $this->is_svg( $full_path ) ) {
			return array( 'content' => $content, 'note' => '', 'sanitized' => null );
		}
		$result = WPVibe_SVG_Sanitizer::sanitize( $content );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return array(
			'content'   => $result['content'],
			'note'      => WPVibe_SVG_Sanitizer::summary( $result ),
			'sanitized' => array( 'removed' => $result['removed'], 'changed' => $result['changed'] ),
		);
	}

	/** Add the sanitizer's report to a write/edit response. */
	private static function with_sanitize_report( array $response, array $prepared ) {
		if ( null === $prepared['sanitized'] ) {
			return $response;
		}
		$response['sanitized'] = $prepared['sanitized'];
		if ( '' !== $prepared['note'] ) {
			$response['message'] .= ' ' . $prepared['note'];
		}
		return $response;
	}

	/**
	 * Validate PHP syntax using the tokenizer.
	 *
	 * Accepts the edit/write temp path (`<real>.wpvibe-tmp`) and strips the
	 * suffix before testing the extension, so the real file's type drives
	 * the decision to validate.
	 *
	 * @param string $file_path Absolute path to the file (may be the temp path).
	 * @return true|WP_Error
	 */
	private function validate_php_syntax( $file_path ) {
		$real_path = $file_path;
		$suffix    = '.wpvibe-tmp';
		if ( substr( $real_path, -strlen( $suffix ) ) === $suffix ) {
			$real_path = substr( $real_path, 0, -strlen( $suffix ) );
		}

		if ( pathinfo( $real_path, PATHINFO_EXTENSION ) !== 'php' ) {
			return true;
		}

		$fs = wpvibe_fs();
		if ( ! $fs ) {
			return true;
		}

		$content = $fs->get_contents( $file_path );
		if ( false === $content ) {
			return true;
		}

		return wpvibe_check_php_syntax( $content, basename( $real_path ) );
	}

	/** php -l passes a redeclared function; the site fatals on load (#78). */
	private function validate_php_redeclarations( $file_path ) {
		$real_path = $file_path;
		$suffix    = '.wpvibe-tmp';
		if ( substr( $real_path, -strlen( $suffix ) ) === $suffix ) {
			$real_path = substr( $real_path, 0, -strlen( $suffix ) );
		}
		if ( pathinfo( $real_path, PATHINFO_EXTENSION ) !== 'php' ) {
			return true;
		}
		$fs = wpvibe_fs();
		if ( ! $fs ) {
			return true;
		}
		$content = $fs->get_contents( $file_path );
		if ( false === $content ) {
			return true;
		}
		return WPVibe_PHP_Guard::check_redeclarations( $content, $real_path );
	}

	/**
	 * Read a file, optionally a specific line range.
	 *
	 * @param string   $path       Relative path within draft theme.
	 * @param int|null $start_line Start line (1-based).
	 * @param int|null $end_line   End line (inclusive).
	 * @return WP_REST_Response|WP_Error
	 */
	public function read( $path, $start_line = null, $end_line = null ) {
		$source = $this->get_read_dir();
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$full_path = $this->resolve_path( $path, $source['dir'] );
		if ( is_wp_error( $full_path ) ) {
			return $full_path;
		}

		if ( ! file_exists( $full_path ) ) {
			/* translators: %s: file path */
			return new WP_Error( 'not_found', sprintf( __( 'File not found: %s', 'vibe-ai' ), $path ), WPVibe_Error_Contract::data( 'not_found', false, array( 'status' => 404 ) ) );
		}

		$fs = wpvibe_fs();
		if ( ! $fs ) {
			return new WP_Error( 'fs_init', __( 'Unable to initialize WP_Filesystem.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'host_environment', false, array( 'status' => 500 ) ) );
		}
		$content = $fs->get_contents( $full_path );
		if ( false === $content ) {
			return new WP_Error( 'read_failed', __( 'Failed to read file.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 500 ) ) );
		}

		if ( null !== $start_line || null !== $end_line ) {
			$lines      = explode( "\n", $content );
			$total      = count( $lines );
			$start      = max( 1, (int) $start_line ) - 1;
			$end        = null !== $end_line ? min( $total, (int) $end_line ) : $total;
			$slice      = array_slice( $lines, $start, $end - $start );
			$content    = implode( "\n", $slice );

			return rest_ensure_response( array(
				'path'       => $path,
				'content'    => $content,
				'start_line' => $start + 1,
				'end_line'   => $start + count( $slice ),
				'total_lines' => $total,
				'scope'      => $source['scope'],
				'theme'      => $source['theme'],
			'editable'   => $source['editable'],
			) );
		}

		return rest_ensure_response( array(
			'path'        => $path,
			'content'     => $content,
			'total_lines' => substr_count( $content, "\n" ) + 1,
			'scope'       => $source['scope'],
			'theme'       => $source['theme'],
			'editable'    => $source['editable'],
		) );
	}

	/**
	 * Edit a file using str_replace (old_content → new_content).
	 *
	 * old_content must match exactly once in the file.
	 *
	 * @param string $path        Relative path within draft theme.
	 * @param string $old_content Exact string to find.
	 * @param string $new_content Replacement string.
	 * @return WP_REST_Response|WP_Error
	 */
	public function edit( $path, $old_content, $new_content ) {
		return WPVibe_Draft_Lock::run( function () use ( $path, $old_content, $new_content ) {
			return $this->edit_locked( $path, $old_content, $new_content );
		} );
	}

	private function edit_locked( $path, $old_content, $new_content ) {
		$full_path = $this->resolve_path( $path );
		if ( is_wp_error( $full_path ) ) {
			return $full_path;
		}

		if ( ! file_exists( $full_path ) ) {
			/* translators: %s: file path */
			return new WP_Error( 'not_found', sprintf( __( 'File not found: %s', 'vibe-ai' ), $path ), WPVibe_Error_Contract::data( 'not_found', false, array( 'status' => 404 ) ) );
		}

		if ( ! $this->is_allowed_extension( $full_path ) ) {
			return new WP_Error( 'forbidden_ext', __( 'File extension not allowed for editing.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'not_supported', false, array( 'status' => 403 ) ) );
		}

		$fs = wpvibe_fs();
		if ( ! $fs ) {
			return new WP_Error( 'fs_init', __( 'Unable to initialize WP_Filesystem.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'host_environment', false, array( 'status' => 500 ) ) );
		}
		$content = $fs->get_contents( $full_path );
		if ( false === $content ) {
			return new WP_Error( 'read_failed', __( 'Failed to read file.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 500 ) ) );
		}
		$count = substr_count( $content, $old_content );

		if ( 0 === $count ) {
			return new WP_Error( 'no_match', __( 'old_content not found in file.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 422 ) ) );
		}

		if ( $count > 1 ) {
			/* translators: %d: number of matching locations */
			return new WP_Error( 'multiple_matches', sprintf( __( 'old_content matches %d locations. Provide more context to make it unique.', 'vibe-ai' ), $count ), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 422 ) ) );
		}

		$updated = str_replace( $old_content, $new_content, $content );

		// An SVG is checked as a whole after the edit: a safe fragment can complete an unsafe one.
		$prepared = $this->prepare_content( $full_path, $updated );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}
		$updated = $prepared['content'];

		// Write to a temp file first for PHP syntax check.
		$tmp = $full_path . '.wpvibe-tmp';
		if ( ! $fs->put_contents( $tmp, $updated, FS_CHMOD_FILE ) ) {
			return new WP_Error( 'write_failed', __( 'Failed to write temp file.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 500 ) ) );
		}

		$syntax = $this->validate_php_syntax( $tmp );
		if ( is_wp_error( $syntax ) ) {
			wp_delete_file( $tmp );
			return $syntax;
		}
		$redeclare = $this->validate_php_redeclarations( $tmp );
		if ( is_wp_error( $redeclare ) ) {
			wp_delete_file( $tmp );
			return $redeclare;
		}

		if ( ! $fs->copy( $tmp, $full_path, true, FS_CHMOD_FILE ) ) {
			wp_delete_file( $tmp );
			return new WP_Error(
				'write_failed',
				sprintf(
					/* translators: 1: target path, 2: temp file status */
					__( 'Could not move temporary file into place at \'%1$s\'. Check filesystem permissions on the target. Temp file %2$s.', 'vibe-ai' ),
					$full_path,
					file_exists( $tmp ) ? "still present at '{$tmp}'" : 'cleaned up'
				),
				WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 500 ) )
			);
		}
		wp_delete_file( $tmp );

		WPVibe_Change_Tracker::mark( array(
			'summary'      => "File edited: {$path}",
			'action_label' => 'Preview Theme',
		) );

		return rest_ensure_response( self::with_sanitize_report( array(
			'path'    => $path,
			'status'  => 'edited',
			'message' => __( 'File updated successfully.', 'vibe-ai' ),
		), $prepared ) );
	}

	/**
	 * Write a new file or fully overwrite an existing file.
	 *
	 * @param string $path    Relative path within draft theme.
	 * @param string $content Full file contents.
	 * @return WP_REST_Response|WP_Error
	 */
	public function write( $path, $content ) {
		return WPVibe_Draft_Lock::run( function () use ( $path, $content ) {
			return $this->write_locked( $path, $content );
		} );
	}

	private function write_locked( $path, $content ) {
		$full_path = $this->resolve_path( $path );
		if ( is_wp_error( $full_path ) ) {
			return $full_path;
		}

		if ( ! $this->is_allowed_extension( $full_path ) ) {
			return new WP_Error( 'forbidden_ext', __( 'File extension not allowed.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'not_supported', false, array( 'status' => 403 ) ) );
		}

		$prepared = $this->prepare_content( $full_path, $content );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}
		$content = $prepared['content'];

		// Ensure parent directory exists. mkdir failures here cascade into
		// misleading "write_failed" errors below; surface the real cause.
		$dir = dirname( $full_path );
		if ( ! is_dir( $dir ) ) {
			if ( ! wp_mkdir_p( $dir ) && ! is_dir( $dir ) ) {
				return new WP_Error(
					'mkdir_failed',
					sprintf(
						/* translators: %s: directory path */
						__( 'Could not create parent directory \'%s\'. Check filesystem permissions on the theme root.', 'vibe-ai' ),
						$dir
					),
					WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 500 ) )
				);
			}
		}

		$is_new = ! file_exists( $full_path );

		$fs = wpvibe_fs();
		if ( ! $fs ) {
			return new WP_Error( 'fs_init', __( 'Unable to initialize WP_Filesystem.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'host_environment', false, array( 'status' => 500 ) ) );
		}

		// Write to temp for syntax check.
		$tmp = $full_path . '.wpvibe-tmp';
		if ( ! $fs->put_contents( $tmp, $content, FS_CHMOD_FILE ) ) {
			return new WP_Error(
				'write_failed',
				sprintf(
					/* translators: %s: temp file path */
					__( 'Could not write temporary file \'%s\'. Check filesystem permissions and free disk space.', 'vibe-ai' ),
					$tmp
				),
				WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 500 ) )
			);
		}

		$syntax = $this->validate_php_syntax( $tmp );
		if ( is_wp_error( $syntax ) ) {
			wp_delete_file( $tmp );
			return $syntax;
		}
		$redeclare = $this->validate_php_redeclarations( $tmp );
		if ( is_wp_error( $redeclare ) ) {
			wp_delete_file( $tmp );
			return $redeclare;
		}

		if ( ! $fs->copy( $tmp, $full_path, true, FS_CHMOD_FILE ) ) {
			wp_delete_file( $tmp );
			return new WP_Error(
				'write_failed',
				sprintf(
					/* translators: 1: target path, 2: temp file status */
					__( 'Could not move temporary file into place at \'%1$s\'. Check filesystem permissions on the target and its parent directory. Temp file %2$s.', 'vibe-ai' ),
					$full_path,
					file_exists( $tmp ) ? "still present at '{$tmp}'" : 'cleaned up'
				),
				WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 500 ) )
			);
		}
		wp_delete_file( $tmp );

		WPVibe_Change_Tracker::mark( array(
			'summary'      => $is_new ? "File created: {$path}" : "File updated: {$path}",
			'action_label' => 'Preview Theme',
		) );

		return rest_ensure_response( self::with_sanitize_report( array(
			'path'    => $path,
			'status'  => $is_new ? 'created' : 'overwritten',
			'message' => $is_new ? __( 'File created successfully.', 'vibe-ai' ) : __( 'File overwritten successfully.', 'vibe-ai' ),
		), $prepared ) );
	}

	/**
	 * Delete a file from the draft theme.
	 *
	 * @param string $path Relative path within draft theme.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete( $path ) {
		return WPVibe_Draft_Lock::run( function () use ( $path ) {
			return $this->delete_locked( $path );
		} );
	}

	private function delete_locked( $path ) {
		$full_path = $this->resolve_path( $path );
		if ( is_wp_error( $full_path ) ) {
			return $full_path;
		}

		if ( ! file_exists( $full_path ) ) {
			/* translators: %s: file path */
			return new WP_Error( 'not_found', sprintf( __( 'File not found: %s', 'vibe-ai' ), $path ), WPVibe_Error_Contract::data( 'not_found', false, array( 'status' => 404 ) ) );
		}

		if ( is_dir( $full_path ) ) {
			return new WP_Error( 'is_directory', __( 'Cannot delete directories. Only files can be deleted.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'not_supported', false, array( 'status' => 400 ) ) );
		}

		wp_delete_file( $full_path );

		WPVibe_Change_Tracker::mark( array(
			'summary'      => "File deleted: {$path}",
			'action_label' => 'Preview Theme',
		) );

		return rest_ensure_response( array(
			'path'    => $path,
			'status'  => 'deleted',
			'message' => __( 'File deleted successfully.', 'vibe-ai' ),
		) );
	}

	/** Glob match for listings: no "/" matches the file name at any depth (as in .gitignore), and "**" spans zero or more folders. */
	public static function path_matches( $pattern, $path ) {
		$pattern = ltrim( 0 === strpos( $pattern, './' ) ? substr( $pattern, 2 ) : $pattern, '/' );
		if ( '/' === substr( $pattern, -1 ) ) {
			$pattern .= '**';
		}
		if ( false === strpos( $pattern, '/' ) ) {
			return fnmatch( $pattern, basename( $path ), FNM_PATHNAME | FNM_CASEFOLD );
		}
		if ( false === strpos( $pattern, '**' ) ) {
			return fnmatch( $pattern, $path, FNM_PATHNAME | FNM_CASEFOLD );
		}
		return 1 === preg_match( self::globstar_regex( $pattern ), $path );
	}

	/** fnmatch has no "**"; a single "*" here still stops at "/". */
	private static function globstar_regex( $pattern ) {
		$re  = '';
		$len = strlen( $pattern );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $pattern[ $i ];
			if ( '*' === $c && '*' === ( $pattern[ $i + 1 ] ?? '' ) ) {
				$i++;
				if ( '/' === ( $pattern[ $i + 1 ] ?? '' ) ) {
					$i++;
					$re .= '(?:.*/)?';
				} else {
					$re .= '.*';
				}
			} elseif ( '*' === $c ) {
				$re .= '[^/]*';
			} elseif ( '?' === $c ) {
				$re .= '[^/]';
			} elseif ( '[' === $c && false !== ( $end = strpos( $pattern, ']', $i + 2 ) ) ) {
				$class = substr( $pattern, $i + 1, $end - $i - 1 );
				$neg   = '!' === $class[0] || '^' === $class[0];
				$re   .= '[' . ( $neg ? '^' : '' ) . str_replace( array( '\\', '#' ), array( '\\\\', '\\#' ), $neg ? substr( $class, 1 ) : $class ) . ']';
				$i     = $end;
			} else {
				$re .= preg_quote( $c, '#' );
			}
		}
		return '#^' . $re . '$#i';
	}

	/**
	 * List all files in the draft theme, optionally filtered by glob pattern.
	 *
	 * @param string|null $pattern Optional glob pattern (e.g., "*.php", "template-parts/*").
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_files( $pattern = null ) {
		$source = $this->get_read_dir();
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$draft_dir = $source['dir'];

		$draft_slug  = 'draft' === $source['scope'] ? $source['theme'] : null;
		$max_entries = 5000;
		$files       = array();
		$truncated   = false;

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $draft_dir, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $item ) {
			if ( count( $files ) >= $max_entries ) {
				$truncated = true;
				break;
			}

			$relative = $iterator->getSubPathName();

			// Apply glob pattern filter if provided.
			if ( $pattern && ! $item->isDir() && ! self::path_matches( $pattern, $relative ) ) {
				continue;
			}

			$entry = array(
				'path' => $relative,
				'type' => $item->isDir() ? 'directory' : 'file',
			);

			if ( ! $item->isDir() ) {
				$entry['size']      = $item->getSize();
				$entry['extension'] = strtolower( pathinfo( $relative, PATHINFO_EXTENSION ) );
			}

			$files[] = $entry;
		}

		$file_count = count( array_filter( $files, function ( $f ) {
			return 'file' === $f['type'];
		} ) );

		return rest_ensure_response( array(
			'draft_slug'  => $draft_slug,
			'scope'       => $source['scope'],
			'theme'       => $source['theme'],
			'editable'    => $source['editable'],
			'files'       => $files,
			'total_files' => $file_count,
			'truncated'   => $truncated,
		) );
	}

	/**
	 * Search file contents across the draft theme (grep-like).
	 *
	 * @param string      $pattern        Search string.
	 * @param bool        $case_sensitive Whether the search is case-sensitive.
	 * @param array|null  $extensions     File extensions to search (defaults to ALLOWED_EXTENSIONS).
	 * @param int         $max_results    Maximum number of matches to return.
	 * @return WP_REST_Response|WP_Error
	 */
	public function search_files( $pattern, $case_sensitive = false, $extensions = null, $max_results = 100 ) {
		$source = $this->get_read_dir();
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$draft_dir = $source['dir'];

		if ( empty( $pattern ) ) {
			return new WP_Error( 'empty_pattern', __( 'Search pattern cannot be empty.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'invalid_input', false, array( 'status' => 400 ) ) );
		}

		$allowed_ext   = $extensions ? $extensions : self::ALLOWED_EXTENSIONS;
		$matches       = array();
		$files_searched = 0;
		$truncated     = false;

		$fs = wpvibe_fs();
		if ( ! $fs ) {
			return new WP_Error( 'fs_init', __( 'Unable to initialize WP_Filesystem.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'host_environment', false, array( 'status' => 500 ) ) );
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $draft_dir, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::LEAVES_ONLY
		);

		foreach ( $iterator as $item ) {
			if ( $item->isDir() ) {
				continue;
			}

			$ext = strtolower( pathinfo( $item->getFilename(), PATHINFO_EXTENSION ) );
			if ( ! in_array( $ext, $allowed_ext, true ) ) {
				continue;
			}

			$relative = $iterator->getSubPathName();
			$content  = $fs->get_contents( $item->getPathname() );
			if ( false === $content ) {
				continue;
			}
			$lines    = explode( "\n", $content );
			$files_searched++;

			foreach ( $lines as $i => $line ) {
				if ( count( $matches ) >= $max_results ) {
					$truncated = true;
					break 2;
				}

				$found = $case_sensitive
					? ( strpos( $line, $pattern ) !== false )
					: ( stripos( $line, $pattern ) !== false );

				if ( $found ) {
					$match = array(
						'file'    => $relative,
						'line'    => $i + 1,
						'content' => mb_substr( trim( $line ), 0, 200 ),
					);

					// Add 1 line of context above and below.
					if ( $i > 0 ) {
						$match['context_before'] = mb_substr( trim( $lines[ $i - 1 ] ), 0, 200 );
					}
					if ( $i < count( $lines ) - 1 ) {
						$match['context_after'] = mb_substr( trim( $lines[ $i + 1 ] ), 0, 200 );
					}

					$matches[] = $match;
				}
			}
		}

		return rest_ensure_response( array(
			'pattern'        => $pattern,
			'scope'          => $source['scope'],
			'theme'          => $source['theme'],
			'editable'       => $source['editable'],
			'matches'        => $matches,
			'total_matches'  => count( $matches ),
			'files_searched' => $files_searched,
			'truncated'      => $truncated,
		) );
	}

	/**
	 * Get a structural outline of a file (functions, hooks, landmarks with line numbers).
	 *
	 * @param string $path Relative path within draft theme.
	 * @return WP_REST_Response|WP_Error
	 */
	public function outline( $path ) {
		$source = $this->get_read_dir();
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$full_path = $this->resolve_path( $path, $source['dir'] );
		if ( is_wp_error( $full_path ) ) {
			return $full_path;
		}

		if ( ! file_exists( $full_path ) ) {
			/* translators: %s: file path */
			return new WP_Error( 'not_found', sprintf( __( 'File not found: %s', 'vibe-ai' ), $path ), WPVibe_Error_Contract::data( 'not_found', false, array( 'status' => 404 ) ) );
		}

		$fs = wpvibe_fs();
		if ( ! $fs ) {
			return new WP_Error( 'fs_init', __( 'Unable to initialize WP_Filesystem.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'host_environment', false, array( 'status' => 500 ) ) );
		}
		$content = $fs->get_contents( $full_path );
		if ( false === $content ) {
			return new WP_Error( 'read_failed', __( 'Failed to read file.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'filesystem', false, array( 'status' => 500 ) ) );
		}
		$lines       = explode( "\n", $content );
		$total_lines = count( $lines );
		$ext         = strtolower( pathinfo( $full_path, PATHINFO_EXTENSION ) );
		$outline     = array();

		// PHP patterns.
		if ( 'php' === $ext ) {
			foreach ( $lines as $i => $line ) {
				// Class definitions.
				if ( preg_match( '/^\s*(?:abstract\s+)?class\s+(\w+)/', $line, $m ) ) {
					$outline[] = array( 'line' => $i + 1, 'type' => 'class', 'name' => $m[1] );
				}

				// Function definitions.
				if ( preg_match( '/^\s*(?:public|private|protected|static\s+)*function\s+(\w+)\s*\(/', $line, $m ) ) {
					$outline[] = array( 'line' => $i + 1, 'type' => 'function', 'name' => $m[1] );
				}

				// WordPress hooks.
				if ( preg_match( '/\b(add_action|add_filter|do_action|apply_filters)\s*\(\s*[\'"]([^\'"]+)[\'"]/', $line, $m ) ) {
					$outline[] = array( 'line' => $i + 1, 'type' => 'hook', 'name' => $m[2], 'detail' => $m[1] );
				}

				// Template parts.
				if ( preg_match( '/\bget_template_part\s*\(\s*[\'"]([^\'"]+)[\'"]/', $line, $m ) ) {
					$outline[] = array( 'line' => $i + 1, 'type' => 'template_part', 'name' => $m[1] );
				}

				// HTML landmarks in PHP templates.
				if ( preg_match( '/<(header|footer|main|nav|aside|section|article)[\s>]/', $line, $m ) ) {
					$id_or_class = '';
					if ( preg_match( '/(?:id|class)\s*=\s*["\']([^"\']+)["\']/', $line, $attr ) ) {
						$id_or_class = $attr[1];
					}
					$outline[] = array( 'line' => $i + 1, 'type' => 'landmark', 'name' => '<' . $m[1] . '>', 'detail' => $id_or_class );
				}

				// HTML comment sections.
				if ( preg_match( '/<!--\s*(.+?)\s*-->/', $line, $m ) ) {
					$comment = mb_substr( $m[1], 0, 80 );
					if ( strlen( $comment ) > 5 ) {
						$outline[] = array( 'line' => $i + 1, 'type' => 'comment_section', 'name' => $comment );
					}
				}

				// WordPress template tags.
				if ( preg_match( '/\b(get_header|get_footer|get_sidebar|the_content|the_title|wp_head|wp_footer)\s*\(/', $line, $m ) ) {
					$outline[] = array( 'line' => $i + 1, 'type' => 'template_tag', 'name' => $m[1] . '()' );
				}
			}
		}

		// CSS patterns.
		if ( 'css' === $ext ) {
			foreach ( $lines as $i => $line ) {
				// Major comment blocks.
				if ( preg_match( '/^\/\*/', $line ) ) {
					$comment = mb_substr( trim( $line, "/* \t\n\r" ), 0, 80 );
					if ( ! empty( $comment ) ) {
						$outline[] = array( 'line' => $i + 1, 'type' => 'comment_section', 'name' => $comment );
					}
				}

				// Media queries.
				if ( preg_match( '/@media\s*(.+?)\s*\{/', $line, $m ) ) {
					$outline[] = array( 'line' => $i + 1, 'type' => 'media_query', 'name' => '@media ' . mb_substr( $m[1], 0, 80 ) );
				}
			}
		}

		// JS patterns.
		if ( 'js' === $ext ) {
			foreach ( $lines as $i => $line ) {
				// Function declarations.
				if ( preg_match( '/^\s*(?:export\s+)?(?:async\s+)?function\s+(\w+)/', $line, $m ) ) {
					$outline[] = array( 'line' => $i + 1, 'type' => 'function', 'name' => $m[1] );
				}

				// Arrow function assignments.
				if ( preg_match( '/^\s*(?:export\s+)?(?:const|let|var)\s+(\w+)\s*=\s*(?:async\s+)?\(/', $line, $m ) ) {
					$outline[] = array( 'line' => $i + 1, 'type' => 'function', 'name' => $m[1] );
				}

				// Event listeners.
				if ( preg_match( '/\b(?:addEventListener|on\w+)\s*\(\s*[\'"](\w+)[\'"]/', $line, $m ) ) {
					$outline[] = array( 'line' => $i + 1, 'type' => 'event_listener', 'name' => $m[1] );
				}
			}
		}

		// HTML patterns (for .html files — PHP templates get landmarks above).
		if ( 'html' === $ext ) {
			foreach ( $lines as $i => $line ) {
				if ( preg_match( '/<(header|footer|main|nav|aside|section|article)[\s>]/', $line, $m ) ) {
					$id_or_class = '';
					if ( preg_match( '/(?:id|class)\s*=\s*["\']([^"\']+)["\']/', $line, $attr ) ) {
						$id_or_class = $attr[1];
					}
					$outline[] = array( 'line' => $i + 1, 'type' => 'landmark', 'name' => '<' . $m[1] . '>', 'detail' => $id_or_class );
				}

				if ( preg_match( '/<!--\s*(.+?)\s*-->/', $line, $m ) ) {
					$comment = mb_substr( $m[1], 0, 80 );
					if ( strlen( $comment ) > 5 ) {
						$outline[] = array( 'line' => $i + 1, 'type' => 'comment_section', 'name' => $comment );
					}
				}
			}
		}

		return rest_ensure_response( array(
			'path'        => $path,
			'type'        => $ext,
			'total_lines' => $total_lines,
			'outline'     => $outline,
			'scope'       => $source['scope'],
			'theme'       => $source['theme'],
			'editable'    => $source['editable'],
		) );
	}
}

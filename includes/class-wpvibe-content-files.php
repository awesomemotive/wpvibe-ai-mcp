<?php

defined( 'ABSPATH' ) || exit;

class WPVibe_Content_Files {

	const EXTENSIONS = array( 'log', 'php', 'css', 'js', 'json', 'txt', 'html' );
	// A log's bounded tail.
	const MAX_BYTES = 65536;
	// Most of a source file one read returns: with line numbers this stays under AI clients' tool-output limits (Claude Code's is 25k tokens).
	const MAX_RANGE_BYTES = 49152;
	// Largest source file read at all. It is redacted whole before a range is cut, so a range never loses a secret's opening context.
	const MAX_SOURCE_BYTES = 1048576;
	const MAX_ENTRIES = 5000;
	const MAX_SECONDS = 2;

	private function error( $code, $message, $status = 403 ) {
		return new WP_Error( $code, $message, WPVibe_Error_Contract::data( 403 === $status ? 'security_gate' : 'filesystem', false, array( 'status' => $status ) ) );
	}

	/**
	 * Why the audit log can't record, when its table was never created (#2182). The database's own answer can name the
	 * database, its account and host, or a drop-in's file paths, and this answer leaves the site (#2233): it gives the
	 * cause only, and the Approval Log page in wp-admin shows the full error.
	 */
	private static function audit_table_error() {
		return '' === WPVibe_Audit_Log::create_error() ? '' : ' The database refused to create its table; the Approval Log page in wp-admin shows the database\'s error.';
	}

	private function resolve( $path, $directory = false ) {
		if ( ! is_string( $path ) || strlen( $path ) > 1024 || preg_match( '/[\x00-\x1f\x7f\\\\:]/', $path ) || ( '' !== $path && '/' === $path[0] ) ) {
			return $this->error( 'path_traversal', 'Use a relative path inside wp-content.' );
		}
		$parts = '' === $path ? array() : explode( '/', $path );
		foreach ( $parts as $part ) {
			if ( '' === $part || '.' === $part || '..' === $part || 'uploads' === strtolower( $part ) || 'wp-config.php' === strtolower( $part ) || '.' === $part[0] ) {
				return $this->error( 'forbidden_path', 'This path is excluded from wp-content reads.' );
			}
		}
		$base = realpath( WP_CONTENT_DIR );
		if ( false === $base ) {
			return $this->error( 'content_missing', 'The wp-content directory is unavailable.', 404 );
		}
		$full = $base;
		foreach ( $parts as $part ) {
			$full .= '/' . $part;
			if ( is_link( $full ) ) {
				return $this->error( 'forbidden_path', 'Symbolic links are excluded from wp-content reads.' );
			}
		}
		$real = realpath( $full );
		if ( false === $real ) {
			return $this->error( 'not_found', 'The requested wp-content path was not found.', 404 );
		}
		if ( ! WPVibe_File_Ops::is_within( $real, $base ) ) {
			return $this->error( 'path_traversal', 'The resolved path is outside wp-content.' );
		}
		$uploads = wp_get_upload_dir();
		$upload_dir = isset( $uploads['basedir'] ) ? realpath( $uploads['basedir'] ) : false;
		if ( $upload_dir && WPVibe_File_Ops::is_within( $real, $upload_dir ) ) {
			return $this->error( 'forbidden_path', 'Uploads are excluded from wp-content reads.' );
		}
		if ( $directory ) {
			return is_dir( $real ) && is_readable( $real ) ? $real : $this->error( 'not_directory', 'The requested directory is not readable.', 400 );
		}
		if ( ! in_array( strtolower( pathinfo( $real, PATHINFO_EXTENSION ) ), self::EXTENSIONS, true ) ) {
			return $this->error( 'forbidden_ext', 'Allowed wp-content file types: .log, .php, .css, .js, .json, .txt, .html.' );
		}
		$stat = lstat( $real );
		if ( ! is_file( $real ) || ! is_readable( $real ) || ! $stat || $stat['nlink'] > 1 ) {
			return $this->error( 'forbidden_path', 'Only readable regular files without hard links are supported.' );
		}
		return $real;
	}

	// Before WP 6.9, wp_check_invalid_utf8( $text, true ) hands a bad byte to iconv, which returns false with a notice; a log with one latin-1 byte would read as empty.
	private static function scrub_utf8( $text ) {
		if ( '' === $text || 1 === @preg_match( '/^./us', $text ) ) {
			return $text;
		}
		if ( function_exists( 'wp_scrub_utf8' ) ) {
			return (string) wp_scrub_utf8( $text );
		}
		if ( function_exists( 'mb_convert_encoding' ) ) {
			return (string) mb_convert_encoding( $text, 'UTF-8', 'UTF-8' );
		}
		if ( function_exists( 'iconv' ) ) {
			$out = @iconv( 'UTF-8', 'UTF-8//IGNORE', $text );
			if ( is_string( $out ) ) {
				return $out;
			}
		}
		return preg_replace( '/[\x80-\xFF]+/', '?', $text );
	}

	public static function redact( $content ) {
		$keys = '(?:[a-z0-9_]*?(?:password|passwd|pwd|secret|token|api[_-]?key|access[_-]?key|private[_-]?key|op[_-]?proof|authorization|cookie|db[_-]?(?:user|name|host))|[a-z0-9_]*_salt|(?:auth|secure_auth|logged_in|nonce)_key)';
		$patterns = array(
			// Keep quote context until redaction is done; line slicing comes afterwards.
			'~(\bdefine\s*\(\s*[\'\"]' . $keys . '[\'\"]\s*,\s*)([\'\"])(?:\\\\.|(?!\2)[\s\S])*?(?:\2|\z)~i' => '$1\'[REDACTED]\'',
			'~([\'\"]?' . $keys . '[\'\"]?\s*(?:=>|[:=])\s*)([\'\"])(?:\\\\.|(?!\2)[\s\S])*?(?:\2|\z)~i' => '$1\'[REDACTED]\'',
			'~(\b' . $keys . '\b[\'\"]?\s*(?:=>|[:=])\s*)[^,;&<>\r\n]+~i' => '$1[REDACTED]',
			'~\b(?:Authorization|Proxy-Authorization|Cookie|Set-Cookie)\s*:[^\r\n]*~i' => '[REDACTED HEADER]',
			'~\b(?:Bearer|Basic)\s+[a-z0-9+/_.=\~-]+~i' => '[REDACTED AUTH]',
			'~-----BEGIN [^-]*PRIVATE KEY-----[\s\S]*?(?:-----END [^-]*PRIVATE KEY-----|\z)~' => '[REDACTED PRIVATE KEY]',
			'~[a-z][a-z0-9+.-]*://[^\s/@:]+:[^\s/@]+@~i' => '[REDACTED CREDENTIALS]@',
			'~[a-z0-9.!#$%&\'*+/=?^_`{|}\~-]+@[a-z0-9.-]+\.[a-z]{2,}~i' => '[REDACTED EMAIL]',
			'~\b(?:sk|pk|rk)_(?:live_|test_|proj_)?[a-z0-9_-]{12,}\b|\b(?:gh[pousr]_|github_pat_)[a-z0-9_]{12,}\b|\bAKIA[A-Z0-9]{16}\b~i' => '[REDACTED KEY]',
			// Google/Gemini API keys are case-sensitive AIza + 35 chars and may end in '-', so no trailing \b.
			'~\bAIza[0-9A-Za-z_-]{35}(?![0-9A-Za-z_-])~' => '[REDACTED KEY]',
			// '[' stops it at a value an earlier rule already masked.
			'~([?&](?:key|api_key|access_token)=)[^&#\s\'"<>\[]+~i' => '$1[REDACTED]',
			'~\beyJ[a-z0-9_-]+\.[a-z0-9_-]+\.[a-z0-9_-]+\b~i' => '[REDACTED TOKEN]',
			// A failed wp_options write logs the whole statement, proof key included; the key is a bare 64-hex string.
			'~\b[a-f0-9]{64}\b~i' => '[REDACTED HEX]',
		);
		foreach ( $patterns as $pattern => $replacement ) {
			$content = preg_replace( $pattern, $replacement, $content );
			if ( null === $content ) {
				return null;
			}
		}
		return $content;
	}

	public function read( $path, $start_line = null, $end_line = null ) {
		$full = $this->resolve( $path );
		if ( is_wp_error( $full ) ) {
			return $full;
		}
		$is_log = 'log' === strtolower( pathinfo( $full, PATHINFO_EXTENSION ) );
		if ( $is_log && ( null !== $start_line || null !== $end_line ) ) {
			return $this->error( 'invalid_range', 'Logs return a bounded tail. Omit start_line and end_line.', 400 );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- needs a handle: fstat() on it is compared with the path's inode so a swapped or linked file is refused (TOCTOU); WP_Filesystem has no handle API.
		$handle = @fopen( $full, 'rb' );
		if ( false === $handle ) {
			return $this->error( 'read_failed', 'The file could not be opened.', 500 );
		}
		try {
			$stat = fstat( $handle );
			clearstatcache( true, $full );
			$rechecked = $this->resolve( $path );
			$path_stat = is_wp_error( $rechecked ) ? false : lstat( $rechecked );
			if ( ! $stat || ! $path_stat || $rechecked !== $full || $stat['dev'] !== $path_stat['dev'] || $stat['ino'] !== $path_stat['ino'] || ( $stat['mode'] & 0170000 ) !== 0100000 || $stat['nlink'] > 1 ) {
				return $this->error( 'forbidden_path', 'Only regular files without hard links are supported.' );
			}
			$size = $stat['size'];
			$truncated = $is_log && $size > self::MAX_BYTES;
			if ( ! $is_log && $size > self::MAX_SOURCE_BYTES ) {
				return $this->error( 'file_too_large', sprintf( 'This source file is %d KiB, over the 1 MiB wp-content read limit, so it cannot be read, not even by line range.', (int) ceil( $size / 1024 ) ), 413 );
			}
			$offset = $is_log ? max( 0, $size - self::MAX_BYTES ) : 0;
			if ( 0 !== fseek( $handle, $offset ) ) {
				return $this->error( 'read_failed', 'The file could not be positioned for reading.', 500 );
			}
			$content = stream_get_contents( $handle, $is_log ? self::MAX_BYTES : self::MAX_SOURCE_BYTES );
			if ( false === $content ) {
				return $this->error( 'read_failed', 'The file could not be read.', 500 );
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the handle opened above.
		}
		if ( $offset > 0 ) {
			// A tail may begin inside a multiline secret: start at a new timestamped record.
			$record = '/^(?:\[(?:\d{2}-[A-Za-z]{3}-\d{4}|\d{4}-\d{2}-\d{2})[^\]\r\n]*\]|\d{4}-\d{2}-\d{2}[T ][0-9:]+)/m';
			$content = preg_match( $record, $content, $match, PREG_OFFSET_CAPTURE ) ? substr( $content, $match[0][1] ) : '';
		}
		$content = self::scrub_utf8( $content );
		$clean = self::redact( $content );
		if ( null === $clean ) {
			return $this->error( 'redaction_failed', 'The file could not be safely redacted.', 500 );
		}
		$redacted = $content !== $clean;
		$total = substr_count( $clean, "\n" ) + 1;
		$start = null === $start_line ? 1 : (int) $start_line;
		$end = null === $end_line ? $total : (int) $end_line;
		if ( $start < 1 || $end < $start ) {
			return $this->error( 'invalid_range', 'Use a positive start_line and an end_line at or after it.', 400 );
		}
		// Walk to the range instead of exploding the file: a 1 MiB file of short lines would cost tens of MB as an array.
		$pos = 0;
		for ( $line = 1; $line < $start && false !== $pos; ++$line ) {
			$pos = strpos( $clean, "\n", $pos );
			$pos = false === $pos ? false : $pos + 1;
		}
		$slice = array();
		$next_start = null;
		$bytes = 0;
		for ( $line = $start; false !== $pos && $line <= $end; ++$line ) {
			$break = strpos( $clean, "\n", $pos );
			$text = false === $break ? substr( $clean, $pos ) : substr( $clean, $pos, $break - $pos );
			if ( ! $is_log ) {
				// Source output stops at the last whole line that fits in MAX_RANGE_BYTES; the rest is a later range.
				$bytes += strlen( $text ) + ( $slice ? 1 : 0 );
				if ( $bytes > self::MAX_RANGE_BYTES ) {
					if ( ! $slice ) {
						return $this->error( 'file_too_large', sprintf( 'Line %d alone is %d KiB (minified or generated code), over the 48 KiB a read returns, and read_file cannot split a line. Start after it (start_line %d) or read a different file.', $start, (int) ceil( strlen( $text ) / 1024 ), $start + 1 ), 413 );
					}
					$next_start = $line;
					break;
				}
			}
			$slice[] = $text;
			$pos = false === $break ? false : $break + 1;
		}
		$clean = implode( "\n", $slice );
		$returned_end = $slice ? $start + count( $slice ) - 1 : min( $end, $total );
		$recorded = WPVibe_Audit_Log::log_execution( array(
			'operation' => 'content_file_read',
			'command' => 'read_file',
			'params' => array( 'scope' => 'wp-content', 'path' => $path, 'start_line' => $start_line, 'end_line' => $end_line ),
			'result_summary' => sprintf( 'Read %d bytes; %s; redacted=%s', strlen( $clean ), $is_log ? 'log tail' : sprintf( 'source lines %d-%d of %d', $start, $returned_end, $total ), $redacted ? 'yes' : 'no' ),
		) );
		if ( ! $recorded ) {
			return $this->error( 'audit_failed', 'The read could not be recorded in the audit log.' . self::audit_table_error() . ' No file content was returned.', 500 );
		}
		$notice = null;
		if ( $truncated && '' === $clean ) {
			$notice = 'No complete timestamped log record was found in the bounded tail.';
		} elseif ( null !== $next_start ) {
			$notice = sprintf( 'One read returns at most 48 KiB: these are lines %d-%d of %d. To read on, call read_file again with start_line %d (and an end_line, or none for as much as fits).', $start, $returned_end, $total, $next_start );
		}
		return rest_ensure_response( array(
			'path' => $path, 'scope' => 'wp-content', 'editable' => false, 'content' => $clean,
			'redacted' => $redacted, 'truncated' => $truncated, 'tail' => $is_log,
			'file_bytes' => $size, 'max_bytes' => $is_log ? self::MAX_BYTES : self::MAX_RANGE_BYTES, 'max_file_bytes' => $is_log ? null : self::MAX_SOURCE_BYTES,
			'notice' => $notice, 'next_start_line' => $next_start,
			'start_line' => $start, 'end_line' => $returned_end,
			'total_lines' => $total, 'line_basis' => $is_log ? 'returned_tail' : 'redacted_file',
		) );
	}

	/** Relative to the listed directory; a pattern that spells out the directory itself keeps the older full-path form. */
	private static function pattern_matches( $pattern, $path, $base ) {
		if ( '' === $base || 0 !== strpos( $path, $base . '/' ) ) {
			return WPVibe_File_Ops::path_matches( $pattern, $path );
		}
		$full = 0 === stripos( ltrim( $pattern, './' ), $base . '/' );
		return WPVibe_File_Ops::path_matches( $pattern, $full ? $path : substr( $path, strlen( $base ) + 1 ) );
	}

	/**
	 * A missing folder's 404, naming the folders in its nearest existing parent (#1811): a client that sends guessed paths in
	 * parallel gets the answer with each one, before it reads any recovery. One level only, and each name through resolve(),
	 * so nothing a listing leaves out (hidden folders, links, uploads) is named. Audited as a listing: if that cannot be
	 * recorded, the plain 404 names nothing.
	 */
	private function missing_folder( $directory, $error ) {
		$parts = explode( '/', trim( (string) $directory, '/' ) );
		while ( $parts ) {
			array_pop( $parts );
			$parent = implode( '/', $parts );
			$dir    = $this->resolve( $parent, true );
			if ( is_wp_error( $dir ) ) {
				if ( 'not_found' === $dir->get_error_code() ) {
					continue;
				}
				return $error;
			}
			$names = array();
			$more  = false;
			try {
				$seen     = 0;
				$deadline = microtime( true ) + self::MAX_SECONDS;
				foreach ( new DirectoryIterator( $dir ) as $item ) {
					if ( ++$seen > self::MAX_ENTRIES || microtime( true ) > $deadline ) {
						$more = true;
						break;
					}
					if ( $item->isDot() || $item->isLink() || ! $item->isDir() ) {
						continue;
					}
					$name = $item->getFilename();
					if ( ! is_wp_error( $this->resolve( ( '' === $parent ? '' : $parent . '/' ) . $name, true ) ) ) {
						$names[] = $name;
					}
				}
			} catch ( UnexpectedValueException $e ) {
				return $error;
			}
			sort( $names );
			if ( count( $names ) > 100 ) {
				$names = array_slice( $names, 0, 100 );
				$more  = true;
			}
			if ( ! WPVibe_Audit_Log::log_execution( array(
				'operation'      => 'content_file_list',
				'command'        => 'list_files',
				'params'         => array( 'scope' => 'wp-content', 'directory' => $directory, 'pattern' => null ),
				'result_summary' => sprintf( 'Folder not found; named %d folders in "%s"', count( $names ), $parent ),
			) ) ) {
				return $error;
			}
			$where = '' === $parent ? 'at the top of wp-content' : sprintf( 'in "%s"', $parent );
			$list  = $names ? implode( ', ', $names ) . ( $more ? ', and more' : '' ) : 'none';
			return new WP_Error( 'not_found', sprintf( '%s Folders %s: %s.', $error->get_error_message(), $where, $list ), $error->get_error_data() );
		}
		return $error;
	}

	public function list_files( $pattern = null, $directory = '' ) {
		$full = $this->resolve( $directory, true );
		if ( is_wp_error( $full ) ) {
			return 'not_found' === $full->get_error_code() ? $this->missing_folder( $directory, $full ) : $full;
		}
		$base  = trim( (string) $directory, '/' );
		$stack = array( array( $full, $directory ) );
		$files = array();
		$visited = 0;
		$truncated = false;
		$deadline = microtime( true ) + self::MAX_SECONDS;
		try {
			while ( $stack ) {
				list( $dir, $relative_dir ) = array_pop( $stack );
				foreach ( new DirectoryIterator( $dir ) as $item ) {
					if ( ++$visited > self::MAX_ENTRIES || microtime( true ) > $deadline ) {
						$truncated = true;
						break 2;
					}
					if ( $item->isDot() || $item->isLink() ) {
						continue;
					}
					$path = ( '' === $relative_dir ? '' : $relative_dir . '/' ) . $item->getFilename();
					$is_dir = $item->isDir();
					if ( is_wp_error( $this->resolve( $path, $is_dir ) ) ) {
						continue;
					}
					if ( $is_dir ) {
						$stack[] = array( $item->getPathname(), $path );
					} elseif ( ! $pattern || self::pattern_matches( $pattern, $path, $base ) ) {
						$files[] = array( 'path' => $path, 'type' => 'file', 'size' => $item->getSize(), 'extension' => strtolower( $item->getExtension() ) );
					}
				}
			}
		} catch ( UnexpectedValueException $e ) {
			return $this->error( 'list_failed', 'A wp-content directory could not be read. Narrow the directory and retry.', 500 );
		}
		usort( $files, function ( $a, $b ) { return strcmp( $a['path'], $b['path'] ); } );
		if ( ! WPVibe_Audit_Log::log_execution( array(
			'operation' => 'content_file_list',
			'command' => 'list_files',
			'params' => array( 'scope' => 'wp-content', 'directory' => $directory, 'pattern' => $pattern ),
			'result_summary' => sprintf( 'Listed %d files; truncated=%s', count( $files ), $truncated ? 'yes' : 'no' ),
		) ) ) {
			return $this->error( 'audit_failed', 'The listing could not be recorded in the audit log.' . self::audit_table_error() . ' No listing was returned.', 500 );
		}
		return rest_ensure_response( array( 'scope' => 'wp-content', 'editable' => false, 'files' => $files, 'total_files' => count( $files ), 'truncated' => $truncated ) );
	}
}

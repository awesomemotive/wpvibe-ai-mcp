<?php
/**
 * WP-CLI emulator: db query/tables/prefix and search-replace.
 *
 * Extracted from class-wpvibe-cli.php (mechanical split; no behavior change).
 */

defined( 'ABSPATH' ) || exit;

trait WPVibe_CLI_Db {
	/** wpdb::$reconnect_retries saved while a db query transaction is open. */
	private $db_query_reconnect_retries = null;
	/** Set true when replace_in_value hits a __PHP_Incomplete_Class; the row is skipped. */
	private $sr_incomplete = false;
	/** Objects replace_in_value has walked in this value, by spl_object_id(), held so no id is reused mid-walk (#1867). */
	private $sr_walked = array();
	/**
	 * replace_in_value's budget for one value (#1963): an array that holds itself, or the level below it twice by
	 * reference, is walked once per path, and arrays have no id to remember. A count, not a clock, so the preview, the
	 * dry run and the run agree: a call costs 1, an array 1 more per key, and a string 1 more per 16 bytes it holds or a
	 * replacement adds. The cap is a million plus the stored value's length, so a value with no references never
	 * reaches it, and a small planted one stops in about half a second.
	 */
	private $sr_value_steps   = 0;
	private $sr_value_cap     = 0;
	private $sr_value_tripped = false;
	/**
	 * replace_in_value's memory for one value (#1963): a decoded leaf whose object refers to itself stays alive until PHP's
	 * cycle collector runs, so a leaf reached again by reference kept every copy. The collector runs each time memory
	 * passes the mark, and still past the cap after it, the value is past its budget.
	 */
	private $sr_gc_mark   = 0;
	private $sr_value_mem = 0;
	/** How many secrets masking found in each JSON text met in this value, so text reached again is masked once (#1963). */
	private $sr_json_masked = array();
	/** Set true when replace_in_value meets JSON text with a secret field it cannot rewrite exactly; the row is skipped, unreported. */
	private $sr_secret_text = false;
	/** The column naming each row of the table being rewritten (option_name, meta_key), or null. */
	private $sr_name_col = null;
	private $sr_skipped_serialized = 0;
	private $sr_timed_out = false;
	/** Options search-replace may rewrite after approval (a domain migration); every other protected option is skipped. */
	private static $sr_address_options = array( 'siteurl', 'home' );
	/** Identity tables resolve_search_replace_tables dropped from scope. */
	private $sr_protected_tables = array();
	/** A live search-replace no human approval named: a session approval, which never covers code-snippet rows. */
	private $sr_session = false;
	/** Whether a session run left out a code-snippet row the search text was in. */
	private $sr_snippets_skipped = false;
	/** Tables a session run left out because they hold code or keys (session_code_table). */
	private $sr_code_tables_skipped = array();
	/** Whether a session run left out a change to a post's type or a term's taxonomy. */
	private $sr_type_changes_skipped = false;

	/**
	 * Whether $name is a table no session approval may write: code that runs on the site (Code Snippets, HFCM, Wow
	 * Coder), a WPVibe table, or WooCommerce API keys. One list for remembered SQL and session search-replace (#1305).
	 */
	private static function session_code_table( $name ) {
		return (bool) preg_match( '/snippets$|hfcm_scripts$|wow_coder|wpvibe_|woocommerce_api_keys$/i', (string) $name );
	}



	// ------------------------------------------------------------------
	// DB Query Handler (SELECT only)
	// ------------------------------------------------------------------

	/**
	 * The statement text for `db query`. The tokenizer strips quote marks and
	 * rejoins tokens with spaces, which turns `SELECT 1 "UNION SELECT SLEEP(1)"`
	 * into live SQL (#397). When the command came through execute(), the raw
	 * statement captured there wins; direct handler calls (tests, internal
	 * callers) still fall back to the positional join.
	 */
	private function db_query_statement( $positional ) {
		if ( null !== $this->db_query_raw ) {
			return $this->db_query_raw;
		}
		return trim( implode( ' ', $positional ) );
	}


	/**
	 * Raw statement from the command text after `db query`, byte for byte.
	 * Trailing/leading `--flag[=value]` tokens are dropped (db query takes only
	 * --limit). A statement wrapped whole in one pair of quotes, the documented
	 * form, is unwrapped with shell semantics (`\"` and `\\` inside double
	 * quotes; the `'\''` apostrophe idiom inside single quotes). Anything else
	 * is handed to MySQL exactly as typed, so a quote mark that is not a
	 * wrapper is a quote mark to MySQL too, never command structure. The one
	 * exception is a read the model misquoted (see db_query_intended_read).
	 */
	private function db_query_raw_statement( $rest ) {
		$rest   = (string) $rest;
		$strict = $this->db_query_strict_statement( $rest );
		if ( '' !== $strict && ( '"' === $strict[0] || "'" === $strict[0] ) ) {
			$intended = $this->db_query_intended_read( $rest );
			if ( null !== $intended ) {
				$this->db_query_glued_limit = $intended[1];
				return $intended[0];
			}
		}
		return $strict;
	}

	private function db_query_strict_statement( $rest ) {
		$rest = trim( (string) $rest );
		$flag = '--[a-z][\w-]*(?:=(?:"[^"]*"|\'[^\']*\'|\S+))?';
		$rest = trim( preg_replace( '/^(?:' . $flag . '\s+)+/i', '', $rest ) );
		$rest = trim( preg_replace( '/(?:\s+' . $flag . ')+$/i', '', $rest ) );
		if ( strlen( $rest ) < 2 ) {
			return $rest;
		}
		$q = $rest[0];
		// Possessive: the backtracking form exhausts PCRE's JIT stack past ~8 KB and silently keeps the quotes.
		if ( '"' === $q && preg_match( '/^"((?:[^"\\\\]++|\\\\.)*+)"$/s', $rest, $m ) ) {
			return preg_replace( '/\\\\(["\\\\])/', '$1', $m[1] );
		}
		if ( "'" === $q ) {
			$joined = str_replace( "'\\''", "\x00", $rest );
			if ( preg_match( "/^'([^']*)'$/s", $joined, $m ) ) {
				return str_replace( "\x00", "'", $m[1] );
			}
		}
		return $rest;
	}

	/**
	 * The read the model meant when its quoting broke: a flag glued inside the
	 * closing quote (`"SELECT ... --limit=5"`, whose flag value swallows the
	 * quote), an unescaped `"` inside a double-quoted statement, single quotes
	 * nested in single quotes, or a missing closing quote. The first and last
	 * quote marks are taken as the wrapper. Only a statement that starts like a
	 * read is taken this way; it then runs in a read-only transaction, so a
	 * wrong guess can fail but cannot write. Returns [sql, glued --limit] or null.
	 */
	private function db_query_intended_read( $rest ) {
		$flag = '--[a-z][\w-]*(?:=(?:"[^"]*"|\'[^\']*\'|\S+))?';
		$s    = trim( preg_replace( '/^(?:' . $flag . '\s+)+/i', '', trim( (string) $rest ) ) );
		$q    = '' === $s ? '' : $s[0];
		if ( '"' !== $q && "'" !== $q ) {
			return null;
		}
		$s     = substr( $s, 1 );
		$limit = null;
		for ( $i = 0; $i < 3; $i++ ) {
			if ( preg_match( '/(?:\s+' . $flag . ')+$/i', $s, $m, PREG_OFFSET_CAPTURE ) ) {
				if ( preg_match_all( '/--limit=[\'"]?(\d+)/i', $m[0][0], $lm ) ) {
					$limit = (int) end( $lm[1] );
				}
				$s = rtrim( substr( $s, 0, $m[0][1] ) );
				continue;
			}
			if ( '' !== $s && substr( $s, -1 ) === $q ) {
				$s = rtrim( substr( $s, 0, -1 ) );
				continue;
			}
			break;
		}
		$sql = '"' === $q ? preg_replace( '/\\\\(["\\\\])/', '$1', $s ) : str_replace( "'\\''", "'", $s );
		if ( '' === trim( $sql ) || 'read' !== $this->sql_verdict( $sql )[0] ) {
			return null;
		}
		return array( $sql, $limit );
	}


	/**
	 * The whole db query gate. A statement that starts like a read (SELECT,
	 * WITH, SHOW, DESCRIBE, DESC or EXPLAIN, after any leading parentheses and
	 * comments) is a read: handle_db_query runs it inside a read-only
	 * transaction, so the server, not this scan, decides whether it writes
	 * (#385: a write word inside a quoted literal is not a write; MySQL 8's
	 * `WITH ... UPDATE` and EXPLAIN ANALYZE of a write are refused by the
	 * server and come back for approval). A read that calls SLEEP, BENCHMARK,
	 * GET_LOCK or RELEASE_LOCK can tie up the database, so it is held for
	 * approval (#397). Everything else is a write and is held for approval.
	 *
	 * @return array{0: 'read'|'slow'|'write', 1: string} kind and the first keyword.
	 */
	private function sql_verdict( $sql ) {
		$upper = strtoupper( ltrim( trim( $this->strip_sql_comments_for_validation( $sql ) ), "( \t\r\n" ) );
		if ( ! preg_match( '/^(SELECT|WITH|SHOW|DESCRIBE|DESC|EXPLAIN)\b/', $upper, $m ) ) {
			preg_match( '/^([A-Z_]+)/', $upper, $w );
			return array( 'write', isset( $w[1] ) ? $w[1] : 'SQL' );
		}
		if ( preg_match( '/\b(SLEEP|BENCHMARK|GET_LOCK|RELEASE_LOCK)\s*\(/', $this->sql_scan_text( $sql ), $s ) ) {
			// An approved slow read runs outside the read-only transaction, so only
			// a statement MySQL cannot make write gets that path; WITH or EXPLAIN
			// with one of these is held (and guarded) as a write.
			return $this->sql_legacy_read( $sql ) ? array( 'slow', $s[1] ) : array( 'write', $m[1] );
		}
		return array( 'read', $m[1] );
	}

	/**
	 * The reads that ran without a transaction before 1.19.3, and still do on
	 * a server that refuses START TRANSACTION READ ONLY: MySQL cannot make
	 * these write, save through a stored function.
	 */
	private function sql_legacy_read( $sql ) {
		// DESC/DESCRIBE are EXPLAIN synonyms: DESC ANALYZE DELETE ... runs the DELETE, so only the table form counts.
		return (bool) preg_match( '/^(SELECT\b|SHOW\b|(?:EXPLAIN|DESCRIBE|DESC)\s+SELECT\b|(?:DESCRIBE|DESC)\s+(?!(?:ANALYZE|FORMAT|EXTENDED|PARTITIONS|UPDATE|DELETE|INSERT|REPLACE|TABLE|FOR|WITH)\b)[`A-Z0-9_$])/', strtoupper( trim( $this->strip_sql_comments_for_validation( $sql ) ) ) );
	}

	/**
	 * A wpdb call (query, get_results, get_var, get_col) for db query. Once something on the site turns on strict mysqli reporting
	 * (mysqli_report(MYSQLI_REPORT_STRICT)), wpdb throws mysqli_sql_exception instead of setting last_error; the
	 * uncaught throw became WordPress's critical error and left the read-only transaction and the statement timeout
	 * open (#1218). The throw becomes last_error again, so every caller's error path runs as it always has.
	 *
	 * A failed read stays out of the site's PHP error log (#2341): the names in it are often the AI's guesses. $log keeps
	 * one there: for WPVibe's own SQL, when its caller doesn't pass the error on. 'query' runs the writes, logged as before.
	 */
	private function db_query_call( $method, $sql, $output = null, $log = false ) {
		global $wpdb;
		$quiet    = 'query' !== $method && ! $log;
		$suppress = $quiet ? $wpdb->suppress_errors( true ) : null;
		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			return null === $output ? $wpdb->$method( $sql ) : $wpdb->$method( $sql, $output ); // nosemgrep: direct-db-query
		} catch ( mysqli_sql_exception $e ) {
			// Only the driver's own throw: anything else (a filter after the statement ran) must not read as "not run".
			// Code 0 is MYSQLI_REPORT_INDEX's "No index used", thrown after the statement succeeded: it ran, so it isn't an error here.
			if ( 0 === (int) $e->getCode() ) {
				throw $e;
			}
			$wpdb->last_error = '' !== (string) $e->getMessage() ? (string) $e->getMessage() : 'mysqli_sql_exception';
			return false;
		} finally {
			if ( $quiet ) {
				$wpdb->suppress_errors( $suppress );
			}
		}
	}

	/** START TRANSACTION READ ONLY (MySQL 5.6.5+, MariaDB 10.0+); false when the server refuses it. */
	private function db_query_begin_read_only() {
		global $wpdb;
		$this->db_query_hold_reconnect();
		$suppress = $wpdb->suppress_errors( true );
		$this->db_query_call( 'query', 'START TRANSACTION READ ONLY' );
		$ok = '' === (string) $wpdb->last_error;
		$wpdb->suppress_errors( $suppress );
		$wpdb->last_error = '';
		if ( ! $ok ) {
			$this->db_query_restore_reconnect();
		}
		return $ok;
	}

	/**
	 * wpdb reconnects and replays a query after "server has gone away"; the
	 * replay would run outside the open transaction (autocommitted), so no
	 * retries until it ends. Pair with db_query_restore_reconnect.
	 */
	private function db_query_hold_reconnect() {
		global $wpdb;
		$this->db_query_reconnect_retries = isset( $wpdb->reconnect_retries ) ? $wpdb->reconnect_retries : null;
		if ( null !== $this->db_query_reconnect_retries ) {
			$wpdb->reconnect_retries = 0;
		}
	}

	/** Whether the transaction's own connection is still up; with retries held at 0 this never reconnects or bails. */
	private function db_query_connected() {
		global $wpdb;
		try {
			return (bool) $wpdb->check_connection( false );
		} catch ( mysqli_sql_exception $e ) {
			return false; // Under strict reporting, a dead link's ping throws instead of answering false.
		}
	}

	private function db_query_restore_reconnect() {
		global $wpdb;
		if ( null !== $this->db_query_reconnect_retries ) {
			$wpdb->reconnect_retries = $this->db_query_reconnect_retries;
		}
	}

	private function db_query_end_read_only() {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$this->db_query_call( 'query', 'ROLLBACK' );
		$wpdb->suppress_errors( $suppress );
		$wpdb->last_error = '';
		$this->db_query_restore_reconnect();
	}

	/**
	 * The approval (or refusal) a statement that starts like a read gets when
	 * it cannot run as one: the server rejected it as a write inside the
	 * read-only transaction, or the server has no read-only transactions and
	 * it is not one of the legacy reads.
	 */
	private function db_query_hold( $positional, $keyword ) {
		$destructive = $this->classify_db_query_write( $this->db_query_statement( $positional ), $keyword );
		if ( ! empty( $destructive['refuse'] ) ) {
			return $destructive['refuse'];
		}
		return $this->approval_required_error( $destructive, 'db query' );
	}


	/**
	 * Uppercased text for keyword scans: the raw statement and the
	 * comment-stripped, whitespace-collapsed copy, one after the other. MySQL
	 * treats a comment as whitespace, so `SLEEP/**\/(1)` and `FOR/**\/UPDATE`
	 * run as written; scanning both copies means neither a comment nor a quote
	 * trick hides a keyword, at the cost of over-refusing a content query that
	 * literally contains one.
	 */
	private function sql_scan_text( $sql ) {
		return strtoupper( $sql ) . "\n" . $this->normalize_sql_for_gate( $sql );
	}


	/**
	 * Best-effort per-session statement timeout for the read path, so a slow
	 * read cannot hold a connection past 30 s. MySQL 5.7.8+ reads
	 * MAX_EXECUTION_TIME (ms); MariaDB reads max_statement_time (s). A server
	 * that knows neither returns an error we swallow. 0 resets.
	 */
	private function db_query_read_timeout( $seconds ) {
		global $wpdb;
		$mariadb = method_exists( $wpdb, 'db_server_info' ) && false !== stripos( (string) $wpdb->db_server_info(), 'mariadb' );
		$set     = $mariadb
			? 'SET SESSION max_statement_time=' . (int) $seconds
			: 'SET SESSION MAX_EXECUTION_TIME=' . ( (int) $seconds * 1000 );
		$suppress = $wpdb->suppress_errors( true );
		$this->db_query_call( 'query', $set );
		$wpdb->suppress_errors( $suppress );
		$wpdb->last_error = '';
	}


	/**
	 * A `;` with SQL after it outside quoted literals; any doubt about where a literal ends (sql_mode, charset, comments, no
	 * closing quote) counts too. Returns false, or why it refuses, so the message names the cause (#1675):
	 * - 'statement': every reading of the literals finds SQL after the `;` (or a literal never closes);
	 * - 'comment': every reading refuses, and the statement passes once a trailing comment with no quote in it is removed;
	 * - 'charset': a charset could merge a non-ASCII byte with the backslash or backtick after it;
	 * - 'quoting': only some readings refuse, because a backslash before a quote reads differently per sql_mode.
	 */
	private function sql_has_second_statement( $sql ) {
		if ( ! preg_match( '/;\s*\S/', $sql ) ) {
			return false;
		}
		$refused = 0;
		$modes   = array( '\'"', '\'', '' );
		foreach ( $modes as $backslash_quotes ) {
			$masked = $this->mask_sql_literals( $sql, $backslash_quotes );
			// Outside literals only plain SQL may remain: anything else can open a comment or a quoting form the mask does not know ([ident], $$body$$).
			if ( null === $masked || preg_match( '#;\s*\S|--|/\*|[^A-Za-z0-9_\s,.()=<>!+\-*/%&|^~:@?;]#', $masked ) ) {
				++$refused;
			}
		}
		if ( count( $modes ) === $refused ) {
			// A comment that holds a quote can hide where a string ends, so only a quote-free trailing comment is named as the
			// cause, and only when the statement passes without it: exactly the rewrite the message asks for.
			$stripped = preg_replace( '#\s*(?:(?:--|\#)[^\n\'"`]*|/\*[^\'"`]*?\*/)\s*$#', '', $sql );
			return ( null !== $stripped && $stripped !== $sql && false === $this->sql_has_second_statement( $stripped ) ) ? 'comment' : 'statement';
		}
		// GBK, Big5 and SJIS can read a high byte plus a following backslash or backtick as one character.
		if ( preg_match( '/[\x80-\xFF][\\\\`]/', $sql ) ) {
			return 'charset';
		}
		return $refused > 0 ? 'quoting' : false;
	}

	/** Quoted literals replaced with `?`, once per quote char in $backslash_quotes honouring backslash escapes; null on an unterminated literal. */
	private function mask_sql_literals( $sql, $backslash_quotes ) {
		$out = '';
		$len = strlen( $sql );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $sql[ $i ];
			if ( "'" !== $c && '"' !== $c && '`' !== $c ) {
				$out .= $c;
				continue;
			}
			$backslash = false !== strpos( $backslash_quotes, $c );
			for ( $j = $i + 1; ; $j++ ) {
				if ( $j >= $len ) {
					return null;
				}
				if ( $backslash && '\\' === $sql[ $j ] ) {
					$j++;
					continue;
				}
				if ( $c === $sql[ $j ] ) {
					if ( $j + 1 < $len && $c === $sql[ $j + 1 ] ) {
						$j++;
						continue;
					}
					break;
				}
			}
			$out .= '?';
			$i    = $j;
		}
		return $out;
	}


	private function handle_db_query( $positional, $flags ) {
		global $wpdb;

		$sql = $this->db_query_statement( $positional );
		if ( '' === $sql ) {
			return $this->error_result( __( 'SQL query required. Example: db query "SELECT * FROM {prefix}posts LIMIT 10"', 'vibe-ai' ) );
		}

		// Replace {prefix} placeholder with actual table prefix.
		$sql = str_replace( '{prefix}', $wpdb->prefix, $sql );

		// One statement at a time (a trailing semicolon is fine).
		$second = $this->sql_has_second_statement( $sql );
		// The SQL here is what runs, after a db query "..." wrapper's own escapes are read; those escapes are never the problem.
		$after = __( ' This is about the SQL itself: the \\" escapes of a db query "..." wrapper are fine.', 'vibe-ai' );
		if ( 'quoting' === $second ) {
			return $this->error_result( __( "Not run: WPVibe can't tell where this statement's strings end, so it can't rule out a second statement inside them. A backslash before a quote mark reads differently depending on the server's sql_mode. Use single-quoted strings, write a quote inside one as two single quotes ('') with no backslash, and write a backslash that ends a string as two (\\\\).", 'vibe-ai' ) . $after );
		}
		if ( 'charset' === $second ) {
			return $this->error_result( __( "Not run: WPVibe can't tell where this statement's strings end, so it can't rule out a second statement inside them. A non-ASCII character sits right before a backslash or backtick, and some database character sets read the two as one character. Rewrite the value so no backslash or backtick follows a non-ASCII character: write a line break as a real line break instead of \\n, for example.", 'vibe-ai' ) . $after );
		}
		if ( 'comment' === $second ) {
			return $this->error_result( __( 'Not run: this statement has a semicolon and ends in a comment (--, # or /* */), which could hide a second statement. Remove the comment and run it again.', 'vibe-ai' ) );
		}
		if ( $second ) {
			return $this->error_result( __( 'Multiple SQL statements are not allowed. Run one statement at a time.', 'vibe-ai' ) );
		}

		// MySQL (/*!...*/) and MariaDB (/*M!...*/) executable comments run at
		// the server; no legitimate query here needs them.
		if ( preg_match( '#/\*[Mm]?!#', $sql ) ) {
			return $this->error_result( __( 'Executable MySQL comments (/*! ... */) are not allowed.', 'vibe-ai' ) );
		}

		// File access (INTO OUTFILE/DUMPFILE, LOAD_FILE) is never legitimate on
		// either path. Scanned on the RAW text and on the comment-stripped copy
		// (INTO/**/OUTFILE), so neither a comment nor a quote game hides it; a
		// content query literally containing this text over-refuses, acceptably.
		$scan = $this->sql_scan_text( $sql );
		if ( preg_match( '/\bINTO\s+(?:OUTFILE|DUMPFILE)\b/', $scan ) || preg_match( '/\bLOAD_FILE\s*\(/', $scan ) ) {
			return $this->error_result( __( 'File-access SQL (INTO OUTFILE / DUMPFILE, LOAD_FILE) is not allowed.', 'vibe-ai' ) );
		}

		// Multisite: manage_options is per site, but users, usermeta and the network tables are shared and every site's tables sit in one schema.
		$foreign = $this->sql_foreign_site_table( $sql );
		if ( null !== $foreign ) {
			return $this->foreign_site_table_refusal( $foreign );
		}

		list( $kind, $keyword ) = $this->sql_verdict( $sql );

		// classify_destructive holds writes and slow reads for approval; this is
		// defense in depth for a direct call.
		if ( 'write' === $kind && ! $this->skip_destructive ) {
			return $this->error_result( __( 'Mutating SQL requires explicit approval. Only reads (SELECT, WITH, SHOW, DESCRIBE, EXPLAIN) auto-execute.', 'vibe-ai' ) );
		}
		if ( 'slow' === $kind && ! $this->skip_destructive ) {
			/* translators: %s: SQL function name */
			return $this->error_result( sprintf( __( 'SQL that calls %s() can tie up the database and needs explicit approval.', 'vibe-ai' ), $keyword ) );
		}

		if ( 'write' !== $kind ) {
			// A read that locks rows or writes a variable/file is not a read.
			if ( preg_match( '/\bINTO\s+@/', $scan ) ) {
				return $this->error_result( __( 'SELECT INTO is not allowed.', 'vibe-ai' ) );
			}
			if ( preg_match( '/\bFOR\s+(UPDATE|SHARE)\b/', $scan ) || preg_match( '/\bLOCK\s+IN\s+SHARE\s+MODE\b/', $scan ) ) {
				return $this->error_result( __( 'FOR UPDATE/SHARE is not allowed.', 'vibe-ai' ) );
			}

			$read = rtrim( $sql, '; ' );
			// Enforce LIMIT on SELECT and WITH; DESCRIBE/SHOW/EXPLAIN don't accept
			// LIMIT and return bounded rows. Appended on a new line so a trailing
			// `-- note` comment cannot swallow it.
			if ( in_array( $keyword, array( 'SELECT', 'WITH' ), true ) ) {
				$default_limit = 100;
				$limit_flag    = ! empty( $flags['limit'] ) ? $flags['limit'] : $this->db_query_glued_limit;
				if ( ! empty( $limit_flag ) && is_numeric( $limit_flag ) ) {
					$default_limit = min( (int) $limit_flag, 1000 );
				}
				if ( preg_match( '/\bLIMIT\s+(\d+)/i', $read ) ) {
					$read = preg_replace_callback( '/\bLIMIT\s+(\d+)/i', function ( $m ) {
						return 'LIMIT ' . min( (int) $m[1], 1000 );
					}, $read );
				} else {
					$read .= "\nLIMIT " . $default_limit;
				}
			}

			// No read returns a secret (#1680, #1624): every table that holds one is read
			// through a derived table that masks it, so no expression, UNION or LIKE over
			// its rows can reach the secret. A form that cannot be rewritten with
			// certainty is refused; WooCommerce API keys are held for approval.
			// A control byte (other than tab and newline) can change where MySQL ends a comment or a literal
			// from where the checks here think it does; no legitimate read needs one.
			// Carriage return too: SQLite's driver (Playground, SQLite hosts) ends a comment at it, MySQL does not.
			if ( preg_match( '/[\x00-\x08\x0B-\x0D\x0E-\x1F\x7F]/', $read ) ) {
				return $this->error_result( __( 'Refused: this SQL contains a control character. Remove it and run the read again.', 'vibe-ai' ) );
			}
			$safe = $this->db_query_secret_safe_read( $read );
			if ( isset( $safe['refuse'] ) ) {
				return $safe['refuse'];
			}
			if ( ! empty( $safe['hold'] ) && ! $this->skip_destructive ) {
				$destructive = $this->classify_db_query_write( $sql, $keyword );
				if ( ! empty( $destructive['refuse'] ) ) {
					return $destructive['refuse'];
				}
				$destructive['reason'] = __( 'This read returns WooCommerce REST API keys (consumer keys and secrets), which WPVibe only returns with the user\'s approval.', 'vibe-ai' );
				return $this->approval_required_error( $destructive, 'db query' );
			}
			$read = $safe['sql'];

			// Unapproved reads run inside a read-only transaction that is always
			// rolled back, so the server refuses any write the text hides; that
			// refusal comes back as an approval. A server without read-only
			// transactions keeps the legacy read set. Approved statements (slow
			// reads, reads the server refused as writes) run as approved.
			// A database drop-in (HyperDB, LudicrousDB) can send the statement to a different
			// connection than the transaction, so only core wpdb gets the wider read set.
			$read_only = 'read' === $kind && ! $this->skip_destructive && $this->wpdb_is_core() && $this->db_query_begin_read_only();
			if ( $read_only || 'slow' === $kind || $this->sql_legacy_read( $sql ) ) {
				/*
				 * Raw SQL justification: this handler accepts user-provided read
				 * statements for database inspection; $wpdb->prepare() cannot be used
				 * because the whole statement is dynamic. Single statement, no file
				 * access, no row locks, LIMIT enforced, 30 s statement timeout, and a
				 * read-only transaction wherever the server supports one.
				 */
				$this->db_query_read_timeout( 30 );
				// Also when MYSQLI_REPORT_INDEX's code-0 notice is rethrown: neither may outlive the statement (#1398).
				try {
					$results = $this->db_query_call( 'get_results', $read, ARRAY_A );
					$error   = $wpdb->last_error;
				} finally {
					if ( $read_only ) {
						$this->db_query_end_read_only();
					}
					$this->db_query_read_timeout( 0 );
				}
				if ( $error && $read_only && false !== stripos( $error, 'READ ONLY transaction' ) ) {
					return $this->db_query_hold( $positional, $keyword );
				}
				if ( $error ) {
					/* translators: %s: SQL error message */
					return $this->error_result( sprintf( __( 'SQL error: %s', 'vibe-ai' ), $error ) );
				}

				$masked = $this->count_masked_cells( $results );
				$output = array(
					'table_prefix'  => $wpdb->prefix,
					'rows_returned' => count( $results ),
					'results'       => $results,
				);
				if ( $masked ) {
					$output['masked'] = sprintf(
						/* translators: %d: number of values masked */
						_n( '%d value is shown as [wpvibe-masked: ...]: it is a password, key, salt, token or other credential (or an option with one inside), which db query does not return. Read an option with `option get <name>` to see its other fields, or post meta with `post meta get`; never write the placeholder back.', '%d values are shown as [wpvibe-masked: ...]: each is a password, key, salt, token or other credential (or an option with one inside), which db query does not return. Read an option with `option get <name>` to see its other fields, or post meta with `post meta get`; never write the placeholders back.', $masked, 'vibe-ai' ),
						$masked
					);
				}

				if ( $this->secret_scan_degraded ) {
					$output['masked_rows'] = __( 'WPVibe could not check every options row this read touches for secrets in time, so each options row whose name or value mentions a password, key, token or secret was read as [wpvibe-masked: ...]. On those rows LENGTH(), comparisons and searches on the value see the placeholder, not the stored value, so counts and matches can be wrong. Read one option with `option get <name>` instead.', 'vibe-ai' );
				}

				return array(
					'exit_code' => 0,
					'stdout'    => wp_json_encode( $output, JSON_PRETTY_PRINT ),
					'stderr'    => '',
				);
			}
			if ( ! $this->skip_destructive ) {
				return $this->db_query_hold( $positional, $keyword );
			}
		}

		// Identity/privilege state is unapprovable by design: approval-gated SQL
		// runs with no WP-level guardrails, so one approved statement against
		// these targets is a site-takeover primitive (siteurl, active_plugins,
		// wp_capabilities, the users table).
		$privileged = $this->privileged_sql_target_error( $sql );
		if ( $privileged ) {
			return $privileged;
		}

		// Mutating path — only reachable when skip_destructive is true (caller is run_approved).
		// Use $wpdb->query() which returns affected row count for INSERT/UPDATE/DELETE.
		$sql = rtrim( $sql, '; ' );
		// A failed write is still a write: without the tier the response falls back to db query's static 'read' (#756).
		if ( $this->db_query_session ) {
			$affected = $this->db_query_session_write( $sql );
			if ( is_array( $affected ) ) {
				return $affected + array( 'tier' => 'write' );
			}
		} else {
			$affected = $this->db_query_call( 'query', $sql );
			if ( false === $affected || $wpdb->last_error ) {
				/* translators: %s: SQL error message */
				return $this->error_result( sprintf( __( 'SQL error: %s', 'vibe-ai' ), $wpdb->last_error ) ) + array( 'tier' => 'write' );
			}
		}

		WPVibe_Change_Tracker::mark( array(
			'summary'      => sprintf(
				/* translators: 1: number of rows affected */
				_n( 'DB query executed (%d row affected)', 'DB query executed (%d rows affected)', (int) $affected, 'vibe-ai' ),
				(int) $affected
			),
			'action_label' => 'Refresh',
		) );

		return array(
			'exit_code' => 0,
			'stdout'    => wp_json_encode( array(
				'table_prefix'  => $wpdb->prefix,
				'affected_rows' => (int) $affected,
			), JSON_PRETTY_PRINT ),
			'stderr'    => '',
			// COMMAND_META has db query as 'read'-tiered (because it was originally
			// SELECT-only). Override to 'write' on the mutating execution path so
			// the response label matches reality.
			'tier'      => 'write',
		);
	}

	/** Words after a table that are not its alias (a word that is none of these, or AS, means the reference has one). */
	private static $sql_not_alias = array(
		'WHERE', 'JOIN', 'INNER', 'LEFT', 'RIGHT', 'FULL', 'OUTER', 'CROSS', 'NATURAL', 'STRAIGHT_JOIN', 'ON', 'USING',
		'GROUP', 'ORDER', 'LIMIT', 'HAVING', 'UNION', 'EXCEPT', 'INTERSECT', 'MINUS', 'WINDOW', 'FOR', 'LOCK', 'INTO',
		'PARTITION', 'FORCE', 'USE', 'IGNORE', 'PROCEDURE', 'SET', 'VALUES', 'VALUE', 'SELECT', 'OFFSET', 'FETCH',
		'RETURNING', 'TABLESAMPLE', 'QUALIFY',
	);

	/**
	 * Which kind of table $name is when its rows hold secrets: options and sitemeta (keys, salts, passwords inside
	 * settings), usermeta (session tokens, application passwords, 2FA secrets), users (password hashes, reset keys),
	 * api_keys (WooCommerce REST keys); 'unknown' when the lookup for another install's table failed; null for any
	 * other table.
	 */
	private function secret_table_kind( $name ) {
		$key = $this->protected_table_key( $name );
		if ( in_array( $key, array( 'options', 'sitemeta', 'usermeta', 'users' ), true ) ) {
			return $key;
		}
		return preg_match( '/woocommerce_api_keys$/i', (string) $name ) ? 'api_keys' : $this->other_install_secret_kind( $name );
	}

	/**
	 * Whether $name is a WordPress post meta table: a table prefix, a multisite site's number, then postmeta (#1746). A
	 * bare `postmeta` (an alias, a CTE) is not one.
	 */
	private function is_post_meta_table( $name ) {
		global $wpdb;
		$prefixes = array_unique( array_filter( array( (string) $wpdb->prefix, isset( $wpdb->base_prefix ) ? (string) $wpdb->base_prefix : '', 'wp_' ), 'strlen' ) );
		foreach ( $prefixes as $prefix ) {
			if ( preg_match( '/^' . preg_quote( $prefix, '/' ) . '(?:\d+_)?postmeta$/i', (string) $name ) ) {
				return true;
			}
		}
		return false;
	}

	/** True when $name is a posts table: this site's, its network's, or one of its sites' (wp_2_posts). */
	private function is_posts_table( $name ) {
		global $wpdb;
		$prefixes = array_unique( array_filter( array( (string) $wpdb->prefix, isset( $wpdb->base_prefix ) ? (string) $wpdb->base_prefix : '', 'wp_' ), 'strlen' ) );
		foreach ( $prefixes as $prefix ) {
			if ( preg_match( '/^' . preg_quote( $prefix, '/' ) . '(?:\d+_)?posts$/i', (string) $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether $sql can read post_content: it names the column, selects `*`, or is MySQL 8's TABLE statement. A statement
	 * with none of them never sees a form's JSON, so the form lookup is skipped (#1998); a false match only costs the lookup.
	 */
	private function sql_may_read_post_content( $sql ) {
		// COUNT(*) reads no column (#2025); any other `*` may be a column list.
		return (bool) preg_match( '/post_content|\*|\bTABLE\b/i', (string) preg_replace( '/\bCOUNT\s*\(\s*\*\s*\)/i', 'COUNT(1)', (string) $sql ) );
	}

	/**
	 * What form_secret_rows found for each posts table in this command.
	 *
	 * @var array<string, array|string|null>
	 */
	private $form_secret_rows = array();

	/**
	 * The rows of a posts table a read must mask (#1998): WPForms forms, form templates and their revisions whose JSON
	 * holds a secret-named setting (a webhook token, a payment key), the settings post get and content/search mask
	 * (WPVibe_Content_Ops::masked_form_content). Returns null when there is none, so the table reads as written;
	 * ['ids' => [...], 'all' => null]; past the row cap or the time budget ['ids' => [], 'all' => <the candidate SQL>]
	 * to mask every form row; 'unknown' when the lookup failed, so the read is refused instead of running raw. $schema:
	 * another database the table is in (#2062), as typed; '' for this one.
	 */
	private function form_secret_rows( $table, $schema = '' ) {
		global $wpdb;
		$table = (string) $table;
		$key   = '' === (string) $schema ? $table : $schema . "\0" . $table; // A NUL never names a table: no clash with `a.b`.
		if ( array_key_exists( $key, $this->form_secret_rows ) ) {
			return $this->form_secret_rows[ $key ];
		}
		$t         = ( '' === (string) $schema ? '' : $this->esc_sql_ident( $schema ) . '.' ) . $this->esc_sql_ident( $table );
		$forms     = "`post_type` IN ('wpforms', 'wpforms-template')";
		$candidate = "({$forms} OR (`post_type` = 'revision' AND `post_parent` IN (SELECT `ID` FROM {$t} WHERE {$forms})))";
		$cap       = 1000;
		$max_bytes = 65536;
		$error     = (string) $wpdb->last_error;
		$wpdb->last_error = '';
		$this->db_query_read_timeout( 30 ); // The same limit as the read itself.
		$rows   = $this->db_query_call( 'get_results', "SELECT `ID` AS id FROM {$t} WHERE {$candidate} LIMIT " . ( $cap + 1 ), ARRAY_A );
		$failed = ! is_array( $rows ) || '' !== (string) $wpdb->last_error;
		$this->db_query_read_timeout( 0 );
		$all = array( 'ids' => array(), 'all' => $candidate );
		if ( $failed ) {
			$wpdb->last_error = $error;
			$found            = 'unknown';
		} elseif ( count( $rows ) > $cap ) {
			$wpdb->last_error = $error;
			$found            = $all;
		} else {
			// Their content a few rows at a time: LEFT counts characters, so one row can be about 256 KB (#2025).
			$batches = array_chunk( array_values( array_filter( array_map( function ( $row ) {
				return (int) ( is_array( $row ) && isset( $row['id'] ) ? $row['id'] : 0 );
			}, $rows ) ) ), 16 );
			$rows = function () use ( $batches, $t, $max_bytes, &$failed ) {
				global $wpdb;
				foreach ( $batches as $batch ) {
					$this->db_query_read_timeout( 30 );
					$read   = $this->db_query_call( 'get_results', "SELECT `ID` AS id, LEFT(`post_content`, {$max_bytes}) AS c FROM {$t} WHERE `ID` IN (" . implode( ', ', $batch ) . ')', ARRAY_A );
					$failed = ! is_array( $read ) || '' !== (string) $wpdb->last_error; // Before the reset, which clears it.
					$this->db_query_read_timeout( 0 );
					if ( $failed ) {
						return;
					}
					foreach ( $read as $row ) {
						yield $row;
					}
				}
			};
			// The same budget as the options lookup (#1752): past it every form row is masked.
			$deadline = microtime( true ) + max( 0.0, (float) apply_filters( 'wpvibe_db_query_secret_scan_seconds', 5.0 ) );
			$ids      = array();
			WPVibe_CLI::mask_deadline( $deadline );
			try {
				foreach ( $rows() as $row ) {
					$id      = (int) ( is_array( $row ) && isset( $row['id'] ) ? $row['id'] : 0 );
					$content = (string) ( is_array( $row ) && isset( $row['c'] ) ? $row['c'] : '' );
					if ( $id <= 0 ) {
						continue;
					}
					// A form cut at the byte cap cannot be checked, so it is masked.
					if ( strlen( $content ) >= $max_bytes || WPVibe_Content_Ops::masked_form_content( $content ) !== $content ) {
						$ids[ $id ] = true;
					}
					if ( microtime( true ) > $deadline || WPVibe_CLI::mask_tripped() ) {
						$ids = null;
						break;
					}
				}
			} finally {
				WPVibe_CLI::mask_deadline( 0 );
				$wpdb->last_error = $error;
			}
			$found = $failed ? 'unknown' : ( null === $ids ? $all : ( $ids ? array( 'ids' => array_keys( $ids ), 'all' => null ) : null ) );
		}
		$this->form_secret_rows[ $key ] = $found;
		return $found;
	}

	/**
	 * The kind of a plugin table that keeps a secret in a plain column (#1745), or null. db query's read masks these and
	 * a write's preview skips them (#1930); approvals treat them as before.
	 */
	private function plugin_secret_table_kind( $name ) {
		foreach ( self::$plugin_secret_tables as $kind => $table ) {
			if ( preg_match( '/' . $table['suffix'] . '$/i', (string) $name ) ) {
				return $kind;
			}
		}
		return null;
	}

	/**
	 * Plugin tables that keep a secret in a plain column (#1745), by name suffix: the columns the masked copy needs, and
	 * the column or columns masked (on every row, or where the row's name column looks like a secret's name).
	 */
	private static $plugin_secret_tables = array(
		'wfconfig'       => array( 'suffix' => 'wfconfig', 'needs' => array( 'name', 'val' ), 'mask' => 'val', 'name' => 'name' ),
		'wc_webhooks'    => array( 'suffix' => 'wc_webhooks', 'needs' => array( 'secret' ), 'mask' => 'secret', 'name' => null ),
		'payment_tokens' => array( 'suffix' => 'woocommerce_payment_tokens', 'needs' => array( 'token' ), 'mask' => 'token', 'name' => null ),
		// Wordfence Login Security (#1933): each user's TOTP seed and recovery codes, and its own shared secrets.
		'wfls_secrets'   => array( 'suffix' => 'wfls_2fa_secrets', 'needs' => array( 'secret', 'recovery' ), 'mask' => array( 'secret', 'recovery' ), 'name' => null ),
		'wfls_settings'  => array( 'suffix' => 'wfls_settings', 'needs' => array( 'name', 'value' ), 'mask' => 'value', 'name' => 'name' ),
	);

	/** The columns that make a table core's table of that kind, whatever its prefix. */
	private static $secret_table_shapes = array(
		'options'  => array( 'option_name', 'option_value' ),
		'sitemeta' => array( 'site_id', 'meta_key', 'meta_value' ),
		'usermeta' => array( 'user_id', 'meta_key', 'meta_value' ),
		'users'    => array( 'user_login', 'user_pass', 'user_activation_key' ),
		'postmeta' => array( 'post_id', 'meta_key', 'meta_value' ),
		'posts'    => array( 'id', 'post_content', 'post_type', 'post_parent' ),
	);

	/**
	 * What other_install_secret_kind found for each name in this command.
	 *
	 * @var array<string, string|null>
	 */
	private $other_install_kinds = array();

	/**
	 * On a single site, the kind of a table in this database that another install left (wp2_options, wp2_users), told
	 * from a plugin table with the same suffix by its columns. Null when $name is no such table; 'unknown' when the
	 * lookup failed, so the read is refused instead of running raw. $kinds: the suffixes asked about; post meta only where
	 * a caller asks for it (the read path, #1933, and a write's preview, #1930), never through secret_table_kind.
	 */
	private function other_install_secret_kind( $name, $kinds = 'usermeta|sitemeta|options|users' ) {
		global $wpdb;
		$name = (string) $name;
		if ( is_multisite() || ! preg_match( '/(' . $kinds . ')$/i', $name, $m ) ) {
			return null;
		}
		// Keyed as typed: with lower_case_table_names=0, WP2_USERS and wp2_users are two tables.
		if ( array_key_exists( $name, $this->other_install_kinds ) ) {
			return $this->other_install_kinds[ $name ];
		}
		$kind             = strtolower( $m[1] );
		$found            = 'unknown';
		$suppress         = $wpdb->suppress_errors( true );
		$wpdb->last_error = '';
		try {
			$tables = $this->db_query_call( 'get_col', 'SHOW TABLES' );
			// A WordPress database always has tables: an empty list means the lookup didn't really run.
			if ( '' === (string) $wpdb->last_error && is_array( $tables ) && $tables ) {
				$found = null;
				if ( in_array( strtolower( $name ), array_map( 'strtolower', $tables ), true ) ) {
					$columns = $this->db_query_call( 'get_col', 'SHOW COLUMNS FROM ' . $this->esc_sql_ident( $name ) );
					if ( '' !== (string) $wpdb->last_error || ! is_array( $columns ) ) {
						$found = 'unknown';
					} elseif ( ! array_diff( self::$secret_table_shapes[ $kind ], array_map( 'strtolower', $columns ) ) ) {
						$found = $kind;
					}
				}
			}
		} catch ( mysqli_sql_exception $e ) {
			$found = 'unknown'; // MYSQLI_REPORT_INDEX's code-0 notice, which db_query_call rethrows.
		}
		$wpdb->suppress_errors( $suppress );
		$wpdb->last_error = '';
		$this->other_install_kinds[ $name ] = $found;
		return $found;
	}

	/**
	 * The kind of the table at $tokens[$i] when it is written `db.table`, db is another database this connection can see,
	 * and the table there has a core secret table's columns (#1776): SHOW TABLES sees only this database. 'unknown' when
	 * that cannot be read, so the read is refused instead of running raw. Null for anything else, a column qualifier
	 * (`t.options`) included.
	 */
	private function other_schema_secret_kind( $tokens, $i, $kinds = 'usermeta|sitemeta|options|users' ) {
		global $wpdb;
		$name = (string) $tokens[ $i ][1];
		$prev = isset( $tokens[ $i - 1 ] ) ? $tokens[ $i - 1 ] : null;
		$db   = isset( $tokens[ $i - 2 ] ) ? $tokens[ $i - 2 ] : null;
		$next = isset( $tokens[ $i + 1 ] ) ? $tokens[ $i + 1 ] : null;
		if ( null === $prev || null === $db || 'p' !== $prev[0] || '.' !== $prev[1] || in_array( $db[0], array( 'p', 'v' ), true )
			|| ( null !== $next && 'p' === $next[0] && '.' === $next[1] ) || ! preg_match( '/(' . $kinds . ')$/i', $name, $m )
			|| ( ( function_exists( 'mb_strtolower' ) || ! preg_match( '/[\x80-\xFF]/', (string) $db[1] ) ) && ! $this->sql_names_other_schema( array( function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $db[1], 'UTF-8' ) : strtolower( (string) $db[1] ) ) ) ) ) {
			return null;
		}
		$kind             = strtolower( $m[1] );
		$found            = 'unknown';
		$suppress         = $wpdb->suppress_errors( true );
		$wpdb->last_error = '';
		try {
			$columns = $this->db_query_call( 'get_col', 'SHOW COLUMNS FROM ' . $this->esc_sql_ident( $db[1] ) . '.' . $this->esc_sql_ident( $name ) );
			if ( '' === (string) $wpdb->last_error && is_array( $columns ) && $columns ) {
				$found = array_diff( self::$secret_table_shapes[ $kind ], array_map( 'strtolower', $columns ) ) ? null : $kind;
			}
		} catch ( mysqli_sql_exception $e ) {
			$found = 'unknown'; // MYSQLI_REPORT_INDEX's code-0 notice, which db_query_call rethrows.
		}
		$wpdb->suppress_errors( $suppress );
		$wpdb->last_error = '';
		return $found;
	}

	/**
	 * The read with each table that holds secrets replaced by a derived table that masks them (#1680, #1624), so the
	 * statement never sees a secret: options and sitemeta show SECRET_ROW_MASK as the value of a secret option or one
	 * with a secret field inside (the rows option get masks), usermeta as the value of a credential key (the keys
	 * user meta get withholds), users NULL as user_pass and user_activation_key. Masking the output could not stop
	 * a UNION, HEX() or a LIKE oracle; with the rows masked no expression over them reaches a secret.
	 *
	 * @return array{sql?: string, hold?: bool, refuse?: array} sql: the statement to run (unchanged when it reads no
	 *   such table); hold: it reads WooCommerce API keys; refuse: it names such a table in a form that cannot be
	 *   rewritten with certainty (schema-qualified, double-quoted, a multibyte quoting doubt, a failed lookup).
	 */
	private function db_query_secret_safe_read( $sql ) {
		$lists = array( $this->sql_identifier_tokens( $sql, true, true ), $this->sql_identifier_tokens( $sql, false, true ) );
		$refs  = array();
		foreach ( $lists as $list ) {
			$found = $this->sql_secret_table_refs( $list, $sql );
			if ( ! is_array( $found ) ) {
				return array( 'refuse' => 'clause' === $found ? $this->secret_clause_refusal() : $this->secret_read_refusal() );
			}
			$refs[] = $found;
		}
		// Where a literal ends depends on the server's sql_mode (backslash escapes) or, after a high byte, on the
		// connection's character set: the rewrite runs only when every reading puts the tables in the same place.
		$doubt = preg_match( '/[\x80-\xFF][\\\\`]/', $sql );
		if ( $refs[0] !== $refs[1] || ( $doubt && preg_match( '/options|sitemeta|usermeta|users|api_keys|wfconfig|wc_webhooks|payment_tokens|wfls_|postmeta/i', $sql ) )
			|| ( $doubt && preg_match( '/posts/i', $sql ) && $this->sql_may_read_post_content( $sql ) ) ) {
			return array( 'refuse' => $this->secret_read_refusal() );
		}
		$refs = $refs[0];
		if ( ! $refs || $this->sql_reads_no_rows( $lists[0] ) ) {
			return array( 'sql' => $sql );
		}
		// WITH ... UPDATE is a write behind a read's first word: the read-only transaction refuses it, and it comes back
		// for approval, or for the refusal its target gets, on its own SQL; a derived table as its target would only turn
		// that into an SQL error. That one form, and only when both lexes agree its statement is the write, is left as
		// written. EXPLAIN of a write runs, and its plan can answer for a subquery: refused. Everything else is masked,
		// so a word that merely looks like a write (a misread variable, a function) can never turn the masking off.
		$first = array( $this->sql_main_verb( $lists[0] ), $this->sql_main_verb( $lists[1] ) );
		if ( 'WITH-WRITE' === $first[0] && 'WITH-WRITE' === $first[1] ) {
			return array( 'sql' => $sql );
		}
		if ( 'EXPLAIN-WRITE' === $first[0] || 'EXPLAIN-WRITE' === $first[1] ) {
			return array( 'refuse' => $this->secret_read_refusal() );
		}
		foreach ( $refs as $ref ) {
			if ( 'api_keys' === $ref['kind'] ) {
				return array( 'sql' => $sql, 'hold' => true );
			}
		}
		$derived                    = array();
		$this->secret_scan_degraded = false;
		for ( $i = count( $refs ) - 1; $i >= 0; $i-- ) {
			$ref = $refs[ $i ];
			$key = $ref['name']; // As typed: with lower_case_table_names=0, X_USERS and x_users are two tables.
			if ( ! isset( $derived[ $key ] ) ) {
				$derived[ $key ] = $this->secret_safe_derived_table( $ref['name'], $ref['kind'] );
			}
			if ( null === $derived[ $key ] ) {
				return array( 'refuse' => $this->secret_read_refusal() );
			}
			$replacement = $derived[ $key ] . ( $ref['alias'] ? '' : ' AS ' . $this->esc_sql_ident( $ref['name'] ) );
			$sql         = substr_replace( $sql, $replacement, $ref['start'], $ref['end'] - $ref['start'] );
		}
		return array( 'sql' => $sql );
	}

	/**
	 * Each reference to a table that holds secrets, as [start, end, name, kind, alias]. 'uncertain' when one cannot be
	 * rewritten with certainty (double-quoted, schema.table); 'clause' when a table clause follows it that a derived
	 * table cannot take (PARTITION, an index hint, MariaDB's AS OF / FOR SYSTEM_TIME). Not a table: a name before a
	 * dot (a column qualifier), after AS (an alias), or right after @ (a quoted variable name, @`x`).
	 */
	private function sql_secret_table_refs( $tokens, $sql ) {
		$refs = array();
		foreach ( $tokens as $i => $t ) {
			if ( 'p' === $t[0] || 'v' === $t[0] ) {
				continue;
			}
			$kind = $this->secret_table_kind( $t[1] );
			if ( null === $kind ) {
				$kind = $this->plugin_secret_table_kind( $t[1] );
			}
			if ( null === $kind && $this->is_post_meta_table( $t[1] ) ) {
				$kind = 'postmeta'; // Masked on reads (#1746); a write's preview skips it (#1930), approvals as before.
			}
			if ( null === $kind && $this->sql_may_read_post_content( $sql ) ) {
				// This site's posts, another install's in this database (as #1933 for post meta), or another database's (#2062):
				// only where a WPForms form holds a secret (#1998). Another database's are looked up there, never in this one.
				$schema = $this->other_schema_secret_kind( $tokens, $i, 'posts' );
				$posts  = null !== $schema ? $schema : ( $this->is_posts_table( $t[1] ) ? 'posts' : $this->other_install_secret_kind( $t[1], 'posts' ) );
				$forms  = 'posts' === $posts ? $this->form_secret_rows( $t[1], null !== $schema ? (string) $tokens[ $i - 2 ][1] : '' ) : $posts;
				$kind  = null === $forms ? null : ( 'unknown' === $forms ? 'unknown' : 'posts' );
			}
			if ( null === $kind ) {
				$kind = $this->other_install_secret_kind( $t[1], 'postmeta' ); // Another install's post meta (#1933).
			}
			if ( null === $kind ) {
				$kind = $this->other_schema_secret_kind( $tokens, $i, 'usermeta|sitemeta|options|users|postmeta' ); // Post meta: not through secret_table_kind (#1933).
			}
			if ( null === $kind ) {
				continue;
			}
			$prev = isset( $tokens[ $i - 1 ] ) ? $tokens[ $i - 1 ] : null;
			if ( ( null !== $prev && 'w' === $prev[0] && 'AS' === strtoupper( $prev[1] ) ) || ( $t[2] > 0 && '@' === $sql[ $t[2] - 1 ] ) ) {
				continue;
			}
			$dot_before = null !== $prev && 'p' === $prev[0] && '.' === $prev[1];
			$dot_after  = isset( $tokens[ $i + 1 ] ) && 'p' === $tokens[ $i + 1 ][0] && '.' === $tokens[ $i + 1 ][1];
			if ( 'd' === $t[0] || ( $dot_before && ! $dot_after ) ) {
				return 'uncertain'; // Double quotes name a table under ANSI_QUOTES; schema.table is not rewritten.
			}
			if ( $dot_after ) {
				continue;
			}
			if ( 'unknown' === $kind ) {
				return 'uncertain';
			}
			// An alias follows only across whitespace and comments: `wp_options, wp_posts` is a list (the lexer drops the comma).
			$next  = isset( $tokens[ $i + 1 ] ) ? $tokens[ $i + 1 ] : null;
			$alias = null !== $next && in_array( $next[0], array( 'w', 'q', 'd' ), true )
				&& '' === trim( $this->sql_strip_comments_exact( substr( $sql, $t[3], $next[2] - $t[3] ) ) )
				&& ( 'w' !== $next[0] || 'AS' === strtoupper( $next[1] ) || ! in_array( strtoupper( $next[1] ), self::$sql_not_alias, true ) );
			$after = $alias ? $i + ( 'w' === $next[0] && 'AS' === strtoupper( $next[1] ) ? 3 : 2 ) : $i + 1;
			foreach ( array( $i + 1, $after ) as $at ) {
				$word  = isset( $tokens[ $at ] ) && 'w' === $tokens[ $at ][0] ? strtoupper( $tokens[ $at ][1] ) : '';
				$word2 = isset( $tokens[ $at + 1 ] ) && 'w' === $tokens[ $at + 1 ][0] ? strtoupper( $tokens[ $at + 1 ][1] ) : '';
				if ( in_array( $word, array( 'PARTITION', 'FORCE', 'USE', 'IGNORE' ), true ) || ( 'FOR' === $word && 'SYSTEM_TIME' === $word2 ) || ( 'AS' === $word && 'OF' === $word2 ) ) {
					return 'clause';
				}
			}
			$refs[] = array( 'start' => $t[2], 'end' => $t[3], 'name' => $t[1], 'kind' => $kind, 'alias' => $alias );
		}
		return $refs;
	}

	/** $text with SQL comments removed, ending them where MySQL does (`--` needs whitespace or a control byte after it). */
	private function sql_strip_comments_exact( $text ) {
		$text = preg_replace( '#/\*.*?\*/#s', ' ', (string) $text );
		return preg_replace( '/(?:#|--(?=[\x00-\x20]|$))[^\n]*/', ' ', $text );
	}

	/**
	 * 'WITH-WRITE' when the statement is WITH <ctes> followed by UPDATE, DELETE, INSERT or REPLACE; 'EXPLAIN-WRITE'
	 * when EXPLAIN/DESC/DESCRIBE has one of those at the top level; '' otherwise. A word counts only as a bare
	 * keyword at depth 0: not a variable (@UPDATE is a v token), not after a dot, not a REPLACE() or INSERT() call.
	 */
	private function sql_main_verb( $tokens ) {
		$first = null;
		$depth = 0;
		foreach ( $tokens as $i => $t ) {
			if ( 'p' === $t[0] ) {
				$depth += '(' === $t[1] ? 1 : ( ')' === $t[1] ? -1 : 0 );
				continue;
			}
			if ( 'w' !== $t[0] || 0 !== $depth ) {
				continue;
			}
			$word = strtoupper( $t[1] );
			if ( null === $first ) {
				$first = $word;
				continue;
			}
			$dot_before = 'p' === $tokens[ $i - 1 ][0] && '.' === $tokens[ $i - 1 ][1];
			$call       = isset( $tokens[ $i + 1 ] ) && 'p' === $tokens[ $i + 1 ][0] && '(' === $tokens[ $i + 1 ][1];
			if ( $dot_before || $call ) {
				continue;
			}
			$write = in_array( $word, array( 'UPDATE', 'DELETE', 'INSERT', 'REPLACE' ), true );
			if ( 'WITH' === $first && ( $write || in_array( $word, array( 'SELECT', 'TABLE', 'VALUES' ), true ) ) ) {
				return $write ? 'WITH-WRITE' : ''; // The first statement word after the CTE list decides.
			}
			if ( $write && in_array( $first, array( 'EXPLAIN', 'DESC', 'DESCRIBE' ), true ) ) {
				return 'EXPLAIN-WRITE';
			}
		}
		return '';
	}

	/**
	 * A statement that names tables but reads none of their rows: SHOW (SHOW COLUMNS FROM wp_options, SHOW CREATE
	 * TABLE) or the table form of DESCRIBE/EXPLAIN, with no parenthesis (so no subquery). A derived table in its
	 * place would only break it.
	 */
	private function sql_reads_no_rows( $tokens ) {
		$words = array();
		foreach ( $tokens as $t ) {
			if ( 'p' === $t[0] && '(' === $t[1] ) {
				return false;
			}
			if ( 'w' === $t[0] ) {
				$words[] = strtoupper( $t[1] );
			}
		}
		if ( ! $words ) {
			return false;
		}
		if ( 'SHOW' === $words[0] ) {
			return true;
		}
		return in_array( $words[0], array( 'DESC', 'DESCRIBE', 'EXPLAIN' ), true )
			&& ! array_intersect( $words, array( 'SELECT', 'WITH', 'TABLE', 'VALUES', 'UPDATE', 'DELETE', 'INSERT', 'REPLACE' ) );
	}

	/** `(SELECT ... FROM table)` with the table's secrets masked (see db_query_secret_safe_read), or null when a lookup failed. */
	private function secret_safe_derived_table( $table, $kind ) {
		global $wpdb;
		$needs = array(
			'options'  => array( 'option_name', 'option_value' ),
			'sitemeta' => array( 'meta_key', 'meta_value' ),
			'usermeta' => array( 'meta_key', 'meta_value' ),
			'postmeta' => array( 'meta_key', 'meta_value' ),
			'users'    => array( 'user_pass', 'user_activation_key' ),
			'posts'    => array( 'id', 'post_content' ),
		);
		$core  = array(
			'options'  => array( 'option_id', 'option_name', 'option_value', 'autoload' ),
			'sitemeta' => array( 'meta_id', 'site_id', 'meta_key', 'meta_value' ),
			'usermeta' => array( 'umeta_id', 'user_id', 'meta_key', 'meta_value' ),
			'postmeta' => array( 'meta_id', 'post_id', 'meta_key', 'meta_value' ),
			'users'    => array( 'ID', 'user_login', 'user_pass', 'user_nicename', 'user_email', 'user_url', 'user_registered', 'user_activation_key', 'user_status', 'display_name' ),
			'posts'    => array( 'ID', 'post_author', 'post_date', 'post_date_gmt', 'post_content', 'post_title', 'post_excerpt', 'post_status', 'comment_status', 'ping_status', 'post_password', 'post_name', 'to_ping', 'pinged', 'post_modified', 'post_modified_gmt', 'post_content_filtered', 'post_parent', 'guid', 'menu_order', 'post_type', 'post_mime_type', 'comment_count' ),
		);
		$wpdb->last_error = '';
		$columns = $this->db_query_call( 'get_col', 'SHOW COLUMNS FROM ' . $this->esc_sql_ident( $table ) );
		// The live column list keeps SELECT * and any added column working; core's list when it cannot be read.
		$lower = is_array( $columns ) ? array_map( 'strtolower', $columns ) : array();
		if ( isset( self::$plugin_secret_tables[ $kind ] ) ) {
			// A plugin's table has no core column list to fall back on: refused rather than read unmasked.
			$plugin           = self::$plugin_secret_tables[ $kind ];
			$failed           = '' !== (string) $wpdb->last_error || array_diff( $plugin['needs'], $lower );
			$wpdb->last_error = '';
			return $failed ? null : $this->plugin_secret_derived_table( $table, $columns, $plugin );
		}
		if ( '' !== (string) $wpdb->last_error || array_diff( $needs[ $kind ], $lower ) ) {
			$columns = $core[ $kind ];
			if ( 'users' === $kind && is_multisite() ) {
				$columns[] = 'spam';
				$columns[] = 'deleted';
			}
		}
		$wpdb->last_error = '';
		$mask = $wpdb->prepare( '%s', WPVibe_CLI::SECRET_ROW_MASK );
		$swap = array();
		if ( 'options' === $kind || 'sitemeta' === $kind ) {
			list( $name_col, $value_col ) = 'options' === $kind ? array( 'option_name', 'option_value' ) : array( 'meta_key', 'meta_value' );
			$found = $this->secret_option_names( $table, $name_col, $value_col );
			if ( null === $found ) {
				return null;
			}
			$quoted = array();
			foreach ( $found['names'] as $name ) {
				$quoted[] = $wpdb->prepare( '%s', $name );
			}
			$when = null !== $found['all_candidates']
				? $found['all_candidates']
				: ( $quoted ? $this->esc_sql_ident( $name_col ) . ' IN (' . implode( ', ', $quoted ) . ')' : null );
			$swap[ $value_col ] = null !== $when
				? 'CASE WHEN ' . $when . ' THEN ' . $mask . ' ELSE ' . $this->esc_sql_ident( $value_col ) . ' END'
				: null;
		} elseif ( 'usermeta' === $kind || 'postmeta' === $kind ) {
			// Post meta (#1746) by the same per-row test of the key as user meta: no lookup, so no scan of a large table.
			$swap['meta_value'] = 'CASE WHEN ' . $this->user_meta_secret_condition( 'meta_key' ) . ' THEN ' . $mask . ' ELSE `meta_value` END';
		} elseif ( 'posts' === $kind ) {
			// A form's secret-named settings (#1998): the whole post_content of each form row that holds one.
			$found = $this->form_secret_rows( $table );
			if ( ! is_array( $found ) ) {
				return null;
			}
			if ( null !== $found['all'] ) {
				$this->secret_scan_degraded = true;
			}
			$when                 = null !== $found['all'] ? $found['all'] : '`ID` IN (' . implode( ', ', array_map( 'intval', $found['ids'] ) ) . ')';
			$swap['post_content'] = 'CASE WHEN ' . $when . ' THEN ' . $mask . ' ELSE `post_content` END';
		} else {
			$swap['user_pass']           = 'NULL';
			$swap['user_activation_key'] = 'NULL';
		}
		$select = array();
		foreach ( $columns as $column ) {
			$expr     = null;
			foreach ( $swap as $target => $replacement ) {
				if ( 0 === strcasecmp( $target, (string) $column ) ) {
					$expr = $replacement;
				}
			}
			$select[] = null === $expr ? $this->esc_sql_ident( $column ) : $expr . ' AS ' . $this->esc_sql_ident( $column );
		}
		return '(SELECT ' . implode( ', ', $select ) . ' FROM ' . $this->esc_sql_ident( $table ) . ')';
	}

	/** `(SELECT ... FROM table)` for a plugin table in $plugin_secret_tables, with its secret columns masked (#1745). */
	private function plugin_secret_derived_table( $table, $columns, $plugin ) {
		global $wpdb;
		$mask = $wpdb->prepare( '%s', WPVibe_CLI::SECRET_ROW_MASK );
		$swap = $mask;
		if ( null !== $plugin['name'] ) {
			// Lowercased, so a camelCase name (Wordfence's apiKey) matches; any name holding "key" counts.
			$col = 'LOWER(' . $this->esc_sql_ident( $plugin['name'] ) . ')';
			$or  = array( $wpdb->prepare( "{$col} LIKE %s", '%key%' ), $wpdb->prepare( "{$col} LIKE %s", '%pass%' ) );
			// Wordfence secrets under other names: the country-block bypass cookie, and the old 2FA list with its secrets.
			$or[] = $wpdb->prepare( "{$col} LIKE %s", '%cookieval%' );
			$or[] = $wpdb->prepare( "{$col} = %s", 'twofactorusers' );
			foreach ( WPVibe_CLI::SECRET_NAME_PARTS as $part ) {
				$or[] = $wpdb->prepare( "{$col} LIKE %s", '%' . $part . '%' );
			}
			$swap = 'CASE WHEN (' . implode( ' OR ', $or ) . ') THEN ' . $mask . ' ELSE ' . $this->esc_sql_ident( $plugin['mask'] ) . ' END';
		}
		$select = array();
		foreach ( $columns as $column ) {
			$select[] = in_array( strtolower( (string) $column ), array_map( 'strtolower', (array) $plugin['mask'] ), true )
				? $swap . ' AS ' . $this->esc_sql_ident( $column )
				: $this->esc_sql_ident( $column );
		}
		return '(SELECT ' . implode( ', ', $select ) . ' FROM ' . $this->esc_sql_ident( $table ) . ')';
	}

	/**
	 * Set when a read's secret lookup fell back to masking every candidate row (past the row cap or the time budget),
	 * so the result can say its values on those rows are not the real ones (#1752).
	 *
	 * @var bool
	 */
	private $secret_scan_degraded = false;

	/**
	 * Names of the rows in an options-shaped table that a read must mask: SECRET_OPTIONS and connector options, and
	 * every row option get would show with a masked field (WPVibe_CLI::mask_secrets, run on the stored text). A
	 * LIKE prefilter finds the candidates. Returns ['names' => [...], 'all_candidates' => null], or past the row cap or
	 * the time budget ['names' => [], 'all_candidates' => <the prefilter SQL>] to mask every candidate (and the read
	 * says so); null when the lookup failed.
	 */
	private function secret_option_names( $table, $name_col, $value_col ) {
		global $wpdb;
		$secret = array_merge( WPVibe_CLI::SECRET_OPTIONS, WPVibe_CLI::connector_secret_options() );
		$likes  = array( '%pass%' );
		foreach ( WPVibe_CLI::SECRET_NAME_PARTS as $part ) {
			if ( false === strpos( $part, 'pass' ) ) {
				$likes[] = '%' . $part . '%'; // `_` matches any one character, so `api_key` covers api-key too.
			}
		}
		$n     = $this->esc_sql_ident( $name_col );
		$v     = $this->esc_sql_ident( $value_col );
		$where = array();
		// The patterns are lowercase: a column with a case-sensitive collation is lowercased first (#1749).
		$cs    = $this->case_sensitive_columns( $table );
		$n_cmp = $this->sql_lowercased_if( $n, $name_col, $cs );
		$v_cmp = $this->sql_lowercased_if( $v, $value_col, $cs );
		foreach ( $likes as $like ) {
			$where[] = $wpdb->prepare( "{$n_cmp} LIKE %s", $like );
			$where[] = $wpdb->prepare( "{$v_cmp} LIKE %s", $like );
		}
		foreach ( $secret as $name ) {
			$prefix  = WPVibe_CLI::option_list_prefix( $name );
			$where[] = null !== $prefix
				? $wpdb->prepare( "{$n} LIKE %s", $wpdb->esc_like( $prefix ) . '%' )
				: $wpdb->prepare( "{$n} = %s", $name );
		}
		$prefilter = '(' . implode( ' OR ', $where ) . ')';
		$cap       = 1000;
		$max_bytes = 65536;
		$wpdb->last_error = '';
		// Capped in rows and bytes. A value cut at the byte cap cannot be checked, so it is masked; past the row cap
		// every candidate row is masked (the prefilter itself goes into the CASE).
		$this->db_query_read_timeout( 30 ); // The same limit as the read itself.
		$rows  = $this->db_query_call( 'get_results', "SELECT {$n} AS n, LEFT({$v}, {$max_bytes}) AS v FROM " . $this->esc_sql_ident( $table ) . " WHERE {$prefilter} LIMIT " . ( $cap + 1 ), ARRAY_A );
		$error = (string) $wpdb->last_error;
		$this->db_query_read_timeout( 0 );
		$wpdb->last_error = $error;
		if ( ! is_array( $rows ) || '' !== $error ) {
			$wpdb->last_error = '';
			return null;
		}
		$all = array( 'names' => array(), 'all_candidates' => $prefilter );
		if ( count( $rows ) > $cap ) {
			$this->secret_scan_degraded = true;
			return $all;
		}
		// Seconds the PHP check of candidate rows may take (#1752); past it every candidate is masked, as past the row cap.
		$budget   = max( 0.0, (float) apply_filters( 'wpvibe_db_query_secret_scan_seconds', 5.0 ) );
		$deadline = microtime( true ) + $budget;
		$names    = array();
		WPVibe_CLI::mask_deadline( $deadline );
		try {
			foreach ( $rows as $row ) {
				if ( microtime( true ) > $deadline ) {
					$this->secret_scan_degraded = true;
					return $all;
				}
				$name   = (string) ( is_array( $row ) && isset( $row['n'] ) ? $row['n'] : '' );
				$value  = (string) ( is_array( $row ) && isset( $row['v'] ) ? $row['v'] : '' );
				$masked = strlen( $value ) >= $max_bytes ? 1 : 0;
				if ( ! $masked && null === WPVibe_CLI::match_option_name( $name, $secret ) ) {
					WPVibe_CLI::mask_secrets( $name, $value, $masked );
					if ( WPVibe_CLI::mask_tripped() ) {
						$this->secret_scan_degraded = true;
						return $all;
					}
				}
				if ( '' !== $name && ( $masked > 0 || null !== WPVibe_CLI::match_option_name( $name, $secret ) ) ) {
					$names[ $name ] = true;
				}
			}
		} finally {
			WPVibe_CLI::mask_deadline( 0 );
		}
		return array( 'names' => array_keys( $names ), 'all_candidates' => null );
	}

	/**
	 * The columns of $table whose collation doesn't compare case-insensitively (anything but `_ci`: `_bin`, `_cs`, `_ks`,
	 * or none, as on a binary column), lowercase name => the charset to read it as text in, or null when they can't be read. A lowercase LIKE prefilter misses API_KEY in such a
	 * column (#1749). WordPress creates every text column with a `_ci` collation, so its tables keep the plain LIKE
	 * (LOWER() over every value was taken out of the masking lookup for its cost, in #1690's review).
	 */
	private function case_sensitive_columns( $table ) {
		global $wpdb;
		$error            = (string) $wpdb->last_error;
		$wpdb->last_error = '';
		$rows             = $this->db_query_call( 'get_results', 'SHOW FULL COLUMNS FROM ' . $this->esc_sql_ident( $table ), ARRAY_A );
		$failed           = ! is_array( $rows ) || '' !== (string) $wpdb->last_error;
		$wpdb->last_error = $error;
		if ( $failed ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $row ) {
			$row = (array) $row;
			if ( ! isset( $row['Field'] ) ) {
				continue;
			}
			$collation = strtolower( (string) ( $row['Collation'] ?? '' ) );
			if ( '_ci' !== substr( $collation, -3 ) ) {
				// Binary bytes read as latin1 never fail to convert; the patterns are ASCII.
				$out[ strtolower( (string) $row['Field'] ) ] = '' === $collation ? 'latin1' : 'utf8mb4';
			}
		}
		return $out;
	}

	/** $sql, lowercased as text when its column compares case-sensitively; every column when the collations are unknown. */
	private function sql_lowercased_if( $sql, $column, $case_sensitive ) {
		if ( null === $case_sensitive ) {
			return "LOWER(CONVERT({$sql} USING utf8mb4))";
		}
		$charset = $case_sensitive[ strtolower( (string) $column ) ] ?? '';
		return '' === $charset ? $sql : "LOWER(CONVERT({$sql} USING {$charset}))";
	}

	/** SQL true for a user-meta key whose value user meta get withholds (credential keys and user_meta_secret_likes()). */
	private function user_meta_secret_condition( $column ) {
		global $wpdb;
		$col   = 'LOWER(' . $this->esc_sql_ident( $column ) . ')';
		$or    = array();
		foreach ( WPVibe_CLI::USER_META_CREDENTIAL_KEYS as $key ) {
			$or[] = $wpdb->prepare( "{$col} = %s", strtolower( $key ) );
		}
		foreach ( WPVibe_CLI::user_meta_secret_likes() as $like ) {
			$or[] = $wpdb->prepare( "{$col} LIKE %s", $like );
		}
		return '(' . implode( ' OR ', $or ) . ')';
	}

	private function secret_clause_refusal() {
		return $this->error_result( __( 'Refused: PARTITION, index hints (FORCE, USE or IGNORE INDEX) and AS OF / FOR SYSTEM_TIME cannot be used on the options, users, user meta or post meta tables, or a plugin table that holds secrets (Wordfence wfconfig or Login Security, WooCommerce webhooks or payment tokens), in db query, because WPVibe reads those through a copy with secrets masked. Run the read without that clause.', 'vibe-ai' ) );
	}

	private function secret_read_refusal() {
		return $this->error_result( __( 'Refused: this read names the options, users, user meta or post meta table, or a plugin table that holds secrets (Wordfence wfconfig or Login Security, WooCommerce webhooks or payment tokens), in a form WPVibe cannot check for secrets (a database-qualified or double-quoted table name, text whose quoting depends on the server\'s settings, or a plugin table whose columns could not be read). Name the table plainly, e.g. `SELECT option_name FROM {prefix}options WHERE ...`, or use `option get`, `option list`, `user list`, `user meta get` or `post meta get`.', 'vibe-ai' ) );
	}

	/** Cells a read returned masked (by the derived tables above). */
	private function count_masked_cells( $results ) {
		$count = 0;
		foreach ( is_array( $results ) ? $results : array() as $row ) {
			foreach ( is_array( $row ) ? $row : array() as $cell ) {
				if ( is_string( $cell ) && false !== strpos( $cell, WPVibe_CLI::SECRET_MASK_MARK ) ) {
					$count++;
				}
			}
		}
		return $count;
	}

	/**
	 * While "Ask before changing published content" is on, SQL that writes the posts tables and search-replace reach
	 * published content past every hook the setting has, so a "Dangerously bypass approvals" claim never runs them: the
	 * same answer as a site with bypass off, so the Worker asks a human (#2162). A person's approval still runs them.
	 * So does SQL into a code table (session_code_table): snippet code runs on every published page's next request,
	 * the door #2231 closed on the snippet route.
	 */
	private function published_content_bypass_refusal( $command_key, $args, $key_length ) {
		if ( ! class_exists( 'WPVibe_Approval_Bypass' ) || ! WPVibe_Approval_Bypass::$request_bypassed || ! class_exists( 'WPVibe_Ask_Published' ) || ! WPVibe_Ask_Published::is_on() ) {
			return null;
		}
		if ( 'db query' === $command_key ) {
			list( $positional ) = $this->split_tokens( $args, $key_length );
			$sql = $this->db_query_statement( $positional );
			if ( ! $this->sql_writes_code_table( $sql ) && ! $this->sql_writes_posts_tables( $sql ) ) {
				return null;
			}
		} elseif ( 'search-replace' !== $command_key ) {
			return null;
		}
		return new WP_Error( 'wpvibe_bypass_off', __( 'Not run: while "Ask before changing published content" is on, SQL writes to the posts tables or a code snippet table, and search-replace, always need an approval, even with "Dangerously bypass approvals" on. Nothing was changed.', 'vibe-ai' ), array( 'status' => 403 ) );
	}

	/** Whether a statement's write target names a code table (session_code_table), in any case or quoting. */
	private function sql_writes_code_table( $sql ) {
		global $wpdb;
		// Case-sensitive, as execution substitutes it: {PREFIX} stays a literal table name.
		$sql = str_replace( '{prefix}', (string) $wpdb->prefix, (string) $sql );
		foreach ( array( true, false ) as $backslash ) {
			foreach ( $this->sql_write_target_zone( $this->sql_identifier_tokens( $sql, $backslash ) ) as $token ) {
				if ( 'p' !== $token[0] && self::session_code_table( $token[1] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether a statement's write target names wp_posts or wp_postmeta, in any case or quoting, or the scan can't be sure:
	 * under the multibyte doubt (#2111), or on a database whose triggers, views or routines could carry a write elsewhere
	 * into them (the same doubt site_allows_session_sql has).
	 */
	private function sql_writes_posts_tables( $sql ) {
		global $wpdb;
		if ( $this->sql_multibyte_quote_doubt( $sql ) ) {
			return true;
		}
		// Case-sensitive, as execution substitutes it: {PREFIX} stays a literal table name.
		$sql   = str_replace( '{prefix}', (string) $wpdb->prefix, (string) $sql );
		$posts = array( strtolower( (string) $wpdb->posts ), strtolower( (string) $wpdb->postmeta ) );
		foreach ( array( true, false ) as $backslash ) {
			foreach ( $this->sql_write_target_zone( $this->sql_identifier_tokens( $sql, $backslash ) ) as $token ) {
				if ( 'p' !== $token[0] && in_array( strtolower( $token[1] ), $posts, true ) ) {
					return true;
				}
			}
		}
		return ! $this->site_allows_session_sql();
	}

	/**
	 * Row writes (UPDATE, INSERT, DELETE, REPLACE) a session approval may
	 * cover. Never: schema changes and every other statement; a write whose
	 * target names a code table (Code Snippets, HFCM, Wow Coder), a WPVibe
	 * table or WooCommerce API keys; a statement naming another database; any
	 * write on multisite (other sites' tables are outside the code-storage
	 * check); or any write on a database with triggers, views or stored
	 * routines (their effects are invisible to the table scan), or whose post
	 * and term tables cannot roll back (db_query_session_write needs that);
	 * nor a write to the posts tables while published content asks (#2149).
	 */
	private function sql_session_rememberable( $sql, $keyword ) {
		// Under the multibyte doubt the scan below can't see every table (#2111): a human sees each one.
		if ( ! in_array( $keyword, array( 'UPDATE', 'INSERT', 'DELETE', 'REPLACE' ), true ) || is_multisite() || $this->sql_multibyte_quote_doubt( $sql ) ) {
			return false;
		}
		global $wpdb;
		// Case-sensitive, as execution substitutes it: {PREFIX} stays a literal table name.
		$sql        = str_replace( '{prefix}', (string) $wpdb->prefix, (string) $sql );
		$qualifiers = array();
		// While "Ask before changing published content" is on, a write to the posts tables asks each time: no hook sees raw SQL (#2149).
		$asks_posts = class_exists( 'WPVibe_Ask_Published' ) && WPVibe_Ask_Published::is_on() ? array( strtolower( (string) $wpdb->posts ), strtolower( (string) $wpdb->postmeta ) ) : array();
		foreach ( array( true, false ) as $backslash ) {
			$tokens = $this->sql_identifier_tokens( $sql, $backslash );
			foreach ( $this->sql_write_target_zone( $tokens ) as $token ) {
				if ( 'p' !== $token[0] && ( self::session_code_table( $token[1] ) || in_array( strtolower( $token[1] ), $asks_posts, true ) ) ) {
					return false;
				}
			}
			// A write that reads a table holding secrets could copy one into a post (#1680): a human sees each one.
			foreach ( $tokens as $token ) {
				if ( 'p' !== $token[0] && null !== $this->secret_table_kind( $token[1] ) ) {
					return false;
				}
			}
			foreach ( $tokens as $i => $token ) {
				if ( 'p' !== $token[0] && isset( $tokens[ $i + 1 ] ) && array( 'p', '.' ) === $tokens[ $i + 1 ] ) {
					$qualifiers[ strtolower( $token[1] ) ] = true;
				}
			}
		}
		if ( $qualifiers && $this->sql_names_other_schema( array_keys( $qualifiers ) ) ) {
			return false;
		}
		if ( ! $this->site_allows_session_sql() ) {
			return false;
		}
		// A rollback leaves a MyISAM (or other non-transactional) table's rows written, so none may appear anywhere in the statement.
		$loose = $this->site_non_transactional_tables();
		if ( null === $loose ) {
			return false;
		}
		foreach ( array( true, false ) as $backslash ) {
			foreach ( $this->sql_identifier_tokens( $sql, $backslash ) as $token ) {
				if ( 'p' !== $token[0] && isset( $loose[ strtolower( $token[1] ) ] ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/** Lowercased names of this database's base tables that cannot roll back, as keys; null when they cannot be read. */
	private function site_non_transactional_tables() {
		if ( null === $this->non_transactional_tables ) {
			global $wpdb;
			$suppress = $wpdb->suppress_errors( true );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$names = $this->db_query_call( 'get_col', "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND (ENGINE IS NULL OR ENGINE <> 'InnoDB')" ); // nosemgrep: direct-db-query
			$ok    = '' === (string) $wpdb->last_error && is_array( $names );
			$wpdb->suppress_errors( $suppress );
			$wpdb->last_error = '';
			if ( ! $ok ) {
				return null;
			}
			$this->non_transactional_tables = array_fill_keys( array_map( 'strtolower', $names ), true );
		}
		return $this->non_transactional_tables;
	}

	/**
	 * db.php drop-ins that make their own connections (HyperDB, LudicrousDB,
	 * the SQLite integration) route statements by table or role and retry on
	 * other servers, so a transaction and its checks may not share one
	 * session. Query Monitor only wraps query() and stays allowed.
	 */
	private function wpdb_is_core() {
		global $wpdb;
		if ( ! class_exists( 'wpdb', false ) ) {
			return true;
		}
		if ( ! $wpdb instanceof wpdb ) {
			return false;
		}
		foreach ( array( 'db_connect', 'check_connection' ) as $method ) {
			if ( method_exists( $wpdb, $method ) && 'wpdb' !== ( new ReflectionMethod( $wpdb, $method ) )->getDeclaringClass()->getName() ) {
				return false;
			}
		}
		return true;
	}

	/** True when a qualifier (`x.` in `x.table` or `x.fn()`) is another database this connection can see, or the list cannot be read. */
	private function sql_names_other_schema( $qualifiers ) {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$schemas = $this->db_query_call( 'get_col', 'SELECT LOWER(SCHEMA_NAME) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME <> DATABASE()' ); // nosemgrep: direct-db-query
		$failed  = '' !== (string) $wpdb->last_error || ! is_array( $schemas );
		$wpdb->suppress_errors( $suppress );
		$wpdb->last_error = '';
		return $failed || (bool) array_intersect( $qualifiers, $schemas );
	}

	/** True for the operation keys classify_db_query_write marks rememberable. */
	private static function is_session_sql_operation( $operation ) {
		return (bool) preg_match( '/^db_query_(update|insert|delete|replace):sql$/D', (string) $operation );
	}

	/**
	 * On the approved path, SQL the human did not approve statement by
	 * statement (no approval snapshot naming this operation, so a remembered
	 * session approval) may run only as a rememberable row write, and then
	 * only through db_query_session_write. Everything else needs its own
	 * approval, whatever the caller claims.
	 */
	private function db_query_approval_scope( $destructive ) {
		$operation = is_array( $destructive ) && isset( $destructive['operation'] ) ? (string) $destructive['operation'] : '';
		if ( 0 !== strpos( $operation, 'db_query_' ) ) {
			return null;
		}
		// A human approval: the snapshot names this operation and the exact SQL the approval page showed.
		$approved_sql = is_array( $this->approved_state ) && isset( $this->approved_state['dry_run']['sql'] ) ? $this->approved_state['dry_run']['sql'] : null;
		$fresh_sql    = isset( $destructive['dry_run']['sql'] ) ? $destructive['dry_run']['sql'] : null;
		if ( isset( $this->approved_state['operation'] ) && (string) $this->approved_state['operation'] === $operation && is_string( $approved_sql ) && $approved_sql === $fresh_sql ) {
			return null;
		}
		if ( self::is_session_sql_operation( $operation ) ) {
			$this->db_query_session = true;
			return null;
		}
		return new WP_Error(
			'sql_needs_own_approval',
			__( 'Not run: this SQL (a schema change, a write to a code-snippet, WPVibe or credential table, or a statement other than a plain row write) needs the user to approve this exact statement. A session approval does not cover it, and nothing was changed.', 'vibe-ai' ),
			WPVibe_Error_Contract::data( 'approval_flow', false, array( 'status' => 409 ) )
		);
	}

	/**
	 * Whether this database can host remembered SQL at all: the post and term
	 * tables are InnoDB (a transaction around the write can roll it back),
	 * the schema has no triggers, views or stored routines, and $wpdb is
	 * core's single connection.
	 */
	private function site_allows_session_sql() {
		if ( ! $this->wpdb_is_core() ) {
			return false;
		}
		if ( null === $this->code_storage_transactional ) {
			global $wpdb;
			$tables   = array( $wpdb->posts, $wpdb->postmeta, $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms );
			$in       = "'" . implode( "','", array_map( 'esc_sql', $tables ) ) . "'";
			$suppress = $wpdb->suppress_errors( true );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$innodb = $this->db_query_call( 'get_var', "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$in}) AND ENGINE = 'InnoDB'" ); // nosemgrep: direct-db-query
			$ok     = '' === (string) $wpdb->last_error;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$indirect = $this->db_query_call( 'get_var', 'SELECT (SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()) + (SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE()) + (SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE())' ); // nosemgrep: direct-db-query
			$ok     = $ok && '' === (string) $wpdb->last_error && null !== $indirect;
			$wpdb->suppress_errors( $suppress );
			$wpdb->last_error                 = '';
			$this->code_storage_transactional = $ok && count( array_unique( $tables ) ) === (int) $innodb && 0 === (int) $indirect;
		}
		return $this->code_storage_transactional;
	}

	/**
	 * WPCode and Elementor Pro custom code live in the posts table (their
	 * posts, meta and type/location terms), so no table name marks a write to
	 * them. Null when the rows cannot be read.
	 */
	private function code_storage_fingerprint() {
		global $wpdb;
		$rows  = array();
		$posts = $this->db_query_call( 'get_results', "SELECT * FROM {$wpdb->posts} WHERE post_type IN ('wpcode','elementor_snippet') ORDER BY ID", ARRAY_A, true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->last_error || ! is_array( $posts ) ) {
			return null;
		}
		$ids = implode( ',', array_map( 'intval', array_column( $posts, 'ID' ) ) );
		$ids = '' === $ids ? '0' : $ids;
		$rows[] = $posts;
		foreach ( array(
			"SELECT * FROM {$wpdb->postmeta} WHERE post_id IN ({$ids}) ORDER BY meta_id",
			"SELECT * FROM {$wpdb->term_relationships} WHERE object_id IN ({$ids}) ORDER BY object_id, term_taxonomy_id",
			"SELECT tt.*, t.name, t.slug, t.term_group FROM {$wpdb->term_taxonomy} tt JOIN {$wpdb->terms} t ON t.term_id = tt.term_id WHERE tt.taxonomy LIKE 'wpcode%' ORDER BY tt.term_taxonomy_id",
		) as $query ) {
			$result = $this->db_query_call( 'get_results', $query, ARRAY_A, true ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( $wpdb->last_error || ! is_array( $result ) ) {
				return null;
			}
			$rows[] = $result;
		}
		return md5( serialize( $rows ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	}

	/**
	 * A remembered row write runs in a transaction and is rolled back if it
	 * changed WPCode or Elementor custom code: that storage is code the user
	 * reviews in code_snippet, never through a session approval. Returns the
	 * affected-row count, or an error result.
	 */
	private function db_query_session_write( $sql ) {
		$this->db_query_hold_reconnect();
		try {
			return $this->db_query_session_transaction( $sql );
		} finally {
			$this->db_query_restore_reconnect();
		}
	}

	private function db_query_session_transaction( $sql ) {
		global $wpdb;
		// A dropped connection cannot take a ROLLBACK (wpdb would bail), and the server discards the open transaction itself.
		$abort = function ( $result ) use ( $wpdb ) {
			if ( ! $this->db_query_connected() ) {
				return $this->db_query_connection_lost( false );
			}
			$this->db_query_discard_transaction();
			return $result;
		};
		// wpdb::query() returns false with no last_error when the connection is gone and not re-made.
		if ( false === $this->db_query_call( 'query', 'START TRANSACTION' ) || $wpdb->last_error ) {
			if ( ! $this->db_query_connected() ) {
				return $this->db_query_connection_lost( false );
			}
			/* translators: %s: SQL error message */
			return $this->error_result( sprintf( __( 'SQL error: %s', 'vibe-ai' ), $wpdb->last_error ) );
		}
		try {
			return $this->db_query_session_checked( $sql, $abort );
		} catch ( Throwable $e ) {
			// A code-0 notice rethrown mid-transaction skipped the checks: never leave it open to a later implicit commit (#1398).
			if ( $this->db_query_connected() ) {
				$this->db_query_discard_transaction();
			}
			throw $e;
		}
	}

	/** db_query_session_transaction's statement and snippet checks, inside the open transaction. */
	private function db_query_session_checked( $sql, $abort ) {
		global $wpdb;
		$unreadable = __( 'Not run: WPVibe could not read the code-snippet storage to check this statement against it, so nothing was changed.', 'vibe-ai' );
		$before     = $this->code_storage_fingerprint();
		if ( null === $before ) {
			return $abort( $this->error_result( $unreadable ) );
		}
		$affected = $this->db_query_call( 'query', $sql );
		$error    = $wpdb->last_error;
		if ( false === $affected || $error ) {
			/* translators: %s: SQL error message */
			return $abort( $this->error_result( sprintf( __( 'SQL error: %s', 'vibe-ai' ), $error ) ) );
		}
		$after = $this->code_storage_fingerprint();
		// A read on a dropped connection comes back empty, not as an error, so both fingerprints count only if the connection held.
		if ( ! $this->db_query_connected() ) {
			return $this->db_query_connection_lost( false );
		}
		if ( null === $after ) {
			return $abort( $this->error_result( $unreadable ) );
		}
		if ( $after !== $before ) {
			return $abort( $this->error_result( __( 'Not run: this statement changes WPCode or Elementor custom-code snippets (their posts, meta or type/location terms). A session approval never covers code, so the statement was rolled back and nothing changed. Leave those rows out (for example post_type NOT IN (\'wpcode\',\'elementor_snippet\')), or use code_snippet for snippet changes.', 'vibe-ai' ) ) );
		}
		$committed = $this->db_query_call( 'query', 'COMMIT' );
		if ( false === $committed || $wpdb->last_error ) {
			if ( ! $this->db_query_connected() ) {
				return $this->db_query_connection_lost( true );
			}
			$error = $wpdb->last_error;
			// A failed COMMIT on a live connection can leave the transaction open (#1398).
			$this->db_query_reopen_connection();
			/* translators: %s: SQL error message */
			return $this->error_result( sprintf( __( 'SQL error: %s', 'vibe-ai' ), $error ) );
		}
		return (int) $affected;
	}

	/** ROLLBACK the open transaction; when that fails, a fresh connection, so the server discards it (#1398). */
	private function db_query_discard_transaction() {
		global $wpdb;
		$wpdb->last_error = ''; // The statement's own error, so it can't read as the ROLLBACK's.
		try {
			$rolled_back = false !== $this->db_query_call( 'query', 'ROLLBACK' ) && '' === (string) $wpdb->last_error;
		} catch ( Throwable $e ) {
			$rolled_back = false;
		}
		if ( ! $rolled_back ) {
			$this->db_query_reopen_connection();
		}
	}

	/**
	 * Closes wpdb's connection, which ends its open transaction without a commit, and opens a new one: after close()
	 * wpdb::query() answers false for the rest of the request. Session SQL runs only on core wpdb (site_allows_session_sql).
	 * The new connection has core's charset and SQL mode, not any session state set on the old one. db_connect() turns
	 * mysqli reporting off, so the site's mode is put back; its connect warning is masked, as check_connection() does.
	 */
	private function db_query_reopen_connection() {
		global $wpdb;
		$report_mode     = class_exists( 'mysqli_driver' ) ? ( new mysqli_driver() )->report_mode : null;
		$error_reporting = error_reporting();
		try {
			$wpdb->close();
			if ( $error_reporting & E_WARNING ) {
				error_reporting( $error_reporting ^ E_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting
			}
			$wpdb->db_connect( false );
		} catch ( Throwable $e ) {
			// Strict reporting throws on a failed connect; the old connection, and with it the transaction, is already gone.
		} finally {
			error_reporting( $error_reporting ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting
			if ( null !== $report_mode ) {
				mysqli_report( $report_mode );
			}
		}
	}

	private function db_query_connection_lost( $at_commit ) {
		return $this->error_result(
			$at_commit
				? __( 'Failed: the database connection was lost while committing this statement, so WPVibe cannot confirm whether it was saved. It was not retried. Check the affected rows before running it again.', 'vibe-ai' )
				: __( 'Failed: the database connection was lost during this statement, before it was committed, so the database server discarded it. WPVibe does not reconnect and retry inside the transaction. Check the site\'s database connection, then run the statement again.', 'vibe-ai' )
		);
	}

	/**
	 * Hard-refuse mutating SQL that names a protected identity table anywhere
	 * in the statement, even on the approved path: the users, usermeta and
	 * options tables (per-site and multisite forms), the network tables, and
	 * the WPVibe audit log. Judged on the table, not on which column, row id,
	 * LIKE, CONCAT or hex literal the statement uses, so no spelling of the
	 * row gets past it. Identifiers are read with a quote-aware scan (string
	 * literals are content, not tables), so prose that mentions a table name
	 * inside a value is unaffected. Reads never reach this.
	 */
	private function privileged_sql_target_error( $sql ) {
		$normalized = $this->normalize_sql_for_gate( $sql );
		if ( preg_match( '/^\s*DROP\s+(?:DATABASE|SCHEMA)\b/', $normalized ) ) {
			return $this->error_result( __( 'Refused: DROP DATABASE removes every table on the site, including accounts, settings and the WPVibe audit log. It is blocked even with approval.', 'vibe-ai' ) );
		}
		// Dynamic SQL runs text the table scan cannot see.
		if ( preg_match( '/^\s*(?:EXECUTE|PREPARE|DEALLOCATE)\b/', $normalized ) ) {
			return $this->error_result( __( 'Refused: dynamic SQL (PREPARE / EXECUTE / EXECUTE IMMEDIATE) is not allowed. Run the statement itself.', 'vibe-ai' ) );
		}
		// Stored routines and events run a body the table scan never sees at CALL time.
		if ( preg_match( '/^\s*(?:CALL\b|CREATE\s+(?:OR\s+REPLACE\s+)?(?:DEFINER\s*=\s*\S+\s+)?(?:AGGREGATE\s+)?(?:PROCEDURE|FUNCTION|EVENT)\b|ALTER\s+EVENT\b)/', $normalized ) ) {
			return $this->error_result( __( 'Refused: stored procedures, functions and events (CREATE PROCEDURE / FUNCTION / EVENT, CALL) are not allowed through db query. Run the statement itself.', 'vibe-ai' ) );
		}
		$tables = $this->sql_protected_tables_named( $sql );
		if ( empty( $tables ) ) {
			return null;
		}
		// Only the multibyte doubt named it (#2111): the statement may only read that table, so name the cause, not a tool.
		if ( ! $this->sql_protected_tables_named( $sql, false ) ) {
			return $this->error_result( __( "Refused: a non-ASCII character sits right before a backslash or backtick, and some database character sets read the two as one character, so WPVibe can't tell which tables this statement writes, and it names a protected table (users, user meta or options). Rewrite it so no backslash or backtick follows a non-ASCII character: write a quote inside a string as two single quotes ('') instead of \\', and keep non-ASCII characters out of backticked names.", 'vibe-ai' ) );
		}
		if ( in_array( 'options', $tables, true ) ) {
			// Builder design-system options have their own diff-previewing path.
			$normalized = $this->normalize_sql_for_gate( $sql );
			foreach ( WPVibe_CLI::GATED_OPTIONS as $name ) {
				if ( $this->sql_names_option( $normalized, $name ) ) {
					return $this->error_result( sprintf(
						/* translators: %1$s: option key */
						__( 'Refused: this raw SQL writes the builder option \'%1$s\' as an opaque blob, bypassing its validation and the leaf-level change preview the user reviews. Use run_wp_cli `option update %1$s \'<json text>\' --format=plaintext` to rewrite the whole value, or `option patch update %1$s <key-path> <value>` to change one key; both show the user the exact change for approval.', 'vibe-ai' ),
						$name
					) );
				}
			}
		}
		return $this->privileged_refusal( $tables[0] );
	}

	/**
	 * Protected tables the statement can write, as short keys (users,
	 * usermeta, options, sitemeta, site, blogs, audit_log). For UPDATE,
	 * DELETE, INSERT and REPLACE that is every table in the target clause
	 * (before SET, before WHERE, after INTO), so a subquery that only reads
	 * the users table in a WHERE stays allowed; for anything else (DDL,
	 * CREATE VIEW/TRIGGER, LOAD DATA, WITH ...) it is every table named.
	 * Scanned twice, with and without backslash escapes in literals, so a
	 * server running NO_BACKSLASH_ESCAPES cannot turn a "literal" into live
	 * identifiers; a double-quoted literal counts as a name (ANSI_QUOTES).
	 */
	private function sql_protected_tables_named( $sql, $with_doubt = true ) {
		global $wpdb;
		$sql   = str_ireplace( '{prefix}', (string) $wpdb->prefix, (string) $sql );
		$found = array();
		$zones = array();
		foreach ( array( true, false ) as $backslash ) {
			$zones[] = $this->sql_write_target_zone( $this->sql_identifier_tokens( $sql, $backslash ) );
		}
		// Under the multibyte doubt the scan can't tell where a name or the target clause ends, so every word counts (#2111).
		if ( $with_doubt && $this->sql_multibyte_quote_doubt( $sql ) ) {
			$zones[] = $this->sql_doubt_words( $sql );
		}
		foreach ( $zones as $zone ) {
			foreach ( $zone as $token ) {
				$key = 'p' === $token[0] ? null : $this->protected_table_key( $token[1] );
				if ( null !== $key && ! in_array( $key, $found, true ) ) {
					$found[] = $key;
				}
			}
		}
		return $found;
	}

	/**
	 * GBK, Big5 and SJIS can read a byte of 0x80 or higher and the backslash or backtick after it as one character, so
	 * where a quoted name ends depends on the connection's charset, which the scan reads byte by byte (as the read path's
	 * db_query_secret_safe_read() knows).
	 */
	private function sql_multibyte_quote_doubt( $sql ) {
		return 1 === preg_match( '/[\x80-\xFF][\\\\`]/', (string) $sql );
	}

	/**
	 * Every bare word of the statement, quoted, commented or not, as w tokens, and each dot as a p token (so another
	 * database's db.table still reads as one): what a reading that ends names elsewhere could make a table.
	 */
	private function sql_doubt_words( $sql ) {
		preg_match_all( '/[A-Za-z0-9_$]+|\./', (string) $sql, $m );
		$words = array();
		foreach ( $m[0] as $word ) {
			$words[] = '.' === $word ? array( 'p', '.' ) : array( 'w', $word );
		}
		return $words;
	}

	/** Whether any identifier anywhere in the statement (not only its write target) is a protected table or holds secrets. */
	private function sql_any_protected_table_named( $sql ) {
		global $wpdb;
		$sql   = str_ireplace( '{prefix}', (string) $wpdb->prefix, (string) $sql );
		$lists = array( $this->sql_identifier_tokens( $sql, true ), $this->sql_identifier_tokens( $sql, false ) );
		// Under the multibyte doubt a protected table can hide inside what the scan reads as one name (#2111). The read path's
		// substring list (db_query_secret_safe_read) also catches a qualifier split by comments (otherdb/**/./**/x_options).
		if ( $this->sql_multibyte_quote_doubt( $sql ) ) {
			if ( preg_match( '/options|sitemeta|usermeta|users|api_keys|wfconfig|wc_webhooks|payment_tokens|wfls_|postmeta/i', $sql ) ) {
				return true;
			}
			$lists[] = $this->sql_doubt_words( $sql );
		}
		foreach ( $lists as $tokens ) {
			foreach ( $tokens as $i => $token ) {
				// Another database's secret table counts too (#1776), or the preview's count would read it before approval.
				if ( 'p' !== $token[0] && ( null !== $this->protected_table_key( $token[1] ) || null !== $this->secret_table_kind( $token[1] ) || null !== $this->other_schema_secret_kind( $tokens, $i ) ) ) {
					return true;
				}
				// And every table the read path masks (#1930): plugin secret tables and post meta, this install's or another's.
				if ( 'p' !== $token[0] && ( null !== $this->plugin_secret_table_kind( $token[1] ) || $this->is_post_meta_table( $token[1] )
					|| null !== $this->other_install_secret_kind( $token[1], 'postmeta' ) || null !== $this->other_schema_secret_kind( $tokens, $i, 'postmeta' ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** The tokens of the statement's write-target clause (see sql_protected_tables_named). */
	private function sql_write_target_zone( $tokens ) {
		$first = '';
		foreach ( $tokens as $t ) {
			if ( 'w' === $t[0] ) {
				$first = strtoupper( $t[1] );
				break;
			}
			if ( 'p' !== $t[0] || '(' !== $t[1] ) {
				return $tokens;
			}
		}
		// WITH ...: the CTE bodies only read; judge the statement they feed.
		if ( 'WITH' === $first ) {
			$depth = 0;
			$prev  = null;
			foreach ( $tokens as $idx => $t ) {
				if ( 'p' === $t[0] && '(' === $t[1] ) {
					$depth++;
				} elseif ( 'p' === $t[0] && ')' === $t[1] ) {
					$depth = max( 0, $depth - 1 );
				} elseif ( 0 === $depth && 'w' === $t[0] && ( null === $prev || '.' !== $prev[1] ) ) {
					$w = strtoupper( $t[1] );
					if ( 'SELECT' === $w ) {
						return array();
					}
					if ( in_array( $w, array( 'UPDATE', 'DELETE', 'INSERT', 'REPLACE' ), true ) ) {
						return $this->sql_write_target_zone( array_slice( $tokens, $idx ) );
					}
				}
				$prev = $t;
			}
			return $tokens;
		}
		// Table maintenance (CHECK/ANALYZE/... TABLE) reads or rebuilds; it never
		// changes a row. MariaDB's ANALYZE UPDATE/DELETE runs the statement, so
		// only the TABLE form is exempt.
		if ( in_array( $first, array( 'CHECK', 'CHECKSUM', 'ANALYZE', 'OPTIMIZE', 'REPAIR' ), true ) ) {
			$words = array();
			foreach ( $tokens as $t ) {
				if ( 'w' === $t[0] && count( $words ) < 3 ) {
					$words[] = strtoupper( $t[1] );
				}
			}
			$form = array_slice( $words, 1 );
			if ( isset( $form[0] ) && ( 'TABLE' === $form[0] || ( in_array( $form[0], array( 'NO_WRITE_TO_BINLOG', 'LOCAL' ), true ) && isset( $form[1] ) && 'TABLE' === $form[1] ) ) ) {
				return array();
			}
			return $tokens;
		}
		// CREATE TABLE ... SELECT / LIKE only reads its source; views, triggers
		// and routines fall through to every table named.
		if ( 'CREATE' === $first ) {
			$zone  = array();
			$after = false;
			$seen  = 0;
			foreach ( $tokens as $t ) {
				$word = 'w' === $t[0] ? strtoupper( $t[1] ) : null;
				if ( ! $after ) {
					if ( null !== $word && ++$seen > 3 ) {
						return $tokens;
					}
					$after = 'TABLE' === $word;
					continue;
				}
				if ( ( 'p' === $t[0] && '(' === $t[1] ) || in_array( $word, array( 'AS', 'SELECT', 'LIKE', 'IGNORE', 'REPLACE', 'WITH' ), true ) ) {
					return $zone;
				}
				$zone[] = $t;
			}
			return $after ? $zone : $tokens;
		}
		$stops = array(
			'UPDATE'  => array( 'SET' ),
			'DELETE'  => array( 'WHERE', 'ORDER', 'LIMIT', 'RETURNING' ),
			'INSERT'  => array( 'VALUES', 'VALUE', 'SELECT', 'SET', 'TABLE', 'WITH', 'PARTITION', '(' ),
			'REPLACE' => array( 'VALUES', 'VALUE', 'SELECT', 'SET', 'TABLE', 'WITH', 'PARTITION', '(' ),
		);
		if ( ! isset( $stops[ $first ] ) ) {
			return $tokens;
		}
		$zone    = array();
		$depth   = 0;
		$started = false;
				$count   = count( $tokens );
		for ( $idx = 0; $idx < $count; $idx++ ) {
			$t = $tokens[ $idx ];
			if ( ! $started ) {
				$started = 'w' === $t[0] && strtoupper( $t[1] ) === $first;
				continue;
			}
			$qualified = $idx > 0 && 'p' === $tokens[ $idx - 1 ][0] && '.' === $tokens[ $idx - 1 ][1];
			// After a dot a keyword is a column name (x.set, x.where), never a clause.
			$word = 'w' === $t[0] && ! $qualified ? strtoupper( $t[1] ) : ( 'p' === $t[0] && '.' !== $t[1] ? $t[1] : null );
			if ( 0 === $depth && null !== $word && in_array( $word, $stops[ $first ], true ) ) {
				return $zone;
			}
			// A derived table, (SELECT ...) or (WITH ...), is read-only in MySQL.
			if ( 'p' === $t[0] && '(' === $t[1] && isset( $tokens[ $idx + 1 ] ) && 'w' === $tokens[ $idx + 1 ][0] && in_array( strtoupper( $tokens[ $idx + 1 ][1] ), array( 'SELECT', 'WITH' ), true ) ) {
				for ( $inner = 0; $idx < $count; $idx++ ) {
					if ( 'p' === $tokens[ $idx ][0] && '(' === $tokens[ $idx ][1] ) {
						$inner++;
					} elseif ( 'p' === $tokens[ $idx ][0] && ')' === $tokens[ $idx ][1] && 0 === --$inner ) {
						break;
					}
				}
				continue;
			}
			if ( 'p' === $t[0] && '(' === $t[1] ) {
				$depth++;
			} elseif ( 'p' === $t[0] && ')' === $t[1] ) {
				$depth = max( 0, $depth - 1 );
			}
			$zone[] = $t;
		}
		return $zone;
	}

	/** Short key (users, usermeta, options, sitemeta, site, blogs, audit_log) when $name is a protected table of this install, else null. */
	private function protected_table_key( $name ) {
		global $wpdb;
		// CUSTOM_USER_TABLE / CUSTOM_USER_META_TABLE and other remaps: the live mapping wins.
		foreach ( array( 'users', 'usermeta', 'options', 'sitemeta', 'site', 'blogs' ) as $prop ) {
			// A schema-qualified mapping (shared.accounts) is compared on its table part; tokens arrive split at the dot.
			$mapped = ! empty( $wpdb->$prop ) ? str_replace( '`', '', (string) $wpdb->$prop ) : '';
			$mapped = false !== strrpos( $mapped, '.' ) ? substr( $mapped, strrpos( $mapped, '.' ) + 1 ) : $mapped;
			if ( '' !== $mapped && 0 === strcasecmp( $mapped, (string) $name ) ) {
				return $prop;
			}
		}
		$prefixes = array_unique( array_filter( array( (string) $wpdb->prefix, isset( $wpdb->base_prefix ) ? (string) $wpdb->base_prefix : '', 'wp_' ), 'strlen' ) );
		$prefix   = '(?:' . implode( '|', array_map( function ( $p ) {
			return preg_quote( $p, '/' );
		}, $prefixes ) ) . ')';
		if ( ! preg_match( '/^' . $prefix . '(?:\d+_)?(users|usermeta|options|sitemeta|site|blogs|wpvibe_audit_log)$/i', (string) $name, $m ) ) {
			return null;
		}
		$key = strtolower( $m[1] );
		return 'wpvibe_audit_log' === $key ? 'audit_log' : $key;
	}

	/** Letters, digits, _, $ and non-ASCII bytes only: every table WordPress or a plugin creates. */
	private function is_plain_table_name( $name ) {
		return is_string( $name ) && '' !== $name && ! preg_match( '/[^A-Za-z0-9_$\x80-\xff]/', $name );
	}

	/**
	 * On multisite, for a caller without network scope: whether $name is a
	 * network-global table or another site's table. Always false on single site.
	 */
	private function table_outside_current_site( $name ) {
		global $wpdb;
		if ( $this->has_network_scope() ) {
			return false;
		}
		$name = (string) $name;
		if ( in_array( $this->protected_table_key( $name ), array( 'users', 'usermeta', 'sitemeta', 'site', 'blogs' ), true ) ) {
			return true;
		}
		$base = isset( $wpdb->base_prefix ) ? (string) $wpdb->base_prefix : (string) $wpdb->prefix;
		if ( preg_match( '/^' . preg_quote( $base, '/' ) . '(?:(blogmeta|signups|registration_log|blog_versions)$|(\d+)_)/i', $name, $m ) ) {
			return '' !== $m[1] || (int) $m[2] !== (int) get_current_blog_id();
		}
		// The main site's prefix is the base prefix; any other site owns only its numbered prefix.
		return 0 !== stripos( $name, (string) $wpdb->prefix );
	}

	/** The first table the statement names that table_outside_current_site() refuses, else null. */
	private function sql_foreign_site_table( $sql ) {
		global $wpdb;
		if ( $this->has_network_scope() ) {
			return null;
		}
		$sql    = str_replace( '{prefix}', (string) $wpdb->prefix, (string) $sql );
		$tables = $wpdb->get_col( 'SHOW TABLES' );
		$tables = array_fill_keys( array_map( 'strtolower', is_array( $tables ) ? $tables : array() ), true );
		foreach ( array( true, false ) as $backslash ) {
			foreach ( $this->sql_identifier_tokens( $sql, $backslash ) as $token ) {
				if ( 'p' === $token[0] ) {
					continue;
				}
				$network = in_array( $this->protected_table_key( $token[1] ), array( 'users', 'usermeta', 'sitemeta', 'site', 'blogs' ), true );
				if ( $network || ( isset( $tables[ strtolower( $token[1] ) ] ) && $this->table_outside_current_site( $token[1] ) ) ) {
					return $token[1];
				}
			}
		}
		return null;
	}

	private function foreign_site_table_refusal( $table ) {
		global $wpdb;
		return $this->error_result( sprintf(
			/* translators: 1: table name, 2: this site's table prefix */
			__( 'Refused: this SQL names %1$s, which the whole network shares or another site on it owns. On a multisite network, db query from a site administrator account only reaches this site\'s own tables (%2$s*). For this site\'s users use `user list` or `user get`. A Super Admin account can run it.', 'vibe-ai' ),
			$table,
			$wpdb->prefix
		) );
	}

	/**
	 * Tokens MySQL would see, as [type, text]: w bare word, q `backticked`
	 * name (`` unescaped), d double-quoted literal, p parenthesis; string
	 * literals and comments are skipped. An executable comment's body is
	 * scanned as code. With $offsets, each token also carries its start and
	 * end byte offsets in $sql ([2], [3]; quotes included), and a variable
	 * (@name, @@name) is a v token.
	 */
	private function sql_identifier_tokens( $sql, $backslash_escapes, $offsets = false ) {
		$tokens = array();
		$len    = strlen( $sql );
		$i      = 0;
		while ( $i < $len ) {
			$c    = $sql[ $i ];
			$next = $i + 1 < $len ? $sql[ $i + 1 ] : '';
			if ( "'" === $c || '"' === $c || '`' === $c ) {
				$buf   = '';
				$start = $i;
				$i++;
				while ( $i < $len ) {
					$ch = $sql[ $i ];
					if ( $backslash_escapes && '\\' === $ch && '`' !== $c ) {
						$buf .= $i + 1 < $len ? $sql[ $i + 1 ] : '';
						$i   += 2;
						continue;
					}
					if ( $ch === $c ) {
						if ( $i + 1 < $len && $sql[ $i + 1 ] === $c ) {
							$buf .= $c;
							$i   += 2;
							continue;
						}
						break;
					}
					$buf .= $ch;
					$i++;
				}
				$i++;
				if ( "'" !== $c ) {
					$tokens[] = $offsets ? array( '`' === $c ? 'q' : 'd', $buf, $start, min( $i, $len ) ) : array( '`' === $c ? 'q' : 'd', $buf );
				}
				continue;
			}
			// MySQL starts a `--` comment at any whitespace or control byte after it, not only a space (#1690 review).
			if ( '#' === $c || ( '-' === $c && '-' === $next && ( $i + 2 >= $len || ord( $sql[ $i + 2 ] ) <= 0x20 ) ) ) {
				$eol = strpos( $sql, "\n", $i );
				$i   = false === $eol ? $len : $eol + 1;
				continue;
			}
			if ( '/' === $c && '*' === $next ) {
				if ( preg_match( '/\G\/\*[Mm]?!/', $sql, $em, 0, $i ) ) {
					$i += strlen( $em[0] );
					continue;
				}
				$end = strpos( $sql, '*/', $i + 2 );
				$i   = false === $end ? $len : $end + 2;
				continue;
			}
			// With offsets, a user or system variable (@name, @@name) is a v token, never a word: @UPDATE is not UPDATE.
			if ( $offsets && '@' === $c ) {
				$start = $i;
				$i    += '@' === $next ? 2 : 1;
				while ( $i < $len && preg_match( '/[A-Za-z0-9_$.\x80-\xff]/', $sql[ $i ] ) ) {
					$i++;
				}
				$tokens[] = array( 'v', substr( $sql, $start, $i - $start ), $start, $i );
				continue;
			}
			if ( preg_match( '/[A-Za-z0-9_$\x80-\xff]/', $c ) ) {
				$start = $i;
				while ( $i < $len && preg_match( '/[A-Za-z0-9_$\x80-\xff]/', $sql[ $i ] ) ) {
					$i++;
				}
				$tokens[] = $offsets ? array( 'w', substr( $sql, $start, $i - $start ), $start, $i ) : array( 'w', substr( $sql, $start, $i - $start ) );
				continue;
			}
			if ( '(' === $c || ')' === $c || '.' === $c ) {
				$tokens[] = $offsets ? array( 'p', $c, $i, $i + 1 ) : array( 'p', $c );
			}
			$i++;
		}
		return $tokens;
	}

	/**
	 * True when the normalized (uppercased) SQL names this option in a quoted
	 * literal. Only picks the builder-option guidance; the refusal itself is
	 * table-based and does not depend on it.
	 */
	private function sql_names_option( $normalized, $name ) {
		$prefix = WPVibe_CLI::option_list_prefix( $name );
		if ( null !== $prefix ) {
			return (bool) preg_match( '/["\']\s*' . preg_quote( strtoupper( $prefix ), '/' ) . '/', $normalized );
		}
		return (bool) preg_match( '/["\']\s*' . preg_quote( strtoupper( (string) $name ), '/' ) . '\s*["\']/', $normalized );
	}


	/**
	 * Strip SQL comments from the VALIDATION copy only. Execution always uses the
	 * original $sql, so real comment-bearing content (Gutenberg block markup,
	 * CSS comments, hex colors) is never altered. Shared by handle_db_query and
	 * classify_destructive so their keyword views cannot desync. Each comment
	 * becomes a SPACE (not empty) so tokens cannot fuse past a word-boundary
	 * guard, and the grammar matches MySQL so the validation copy agrees with
	 * what the server runs: a double-dash starts a comment only when followed by
	 * whitespace or end (so a no-space double-dash stays as arithmetic and any
	 * keyword after it is still seen), a hash runs to line end, and a slash-star
	 * block is removed. Quote-blind (the limitation #59 is about), so it can
	 * over-strip a comment token that is really inside a value; harmless, because
	 * it only mangles the copy we validate, never what we execute, and the one
	 * visible effect is a rare over-refusal (e.g. the no-WHERE options guard on a
	 * hex-color value before the WHERE). Server-executed comments are rejected
	 * upstream, before this runs.
	 */
	private function strip_sql_comments_for_validation( $sql ) {
		$s = preg_replace( '/--(?=\s|$)[^\n]*/m', ' ', (string) $sql );
		$s = preg_replace( '/#[^\n]*/', ' ', $s );
		return preg_replace( '#/\*.*?\*/#s', ' ', $s );
	}


	/** Case-fold + whitespace-collapse the comment-stripped copy for the gate checks. */
	private function normalize_sql_for_gate( $sql ) {
		return preg_replace( '/\s+/', ' ', strtoupper( trim( $this->strip_sql_comments_for_validation( $sql ) ) ) );
	}


	private function privileged_refusal( $table ) {
		$guidance = array(
			'users'     => __( 'the users table. Use `user update <id> --user_email=... / --display_name=...`, `user set-role`, or `user create` instead; they carry the approval and last-admin checks raw SQL skips.', 'vibe-ai' ),
			'usermeta'  => __( 'the usermeta table. Use `user meta update <id> <key> <value>` for ordinary user meta, and `user set-role` / `user add-cap` for roles and capabilities.', 'vibe-ai' ),
			'options'   => __( 'the options table. Use `option update <name> <value>` or `option patch update <name> <key-path> <value>` instead; ordinary options apply without an approval prompt.', 'vibe-ai' ),
			'sitemeta'  => __( 'the network options table (sitemeta). Change network settings in Network Admin instead.', 'vibe-ai' ),
			'site'      => __( 'the network table (site). Change network settings in Network Admin instead.', 'vibe-ai' ),
			'blogs'     => __( 'the network sites table (blogs). Change a site\'s address in Network Admin > Sites instead.', 'vibe-ai' ),
			'audit_log' => __( 'the WPVibe audit log. The log is append-only and cannot be edited or cleared through SQL. To remove a person\'s name, email or username from it, an Administrator uses the form on the WPVibe > Approval Log page in wp-admin.', 'vibe-ai' ),
		);
		return $this->error_result( sprintf(
			/* translators: %s: the protected table and the command to use instead */
			__( 'Refused: this SQL writes to %s Raw SQL writes to this table are blocked even with approval, whatever column, row id or expression the statement uses. Reads (SELECT) still work.', 'vibe-ai' ),
			isset( $guidance[ $table ] ) ? $guidance[ $table ] : $table
		) );
	}

	private function handle_search_replace( $positional, $flags ) {
		global $wpdb;

		if ( ! empty( $flags['regex'] ) ) {
			return $this->error_result( __( '--regex is not supported by the WPVibe emulation. Use a literal search string.', 'vibe-ai' ) );
		}
		if ( ! empty( $flags['export'] ) || ! empty( $flags['log'] ) || ! empty( $flags['network'] ) ) {
			return $this->error_result( __( '--export, --log, and --network are not supported by the WPVibe emulation.', 'vibe-ai' ) );
		}
		if ( count( $positional ) < 2 ) {
			return $this->error_result( __( 'Usage: search-replace <old> <new> [<table>...] [--dry-run]', 'vibe-ai' ) );
		}
		$old = $positional[0];
		$new = $positional[1];
		if ( '' === $old ) {
			return $this->error_result( __( 'The <old> search string cannot be empty.', 'vibe-ai' ) );
		}
		if ( $old === $new ) {
			return $this->error_result( __( 'Replacement value is identical to search value; nothing to do.', 'vibe-ai' ) );
		}

		$dry_run = ! empty( $flags['dry_run'] );
		if ( ! $dry_run && ! $this->skip_destructive ) {
			// classify_destructive should have caught this; defense-in-depth.
			return $this->error_result( __( 'search-replace requires explicit approval. Run with --dry-run to preview.', 'vibe-ai' ) );
		}

		$tables = $this->resolve_search_replace_tables( array_slice( $positional, 2 ), $flags );
		if ( is_wp_error( $tables ) ) {
			return $this->error_result( $tables->get_error_message() );
		}

		list( $skip_columns, $include_columns, $guid_skipped ) = $this->search_replace_column_filters( $flags );

		$protected = $this->search_replace_protected_option_refusal( $tables, $skip_columns, $include_columns, $old, $new );
		if ( $protected ) {
			return $protected;
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( $this->detached ? 0 : 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		// Inside a REST request keep a hard budget and report completed vs
		// remaining tables so the AI can re-run scoped; a detached run has the
		// whole background process to itself.
		$deadline = $this->detached ? PHP_INT_MAX : microtime( true ) + 240;

		$this->sr_skipped_serialized = 0;
		$this->sr_timed_out          = false;
		// A human approval's snapshot names this exact operation (the approval page showed it) and no grant; anything
		// else is a session approval (the Worker marks those `grant`), and code-snippet rows stay out of it as they do
		// for remembered SQL (#795). A dry run is unchanged, so the preview a human approves still counts snippet matches.
		$state                     = is_array( $this->approved_state ) ? $this->approved_state : array();
		$named                     = isset( $state['operation'] ) && 'search_replace:' . $old . '=>' . $new === (string) $state['operation'];
		$this->sr_session          = ! $dry_run && ( ! $named || ! empty( $state['grant'] ) );
		$this->sr_snippets_skipped = false;
		// The tables remembered SQL refuses stay out of a session run too: Code Snippets runs PHP from its table (#1305).
		$this->sr_code_tables_skipped  = array();
		$this->sr_type_changes_skipped = false;
		if ( $this->sr_session ) {
			$this->sr_code_tables_skipped = array_values( array_filter( $tables, array( __CLASS__, 'session_code_table' ) ) );
			$tables                       = array_values( array_diff( $tables, $this->sr_code_tables_skipped ) );
			if ( empty( $tables ) ) {
				return $this->error_result( sprintf(
					/* translators: %s: table names */
					__( 'Refused: %s hold code that runs on the site, WPVibe\'s own records or API keys, and only an approval that showed this exact search-replace covers them. Nothing was changed.', 'vibe-ai' ),
					implode( ', ', $this->sr_code_tables_skipped )
				) );
			}
		}
		$report         = array();
		$total          = 0;
		$completed      = array();
		$secret_columns = array();
		$remaining = array();

		foreach ( $tables as $i => $table ) {
			if ( microtime( true ) > $deadline ) {
				$this->sr_timed_out = true;
			}
			if ( $this->sr_timed_out ) {
				$remaining = array_slice( $tables, $i );
				break;
			}
			list( $primary_keys, $text_columns ) = $this->table_columns( $table );
			$this->sr_name_col                   = $this->sr_name_column( $text_columns );
			$secret_columns                      = array_merge( $secret_columns, $this->sr_secret_columns( $table, $text_columns ) );
			if ( empty( $primary_keys ) ) {
				$report[] = array( 'table' => $table, 'column' => '', 'count' => 0, 'note' => __( 'Skipped: no primary key.', 'vibe-ai' ) );
				$completed[] = $table;
				continue;
			}
			$searched = array();
			// The naming column goes last, so every other column is judged by the row's original name.
			$ordered = $text_columns;
			if ( null !== $this->sr_name_col ) {
				$ordered   = array_values( array_diff( $text_columns, array( $this->sr_name_col ) ) );
				$ordered[] = $this->sr_name_col;
			}
			foreach ( $ordered as $col ) {
				if ( ! $this->search_replace_column_in_scope( $table, $col, $skip_columns, $include_columns ) ) {
					continue;
				}
				$searched[] = $col;
				$count      = $this->search_replace_column( $table, $col, $primary_keys, $old, $new, $dry_run, $deadline );
				if ( $count > 0 ) {
					$report[] = array( 'table' => $table, 'column' => $col, 'count' => $count );
				}
				$total += $count;
				if ( $this->sr_timed_out ) {
					break;
				}
			}
			if ( ! $this->sr_snippets_skipped && ! $this->sr_timed_out && $this->search_replace_snippet_rows_skipped( $table, $searched, $old ) ) {
				$this->sr_snippets_skipped = true;
			}
			if ( $this->sr_timed_out ) {
				$remaining = array_slice( $tables, $i );
				break;
			}
			$completed[] = $table;
		}

		if ( ! $dry_run && $total > 0 ) {
			WPVibe_Change_Tracker::mark( array(
				'summary'      => "search-replace: {$total} replacement(s)",
				'action_label' => 'View Site',
				'url'          => home_url( '/' ),
			) );
		}

		$message = $dry_run
			/* translators: %d: replacement count */
			? sprintf( __( '%d replacement(s) to be made.', 'vibe-ai' ), $total )
			/* translators: %d: replacement count */
			: sprintf( __( 'Made %d replacement(s).', 'vibe-ai' ), $total );
		if ( ! $dry_run && $total > 0 && function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			$message .= ' ' . __( 'A persistent object cache is active — run `cache flush` so stale values are not served.', 'vibe-ai' );
		}

		$data = array(
			'dry_run'      => $dry_run,
			'total'        => $total,
			'report'       => $report,
			'message'      => $message,
		);
		$address = $this->search_replace_address_warnings( $old );
		if ( $address ) {
			$data['site_address_note'] = implode( ' ', $address );
		}
		$protected_rows = $this->search_replace_protected_rows_matching( $tables, $old );
		if ( $protected_rows ) {
			$data['protected_options_skipped'] = $protected_rows;
			$data['protected_note']            = $this->search_replace_protected_note( $protected_rows );
		}
		if ( ! empty( $this->sr_protected_tables ) ) {
			$data['protected_tables_skipped'] = $this->sr_protected_tables;
		}
		if ( $secret_columns ) {
			$data['secret_columns_skipped'] = $secret_columns;
			$data['secret_columns_note']    = $this->sr_secret_columns_note();
		}
		// Named only when they hold the search text: every site has a WPVibe table, and a plain URL swap needs no note.
		$code_tables_held = array_values( array_filter( $this->sr_code_tables_skipped, function ( $t ) use ( $old ) {
			return $this->search_replace_table_holds( $t, $old );
		} ) );
		if ( $code_tables_held ) {
			$data['code_tables_skipped'] = $code_tables_held;
			$data['code_tables_note']    = __( 'These tables hold code that runs on the site, WPVibe\'s own records or API keys, and were left out, because only an approval that showed this exact search-replace covers them.', 'vibe-ai' );
		}
		if ( $this->sr_snippets_skipped ) {
			$data['snippet_note'] = __( 'Code-snippet rows (WPCode and Elementor custom code: their posts, post meta and WPCode terms, and any row the change would have made one) that contain the search text were left out, because only an approval that showed this exact search-replace covers code. If they need the change, edit them with code_snippet.', 'vibe-ai' );
		}
		if ( $this->sr_type_changes_skipped ) {
			$data['type_change_note'] = __( 'Changes to a post\'s type or a term\'s taxonomy were left out: a session approval never makes them, since one could turn a row into a code snippet. If the change is wanted, approve this search-replace on its own, or change the post with `post update`.', 'vibe-ai' );
		}
		if ( $guid_skipped ) {
			$data['guid_note'] = __( 'The guid column was skipped (WordPress best practice). Pass --include-guids to replace inside GUIDs too.', 'vibe-ai' );
		}
		if ( $this->sr_skipped_serialized > 0 ) {
			/* translators: %d: skipped row count */
			$data['skipped_serialized_rows'] = $this->sr_skipped_serialized;
			$data['skipped_serialized_note'] = __( 'Rows whose serialized data references PHP classes that are not loadable, or is too large to walk, were skipped to avoid corruption.', 'vibe-ai' );
		}
		if ( $this->sr_timed_out ) {
			$data['timed_out']        = true;
			$data['tables_completed'] = $completed;
			$data['tables_remaining'] = $remaining;
			$data['note']             = __( 'Time budget exceeded. Re-run the same command scoped to the remaining tables to finish.', 'vibe-ai' );
		}

		$result = $this->success_result( $data );
		if ( $dry_run ) {
			$result['tier'] = 'read';
		}
		return $result;
	}


	private function resolve_search_replace_tables( $table_args, $flags ) {
		global $wpdb;
		$all = $wpdb->get_col( 'SHOW TABLES' );
		if ( ! is_array( $all ) ) {
			$all = array();
		}
		if ( ! empty( $table_args ) ) {
			$resolved = array();
			foreach ( $table_args as $arg ) {
				$arg = str_replace( '{prefix}', $wpdb->prefix, $arg );
				if ( false !== strpos( $arg, '*' ) || false !== strpos( $arg, '?' ) ) {
					$matched = array();
					foreach ( $all as $t ) {
						if ( fnmatch( $arg, $t ) ) {
							$matched[] = $t;
						}
					}
					if ( empty( $matched ) ) {
						/* translators: %s: table pattern */
						return new WP_Error( 'no_tables', sprintf( __( 'No tables match "%s".', 'vibe-ai' ), $arg ), WPVibe_Error_Contract::data( 'not_found', false ) );
					}
					$resolved = array_merge( $resolved, $matched );
				} elseif ( in_array( $arg, $all, true ) ) {
					$resolved[] = $arg;
				} else {
					/* translators: %s: table name */
					return new WP_Error( 'no_table', sprintf( __( 'Table "%s" does not exist.', 'vibe-ai' ), $arg ), WPVibe_Error_Contract::data( 'not_found', false ) );
				}
			}
			$tables = array_values( array_unique( $resolved ) );
		} elseif ( ! empty( $flags['all_tables'] ) ) {
			$tables = $all;
		} else {
			$tables = array();
			foreach ( $all as $t ) {
				if ( 0 === strpos( $t, $wpdb->prefix ) ) {
					$tables[] = $t;
				}
			}
		}

		$skip_tables = array_filter( wp_parse_list( (string) ( $flags['skip_tables'] ?? '' ) ) );
		if ( $skip_tables ) {
			$tables = array_values( array_filter( $tables, function ( $t ) use ( $skip_tables ) {
				foreach ( $skip_tables as $skip ) {
					if ( $t === $skip || fnmatch( $skip, $t ) ) {
						return false;
					}
				}
				return true;
			} ) );
		}

		// Identity tables are never rewritten; the options table stays in scope
		// with its protected rows filtered out per row (search_replace_row_guard).
		// A name that is not a plain identifier can only be planted, and the
		// anchored protected-table match would not recognise it, so it goes too.
		$protected = array();
		$foreign   = array();
		$tables    = array_values( array_filter( $tables, function ( $t ) use ( &$protected, &$foreign ) {
			$key = $this->protected_table_key( $t );
			// WooCommerce keeps API consumer secrets in plain text: no search-replace reads, counts or rewrites that table (#1624).
			if ( ! $this->is_plain_table_name( $t ) || ( null !== $key && 'options' !== $key ) || preg_match( '/woocommerce_api_keys$/i', $t ) ) {
				$protected[] = $t;
				return false;
			}
			if ( $this->table_outside_current_site( $t ) ) {
				$foreign[] = $t;
				return false;
			}
			return true;
		} ) );
		$this->sr_protected_tables = array_merge( $protected, $foreign );

		if ( empty( $tables ) ) {
			if ( ! empty( $foreign ) && empty( $protected ) ) {
				return new WP_Error( 'foreign_tables', sprintf(
					/* translators: %s: table names */
					__( 'Refused: %s belong to the network or to another site on it. From a site administrator account, search-replace only rewrites this site\'s own tables. Nothing was changed.', 'vibe-ai' ),
					implode( ', ', $foreign )
				), WPVibe_Error_Contract::data( 'not_allowed', false ) );
			}
			if ( ! empty( $protected ) ) {
				return new WP_Error( 'protected_tables', sprintf(
					/* translators: %s: table names */
					__( 'Refused: search-replace never rewrites %s (accounts, roles and capabilities, network settings, or the WPVibe audit log). Use `user update`, `user meta update` or `user set-role` for account changes. Nothing was changed.', 'vibe-ai' ),
					implode( ', ', $protected )
				), WPVibe_Error_Contract::data( 'not_allowed', false ) );
			}
			return new WP_Error( 'no_tables', __( 'No tables in scope for search-replace.', 'vibe-ai' ), WPVibe_Error_Contract::data( 'not_found', false ) );
		}
		return $tables;
	}

	/**
	 * SQL appended to an options-table row match so protected options
	 * (BLOCKED_OPTIONS and this site's <prefix>user_roles) are never
	 * rewritten by search-replace, value or name. '' for other tables.
	 */
	private function search_replace_row_guard( $table ) {
		global $wpdb;
		if ( 'options' !== $this->protected_table_key( $table ) ) {
			return '';
		}
		$exact = array();
		$like  = array( '%' . $wpdb->esc_like( '_user_roles' ) );
		// With every option a registered connector names (#1624), as match_option_name() adds them.
		foreach ( array_merge( WPVibe_CLI::BLOCKED_OPTIONS, WPVibe_CLI::connector_secret_options() ) as $name ) {
			// The site address stays migratable: approved, with the preview saying so.
			if ( in_array( $name, self::$sr_address_options, true ) ) {
				continue;
			}
			$prefix = WPVibe_CLI::option_list_prefix( $name );
			if ( null !== $prefix ) {
				$like[] = $wpdb->esc_like( $prefix ) . '%';
			} else {
				$exact[] = $wpdb->prepare( '%s', $name );
			}
		}
		$parts = array( '`option_name` NOT IN (' . implode( ', ', $exact ) . ')' );
		foreach ( $like as $pattern ) {
			$parts[] = '`option_name`' . $wpdb->prepare( ' NOT LIKE %s', $pattern );
		}
		return ' AND ' . implode( ' AND ', $parts );
	}

	/**
	 * Which code-snippet table $table is, as [ kind, its site's prefix ]: kind is posts, postmeta, terms or
	 * term_taxonomy. Every site's on multisite (a network-scope caller reaches wp_2_posts too); null otherwise.
	 */
	private function search_replace_snippet_table( $table ) {
		global $wpdb;
		$base   = isset( $wpdb->base_prefix ) ? (string) $wpdb->base_prefix : (string) $wpdb->prefix;
		$prefix = is_multisite() ? preg_quote( $base, '/' ) . '(?:\d+_)?' : preg_quote( (string) $wpdb->prefix, '/' );
		if ( ! preg_match( '/^(' . $prefix . ')(posts|postmeta|terms|term_taxonomy)$/i', (string) $table, $m ) ) {
			return null;
		}
		return array( strtolower( $m[2] ), $m[1] );
	}

	/**
	 * SQL appended to a row match so a session-approved search-replace never
	 * rewrites WPCode or Elementor custom code: their posts, those posts' meta,
	 * and WPCode's terms, on whichever site the table belongs to. '' for other
	 * tables, and for a human-approved run.
	 */
	private function search_replace_snippet_guard( $table ) {
		$snippet = $this->sr_session ? $this->search_replace_snippet_table( $table ) : null;
		if ( null === $snippet ) {
			return '';
		}
		list( $kind, $prefix ) = $snippet;
		$types = "'wpcode','elementor_snippet'";
		switch ( $kind ) {
			case 'posts':
				return " AND `post_type` NOT IN ({$types})";
			case 'postmeta':
				return ' AND `post_id` NOT IN (SELECT `ID` FROM ' . $this->esc_sql_ident( $prefix . 'posts' ) . " WHERE `post_type` IN ({$types}))";
			case 'term_taxonomy':
				return " AND `taxonomy` NOT LIKE 'wpcode%'";
		}
		return ' AND `term_id` NOT IN (SELECT `term_id` FROM ' . $this->esc_sql_ident( $prefix . 'term_taxonomy' ) . " WHERE `taxonomy` LIKE 'wpcode%')";
	}

	/** Whether, in a session run, rewriting $col could turn a post or a term into a code snippet: any change to a post's type or a term's taxonomy. */
	private function search_replace_makes_snippet( $table, $col, $replaced ) {
		$snippet = $this->sr_session && is_string( $replaced ) ? $this->search_replace_snippet_table( $table ) : null;
		if ( null === $snippet ) {
			return false;
		}
		// A session run never changes a post's type or a term's taxonomy at all: those columns' collations also fold
		// accents, so no PHP comparison can tell which new value WPCode or Elementor would find as theirs (#1305).
		return ( 'posts' === $snippet[0] && 'post_type' === strtolower( $col ) )
			|| ( 'term_taxonomy' === $snippet[0] && 'taxonomy' === strtolower( $col ) );
	}

	/** Whether the snippet guard left out a row of $table holding the search text in a column the run searched. */
	private function search_replace_snippet_rows_skipped( $table, $columns, $old ) {
		global $wpdb;
		$guard = $this->search_replace_snippet_guard( $table );
		if ( '' === $guard || empty( $columns ) ) {
			return false;
		}
		$old_json = $this->json_encode_strip_quotes( $old );
		$matches  = array();
		foreach ( $columns as $col ) {
			$matches[] = $this->search_replace_match( $this->esc_sql_ident( $col ), $old, $old_json );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $wpdb->get_var( 'SELECT 1 FROM ' . $this->esc_sql_ident( $table ) . ' WHERE ( ' . implode( ' OR ', $matches ) . ' ) AND NOT (1' . $guard . ') LIMIT 1' ); // nosemgrep: direct-db-query
	}

	/** Whether any text column of $table holds $old, literally or JSON-escaped. */
	private function search_replace_table_holds( $table, $old ) {
		global $wpdb;
		list( , $columns ) = $this->table_columns( $table );
		if ( empty( $columns ) ) {
			return false;
		}
		$old_json = $this->json_encode_strip_quotes( $old );
		$matches  = array();
		foreach ( $columns as $col ) {
			$matches[] = $this->search_replace_match( $this->esc_sql_ident( $col ), $old, $old_json );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $wpdb->get_var( 'SELECT 1 FROM ' . $this->esc_sql_ident( $table ) . ' WHERE ( ' . implode( ' OR ', $matches ) . ' ) LIMIT 1' ); // nosemgrep: direct-db-query
	}

	/** The row match for $old in one column: the literal, or its JSON-escaped form. */
	private function search_replace_match( $col_sql, $old, $old_json ) {
		global $wpdb;
		$match = $col_sql . $wpdb->prepare( ' LIKE BINARY %s', '%' . $wpdb->esc_like( $old ) . '%' );
		if ( $old_json !== $old ) {
			$match = '( ' . $match . ' OR ' . $col_sql . $wpdb->prepare( ' LIKE BINARY %s', '%' . $wpdb->esc_like( $old_json ) . '%' ) . ' )';
		}
		return $match;
	}

	/**
	 * Whether a row's value is a secret or holds one: a secret option, a secret-named option or meta key, or a value
	 * with a secret field inside (what option get masks). search-replace never rewrites, counts or names such a value,
	 * so neither a dry run nor its approval preview answers whether the search text is in a secret (#1624, Fable S1).
	 */
	private function sr_row_holds_secret( $name, $value ) {
		if ( '' !== $name && ( WPVibe_CLI::is_secret_option( $name ) || WPVibe_CLI::is_secret_field( $name ) ) ) {
			return true;
		}
		$masked = 0;
		WPVibe_CLI::mask_secrets( '', $value, $masked );
		return $masked > 0;
	}

	/** The column naming each row (option_name, meta_key) when $table has one, else null. */
	private function sr_name_column( $text_columns ) {
		foreach ( array( 'option_name', 'meta_key' ) as $col ) {
			if ( in_array( $col, (array) $text_columns, true ) ) {
				return $col;
			}
		}
		return null;
	}

	/**
	 * SQL true (1) for a row that may hold a secret: a secret-named row, or a value naming any secret part anywhere.
	 * Broad on purpose and independent of the search text; the preview judges these rows in PHP rather than leaving
	 * them out. Never NULL: a NULL column reads as '', so a row lands in exactly one of the preview's two counts.
	 */
	private function sr_secret_candidates( $name_col, $value_cols, $table ) {
		global $wpdb;
		$parts = $this->sr_secret_name_parts();
		$or    = array();
		$cs = $this->case_sensitive_columns( $table ); // The parts are lowercase (#1749).
		foreach ( array_unique( array_filter( array_merge( array( $name_col ), $value_cols ) ) ) as $col ) {
			$cmp = $this->sql_lowercased_if( 'COALESCE(' . $this->esc_sql_ident( $col ) . ", '')", $col, $cs );
			foreach ( $parts as $part ) {
				$or[] = $cmp . $wpdb->prepare( ' LIKE %s', '%' . $part . '%' );
			}
		}
		return $or ? 'IFNULL((' . implode( ' OR ', $or ) . '), 0)' : '0';
	}

	/** The lowercase parts whose presence anywhere in a row means it may hold a secret, for SQL and for PHP alike. */
	private function sr_secret_name_parts() {
		$parts = array( 'pass' );
		foreach ( WPVibe_CLI::SECRET_NAME_PARTS as $part ) {
			if ( false === strpos( $part, 'pass' ) ) {
				$parts[] = $part;
			}
		}
		return $parts;
	}

	/**
	 * The preview's count for one table, as [ count, up to 4 ids of counted rows (posts only) ], exactly as the dry run
	 * would count it: rows that cannot hold a secret in SQL; the rest paged by primary key and read in chunks of up to
	 * 50 rows and 8 MB of values (a bigger row alone, #1920), each judged by sr_replace_value() with secret fields skipped, until the count passes $cap or the rows run out.
	 * A count above $cap means "more than $cap". Null when the preview's time ran out first; false on an SQL error.
	 */
	private function sr_preview_count_table( $table, $primary_keys, $name_col, $scoped, $where, $old, $new, $cap, $deadline, $want_ids ) {
		global $wpdb;
		$t        = $this->esc_sql_ident( $table );
		$risky    = $this->sr_secret_candidates( $name_col, $scoped, $table );
		$pk_sql   = implode( ', ', array_map( array( $this, 'esc_sql_ident' ), $primary_keys ) );
		$old_json = $this->json_encode_strip_quotes( $old );
		$new_json = $this->json_encode_strip_quotes( $new );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$n = $wpdb->get_var( "SELECT COUNT(*) FROM (SELECT 1 FROM {$t} WHERE {$where} AND NOT {$risky} LIMIT " . ( $cap + 1 ) . ') AS subq' ); // nosemgrep: direct-db-query
		if ( null === $n || ! empty( $wpdb->last_error ) ) {
			return false;
		}
		$n   = (int) $n;
		$ids = array();
		if ( $want_ids && $n > 0 && $n <= 3 ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ids = (array) $wpdb->get_col( "SELECT ID FROM {$t} WHERE {$where} AND NOT {$risky} LIMIT 4" ); // nosemgrep: direct-db-query
		}
		if ( $n > $cap ) {
			return array( $n, $ids );
		}
		$cols   = array_values( array_unique( array_merge( $primary_keys, array_filter( array( $name_col ) ), $scoped ) ) );
		// Each key page carries its rows' value sizes, so a chunk of large page-builder values stays bounded in bytes (#1920).
		$len_sql = implode( ' + ', array_map( function ( $col ) {
			return 'COALESCE(LENGTH(' . $this->esc_sql_ident( $col ) . '), 0)';
		}, $scoped ) );
		$single = 1 === count( $primary_keys );
		$last   = null;
		$offset = 0;
		while ( true ) {
			if ( microtime( true ) > $deadline ) {
				return null;
			}
			$page_where = $single && null !== $last ? ' AND ' . $pk_sql . ' > ' . $this->esc_sql_value( $last ) : '';
			$page_tail  = $single ? '' : ' OFFSET ' . $offset;
			// Keys only: a page of large page-builder values never sits in memory at once.
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$keys = $wpdb->get_results( "SELECT {$pk_sql}, ({$len_sql}) AS `wpvibe_sr_bytes` FROM {$t} WHERE {$where} AND {$risky}{$page_where} ORDER BY {$pk_sql} LIMIT 200{$page_tail}", ARRAY_A ); // nosemgrep: direct-db-query
			if ( ! empty( $wpdb->last_error ) ) {
				return false;
			}
			if ( empty( $keys ) ) {
				return array( $n, $ids );
			}
			$chunks = array();
			$bytes  = 0;
			foreach ( $keys as $key ) {
				$size = (int) ( $key['wpvibe_sr_bytes'] ?? 0 );
				if ( ! $chunks || count( end( $chunks ) ) >= 50 || ( end( $chunks ) && $bytes + $size > 8388608 ) ) {
					$chunks[] = array();
					$bytes    = 0;
				}
				$chunks[ count( $chunks ) - 1 ][] = $key;
				$bytes += $size;
			}
			foreach ( $chunks as $chunk ) {
				if ( microtime( true ) > $deadline ) {
					return null;
				}
				$in = array();
				foreach ( $chunk as $key ) {
					$parts = array();
					foreach ( $primary_keys as $pk ) {
						$parts[] = $this->esc_sql_ident( $pk ) . ' = ' . $this->esc_sql_value( $key[ $pk ] ?? '' );
					}
					$in[] = '(' . implode( ' AND ', $parts ) . ')';
				}
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$rows = $wpdb->get_results( 'SELECT ' . implode( ', ', array_map( array( $this, 'esc_sql_ident' ), $cols ) ) . " FROM {$t} WHERE " . implode( ' OR ', $in ), ARRAY_A ); // nosemgrep: direct-db-query
				foreach ( (array) $rows as $row ) {
					if ( $this->sr_preview_row_changes( $row, $name_col, $scoped, $old, $new, $old_json, $new_json ) ) {
						$n++;
						if ( $want_ids && count( $ids ) < 4 && isset( $row['ID'] ) ) {
							$ids[] = $row['ID'];
						}
						if ( $n > $cap ) {
							return array( $n, $ids );
						}
					}
				}
			}
			$last_key = end( $keys );
			$last     = $single ? ( $last_key[ $primary_keys[0] ] ?? null ) : null;
			$offset  += count( $keys );
		}
	}

	/** Whether the run would change this row: any scoped column changes, a secret-named row's values never. */
	private function sr_preview_row_changes( $row, $name_col, $scoped, $old, $new, $old_json, $new_json ) {
		$name   = null !== $name_col ? (string) ( $row[ $name_col ] ?? '' ) : '';
		$secret = null !== $name_col && ( WPVibe_CLI::is_secret_option( $name ) || WPVibe_CLI::is_secret_field( $name ) );
		foreach ( $scoped as $col ) {
			$value = $row[ $col ] ?? null;
			if ( null === $value || '' === $value || ( $secret && $col !== $name_col ) ) {
				continue;
			}
			if ( 'changed' === $this->sr_replace_value( $value, $old, $new, $old_json, $new_json )[1] ) {
				return true;
			}
		}
		return false;
	}

	/** The text columns of $table named for a secret, as table.column: never searched, named whatever the search text. */
	private function sr_secret_columns( $table, $text_columns ) {
		$out = array();
		foreach ( (array) $text_columns as $col ) {
			if ( 'user_pass' !== $col && WPVibe_CLI::is_secret_field( $col ) ) {
				$out[] = $table . '.' . $col;
			}
		}
		return $out;
	}

	private function sr_secret_columns_note() {
		return __( 'These columns are named for a password, secret, token or key, so search-replace never searches or changes them. If one needs the change, the user makes it where that plugin keeps the setting.', 'vibe-ai' );
	}

	/** Protected option rows in scope whose value contains the needle: skipped, and named in the result so the change is not silently partial. */
	private function search_replace_protected_rows_matching( $tables, $old ) {
		global $wpdb;
		$names = array();
		foreach ( $tables as $table ) {
			$guard = $this->search_replace_row_guard( $table );
			if ( '' === $guard ) {
				continue;
			}
			$old_json = $this->json_encode_strip_quotes( $old );
			$match    = '`option_value`' . $wpdb->prepare( ' LIKE BINARY %s', '%' . $wpdb->esc_like( $old ) . '%' );
			if ( $old_json !== $old ) {
				$match = '( ' . $match . ' OR `option_value`' . $wpdb->prepare( ' LIKE BINARY %s', '%' . $wpdb->esc_like( $old_json ) . '%' ) . ' )';
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( 'SELECT `option_name`, `option_value` FROM ' . $this->esc_sql_ident( $table ) . ' WHERE ' . $match . ' AND NOT (1' . $guard . ') LIMIT 50', ARRAY_A ); // nosemgrep: direct-db-query
			foreach ( (array) $rows as $row ) {
				$name = (string) ( $row['option_name'] ?? '' );
				// Naming a secret, or a row with a secret field, would answer "is this text in it" (#1624, Fable S1).
				if ( $this->sr_row_holds_secret( $name, (string) ( $row['option_value'] ?? '' ) ) ) {
					continue;
				}
				$names[] = count( $tables ) > 1 ? $table . '.' . $name : $name;
				if ( count( $names ) >= 20 ) {
					break;
				}
			}
		}
		return $names;
	}


	/** DESCRIBE a table: [primary key columns, text-family columns (char/varchar/text)]. */
	private function table_columns( $table ) {
		global $wpdb;
		$primary = array();
		$text    = array();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$results = $wpdb->get_results( 'DESCRIBE ' . $this->esc_sql_ident( $table ) ); // nosemgrep: direct-db-query
		foreach ( (array) $results as $col ) {
			if ( isset( $col->Key ) && 'PRI' === $col->Key ) {
				$primary[] = $col->Field;
			}
			if ( isset( $col->Type ) && ( false !== stripos( $col->Type, 'char' ) || false !== stripos( $col->Type, 'text' ) ) ) {
				$text[] = $col->Field;
			}
		}
		return array( $primary, $text );
	}


	/**
	 * Replace within one table column, chunked by primary key so large tables
	 * never load whole. Mirrors wp-cli's php_handle_col (the --precise path —
	 * always serialized-safe, never blind SQL UPDATE).
	 */
	/**
	 * Rows whose composite key comes after $last in key order: (a > x) OR (a = x AND b > y) OR ..., written out rather than
	 * as (a, b) > (x, y), which MySQL reads as a range on the key and MariaDB may not (#1919).
	 */
	private function sr_after_key( $primary_keys, $last ) {
		$or = array();
		foreach ( array_values( $primary_keys ) as $i => $pk ) {
			$and = array();
			for ( $j = 0; $j < $i; $j++ ) {
				$and[] = $this->esc_sql_ident( $primary_keys[ $j ] ) . ' = ' . $this->esc_sql_value( $last[ $j ] );
			}
			$and[] = $this->esc_sql_ident( $pk ) . ' > ' . $this->esc_sql_value( $last[ $i ] );
			$or[]  = '(' . implode( ' AND ', $and ) . ')';
		}
		return '(' . implode( ' OR ', $or ) . ')';
	}

	private function search_replace_column( $table, $col, $primary_keys, $old, $new, $dry_run, $deadline ) {
		global $wpdb;

		$count     = 0;
		$table_sql = $this->esc_sql_ident( $table );
		$col_sql   = $this->esc_sql_ident( $col );
		$old_json  = $this->json_encode_strip_quotes( $old );
		$new_json  = $this->json_encode_strip_quotes( $new );

		$match = $this->search_replace_match( $col_sql, $old, $old_json );

		$single_pk = ( 1 === count( $primary_keys ) );
		$pk_sql    = implode( ', ', array_map( array( $this, 'esc_sql_ident' ), $primary_keys ) );
		// Each row's name comes with its key, so a secret-named row is skipped with no extra query.
		$name_col  = null !== $this->sr_name_col && $col !== $this->sr_name_col && ! in_array( $this->sr_name_col, $primary_keys, true ) ? $this->sr_name_col : null;
		$name_sql  = null !== $name_col ? ', ' . $this->esc_sql_ident( $name_col ) : '';
		$chunk     = 1000;
		$last_key  = null;

		while ( true ) {
			if ( microtime( true ) > $deadline ) {
				$this->sr_timed_out = true;
				break;
			}
			$where = 'WHERE ' . $match . $this->search_replace_row_guard( $table ) . $this->search_replace_snippet_guard( $table );
			// Paged by key, a composite one too (#1919): every matching row is read once, so rows skipped as secret-only
			// matches never hold the page, and a live run's replaced rows dropping out of the match can't shift it.
			if ( null !== $last_key ) {
				$where .= $single_pk
					? ' AND ' . $pk_sql . ' > ' . $this->esc_sql_value( $last_key )
					: ' AND ' . $this->sr_after_key( $primary_keys, $last_key );
			}
			$order = " ORDER BY {$pk_sql} ASC";
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( "SELECT {$pk_sql}{$name_sql} FROM {$table_sql} {$where}{$order} LIMIT {$chunk}" ); // nosemgrep: direct-db-query
			if ( empty( $rows ) ) {
				break;
			}

			foreach ( $rows as $keys ) {
				$keys     = (array) $keys;
				$row_name = null !== $name_col ? (string) ( $keys[ $name_col ] ?? '' ) : '';
				unset( $keys[ (string) $name_col ] );
				// A secret-named row (an API key option, a token meta key) is never rewritten or counted (#1624, Fable S1).
				if ( null !== $name_col && ( WPVibe_CLI::is_secret_option( $row_name ) || WPVibe_CLI::is_secret_field( $row_name ) ) ) {
					continue;
				}
				$where_parts = array();
				foreach ( $keys as $k => $v ) {
					$where_parts[] = $this->esc_sql_ident( $k ) . ' = ' . $this->esc_sql_value( $v );
				}
				$where_row = implode( ' AND ', $where_parts );
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$value = $wpdb->get_var( "SELECT {$col_sql} FROM {$table_sql} WHERE {$where_row}" ); // nosemgrep: direct-db-query
				if ( null === $value || '' === $value ) {
					continue;
				}
				list( $replaced, $status ) = $this->sr_replace_value( $value, $old, $new, $old_json, $new_json );
				if ( 'incomplete' === $status ) {
					$this->sr_skipped_serialized++;
					continue;
				}
				if ( 'unchanged' === $status || 'secret' === $status ) {
					continue; // A secret skip is unreported: a count of these would answer for the secret.
				}
				if ( $this->search_replace_makes_snippet( $table, $col, $replaced ) ) {
					$this->sr_type_changes_skipped = true;
					continue;
				}
				if ( $dry_run ) {
					$count++;
					continue;
				}
				// Not wpdb::update(): it backticks the table, column and key names without escaping them.
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$ok = $wpdb->query( "UPDATE {$table_sql} SET {$col_sql} = " . $this->esc_sql_value( $replaced ) . " WHERE {$where_row}" ); // nosemgrep: direct-db-query
				if ( false !== $ok ) {
					$count++;
				}
			}

			$last_row = end( $rows );
			if ( $single_pk ) {
				$last_key = $last_row->{$primary_keys[0]};
			} else {
				$last_key = array();
				foreach ( $primary_keys as $pk ) {
					$last_key[] = $last_row->{$pk};
				}
			}
			if ( count( $rows ) < $chunk ) {
				break;
			}
		}

		return $count;
	}


	private function replace_in_value( $data, $old, $new, $old_json, $new_json, $depth = 0 ) {
		if ( 0 === $depth ) {
			$this->sr_walked        = array();
			$this->sr_value_steps   = 0;
			$this->sr_value_cap     = 1000000 + ( is_string( $data ) ? strlen( $data ) : 0 );
			$this->sr_value_tripped = false;
			$this->sr_json_masked   = array();
			$usage                  = memory_get_usage();
			$this->sr_gc_mark       = $usage + 16 * 1024 * 1024;
			// About 64 MB, and room for a large stored value's own decoding, which a value with no references needs too.
			$this->sr_value_mem = $usage + 64 * 1024 * 1024 + 16 * ( is_string( $data ) ? strlen( $data ) : 0 );
		}
		// A string costs its length, an array its keys: reached again by reference, a JSON string is masked again, any
		// string replaced again in place, and every key's name checked again.
		if ( $this->sr_charge( is_string( $data ) ? 1 + ( strlen( $data ) >> 4 ) : ( is_array( $data ) ? 1 + count( $data ) : 1 ) ) ) {
			return $data;
		}
		if ( $depth > 64 ) {
			return $data;
		}
		if ( is_string( $data ) ) {
			if ( 'b:0;' === trim( $data ) ) {
				return $data;
			}
			$unserialized = false;
			if ( function_exists( 'is_serialized' ) && is_serialized( $data ) ) {
				$error_level = error_reporting();
				error_reporting( $error_level & ~E_NOTICE & ~E_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				// stdClass only: WordPress uses it everywhere (theme mods, widget
				// data); arbitrary classes would deserialize as side effects.
				$unserialized = @unserialize( $data, array( 'allowed_classes' => array( 'stdClass' ) ) ); // phpcs:ignore
				error_reporting( $error_level ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
			if ( false !== $unserialized ) {
				// A leaf's decoded objects are its own, shared with nothing outside it: its walk starts with none walked, so the
				// first it meets doesn't copy the outer set, and they are let go once it is walked, or a leaf reached again by
				// reference keeps every copy decoded on each visit.
				$held            = $this->sr_walked;
				$this->sr_walked = array();
				$inner           = $this->replace_in_value( $unserialized, $old, $new, $old_json, $new_json, $depth + 1 );
				$this->sr_walked = $held;
				$out             = $this->sr_incomplete ? $data : serialize( $inner ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
				unset( $unserialized, $inner );
				$this->sr_leaf_walked();
				return $this->sr_value_tripped ? $data : $out;
			}
			$json = $this->sr_secret_json_replace( $data, $old, $new, $old_json, $new_json, $depth );
			if ( null !== $json ) {
				return $json;
			}
			// What each replacement adds is charged before it is made: a string reached again by reference grows each
			// time, and the escaped pass runs on what the first pass made.
			if ( $this->sr_charge( ( max( 0, strlen( $new ) - strlen( $old ) ) * substr_count( $data, $old ) ) >> 4 ) ) {
				return $data;
			}
			$replaced = str_replace( $old, $new, $data );
			if ( $old_json !== $old ) {
				// Raw JSON in the DB (font data, block attrs) stores escaped slashes.
				if ( $this->sr_charge( ( max( 0, strlen( $new_json ) - strlen( $old_json ) ) * substr_count( $replaced, $old_json ) ) >> 4 ) ) {
					return $data;
				}
				$replaced = str_replace( $old_json, $new_json, $replaced );
			}
			return $replaced;
		}
		// A secret field is never rewritten, so neither the run nor its count says whether it held the text (#1624).
		if ( is_array( $data ) ) {
			foreach ( $data as $k => $v ) {
				// A key's name is checked on every visit, and the check grows with its length.
				if ( $this->sr_value_tripped || ( is_string( $k ) && $this->sr_charge( strlen( $k ) >> 4 ) ) ) {
					break;
				}
				if ( is_string( $k ) && WPVibe_CLI::is_secret_field( $k ) ) {
					continue;
				}
				$data[ $k ] = $this->replace_in_value( $v, $old, $new, $old_json, $new_json, $depth + 1 );
			}
			return $data;
		}
		if ( $data instanceof \__PHP_Incomplete_Class ) {
			$this->sr_incomplete = true;
			return $data;
		}
		if ( is_object( $data ) ) {
			// A value's objects can point back to their parent (unserialize keeps references): reached again, an object is
			// already replaced, so walking it again would only replace inside it again, once per level (#1867).
			$id = spl_object_id( $data );
			if ( isset( $this->sr_walked[ $id ] ) ) {
				return $data;
			}
			$this->sr_walked[ $id ] = $data;
			foreach ( get_object_vars( $data ) as $k => $v ) {
				// A key's name is checked on every visit, and the check grows with its length.
				if ( $this->sr_value_tripped || ( is_string( $k ) && $this->sr_charge( strlen( $k ) >> 4 ) ) ) {
					break;
				}
				if ( is_string( $k ) && WPVibe_CLI::is_secret_field( $k ) ) {
					continue;
				}
				$data->$k = $this->replace_in_value( $v, $old, $new, $old_json, $new_json, $depth + 1 );
			}
			return $data;
		}
		return $data;
	}

	/** Adds $units to replace_in_value's budget for this value; true once it is spent (the value is then incomplete). */
	private function sr_charge( $units ) {
		$this->sr_value_steps += $units;
		if ( ! $this->sr_value_tripped && $this->sr_value_steps > $this->sr_value_cap ) {
			$this->sr_value_tripped = true;
			$this->sr_incomplete    = true;
		}
		return $this->sr_value_tripped;
	}

	/**
	 * After a decoded leaf is walked and let go (#1963): a collection on every leaf costs seconds on a large value, so one
	 * runs only once memory passes the mark, which then moves to 16 MB above what it left. Still past the value's memory
	 * cap after one, the value is past its budget (incomplete, or secret), and left as stored.
	 */
	private function sr_leaf_walked() {
		if ( memory_get_usage() <= $this->sr_gc_mark ) {
			return;
		}
		gc_collect_cycles();
		$usage            = memory_get_usage();
		$this->sr_gc_mark = $usage + 16 * 1024 * 1024;
		if ( ! $this->sr_value_tripped && $usage > $this->sr_value_mem ) {
			$this->sr_value_tripped = true;
			$this->sr_incomplete    = true;
		}
	}

	/**
	 * One stored value through replace_in_value, as [ replaced, status ]: 'changed', 'unchanged', 'incomplete' (an
	 * object WPVibe will not load, or a value past replace_in_value's budget, #1963; counted as skipped), or 'secret' (a
	 * value with a secret field that cannot be walked field by field: malformed serialized text, an unloadable object,
	 * JSON that will not re-encode exactly, or a value past the budget whose text names a secret part; skipped
	 * unreported, since a count would answer for the secret). The dry run, the live run and the preview share it.
	 */
	private function sr_replace_value( $value, $old, $new, $old_json, $new_json ) {
		$text = is_string( $value ) ? trim( $value ) : '';
		if ( '' !== $text && 'b:0;' !== $text && is_serialized( $text ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- no classes are instantiated; only checks it parses.
			if ( false === @unserialize( $text, array( 'allowed_classes' => false ) ) && $this->sr_value_holds_secret( $value ) ) {
				return array( $value, 'secret' );
			}
		}
		$this->sr_incomplete  = false;
		$this->sr_secret_text = false;
		$replaced             = $this->replace_in_value( $value, $old, $new, $old_json, $new_json );
		if ( $this->sr_value_tripped ) {
			// Too big to walk is too big to check field by field: masking would walk it the same way, spending the
			// request's masking budget (#1760). Text naming no secret part cannot hold one, so it is counted as skipped;
			// otherwise it is skipped unreported, as sr_secret_candidates() judges a row in SQL (#1963). Matched as LIKE
			// matches there: `_` is any one character (`x-api-key`); text that isn't valid UTF-8 fails closed. JSON the walk
			// already found a secret in (an escaped key, `\u0074oken`) is judged by that.
			if ( $this->sr_secret_text || array_sum( $this->sr_json_masked ) > 0 ) {
				return array( $value, 'secret' );
			}
			$lower = strtolower( (string) $value );
			foreach ( $this->sr_secret_name_parts() as $part ) {
				if ( 0 !== preg_match( '/' . strtr( preg_quote( $part, '/' ), array( '_' => '.' ) ) . '/su', $lower ) ) {
					return array( $value, 'secret' );
				}
			}
			return array( $value, 'incomplete' );
		}
		if ( $this->sr_incomplete ) {
			return array( $value, $this->sr_value_holds_secret( $value ) ? 'secret' : 'incomplete' );
		}
		if ( $this->sr_secret_text ) {
			return array( $value, 'secret' );
		}
		if ( $replaced === $value || gettype( $replaced ) !== gettype( $value ) ) {
			return array( $value, 'unchanged' );
		}
		return array( $replaced, 'changed' );
	}

	private function sr_value_holds_secret( $value ) {
		$masked = 0;
		WPVibe_CLI::mask_secrets( '', $value, $masked );
		return $masked > 0;
	}

	/**
	 * JSON text with a secret field: rewritten decoded, leaving the secret fields alone, when re-encoding reproduces
	 * the stored text exactly; otherwise the row is skipped (sr_secret_text). Null for any other string, which keeps
	 * the plain text replace.
	 */
	private function sr_secret_json_replace( $text, $old, $new, $old_json, $new_json, $depth ) {
		$trim = trim( $text );
		if ( '' === $trim || ( '{' !== $trim[0] && '[' !== $trim[0] ) ) {
			return null;
		}
		if ( ! isset( $this->sr_json_masked[ $text ] ) ) {
			$masked = 0;
			WPVibe_CLI::mask_secrets( '', $text, $masked );
			$this->sr_json_masked[ $text ] = $masked;
		}
		$masked = $this->sr_json_masked[ $text ];
		if ( 0 === $masked ) {
			return null;
		}
		$decoded = json_decode( $text );
		foreach ( array( 0, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) as $flags ) {
			if ( json_encode( $decoded, $flags ) === $text ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- must match the stored bytes exactly.
				$held            = $this->sr_walked; // As for a serialized leaf: its decoded objects are its own.
				$this->sr_walked = array();
				$walked          = $this->replace_in_value( $decoded, $old, $new, $old_json, $new_json, $depth + 1 );
				$this->sr_walked = $held;
				$out             = json_encode( $walked, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
				unset( $decoded, $walked );
				$this->sr_leaf_walked();
				return $out;
			}
		}
		$this->sr_secret_text = true;
		return $text;
	}


	/**
	 * Column filters shared by execution and the approval preview, so the
	 * preview counts exactly the columns the replace will touch. user_pass is
	 * never rewritable (a needle inside a bcrypt hash would lock the user out;
	 * the skip test runs before the include test so --include_columns cannot
	 * reopen it); guid is skipped unless --include-guids or an explicit include.
	 */
	private function search_replace_column_filters( $flags ) {
		$skip_columns    = array_filter( wp_parse_list( (string) ( $flags['skip_columns'] ?? '' ) ) );
		$include_columns = array_filter( wp_parse_list( (string) ( $flags['include_columns'] ?? '' ) ) );
		$skip_columns[]  = 'user_pass';
		$guid_skipped    = false;
		if ( empty( $flags['include_guids'] ) && ! in_array( 'guid', $include_columns, true ) ) {
			$skip_columns[] = 'guid';
			$guid_skipped   = true;
		}
		return array( $skip_columns, $include_columns, $guid_skipped );
	}

	private function search_replace_column_in_scope( $table, $col, $skip_columns, $include_columns ) {
		if ( in_array( $col, $skip_columns, true ) || in_array( "$table.$col", $skip_columns, true ) ) {
			return false;
		}
		// A column named for a secret (consumer_secret, api_key, post_password) is never searched (#1624).
		if ( WPVibe_CLI::is_secret_field( $col ) ) {
			return false;
		}
		if ( ! empty( $include_columns ) && ! in_array( $col, $include_columns, true ) && ! in_array( "$table.$col", $include_columns, true ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Refuse (before any write) an option_name rewrite that moves a row into or out of a BLOCKED_OPTIONS name, or that changes
	 * whether the name is one option reads mask as a secret (#1702).
	 */
	private function search_replace_protected_option_refusal( $tables, $skip_columns, $include_columns, $old, $new ) {
		global $wpdb;
		$old_json = $this->json_encode_strip_quotes( $old );
		$new_json = $this->json_encode_strip_quotes( $new );
		foreach ( $tables as $table ) {
			if ( ( 'options' !== $this->protected_table_key( $table ) && ! preg_match( '/options$/i', (string) $table ) ) || ! $this->search_replace_column_in_scope( $table, 'option_name', $skip_columns, $include_columns ) ) {
				continue;
			}
			list( , $text_columns ) = $this->table_columns( $table );
			if ( ! in_array( 'option_name', $text_columns, true ) ) {
				continue;
			}
			$match = '`option_name`' . $wpdb->prepare( ' LIKE BINARY %s', '%' . $wpdb->esc_like( $old ) . '%' );
			if ( $old_json !== $old ) {
				$match .= ' OR `option_name`' . $wpdb->prepare( ' LIKE BINARY %s', '%' . $wpdb->esc_like( $old_json ) . '%' );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$names = $wpdb->get_col( 'SELECT `option_name` FROM ' . $this->esc_sql_ident( $table ) . ' WHERE ' . $match ); // nosemgrep: direct-db-query
			foreach ( (array) $names as $name ) {
				$name                = (string) $name;
				$this->sr_incomplete = false;
				$renamed             = $this->replace_in_value( $name, $old, $new, $old_json, $new_json );
				$this->sr_incomplete = false;
				if ( ! is_string( $renamed ) || $renamed === $name ) {
					continue;
				}
				$protected = null !== WPVibe_CLI::match_option_name( $name, WPVibe_CLI::BLOCKED_OPTIONS )
					|| null !== WPVibe_CLI::match_option_name( $renamed, WPVibe_CLI::BLOCKED_OPTIONS )
					|| WPVibe_CLI::option_name_not_printable_ascii( $renamed );
				if ( $protected ) {
					return $this->error_result( sprintf(
						/* translators: 1: table name, 2: current option name, 3: option name after the replacement */
						__( 'Refused: this search-replace would rename the option "%2$s" to "%3$s" in %1$s. Renaming an option into or out of a name WPVibe protects (site identity, active plugins, auth keys, WPVibe connection and hand-off state) is blocked even with approval, and so is renaming one to a non-ASCII name. Nothing was changed. To replace only the values, re-run with --skip-columns=option_name, or use a more specific search string.', 'vibe-ai' ),
						$table,
						$name,
						$renamed
					) );
				}
				// #1702: option reads mask a secret-named option's value by its name, so renaming one to a plain name would print
				// the secret, and renaming a plain one into a secret name would hide a value the user expects to read. A rename
				// between two secret names (myplugin_license_key to acme_license_key) stays masked, so it runs.
				$secret = function ( $n ) {
					return WPVibe_CLI::is_secret_option( $n ) || WPVibe_CLI::is_secret_field( $n );
				};
				if ( $secret( $name ) !== $secret( $renamed ) ) {
					return $this->error_result( sprintf(
						/* translators: 1: table name, 2: current option name, 3: option name after the replacement */
						__( 'Refused: this search-replace would rename the option "%2$s" to "%3$s" in %1$s. Only one of the two names is one WPVibe treats as holding a secret (an API key, password, token or license key), and option reads hide a secret by its name, so renaming into or out of such a name is blocked even with approval. Nothing was changed. To replace only the values, re-run with --skip-columns=option_name, or use a more specific search string.', 'vibe-ai' ),
						$table,
						$name,
						$renamed
					) );
				}
			}
		}
		return null;
	}

	private function search_replace_protected_note( $names ) {
		return sprintf(
			/* translators: %s: option names */
			__( 'Not changed: %s. These options are protected (admin email, roles, active plugins, security keys, WPVibe connection state), so search-replace skips them even though they contain the search string. If the admin email should change, the user changes it in wp-admin > Settings > General; tell the user this rather than retrying.', 'vibe-ai' ),
			implode( ', ', $names )
		);
	}

	/** One line per site-address option (siteurl, home) this replacement rewrites. */
	private function search_replace_address_warnings( $old ) {
		$warnings = array();
		foreach ( self::$sr_address_options as $opt ) {
			$val = get_option( $opt );
			if ( is_string( $val ) && '' !== $val && false !== strpos( $val, $old ) ) {
				$warnings[] = sprintf(
					/* translators: 1: option name, 2: current value */
					__( 'This changes the site\'s address: the "%1$s" option (currently "%2$s") will be rewritten. The site will load at the new address, everyone is logged out, and the WPVibe connection must be reconnected if the stored site URL no longer matches. Only approve if this is an intentional domain migration.', 'vibe-ai' ),
					$opt,
					$val
				);
			}
		}
		return $warnings;
	}

	/**
	 * Row-count preview per table for the approval card. Mirrors execution:
	 * the same column filters, and the JSON-escaped variant of the needle
	 * (a URL inside Elementor's _elementor_data is stored with escaped
	 * slashes; execution replaces it, so the preview must count it). When the
	 * only matches are a few posts rows, the post ids ride along so the
	 * Worker can name the exact content/edit calls instead of a raw replace.
	 */
	private function build_search_replace_dry_run( $old, $new, $table_args, $flags ) {
		global $wpdb;
		$preview = array(
			'command' => 'wp search-replace',
			'old'     => $old,
			'new'     => $new,
		);

		$tables = $this->resolve_search_replace_tables( $table_args, $flags );
		if ( is_wp_error( $tables ) ) {
			$preview['note'] = $tables->get_error_message();
			return $preview;
		}

		list( $skip_columns, $include_columns, ) = $this->search_replace_column_filters( $flags );
		$old_json = $this->json_encode_strip_quotes( $old );

		$deadline      = microtime( true ) + 15;
		$cap           = 1000;
		$counts        = array();
		$not_previewed  = 0;
		$ids_by_table   = array();
		$secret_columns = array();
		foreach ( $tables as $table ) {
			if ( microtime( true ) > $deadline ) {
				$not_previewed++;
				continue;
			}
			list( $primary_keys, $text_columns ) = $this->table_columns( $table );
			$secret_columns = array_merge( $secret_columns, $this->sr_secret_columns( $table, $text_columns ) );
			if ( empty( $primary_keys ) ) {
				continue; // The run skips a table with no primary key, so the preview counts none of it.
			}
			$conds = array();
			foreach ( $text_columns as $col ) {
				if ( ! $this->search_replace_column_in_scope( $table, $col, $skip_columns, $include_columns ) ) {
					continue;
				}
				$col_sql = $this->esc_sql_ident( $col );
				$cond    = $col_sql . $wpdb->prepare( ' LIKE BINARY %s', '%' . $wpdb->esc_like( $old ) . '%' );
				if ( $old_json !== $old ) {
					$cond = '( ' . $cond . ' OR ' . $col_sql . $wpdb->prepare( ' LIKE BINARY %s', '%' . $wpdb->esc_like( $old_json ) . '%' ) . ' )';
				}
				$conds[] = $cond;
			}
			if ( empty( $conds ) ) {
				continue;
			}
			$scoped = array_values( array_filter( $text_columns, function ( $col ) use ( $table, $skip_columns, $include_columns ) {
				return $this->search_replace_column_in_scope( $table, $col, $skip_columns, $include_columns );
			} ) );
			$where    = '( ' . implode( ' OR ', $conds ) . ' )' . $this->search_replace_row_guard( $table );
			$counted  = $this->sr_preview_count_table( $table, $primary_keys, $this->sr_name_column( $text_columns ), $scoped, $where, $old, $new, $cap, $deadline, $table === $wpdb->prefix . 'posts' );
			if ( null === $counted ) {
				$not_previewed++; // Out of time mid-table: the Worker then never calls the counts complete.
				continue;
			}
			if ( false === $counted ) {
				continue;
			}
			list( $n, $ids ) = $counted;
			if ( $n > 0 ) {
				$counts[ $table ]       = ( $n > $cap ) ? $cap . '+' : $n;
				$ids_by_table[ $table ] = $ids;
			}
		}

		$preview['tables_in_scope']          = count( $tables );
		$preview['matching_rows_per_table']  = $counts;
		// Few posts rows and nothing else: name them, so the reviewer (and the
		// Worker's nudge) can route the edit through content/edit instead.
		$posts_table = $wpdb->prefix . 'posts';
		if ( 0 === $not_previewed && 1 === count( $counts ) && isset( $counts[ $posts_table ] ) && is_int( $counts[ $posts_table ] ) && $counts[ $posts_table ] <= 3 ) {
			// The ids of the rows the count included, never of a row left out for its secret.
			$ids = $ids_by_table[ $posts_table ] ?? array();
			if ( $ids ) {
				$preview['matching_post_ids'] = array_map( 'intval', array_slice( $ids, 0, 3 ) );
			}
		}
		if ( $not_previewed > 0 ) {
			/* translators: %d: table count */
			$preview['preview_truncated'] = sprintf( __( '%d table(s) not scanned for the preview (time budget); they will still be processed on execution.', 'vibe-ai' ), $not_previewed );
		}

		$warnings = $this->search_replace_address_warnings( $old );
		$skipped  = $this->search_replace_protected_rows_matching( $tables, $old );
		if ( $skipped ) {
			$warnings[] = $this->search_replace_protected_note( $skipped );
		}
		if ( $warnings ) {
			$preview['warnings'] = $warnings;
		}
		if ( ! empty( $this->sr_protected_tables ) ) {
			$preview['protected_tables_skipped'] = $this->sr_protected_tables;
		}
		if ( $secret_columns ) {
			$preview['secret_columns_skipped'] = $secret_columns;
			$preview['secret_columns_note']    = $this->sr_secret_columns_note();
		}
		if ( empty( $flags['include_guids'] ) ) {
			$preview['guid_note'] = __( 'The guid column is skipped by default (WordPress best practice). Pass --include-guids to replace inside GUIDs too.', 'vibe-ai' );
		}
		$preview['note'] = __( 'Counts are rows containing the search string per table, not total replacements. Serialized values are handled safely at execution. Tip: run with --dry-run first for an exact replacement count.', 'vibe-ai' );
		return $preview;
	}


	/** Backtick-escape a MySQL identifier (doubling embedded backticks). */
	private function esc_sql_ident( $ident ) {
		return '`' . str_replace( '`', '``', $ident ) . '`';
	}


	/**
	 * Quote a value for use in WHERE against a primary key. Deliberately
	 * diverges from upstream WP-CLI (which passes numeric-looking values as
	 * bare literals): on a string PK, `pk = 0123` compares numerically and
	 * matches '123' too — the row loop then reads one row's content and
	 * writes it into another. Quoted constants cast once on int columns and
	 * still use the index, so always quoting costs nothing.
	 */
	private function esc_sql_value( $value ) {
		return "'" . esc_sql( (string) $value ) . "'";
	}


	/** JSON-encoded form of a string without the surrounding quotes ("a/b" → "a\/b"). */
	private function json_encode_strip_quotes( $str ) {
		$encoded = json_encode( $str ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		return false !== $encoded ? substr( $encoded, 1, -1 ) : $str;
	}


	private function handle_db_tables( $positional, $flags ) {
		global $wpdb;
		$tables = $wpdb->get_col( 'SHOW TABLES' );
		return $this->success_result( is_array( $tables ) ? $tables : array() );
	}


	private function handle_db_prefix( $positional, $flags ) {
		global $wpdb;
		return $this->success_result( array( 'prefix' => $wpdb->prefix ) );
	}

}

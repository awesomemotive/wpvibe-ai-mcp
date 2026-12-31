<?php
/**
 * Removes a person's name, email or login from the Approval Log, for a privacy request (#1768).
 *
 * Only an administrator's own wp-admin form, in a cookie-authenticated browser session, can run it; no WPVibe path
 * (CLI, SQL, REST, an application password) reaches it. Only the matched text is replaced: every entry stays, and the
 * erase adds an entry of its own.
 *
 * @package WPVibe
 */

defined( 'ABSPATH' ) || exit;

class WPVibe_Audit_Log_Erase {

	const ACTION      = 'wpvibe_audit_log_erase';
	const REPLACEMENT = '[removed]';
	const BATCH       = 20;
	/**
	 * WPVibe's own words, which stay whatever was typed (#2428): what kind of operation ran, up to the first colon (a
	 * person's login comes after it), all of a settings change, and whether a run had an approval.
	 */
	const OWN_OPERATION = '\A(?-i:(?:approval_bypass|ask_published_content):(?:on|off)\z|standing_approvals:update\z|approval_log_erase:started\z|[a-z][a-z0-9_-]*(?: [a-z][a-z_-]*)*(?=:|\z))';
	const OWN_COMMAND   = '(?-i:\A(?:(?:wp-admin|WP-CLI): Dangerously bypass approvals turned (?:on|off)|wp-admin: Ask before changing published content turned (?:on|off)|wp-admin: always allowed kinds of task changed|wp-admin: a person\'s details removed from the Approval Log)\z| \[(?:no approval: (?:bypass on|always allowed \([a-z_ ]+\))|session approval batch_[0-9a-f]+(?:,batch_[0-9a-f]+)*)\]\z)';

	/** @return array|WP_Error 'changed' and 'unchecked' entry counts. */
	public static function save_from_request( $post ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'wpvibe_audit_log_erase_forbidden', __( 'You do not have permission to do this.', 'vibe-ai' ), array( 'status' => 403 ) );
		}
		$nonce = isset( $post['_wpnonce'] ) ? (string) wp_unslash( $post['_wpnonce'] ) : '';
		if ( ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			return new WP_Error( 'wpvibe_audit_log_erase_nonce', __( 'This form has expired. Reload the Approval Log page and try again.', 'vibe-ai' ), array( 'status' => 403 ) );
		}
		if ( ! WPVibe_Approval_Bypass::is_cookie_session() ) {
			return new WP_Error( 'wpvibe_audit_log_erase_session', __( 'The Approval Log can only be changed from wp-admin while signed in to this site in your browser.', 'vibe-ai' ), array( 'status' => 403 ) );
		}
		$text = isset( $post['text'] ) && is_string( $post['text'] ) ? trim( wp_unslash( $post['text'] ) ) : '';
		// Invalid UTF-8 would build a pattern that matches everywhere.
		if ( mb_strlen( $text ) < 2 || 1 !== preg_match( '//u', $text ) ) {
			return new WP_Error( 'wpvibe_audit_log_erase_text', __( 'Enter the full name, email address or username to remove.', 'vibe-ai' ), array( 'status' => 400 ) );
		}
		return self::erase( $text );
	}

	private static function erase( $text ) {
		$pattern   = self::pattern( $text );
		$cut_off   = self::pattern( $text, true );
		$changed   = 0;
		$unchecked = 0;
		$last_id   = 0;
		$user      = wp_get_current_user();
		// An administrator can erase their own login; user_id still says who ran it.
		$by = 'by ' . self::redact( is_object( $user ) && isset( $user->user_login ) ? (string) $user->user_login : '', $pattern );
		// Recorded before the first change, so an erase that dies partway can't pass unnoticed.
		if ( ! self::record( 'approval_log_erase:started', $by ) ) {
			return new WP_Error( 'wpvibe_audit_log_erase_unrecorded', __( 'Nothing was changed: the Approval Log could not record this removal.', 'vibe-ai' ), array( 'status' => 500 ) );
		}
		do {
			$rows = WPVibe_Audit_Log::entries_after( $last_id, self::BATCH );
			foreach ( (array) $rows as $row ) {
				if ( ! is_object( $row ) ) {
					continue;
				}
				$last_id = (int) $row->id;
				$new     = array(
					'operation'      => self::redact_cut( $row->operation, self::keep( self::OWN_OPERATION, $pattern ), $cut_off, 64, 'strlen' ),
					'command'        => self::redact( $row->command, self::keep( self::OWN_COMMAND, $pattern ) ),
					'params_json'    => self::redact_json( $row->params_json, $pattern ),
					'dry_run_json'   => self::redact_json( $row->dry_run_json, $pattern ),
					'result_summary' => self::redact_cut( $row->result_summary, $pattern, $cut_off, self::result_limit( $row->result_summary ), 'mb_strlen' ),
				);
				if ( false !== $new['operation'] ) {
					// The column holds 64 characters, and [removed] can be longer than the text it replaces.
					$new['operation'] = mb_substr( $new['operation'], 0, 64 );
				}
				$changes = array();
				$failed  = false;
				foreach ( $new as $column => $value ) {
					if ( false === $value ) {
						$failed = true;
					} elseif ( $value !== $row->$column ) {
						$changes[ $column ] = $value;
					}
				}
				if ( $changes && ! WPVibe_Audit_Log::replace_text( $last_id, $changes ) ) {
					$failed  = true;
					$changes = array();
				}
				$changed   += $changes ? 1 : 0;
				$unchecked += $failed ? 1 : 0;
			}
		} while ( $rows );

		$summary  = sprintf( '%s, %d %s changed', $by, $changed, 1 === $changed ? 'entry' : 'entries' );
		$summary .= $unchecked ? sprintf( ', %d could not be checked or changed', $unchecked ) : '';
		$summary .= false === $rows ? ', stopped early by a database error' : '';
		$recorded = self::record( 'approval_log_erase', $summary );
		if ( false === $rows ) {
			/* translators: %d: number of log entries */
			return new WP_Error( 'wpvibe_audit_log_erase_failed', sprintf( __( 'The database stopped answering before the whole Approval Log was checked. Entries changed so far: %d. Try again.', 'vibe-ai' ), $changed ), array( 'status' => 500 ) );
		}
		if ( ! $recorded ) {
			/* translators: %d: number of log entries */
			return new WP_Error( 'wpvibe_audit_log_erase_unrecorded', sprintf( __( 'Entries changed: %d. The entry with this count could not be saved; the one that says the removal started is in the log.', 'vibe-ai' ), $changed ), array( 'status' => 500 ) );
		}
		return array( 'changed' => $changed, 'unchecked' => $unchecked );
	}

	private static function record( $operation, $summary ) {
		return WPVibe_Audit_Log::log_execution( array(
			'operation'      => $operation,
			'command'        => 'wp-admin: a person\'s details removed from the Approval Log',
			'result_summary' => $summary,
		) );
	}

	/**
	 * Matches the text in any case, and as it reads inside JSON, a URL, a quoted SQL value or HTML. A longer name, login
	 * or address that contains it (jane.doe, wp-admin, mary.ann@...) is someone or something else, so it never matches.
	 *
	 * @param bool $cut_off match the text's first characters (3 or more) at the very end of the value instead.
	 */
	private static function pattern( $text, $cut_off = false ) {
		$letters  = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$chars    = array_map( array( __CLASS__, 'char_pattern' ), $letters );
		$chars[0] = self::char_pattern( $letters[0], true );
		if ( $cut_off ) {
			$rest  = array_slice( $chars, 3, 61 );
			$chars = implode( '', array_slice( $chars, 0, 3 ) ) . implode( '', array_map( function ( $char ) {
				return '(?:' . $char;
			}, $rest ) ) . str_repeat( ')?', count( $rest ) );
		} else {
			$chars = implode( '', $chars );
		}
		$word   = '[\p{L}\p{M}\p{N}_]';
		$before = '(?:(?<!' . $word . ')(?<!' . $word . '[.\-@])'
			// The letters of an escape just before the text (\n, \u003e, %20) belong to no word.
			. '|(?<=\\\\[nrtbf])|(?<=\\\\u00[23a][0-9a-f])|(?<=\\\\u20[0-9a-f]{2})|(?<=%[0-3][0-9a-f])|(?<=%c2%[0-9a-f]{2})|(?<=%e2%[0-9a-f]{2}%[0-9a-f]{2}))';
		if ( false !== strpos( $text, '@' ) ) {
			// A + before an address is part of it (mary+jane@...), except in a URL, where it is a space.
			$before .= '(?:(?<!' . $word . '\+)|(?<=\+)(?=[^@\s]{0,254}%40))';
		}
		// An accented letter just after the text continues the word when it is escaped too.
		$after = '(?!' . $word . '|(?:[.\-@]|%40)[\p{L}\p{N}]'
			. '|\\\\+u(?:00[c-f]|0[1-9a-f][0-9a-f]|1[0-9a-f]{2}|30[4-9a-f]|3[1-9a-f][0-9a-f]|[4-9a-c][0-9a-f]{2}|d[0-7][0-9a-f])[0-9a-f]'
			. '|%(?:c[3-9a-f]|d[0-9a-f]|e[013-9a-d]))';
		return '/' . $before . $chars . ( $cut_off ? '\z' : $after ) . '/iu';
	}

	/** $pattern, passing over what $own matches. */
	private static function keep( $own, $pattern ) {
		return '/' . $own . '(*SKIP)(*FAIL)|' . substr( $pattern, 1 );
	}

	/**
	 * One character, and each way the log may have escaped it. The i flag can't match the case of an escaped letter.
	 *
	 * @param bool $first the text's first character: a match can start at any backslash of a run before it, so it takes 16
	 *                    at most, or a very long run is read again from each one.
	 */
	private static function char_pattern( $char, $first = false ) {
		$slashes = $first ? '\\\\{1,16}' : '\\\\+';
		if ( preg_match( '/^[a-z0-9]$/i', $char ) ) {
			// I is also the capital of ı, which the i flag doesn't pair it with: YILMAZ finds Yılmaz too.
			return 'I' === $char ? '(?:I|ı|' . $slashes . 'u0131|%C4%B1)' : $char;
		}
		// Each form once: two that match the same letter double the work for every letter of a near match.
		$forms = array( ( $first ? '\\\\{0,16}' : '\\\\*' ) . preg_quote( $char, '/' ) );
		if ( ' ' === $char ) {
			$forms[] = '\+';
		}
		if ( esc_html( $char ) !== $char ) {
			$forms[] = preg_quote( esc_html( $char ), '/' );
		}
		// WordPress has no stand-in for these two on a host without mbstring.
		$cases = function_exists( 'mb_strtolower' ) ? array( $char, mb_strtolower( $char, 'UTF-8' ), mb_strtoupper( $char, 'UTF-8' ) ) : array( $char );
		foreach ( array_unique( $cases ) as $form ) {
			// The i flag doesn't pair every letter with its other case (ı and I). Matched as is, so Yılmaz never takes Yilmaz.
			if ( 1 !== preg_match( '/^' . preg_quote( $char, '/' ) . '$/iu', $form ) ) {
				$forms[] = '(?-i:' . preg_quote( $form, '/' ) . ')';
			}
			$json    = strlen( $form ) > 1 ? substr( (string) wp_json_encode( $form ), 1, -1 ) : sprintf( '\\u%04x', ord( $form ) );
			$forms[] = str_replace( '\\', $slashes, $json );
			if ( rawurlencode( $form ) !== $form ) {
				$forms[] = preg_quote( rawurlencode( $form ), '/' );
			}
		}
		return '(?:' . implode( '|', array_unique( $forms ) ) . ')';
	}

	/** @return string|null|false false when the value could not be checked. */
	private static function redact( $value, $pattern ) {
		if ( null === $value || '' === $value ) {
			return $value;
		}
		$new = preg_replace( $pattern, self::REPLACEMENT, $value );
		return null === $new ? false : $new;
	}

	/** The length of a full result: 500, or for a failed or refused command the 480 WPVibe_CLI cuts its error to, after the prefix. */
	private static function result_limit( $value ) {
		return preg_match( '/\A(?:FAILED|REFUSED): /', (string) $value, $m ) ? 480 + strlen( $m[0] ) : 500;
	}

	/**
	 * redact() for a column log_execution() cuts to $limit by $length: the text can be cut off at the end of a full one.
	 * One an erase shortened is filled up again with tabs, which a page doesn't show, so the next erase still finds it full.
	 */
	private static function redact_cut( $value, $pattern, $cut_off, $limit, $length ) {
		if ( null === $value || $length( $value ) < $limit ) {
			return self::redact( $value, $pattern );
		}
		$text = false !== strpos( $value, self::REPLACEMENT ) ? rtrim( $value, "\t" ) : $value;
		$new  = self::redact( $text, $pattern );
		$new  = false === $new ? false : self::redact( $new, $cut_off );
		if ( false === $new || $new === $text ) {
			return false === $new ? false : $value;
		}
		// Ending in [removed], nothing cut off is left to find.
		$ends = self::REPLACEMENT === substr( $new, -strlen( self::REPLACEMENT ) );
		return $ends ? $new : $new . str_repeat( "\t", max( 0, $limit - $length( $new ) ) );
	}

	/** Rewrites only the strings that match, so the rest of the JSON keeps its exact bytes ({} and [], large numbers). */
	private static function redact_json( $json, $pattern ) {
		if ( null === $json || '' === $json ) {
			return $json;
		}
		$ok  = true;
		$new = preg_replace_callback(
			'/"(?:[^"\\\\]++|\\\\.)*+"/s',
			function ( $m ) use ( $pattern, &$ok ) {
				$value = json_decode( $m[0] );
				$clean = is_string( $value ) ? self::redact( $value, $pattern ) : false;
				if ( false === $clean ) {
					$ok = false;
					return $m[0];
				}
				return $clean === $value ? $m[0] : wp_json_encode( $clean );
			},
			$json
		);
		return $ok && null !== $new ? $new : false;
	}

	public static function handle_save() {
		$result = self::save_from_request( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in save_from_request().
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => (int) $data['status'], 'back_link' => true ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=vibe-ai-activity&erased=' . $result['changed'] . '&unchecked=' . $result['unchecked'] ) );
		exit;
	}

	public static function notice_html() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- two counts to show, nothing is changed.
		if ( ! isset( $_GET['erased'] ) ) {
			return '';
		}
		$changed   = absint( $_GET['erased'] );
		$unchecked = isset( $_GET['unchecked'] ) ? absint( $_GET['unchecked'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		/* translators: %d: number of log entries */
		$text = sprintf( _n( 'Removed from %d entry.', 'Removed from %d entries.', $changed, 'vibe-ai' ), $changed );
		if ( $unchecked ) {
			/* translators: %d: number of log entries */
			$text .= ' ' . sprintf( _n( '%d entry could not be checked or changed and may still contain it.', '%d entries could not be checked or changed and may still contain it.', $unchecked, 'vibe-ai' ), $unchecked );
		}
		return '<div class="notice ' . ( $unchecked ? 'notice-warning' : 'notice-success' ) . '"><p>' . esc_html( $text ) . '</p></div>';
	}

	public static function form_html() {
		ob_start();
		?>
		<h2><?php esc_html_e( 'Remove a person from the log', 'vibe-ai' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'For privacy requests. Type a name, email address or username exactly as the log shows it; upper and lower case don\'t matter. It is replaced with [removed] in every entry. A longer name, username or address that contains it is left alone. The entries stay, and the log records who did this and how many entries changed. This can\'t be undone. Run it once for each name, email address or username.', 'vibe-ai' ); ?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
			<?php wp_nonce_field( self::ACTION ); ?>
			<p>
				<input type="text" name="text" class="regular-text" minlength="2" required autocomplete="off" aria-label="<?php echo esc_attr( __( 'Name, email address or username to remove', 'vibe-ai' ) ); ?>" />
				<button type="submit" class="button"><?php esc_html_e( 'Remove from the log', 'vibe-ai' ); ?></button>
			</p>
		</form>
		<?php
		return (string) ob_get_clean();
	}
}

<?php
/**
 * Saves a post's current title and content as a revision before a WPVibe
 * request first changes them (#684). Core only revisions the NEW state, so the
 * first edit to a never-revised post had no way back. With revisions off for
 * the post, nothing is saved and the response says the change can't be undone.
 */

defined( 'ABSPATH' ) || exit;

class WPVibe_Revision_Guard {

	// Internal or file-backed types where a content revision restores nothing useful.
	const SKIP_TYPES = array( 'revision', 'attachment', 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'user_request' );

	/** @var array<int,true> posts already handled in this request. */
	private static $seen = array();

	/** @var array<int,true> posts this request changed while revisions are off for them. */
	private static $unrevisioned = array();

	public static function register() {
		add_action( 'pre_post_update', array( __CLASS__, 'on_pre_post_update' ), 1, 2 );
	}

	public static function reset() {
		self::$seen         = array();
		self::$unrevisioned = array();
	}

	/**
	 * @param int        $post_id Post being updated.
	 * @param array|null $data    Unslashed row about to be written; another plugin may fire the hook with the post ID alone (#2238).
	 */
	public static function on_pre_post_update( $post_id, $data = null ) {
		if ( ! WPVibe_Auth_Diagnostics::is_wpvibe_request() ) {
			return;
		}
		$post = get_post( (int) $post_id );
		if ( ! self::applies( $post ) || ! is_array( $data ) || isset( self::$seen[ (int) $post->ID ] ) ) {
			return;
		}
		foreach ( self::revision_fields( $post ) as $field ) {
			if ( array_key_exists( $field, $data ) && (string) $data[ $field ] !== (string) $post->$field ) {
				self::$seen[ (int) $post->ID ] = true;
				if ( wp_revisions_enabled( $post ) ) {
					// The row still holds the old state here; core skips this when the newest revision already matches it.
					wp_save_post_revision( (int) $post->ID );
				} else {
					self::$unrevisioned[ (int) $post->ID ] = true;
				}
				return;
			}
		}
	}

	/**
	 * The fields core revisions, as core's _wp_post_revision_fields() returns them (a function marked private, so
	 * not called here): title, content and excerpt, plus what plugins add through core's filter of the same name,
	 * minus the fields core protects.
	 *
	 * @param WP_Post $post
	 * @return string[] post field names.
	 */
	private static function revision_fields( $post ) {
		$fields = array( 'post_title' => 'Title', 'post_content' => 'Content', 'post_excerpt' => 'Excerpt' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's filter.
		$fields = apply_filters( '_wp_post_revision_fields', $fields, get_post( $post->ID, ARRAY_A ) );
		if ( ! is_array( $fields ) ) {
			return array();
		}
		// As core does after the filter: fields WordPress uses internally can never be revisioned.
		foreach ( array( 'ID', 'post_name', 'post_parent', 'post_date', 'post_date_gmt', 'post_status', 'post_type', 'comment_count', 'post_author' ) as $protect ) {
			unset( $fields[ $protect ] );
		}
		return array_keys( $fields );
	}

	/**
	 * A revision of $post as it is now, carrying copies of $meta_keys (#1489): a page builder's save keeps one before it
	 * overwrites a published layout, since core only revisions the new state. Null when revisions are off for the post or
	 * WordPress refused one. update_metadata, because update_post_meta on a revision writes to its parent.
	 */
	public static function snapshot( $post, array $meta_keys ) {
		$revision_id = wp_revisions_enabled( $post ) ? _wp_put_post_revision( $post ) : 0;
		if ( ! $revision_id || is_wp_error( $revision_id ) ) {
			return null;
		}
		foreach ( $meta_keys as $key ) {
			$value = get_post_meta( $post->ID, $key, true );
			if ( '' !== $value && array() !== $value ) {
				self::put_meta( (int) $revision_id, $key, $value );
			}
		}
		return (int) $revision_id;
	}

	/**
	 * Writes $value to $post_id's $key (a revision's too: update_post_meta would write a revision's parent), slashed by
	 * slash_deep and unslashed once by core.
	 */
	public static function put_meta( $post_id, $key, $value ) {
		$slashed = self::slash_deep( $value );
		// Core's update_metadata unslashes an object in place and, for a key not stored yet, hands it on to add_metadata,
		// which unslashes it again (#1293): add_metadata directly for a new key, so the value is unslashed exactly once.
		return metadata_exists( 'post', (int) $post_id, $key )
			? update_metadata( 'post', (int) $post_id, $key, $slashed )
			: add_metadata( 'post', (int) $post_id, $key, $slashed );
	}

	/**
	 * wp_slash() for a value update_metadata() will unslash, objects included: core's wp_slash leaves an object alone,
	 * but update_metadata unslashes into its properties, so a builder's stdClass layout lost every backslash (#1293).
	 * Arrays and strings come out as wp_slash gives them. Objects are copied, never changed in place.
	 */
	public static function slash_deep( $value ) {
		if ( is_string( $value ) ) {
			return addslashes( $value );
		}
		if ( is_array( $value ) ) {
			return array_map( array( __CLASS__, 'slash_deep' ), $value );
		}
		if ( is_object( $value ) ) {
			$copy = clone $value;
			foreach ( get_object_vars( $copy ) as $name => $prop ) {
				$copy->$name = self::slash_deep( $prop );
			}
			return $copy;
		}
		return $value;
	}

	/** For posts this request changed with revisions off: the change can't be undone from WordPress. '' when none. */
	public static function revisions_off_note( $post_ids ) {
		$lines = array();
		foreach ( (array) $post_ids as $post_id ) {
			if ( ! empty( self::$unrevisioned[ (int) $post_id ] ) ) {
				/* translators: %d: post ID */
				$lines[] = sprintf( __( 'Post %d has revisions turned off, so WordPress kept no copy of its previous title and content: this change cannot be undone from revision history. Tell the user.', 'vibe-ai' ), (int) $post_id );
			}
		}
		return implode( "\n", $lines );
	}

	private static function applies( $post ) {
		if ( ! is_object( $post ) || empty( $post->ID ) || ! isset( $post->post_type ) ) {
			return false;
		}
		if ( in_array( $post->post_type, self::SKIP_TYPES, true ) || 'auto-draft' === ( $post->post_status ?? '' ) ) {
			return false;
		}
		return ! WPVibe_Code_Snippet::is_code_post_type( $post->post_type );
	}
}

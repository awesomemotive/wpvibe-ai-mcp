<?php
/**
 * WP-CLI emulator: theme * handlers.
 *
 * Extracted from class-wpvibe-cli.php (mechanical split; no behavior change).
 */

defined( 'ABSPATH' ) || exit;

trait WPVibe_CLI_Theme {


	private function handle_theme_list( $positional, $flags ) {
		// Update availability mirrors handle_plugin_list: refresh from WP.org
		// only when the caller asks for update info or the cache is empty.
		// Theme update responses are arrays keyed by stylesheet (plugins: objects).
		$wants_updates = isset( $flags['update'] )
			|| ( ! empty( $flags['fields'] ) && preg_match( '/\bupdate(_version)?\b/', $flags['fields'] ) );
		$update_cache = get_site_transient( 'update_themes' );
		if ( $wants_updates || ! is_object( $update_cache ) || empty( $update_cache->checked ) ) {
			wp_update_themes();
			$update_cache = get_site_transient( 'update_themes' );
		}
		$responses = ( is_object( $update_cache ) && ! empty( $update_cache->response ) ) ? $update_cache->response : array();

		$themes      = wp_get_themes();
		$active_slug = get_stylesheet();
		$results     = array();
		foreach ( $themes as $slug => $theme ) {
			$status = ( $slug === $active_slug ) ? 'active' : 'inactive';
			if ( isset( $flags['status'] ) && $flags['status'] !== $status ) {
				continue;
			}
			$has_update = isset( $responses[ $slug ]['new_version'] );
			if ( isset( $flags['update'] ) && 'available' === $flags['update'] && ! $has_update ) {
				continue;
			}
			$results[] = array(
				'name'           => $theme->get( 'Name' ),
				'status'         => $status,
				'version'        => $theme->get( 'Version' ),
				'update'         => $has_update ? 'available' : 'none',
				'update_version' => $has_update ? $responses[ $slug ]['new_version'] : '',
				'slug'           => $slug,
			);
		}
		return $this->success_result( $this->filter_fields( $results, $flags ) );
	}


	private function handle_theme_status( $positional, $flags ) {
		if ( empty( $positional[0] ) ) {
			return $this->error_result( __( 'Theme slug required.', 'vibe-ai' ) );
		}
		$refused = $this->theme_path_refusal( $positional[0] );
		if ( null !== $refused ) {
			return $this->error_result( $refused );
		}
		$theme = wp_get_theme( $positional[0] );
		if ( ! $theme->exists() ) {
			/* translators: %s: theme slug */
			return $this->error_result( sprintf( __( 'Theme \'%s\' not found.', 'vibe-ai' ), $positional[0] ) );
		}
		return $this->success_result( array(
			'name'    => $theme->get( 'Name' ),
			'status'  => ( get_stylesheet() === $positional[0] ) ? 'active' : 'inactive',
			'version' => $theme->get( 'Version' ),
			'author'  => $theme->get( 'Author' ),
			'slug'    => $positional[0],
		) );
	}


	// ------------------------------------------------------------------
	// Write Handlers
	// ------------------------------------------------------------------

	/**
	 * WordPress's own rules for switching themes, which switch_theme() doesn't check (WordPress.org review 11-17, #1624):
	 * the switch_themes capability, and on multisite only a theme the network allows for this site.
	 *
	 * @param WP_Theme|null $theme The theme to switch to; null checks the capability alone.
	 * @param string        $slug  Its slug, for the message.
	 * @return array|null A refusal, or null when the switch may go ahead.
	 */
	private function theme_switch_refusal( $theme, $slug ) {
		if ( ! current_user_can( 'switch_themes' ) ) {
			return $this->error_result( __( 'You do not have permission to switch themes on this site.', 'vibe-ai' ) );
		}
		if ( $theme && is_multisite() && ! $theme->is_allowed() ) {
			/* translators: %s: theme slug */
			return $this->error_result( sprintf( __( 'Theme \'%s\' is not enabled for this site. On a multisite network, a network administrator enables it in Network Admin > Themes, or for this site in Network Admin > Sites > Edit > Themes.', 'vibe-ai' ), $slug ) );
		}
		return null;
	}

	private function handle_theme_activate( $positional, $flags ) {
		if ( empty( $positional[0] ) ) {
			return $this->error_result( __( 'Theme slug required.', 'vibe-ai' ) );
		}
		$refused = $this->draft_activation_refusal( $positional[0] );
		if ( $refused ) {
			return $refused;
		}
		$refused = $this->theme_path_refusal( $positional[0] );
		if ( null !== $refused ) {
			return $this->error_result( $refused );
		}
		$theme = wp_get_theme( $positional[0] );
		if ( ! $theme->exists() ) {
			/* translators: %s: theme slug */
			return $this->error_result( sprintf( __( 'Theme \'%s\' not found.', 'vibe-ai' ), $positional[0] ) );
		}
		$refused = $this->theme_switch_refusal( $theme, $positional[0] );
		if ( $refused ) {
			return $refused;
		}
		switch_theme( $positional[0] );

		// switch_theme() is void; verify by reading back the active stylesheet.
		// Theme requirement validation (WP version, PHP version, parent theme) can
		// silently no-op the switch on some WP versions.
		if ( get_stylesheet() !== $positional[0] ) {
			return $this->error_result(
				sprintf(
					/* translators: 1: requested theme slug, 2: actual active theme */
					__( 'switch_theme(\'%1$s\') did not take effect. Active stylesheet is still \'%2$s\'. The theme may not meet WP/PHP version requirements, may be missing a parent theme, or may have been rejected by the theme validator.', 'vibe-ai' ),
					$positional[0],
					get_stylesheet()
				)
			);
		}

		WPVibe_Change_Tracker::mark( array(
			'summary'      => "Theme activated: {$positional[0]}",
			'action_label' => 'View Site',
			'url'          => home_url( '/' ),
			'admin_url'    => home_url( '/' ),
		) );
		/* translators: %s: theme name */
		return $this->success_result( array( 'message' => sprintf( __( 'Switched to theme \'%s\'.', 'vibe-ai' ), $theme->get( 'Name' ) ) ) );
	}


	/** A draft is a working copy: once active, every draft operation refuses it and the site loses its compiled CSS. */
	private function draft_activation_refusal( $slug ) {
		$bare  = strtolower( rtrim( trim( (string) $slug ), '/\\' ) );
		$draft = (string) get_option( 'wpvibe_draft_theme', '' );
		$is_registered = '' !== $draft && strtolower( $draft ) === $bare;
		if ( ! $is_registered && '-wpvibe-draft' !== substr( $bare, -13 ) ) {
			return null;
		}
		$source = $is_registered ? (string) get_option( 'wpvibe_draft_source', '' ) : '';
		if ( '' === $source ) {
			$source = substr( rtrim( trim( (string) $slug ), '/\\' ), 0, -13 );
		}
		return $this->error_result(
			sprintf(
				/* translators: 1: draft theme folder, 2: theme the draft belongs to */
				__( '\'%1$s\' is the WPVibe draft of \'%2$s\', a working copy rather than a theme, so it cannot be activated: an active draft is served without its compiled CSS and blocks every draft operation. Nothing was changed. To show the draft, use get_preview_url; to put it live, use publish_draft_theme once the user has previewed it and said to publish.', 'vibe-ai' ),
				$slug,
				$source
			)
		);
	}


	private function handle_theme_get( $positional, $flags ) {
		if ( empty( $positional[0] ) ) {
			return $this->error_result( __( 'Theme slug required. Usage: theme get <slug>', 'vibe-ai' ) );
		}
		$refused = $this->theme_path_refusal( $positional[0] );
		if ( null !== $refused ) {
			return $this->error_result( $refused );
		}
		$theme = wp_get_theme( $positional[0] );
		if ( ! $theme->exists() ) {
			/* translators: %s: theme slug */
			return $this->error_result( sprintf( __( 'Theme \'%s\' not found.', 'vibe-ai' ), $positional[0] ) );
		}
		$parent = $theme->parent();
		$data   = array(
			'name'           => $theme->get( 'Name' ),
			'version'        => $theme->get( 'Version' ),
			'status'         => ( get_stylesheet() === $positional[0] ) ? 'active' : 'inactive',
			'parent_theme'   => $parent ? $parent->get( 'Name' ) : '',
			'template'       => $theme->get_template(),
			'stylesheet'     => $theme->get_stylesheet(),
			'template_dir'   => $theme->get_template_directory(),
			'stylesheet_dir' => $theme->get_stylesheet_directory(),
			'description'    => $theme->get( 'Description' ),
			'author'         => wp_strip_all_tags( $theme->get( 'Author' ) ),
			'tags'           => (array) $theme->get( 'Tags' ),
		);
		return $this->success_result( $this->filter_fields( array( $data ), $flags )[0] ?? $data );
	}


	/** Undo a draft publish: the theme's backup archive goes back in place (WordPress.org review 11-17, #1624). */
	private function handle_theme_restore_backup( $positional, $flags ) {
		$slug   = (string) ( $positional[0] ?? '' );
		$result = WPVibe_Draft_Lock::run( function () use ( $slug ) {
			return WPVibe_Theme_Backup::restore( $slug );
		} );
		if ( is_wp_error( $result ) ) {
			return $this->error_result( $result->get_error_message() );
		}
		return $this->success_result( array( 'message' => $result ) );
	}

	private function handle_theme_install( $positional, $flags, $confirm_write = false ) {
		if ( empty( $positional[0] ) ) {
			return $this->error_result( __( 'Theme slug required.', 'vibe-ai' ) );
		}
		$slug = sanitize_key( $positional[0] );
		// install --activate is approval-gated in classify_destructive() (#2061): the approval page already showed what it
		// installs, so an approved run goes ahead without a second confirmation round-trip, as plugin install does.
		$confirm_write = $confirm_write || $this->skip_destructive;
		// --activate also switches themes, so it needs switch_themes before anything is downloaded.
		$refused = empty( $flags['activate'] ) ? null : $this->theme_switch_refusal( null, $slug );
		if ( $refused ) {
			return $refused;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';

		$api = themes_api( 'theme_information', array( 'slug' => $slug, 'fields' => array( 'sections' => false ) ) );
		if ( is_wp_error( $api ) ) {
			return $this->error_result( $api->get_error_message() );
		}

		// themes_api ignores a version argument and always describes the latest
		// release, so a pinned version must rewrite the download URL to the
		// versioned zip and verify it exists (WP-CLI's alter_api_response).
		// Mirrors handle_plugin_install; without it --version installs latest.
		$requested = ! empty( $flags['version'] ) ? trim( (string) $flags['version'] ) : '';
		if ( 'dev' === $requested || 'trunk' === $requested ) {
			return $this->error_result( __( 'Installing development/trunk builds is not emulated; name a released version, e.g. --version=1.2.3.', 'vibe-ai' ) );
		}
		// The version is interpolated into the download URL path; a slash or query
		// char would address a different file on downloads.wordpress.org.
		if ( '' !== $requested && ! preg_match( '/^[A-Za-z0-9._-]+$/', $requested ) ) {
			return $this->error_result( sprintf(
				/* translators: %s: the rejected version string */
				__( '"%s" is not a valid theme version string.', 'vibe-ai' ),
				$requested
			) );
		}
		if ( '' !== $requested && $requested !== $api->version ) {
			$base = str_replace( $api->slug . '.' . $api->version . '.zip', '', $api->download_link );
			if ( $base === $api->download_link ) {
				$base = 'https://downloads.wordpress.org/theme/';
			}
			$versioned_link = $base . $api->slug . '.' . $requested . '.zip';
			$head           = wp_remote_head( $versioned_link, array( 'timeout' => 10, 'redirection' => 3 ) );
			$head_code      = is_wp_error( $head ) ? 0 : (int) wp_remote_retrieve_response_code( $head );
			if ( 200 !== $head_code ) {
				return $this->error_result( sprintf(
					/* translators: 1: requested version, 2: HTTP status or transport error */
					__( "Can't find the requested theme's version %1\$s in the WordPress.org theme repository (%2\$s). Available versions are listed on the theme's page under Previous Versions.", 'vibe-ai' ),
					$requested,
					is_wp_error( $head ) ? $head->get_error_message() : 'HTTP ' . $head_code
				) );
			}
			$api->download_link = $versioned_link;
			$api->version       = $requested;
		}

		if ( ! $confirm_write ) {
			return array(
				'exit_code'             => 0,
				'stdout'                => wp_json_encode( array(
					'name'          => $api->name,
					'slug'          => $api->slug,
					'version'       => $api->version,
					'requires'      => $api->requires ?? '',
					'requires_php'  => $api->requires_php ?? '',
					'rating'        => $api->rating ?? 0,
					'download_link' => $api->download_link,
				), JSON_PRETTY_PRINT ),
				'stderr'                => '',
				'requires_confirmation' => true,
				'message'               => sprintf(
					/* translators: 1: theme name, 2: theme version */
					__( 'Ready to install %1$s v%2$s. Call again with confirm_write=true to proceed.', 'vibe-ai' ),
					$api->name,
					$api->version
				),
			);
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		global $wpdb;
		if ( empty( $wpdb->dbname ) ) {
			// SQLite-integration sites (Studio, Playground) leave dbname empty.
			$wpdb->dbname = 'wordpress';
		}

		$skin     = new Automatic_Upgrader_Skin();
		$upgrader = new Theme_Upgrader( $skin );
		try {
			$result = $upgrader->install( $api->download_link );
		} catch ( \Throwable $e ) {
			$skin_messages = $skin->get_upgrade_messages();
			return $this->error_result(
				sprintf(
					/* translators: 1: theme name, 2: error message, 3: upgrader messages */
					__( 'Install of %1$s threw a fatal error: %2$s%3$s', 'vibe-ai' ),
					$api->name,
					$e->getMessage(),
					$skin_messages ? ' Upgrader log: ' . implode( ' / ', $skin_messages ) : ''
				)
			);
		}
		if ( is_wp_error( $result ) ) {
			return $this->error_result( $result->get_error_message() );
		}
		if ( ! $result ) {
			$messages = $skin->get_upgrade_messages();
			return $this->error_result( __( 'Install failed.', 'vibe-ai' ) . ( $messages ? ' Upgrader log: ' . implode( ' / ', $messages ) : '' ) );
		}

		$activated = false;
		if ( ! empty( $flags['activate'] ) ) {
			$theme      = $upgrader->theme_info();
			$stylesheet = $theme ? $theme->get_stylesheet() : $slug;
			$refused    = $this->theme_switch_refusal( $theme ? $theme : wp_get_theme( $stylesheet ), $stylesheet );
			if ( $refused ) {
				/* translators: 1: theme name, 2: why it was not activated */
				$refused['stderr'] = sprintf( __( 'Installed %1$s, but did not activate it: %2$s', 'vibe-ai' ), $api->name, $refused['stderr'] );
				return $refused;
			}
			switch_theme( $stylesheet );
			$activated = ( get_stylesheet() === $stylesheet );
			if ( ! $activated ) {
				return $this->error_result(
					sprintf(
						/* translators: 1: theme name, 2: theme version */
						__( 'Installed %1$s v%2$s, but activation did not take effect. The theme may not meet WP/PHP requirements. Activate it manually or run `theme activate`.', 'vibe-ai' ),
						$api->name,
						$api->version
					)
				);
			}
		}

		WPVibe_Change_Tracker::mark( array(
			'summary'      => "Theme installed: {$slug}" . ( $activated ? ' (activated)' : '' ),
			'action_label' => 'Manage Themes',
			'admin_url'    => admin_url( 'themes.php' ),
		) );

		/* translators: 1: theme name, 2: theme version */
		$msg = sprintf( __( 'Installed %1$s v%2$s.', 'vibe-ai' ), $api->name, $api->version );
		if ( $activated ) {
			$msg .= ' ' . __( 'Theme activated.', 'vibe-ai' );
		}
		return $this->success_result( array( 'message' => $msg ) );
	}


	private function handle_theme_update( $positional, $flags, $confirm_write = false ) {
		$update_all = ! empty( $flags['all'] );
		$dry_run    = ! empty( $flags['dry_run'] );

		if ( empty( $positional ) && ! $update_all ) {
			return $this->error_result( __( 'Theme slug required. Usage: theme update <slug>... | --all [--exclude=<slugs>] [--dry-run]', 'vibe-ai' ) );
		}

		$reject = $this->reject_unknown_flags( 'theme update', $flags, array( 'all', 'exclude', 'dry_run', 'expect_version' ), array(
			'version' => __( 'Version pinning on update is not emulated; this always installs the latest available version. To roll a theme back to a specific version, upload that version from wp-admin > Appearance > Themes instead.', 'vibe-ai' ),
			'minor'   => __( 'Constraining to minor releases is not emulated; this always installs the latest available version.', 'vibe-ai' ),
			'patch'   => __( 'Constraining to patch releases is not emulated; this always installs the latest available version.', 'vibe-ai' ),
		) );
		if ( $reject ) {
			return $reject;
		}

		$expect_version = '';
		if ( isset( $flags['expect_version'] ) ) {
			if ( true === $flags['expect_version'] || '' === trim( (string) $flags['expect_version'] ) ) {
				return $this->error_result( __( '--expect-version requires a value, e.g. --expect-version=1.2.3.', 'vibe-ai' ) );
			}
			if ( $update_all || count( $positional ) > 1 ) {
				return $this->error_result( __( '--expect-version applies to exactly one theme; run one update per slug.', 'vibe-ai' ) );
			}
			$expect_version = trim( (string) $flags['expect_version'] );
		}

		wp_update_themes();
		$update_data = get_site_transient( 'update_themes' );
		// Theme update entries are arrays keyed by stylesheet (plugins: objects).
		$available = ( is_object( $update_data ) && ! empty( $update_data->response ) ) ? $update_data->response : array();

		$themes  = wp_get_themes();
		$single  = ! $update_all && 1 === count( $positional );
		$targets = array();
		$skipped = array();

		if ( $update_all ) {
			$exclude = array_filter( array_map( 'trim', explode( ',', (string) ( $flags['exclude'] ?? '' ) ) ) );
			foreach ( $available as $slug => $update ) {
				if ( ! isset( $themes[ $slug ] ) ) {
					continue;
				}
				if ( in_array( $slug, $exclude, true ) ) {
					$skipped[] = array( 'name' => $slug, 'status' => 'skipped', 'reason' => 'excluded' );
					continue;
				}
				$targets[ $slug ] = (array) $update;
			}
		} else {
			foreach ( $positional as $slug ) {
				$theme = wp_get_theme( $slug );
				if ( null !== $this->theme_slug_refusal( $slug ) || ! $theme->exists() ) {
					$skipped[] = array( 'name' => $slug, 'status' => 'error', 'reason' => 'not found' );
				} elseif ( ! isset( $available[ $slug ] ) ) {
					$skipped[] = array( 'name' => $slug, 'status' => 'skipped', 'reason' => 'no update available' );
				} else {
					$targets[ $slug ] = (array) $available[ $slug ];
				}
			}
			if ( $single && empty( $targets ) ) {
				$only = $skipped[0] ?? array();
				if ( 'not found' === ( $only['reason'] ?? '' ) ) {
					/* translators: %s: theme slug */
					return $this->error_result( sprintf( __( 'Theme \'%s\' not found.', 'vibe-ai' ), $positional[0] ) );
				}
				return $this->error_result( __( 'No update available for this theme.', 'vibe-ai' ) );
			}
		}

		if ( $single && '' !== $expect_version ) {
			$slug    = array_keys( $targets )[0];
			$offered = (string) ( $targets[ $slug ]['new_version'] ?? '' );
			if ( $offered !== $expect_version ) {
				return $this->error_result( sprintf(
					/* translators: 1: theme slug, 2: expected version, 3: offered version */
					__( 'Refused: expected to install %1$s %2$s but the available update is %3$s. Re-check with `theme list --update=available` and re-issue with the version you mean to approve.', 'vibe-ai' ),
					$slug,
					$expect_version,
					$offered
				) );
			}
		}

		$preview = array();
		foreach ( $targets as $slug => $update ) {
			$preview[] = array(
				'name'            => $themes[ $slug ]->get( 'Name' ),
				'current_version' => $themes[ $slug ]->get( 'Version' ),
				'new_version'     => (string) ( $update['new_version'] ?? '' ),
				'slug'            => $slug,
			);
		}

		if ( $dry_run ) {
			return $this->success_result( array( 'dry_run' => true, 'updates_available' => $preview, 'skipped' => $skipped ) );
		}

		if ( empty( $targets ) ) {
			return $this->success_result( array( 'message' => __( 'No theme updates available.', 'vibe-ai' ), 'skipped' => $skipped ) );
		}

		// Phase 1: Return info and require confirmation.
		if ( ! $confirm_write ) {
			if ( $single ) {
				return array(
					'exit_code'             => 0,
					'stdout'                => wp_json_encode( $preview[0], JSON_PRETTY_PRINT ),
					'stderr'                => '',
					'requires_confirmation' => true,
					'message'               => sprintf(
						/* translators: 1: theme name, 2: current version, 3: new version */
						__( 'Ready to update %1$s from %2$s to %3$s. Call again with confirm_write=true to proceed.', 'vibe-ai' ),
						$preview[0]['name'],
						$preview[0]['current_version'],
						$preview[0]['new_version']
					),
				);
			}
			return array(
				'exit_code'             => 0,
				'stdout'                => wp_json_encode( array( 'updates' => $preview, 'skipped' => $skipped ), JSON_PRETTY_PRINT ),
				'stderr'                => '',
				'requires_confirmation' => true,
				'message'               => sprintf(
					/* translators: 1: number of themes, 2: comma-separated theme names */
					__( 'Ready to update %1$d themes: %2$s. Call again with confirm_write=true to proceed.', 'vibe-ai' ),
					count( $preview ),
					implode( ', ', array_column( $preview, 'name' ) )
				),
			);
		}

		// Phase 2: bulk_upgrade for single AND bulk (one code path; the active
		// theme survives, matching the plugin handler's precedent).
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$skin     = new Automatic_Upgrader_Skin();
		$upgrader = new Theme_Upgrader( $skin );
		$bulk     = $upgrader->bulk_upgrade( array_keys( $targets ) );

		$results = array();
		$updated = array();
		foreach ( $targets as $slug => $update ) {
			$row = array(
				'name'        => $themes[ $slug ]->get( 'Name' ),
				'old_version' => $themes[ $slug ]->get( 'Version' ),
				'new_version' => (string) ( $update['new_version'] ?? '' ),
			);
			$result = is_array( $bulk ) && isset( $bulk[ $slug ] ) ? $bulk[ $slug ] : null;
			if ( is_wp_error( $result ) ) {
				$row['status'] = 'error: ' . $result->get_error_message();
			} elseif ( empty( $result ) ) {
				$row['status'] = 'error: update failed';
			} else {
				$row['status'] = 'updated';
				$updated[]     = $slug;
			}
			$results[] = $row;
		}

		if ( $updated ) {
			WPVibe_Change_Tracker::mark( array(
				'summary'      => 'Themes updated: ' . implode( ', ', $updated ),
				'action_label' => 'Manage Themes',
				'admin_url'    => admin_url( 'themes.php' ),
			) );
		}

		if ( $single ) {
			$only = $results[0];
			if ( 'updated' !== $only['status'] ) {
				$messages = $skin->get_upgrade_messages();
				return $this->error_result( __( 'Update failed.', 'vibe-ai' ) . ( $messages ? ' Upgrader log: ' . implode( ' / ', $messages ) : '' ) );
			}
			return $this->success_result( array(
				/* translators: 1: theme name, 2: new version */
				'message' => sprintf( __( 'Updated %1$s to v%2$s.', 'vibe-ai' ), $only['name'], $only['new_version'] ),
			) );
		}

		$payload = array(
			/* translators: 1: updated count, 2: total count */
			'message' => sprintf( __( 'Updated %1$d of %2$d themes.', 'vibe-ai' ), count( $updated ), count( $targets ) ),
			'results' => $results,
		);
		if ( $skipped ) {
			$payload['skipped'] = $skipped;
		}
		if ( count( $updated ) === count( $targets ) ) {
			return $this->success_result( $payload );
		}
		return array(
			'exit_code' => 1,
			'stdout'    => wp_json_encode( $payload, JSON_PRETTY_PRINT ),
			'stderr'    => __( 'Some theme updates failed.', 'vibe-ai' ),
		);
	}


	/** The registered draft is removed with its record by delete_draft_theme; deleting only the folder strands the record (#871). */
	private function draft_delete_refusal( $slug ) {
		$draft = (string) get_option( 'wpvibe_draft_theme', '' );
		if ( '' === $draft ) {
			return null;
		}
		$named = strtolower( $draft ) === strtolower( rtrim( trim( (string) $slug ), '/\\' ) );
		// A path spelling (./x, x/., ../themes/x) reaches the same folder through delete_theme().
		$folder = realpath( rtrim( get_theme_root( $draft ), '/\\' ) . '/' . $draft );
		if ( ! $named && ( false === $folder || realpath( rtrim( get_theme_root(), '/\\' ) . '/' . trim( (string) $slug ) ) !== $folder ) ) {
			return null;
		}
		return sprintf(
			/* translators: 1: draft theme folder, 2: theme the draft belongs to */
			__( '\'%1$s\' is the WPVibe draft of \'%2$s\', so it is not deleted here: deleting the folder alone leaves WPVibe pointing at a draft that no longer exists. Nothing was changed. To discard the draft and its unpublished edits, use delete_draft_theme.', 'vibe-ai' ),
			$draft,
			(string) get_option( 'wpvibe_draft_source', '' ) ?: substr( $draft, 0, -13 )
		);
	}

	/** A theme slug is a folder name in the themes folder; a path (../x, ./x, a/b) reaches other folders through delete_theme() (#1394). */
	private function theme_slug_refusal( $slug ) {
		if ( WPVibe_Draft_Lock::valid_slug( $slug ) ) {
			return null;
		}
		/* translators: %s: the slug as given */
		return sprintf( __( '\'%s\' is not a theme folder name (it contains a slash, a backslash, or is . or ..), so it is refused. Nothing was changed. Use the folder name theme list shows.', 'vibe-ai' ), (string) $slug );
	}

	/** Like theme_slug_refusal(), but WordPress also lists themes one folder down (collection/theme), and those stay usable. */
	private function theme_path_refusal( $slug ) {
		$refusal = $this->theme_slug_refusal( $slug );
		if ( null === $refusal ) {
			return null;
		}
		$parts  = explode( '/', (string) $slug );
		$listed = 2 === count( $parts ) && WPVibe_Draft_Lock::valid_slug( $parts[0] ) && WPVibe_Draft_Lock::valid_slug( $parts[1] )
			&& array_key_exists( $slug, wp_get_themes( array( 'errors' => null ) ) );
		return $listed ? null : $refusal;
	}

	/** On a case-insensitive disk another spelling finds the live theme, and deleting a symlinked folder empties what it points to. */
	private function theme_folder_refusal( $slug ) {
		// delete_theme() always works in the default themes folder.
		$root = rtrim( get_theme_root(), '/\\' );
		if ( is_link( $root . '/' . $slug ) ) {
			/* translators: %s: theme slug */
			return sprintf( __( '\'%s\' is a symbolic link, so it is refused: deleting it could remove the files of the folder it points to. Nothing was changed. Removing the link in the host\'s file manager or over SFTP leaves its target untouched.', 'vibe-ai' ), $slug );
		}
		$names = is_dir( $root ) ? scandir( $root ) : array( $slug );
		if ( ! is_array( $names ) || ! in_array( $slug, $names, true ) ) {
			/* translators: %s: the slug as given */
			return sprintf( __( '\'%s\' is not the exact folder name of an installed theme, so it is refused. Nothing was changed. Use the slug exactly as theme list shows it.', 'vibe-ai' ), $slug );
		}
		$link = $this->theme_folder_link( $root . '/' . $slug );
		if ( null === $link ) {
			return null;
		}
		/* translators: 1: theme slug, 2: the link's path inside the theme folder */
		return sprintf( __( '\'%1$s\' holds a symbolic link (%2$s), so it is refused: deleting the theme would remove the files the link points to. Nothing was changed. Removing the link in the host\'s file manager or over SFTP leaves its target untouched.', 'vibe-ai' ), $slug, $link );
	}

	/** The first symbolic link inside $dir, relative to it, found without following any: delete_theme() deletes through one. */
	private function theme_folder_link( $dir, $rel = '' ) {
		$names = scandir( $dir . $rel );
		foreach ( is_array( $names ) ? $names : array() as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$path = $rel . '/' . $name;
			if ( is_link( $dir . $path ) ) {
				return ltrim( $path, '/' );
			}
			$found = is_dir( $dir . $path ) ? $this->theme_folder_link( $dir, $path ) : null;
			if ( null !== $found ) {
				return $found;
			}
		}
		return null;
	}

	/** Whether $slug's folder is the $active theme's, or holds it, however either is spelled or linked. */
	private function theme_folder_is( $slug, $active ) {
		if ( $slug === $active ) {
			return true;
		}
		$folder = rtrim( get_theme_root(), '/\\' ) . '/' . $slug;
		$live   = rtrim( get_theme_root( $active ), '/\\' ) . '/' . $active;
		if ( ! file_exists( $folder ) || ! file_exists( $live ) ) {
			return false;
		}
		$a    = stat( $folder );
		$b    = stat( $live );
		$same = $a['ino'] && $b['ino']
			? $a['ino'] === $b['ino'] && $a['dev'] === $b['dev']
			: 0 === strcasecmp( (string) realpath( $folder ), (string) realpath( $live ) );
		if ( $same ) {
			return true;
		}
		// A folder holding the live theme (collection/nested, or the target of a live symlink) deletes it too. Case-blind, so it fails safe.
		$outer = realpath( $folder ) . DIRECTORY_SEPARATOR;
		return 0 === strncasecmp( (string) realpath( $live ), $outer, strlen( $outer ) );
	}

	private function handle_theme_delete( $positional, $flags ) {
		if ( empty( $positional[0] ) ) {
			return $this->error_result( __( 'Theme slug required. Usage: theme delete <slug> [<slug>...]', 'vibe-ai' ) );
		}

		require_once ABSPATH . 'wp-admin/includes/theme.php';

		$results = array();
		$ok      = 0;
		foreach ( $positional as $slug ) {
			$draft_refusal = $this->draft_delete_refusal( $slug );
			if ( null !== $draft_refusal ) {
				$results[] = array( 'target' => $slug, 'status' => 'error', 'error' => $draft_refusal );
				continue;
			}
			$slug_refusal = $this->theme_slug_refusal( $slug );
			if ( null !== $slug_refusal ) {
				$results[] = array( 'target' => $slug, 'status' => 'error', 'error' => $slug_refusal );
				continue;
			}
			$theme = wp_get_theme( $slug );
			if ( ! $theme->exists() ) {
				$results[] = array( 'target' => $slug, 'status' => 'error', 'error' => 'not found' );
				continue;
			}
			$folder_refusal = $this->theme_folder_refusal( $slug );
			if ( null !== $folder_refusal ) {
				$results[] = array( 'target' => $slug, 'status' => 'error', 'error' => $folder_refusal );
				continue;
			}
			if ( $this->theme_folder_is( $slug, get_stylesheet() ) ) {
				$results[] = array( 'target' => $slug, 'status' => 'error', 'error' => __( 'cannot delete the active theme', 'vibe-ai' ) );
				continue;
			}
			if ( $this->theme_folder_is( $slug, get_template() ) ) {
				$results[] = array( 'target' => $slug, 'status' => 'error', 'error' => __( 'cannot delete the parent of the active child theme', 'vibe-ai' ) );
				continue;
			}
			$result = delete_theme( $slug );
			if ( is_wp_error( $result ) ) {
				$results[] = array( 'target' => $slug, 'status' => 'error', 'error' => $result->get_error_message() );
				continue;
			}
			if ( false === $result ) {
				$results[] = array( 'target' => $slug, 'status' => 'error', 'error' => 'filesystem error' );
				continue;
			}
			$ok++;
			$results[] = array( 'target' => $slug, 'status' => 'deleted' );
		}

		WPVibe_Change_Tracker::mark( array(
			'summary'      => count( $positional ) > 1 ? "Themes deleted: {$ok}/" . count( $positional ) : "Theme deleted: {$positional[0]}",
			'action_label' => 'Manage Themes',
			'admin_url'    => admin_url( 'themes.php' ),
		) );

		if ( 1 === count( $positional ) ) {
			$only = $results[0];
			if ( 'error' === $only['status'] ) {
				/* translators: 1: theme slug, 2: error message */
				return $this->error_result( sprintf( __( 'Theme \'%1$s\': %2$s', 'vibe-ai' ), $only['target'], $only['error'] ) );
			}
			/* translators: %s: theme slug */
			return $this->success_result( array( 'message' => sprintf( __( 'Theme \'%s\' deleted.', 'vibe-ai' ), $positional[0] ) ) );
		}

		return $this->success_result( array(
			/* translators: 1: success count, 2: total */
			'message'   => sprintf( __( 'Deleted %1$d of %2$d themes.', 'vibe-ai' ), $ok, count( $positional ) ),
			'succeeded' => $ok,
			'total'     => count( $positional ),
			'results'   => $results,
		) );
	}


	private function handle_theme_mod_list( $positional, $flags ) {
		$mods    = get_theme_mods();
		$results = array();
		// A theme with no mods returns false, which (array) would turn into one bogus row.
		foreach ( is_array( $mods ) ? $mods : array() as $key => $value ) {
			$value     = self::mask_secrets( (string) $key, $value ); // As option get masks theme_mods_*.
			$results[] = array(
				'key'   => (string) $key,
				'value' => is_scalar( $value ) ? (string) $value : wp_json_encode( $value ),
			);
		}
		return $this->success_result( $results );
	}


	private function handle_theme_mod_get( $positional, $flags ) {
		$reject = $this->reject_unknown_flags( 'theme mod get', $flags, array( 'all', 'field', 'format' ) );
		if ( ! $reject ) {
			$reject = $this->reject_unsupported_format( 'theme mod get', $flags );
		}
		if ( $reject ) {
			return $reject;
		}
		if ( empty( $flags['all'] ) && empty( $positional ) ) {
			return $this->error_result( __( 'You must specify at least one mod or use --all.', 'vibe-ai' ) );
		}
		$rows = array();
		if ( ! empty( $flags['all'] ) ) {
			$mods = get_theme_mods();
			foreach ( is_array( $mods ) ? $mods : array() as $key => $value ) {
				$rows[] = array( 'key' => (string) $key, 'value' => self::mask_secrets( (string) $key, $value ) );
			}
		} else {
			foreach ( $positional as $mod ) {
				$rows[] = array( 'key' => (string) $mod, 'value' => self::mask_secrets( (string) $mod, get_theme_mod( (string) $mod, null ) ) );
			}
		}
		if ( isset( $flags['field'] ) ) {
			$field = (string) $flags['field'];
			if ( ! in_array( $field, array( 'key', 'value' ), true ) ) {
				/* translators: %s: field name */
				return $this->error_result( sprintf( __( 'Invalid field: %s. Supported fields: key, value.', 'vibe-ai' ), $field ) );
			}
			return $this->success_result( array_column( $rows, $field ) );
		}
		return $this->success_result( $this->format_rows( $rows, $flags, 'key' ) );
	}


	private function handle_theme_mod_set( $positional, $flags ) {
		$reject = $this->reject_unknown_flags( 'theme mod set', $flags, array() );
		if ( $reject ) {
			return $reject;
		}
		$mod = isset( $positional[0] ) ? (string) $positional[0] : '';
		if ( '' === $mod || ! isset( $positional[1] ) ) {
			return $this->error_result( __( 'Usage: theme mod set <mod> <value>', 'vibe-ai' ) );
		}
		if ( in_array( $mod, self::THEME_MOD_OPTION_KEYS, true ) ) {
			// set_theme_mod() on these writes where nothing reads: exit-0 no-op.
			/* translators: 1: key name, 2: key name */
			return $this->error_result( sprintf( __( '"%1$s" is a core option, not a theme mod; setting it as a theme mod would report success while changing nothing. Use `option update %2$s <value>` instead.', 'vibe-ai' ), $mod, $mod ) );
		}
		if ( ! in_array( $mod, self::THEME_MOD_SET_ALLOWED, true ) ) {
			/* translators: 1: theme mod name, 2: allowed mod names */
			return $this->error_result( sprintf( __( 'theme mod "%1$s" cannot be set via AI. Only scalar, non-markup mods are allowed: %2$s. Theme mods that hold HTML or scripts (header/footer code, custom HTML) must go through the code_snippet tool, which routes code through the approval panel; other options can be changed in the WordPress Customizer.', 'vibe-ai' ), $mod, implode( ', ', self::THEME_MOD_SET_ALLOWED ) ) );
		}
		$clean = $this->sanitize_theme_mod_value( $mod, (string) $positional[1] );
		if ( null === $clean ) {
			// Coercing bad input into a plausible value ("blank" -> "ba") is a
			// stored wrong-success the AI cannot detect; refuse instead.
			/* translators: 1: theme mod name, 2: expected format */
			return $this->error_result( sprintf( __( 'Invalid value for theme mod "%1$s". Expected %2$s.', 'vibe-ai' ), $mod, $this->theme_mod_expected_format( $mod ) ) );
		}
		set_theme_mod( $mod, $clean );
		WPVibe_Change_Tracker::mark( array(
			'summary'      => "Theme mod set: {$mod}",
			'action_label' => 'Refresh',
		) );
		return $this->success_result( array(
			/* translators: 1: theme mod name, 2: stored value */
			'message' => sprintf( __( 'Theme mod %1$s set to %2$s.', 'vibe-ai' ), $mod, (string) $clean ),
		) );
	}


	/** Validate a safelisted theme mod to its expected scalar shape; null = refuse. */
	private function sanitize_theme_mod_value( $mod, $value ) {
		$value = (string) $value;
		switch ( $mod ) {
			case 'custom_logo':
			case 'custom_css_post_id':
				return ctype_digit( $value ) ? (int) $value : null;
			case 'header_textcolor':
				// 'blank' is core's sentinel for hiding header text (display_header_text()).
				if ( 'blank' === $value ) {
					return 'blank';
				}
				// Fall through to hex validation.
			case 'background_color':
				return preg_match( '/^#?([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $value ) ? ltrim( $value, '#' ) : null;
			case 'background_image':
			case 'header_image':
				$url = esc_url_raw( $value );
				return '' !== $url ? $url : null;
			default:
				return sanitize_text_field( $value );
		}
	}


	/** Human-readable expected format per safelisted mod, for the refusal text. */
	private function theme_mod_expected_format( $mod ) {
		switch ( $mod ) {
			case 'custom_logo':
			case 'custom_css_post_id':
				return __( 'a numeric attachment/post ID', 'vibe-ai' );
			case 'header_textcolor':
				return __( 'a 3- or 6-digit hex color (with or without #), or "blank" to hide header text', 'vibe-ai' );
			case 'background_color':
				return __( 'a 3- or 6-digit hex color, with or without #', 'vibe-ai' );
			case 'background_image':
			case 'header_image':
				return __( 'a valid http(s) URL', 'vibe-ai' );
			default:
				return __( 'a plain scalar value', 'vibe-ai' );
		}
	}

}

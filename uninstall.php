<?php
/**
 * Uninstall handler for HandL AI Connector Access Control.
 *
 * Default is Keep (leave data for reinstall). Purge is opt-in via
 * `wp handl-aicac uninstall set purge`. That is an intentional change from
 * earlier releases, which always deleted plugin options on uninstall.
 *
 * @package HandL_AICAC
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) && ! defined( 'HANDL_AICAC_UNINSTALL_HELPERS' ) ) {
	exit;
}

/**
 * Per-site option storing keep vs purge.
 */
function handl_aicac_uninstall_option_key(): string {
	return 'handl_aicac_uninstall_policy';
}

/**
 * @return 'keep'|'purge'
 */
function handl_aicac_uninstall_policy(): string {
	$key = handl_aicac_uninstall_option_key();
	$raw = function_exists( 'get_option' ) ? get_option( $key, 'keep' ) : 'keep';
	return ( 'purge' === $raw ) ? 'purge' : 'keep';
}

/**
 * Cron hooks this plugin schedules. Cleared only on purge.
 *
 * @return list<string>
 */
function handl_aicac_uninstall_cron_hooks(): array {
	return array(
		'handl_aicac_send_denial_digest',
		'handl_aicac_send_weekly_report',
		'handl_aicac_keyscan_weekly',
		'handl_aicac_send_monthly_report',
		'handl_aicac_prune_activity_log',
		'handl_aicac_send_governance_digest',
		'handl_aicac_send_policy_backup',
		'handl_aicac_demo_expire',
	);
}

/**
 * Option keys from prior plugin slugs. Not `handl_aicac_`-prefixed.
 *
 * @return list<string>
 */
function handl_aicac_uninstall_legacy_option_keys(): array {
	return array(
		'handl_aigate_policy',
		'handl_aigate_recent_calls',
		'ai_not_policy',
		'ai_not_recent_calls',
	);
}

/**
 * Delete every plugin-prefixed option, transient, cron hook, and legacy key.
 */
function handl_aicac_uninstall_purge(): void {
	handl_aicac_uninstall_remove_mu_guard_stub();
	handl_aicac_uninstall_remove_rollback_watermark();
	handl_aicac_uninstall_remove_legal_holds();

	// Snapshot before the prefixed-option wipe deletes the grants option itself.
	$site_health_grants = function_exists( 'get_option' )
		? get_option( handl_aicac_uninstall_site_health_grants_option_key(), null )
		: null;

	// Caps and user meta before options go — grants are already snapshotted.
	handl_aicac_uninstall_purge_capabilities( $site_health_grants );
	handl_aicac_uninstall_purge_user_meta();

	// Canary honeytoken is stored under a provider-looking option name, not
	// the handl_aicac_ prefix. Read the registry before prefixed options go.
	handl_aicac_uninstall_purge_canary_plant();

	if ( isset( $GLOBALS['handl_aicac_test_options'] ) && is_array( $GLOBALS['handl_aicac_test_options'] ) ) {
		foreach ( array_keys( $GLOBALS['handl_aicac_test_options'] ) as $key ) {
			if ( 0 === strpos( (string) $key, 'handl_aicac_' ) ) {
				delete_option( (string) $key );
			}
		}
	}

	if ( isset( $GLOBALS['handl_aicac_test_transients'] ) && is_array( $GLOBALS['handl_aicac_test_transients'] ) ) {
		foreach ( array_keys( $GLOBALS['handl_aicac_test_transients'] ) as $key ) {
			if ( 0 === strpos( (string) $key, 'handl_aicac_' ) ) {
				delete_transient( (string) $key );
			}
		}
	}

	if ( isset( $GLOBALS['handl_aicac_test_cron'] ) && is_array( $GLOBALS['handl_aicac_test_cron'] ) ) {
		foreach ( array_keys( $GLOBALS['handl_aicac_test_cron'] ) as $hook ) {
			if ( 0 === strpos( (string) $hook, 'handl_aicac_' ) && function_exists( 'wp_clear_scheduled_hook' ) ) {
				wp_clear_scheduled_hook( (string) $hook );
			}
		}
	}

	global $wpdb;
	if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->options ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'esc_like' ) ) {
		$like = $wpdb->esc_like( 'handl_aicac_' ) . '%';
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_handl_aicac_' ) . '%' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_timeout_handl_aicac_' ) . '%' ) );
		if ( isset( $wpdb->sitemeta ) && function_exists( 'is_multisite' ) && is_multisite() ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $like ) );
		}
	}

	foreach ( handl_aicac_uninstall_legacy_option_keys() as $legacy ) {
		delete_option( $legacy );
	}

	if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
		foreach ( handl_aicac_uninstall_cron_hooks() as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	handl_aicac_uninstall_remove_siem_dir();
	handl_aicac_uninstall_remove_empty_uploads_root();
}

/**
 * Option key that would list roles we granted view_site_health_checks.
 * Caps never writes this today — without a record, SITE_HEALTH is left alone.
 */
function handl_aicac_uninstall_site_health_grants_option_key(): string {
	return 'handl_aicac_site_health_grants';
}

/**
 * Delete every handl_aicac_* user meta row (prefix sweep, not a named list).
 */
function handl_aicac_uninstall_purge_user_meta(): void {
	if ( isset( $GLOBALS['handl_aicac_test_user_meta'] ) && is_array( $GLOBALS['handl_aicac_test_user_meta'] ) ) {
		foreach ( $GLOBALS['handl_aicac_test_user_meta'] as $uid => $meta ) {
			if ( ! is_array( $meta ) ) {
				continue;
			}
			foreach ( array_keys( $meta ) as $key ) {
				if ( 0 === strpos( (string) $key, 'handl_aicac_' ) ) {
					unset( $GLOBALS['handl_aicac_test_user_meta'][ $uid ][ (string) $key ] );
				}
			}
		}
	}

	global $wpdb;
	if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->usermeta ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'esc_like' ) ) {
		$like = $wpdb->esc_like( 'handl_aicac_' ) . '%';
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $like ) );
	} elseif ( function_exists( 'delete_metadata' ) ) {
		// Fallback when $wpdb is unavailable: drop the historically listed key.
		delete_metadata( 'user', 0, 'handl_aicac_whats_new_dismissed', '', true );
	}
}

/**
 * Strip handl_aicac_view from every role. Strip view_site_health_checks only
 * for roles listed in the grants snapshot — absent a record, leave core caps alone.
 *
 * @param mixed $grants_raw Role keys snapshotted before the options wipe.
 */
function handl_aicac_uninstall_purge_capabilities( $grants_raw = null ): void {
	$site_health_roles = array();
	if ( is_array( $grants_raw ) ) {
		foreach ( $grants_raw as $role_key ) {
			$role_key = is_string( $role_key ) ? $role_key : '';
			if ( '' !== $role_key ) {
				$site_health_roles[ $role_key ] = true;
			}
		}
	}

	foreach ( handl_aicac_uninstall_role_keys() as $role_key ) {
		$role = handl_aicac_uninstall_get_role( $role_key );
		if ( null === $role ) {
			continue;
		}
		handl_aicac_uninstall_role_remove_cap( $role, 'handl_aicac_view' );
		if ( isset( $site_health_roles[ $role_key ] ) ) {
			handl_aicac_uninstall_role_remove_cap( $role, 'view_site_health_checks' );
			handl_aicac_uninstall_role_remove_cap( $role, 'view_site_health_tests' );
		}
	}
}

/**
 * @return list<string>
 */
function handl_aicac_uninstall_role_keys(): array {
	if ( isset( $GLOBALS['handl_aicac_test_roles'] ) && is_array( $GLOBALS['handl_aicac_test_roles'] ) ) {
		return array_map( 'strval', array_keys( $GLOBALS['handl_aicac_test_roles'] ) );
	}
	if ( ! function_exists( 'wp_roles' ) ) {
		return array();
	}
	$roles = wp_roles();
	if ( ! is_object( $roles ) || ! isset( $roles->roles ) || ! is_array( $roles->roles ) ) {
		return array();
	}
	return array_map( 'strval', array_keys( $roles->roles ) );
}

/**
 * @return object|null
 */
function handl_aicac_uninstall_get_role( string $role_key ) {
	if ( isset( $GLOBALS['handl_aicac_test_roles'][ $role_key ] ) ) {
		return $GLOBALS['handl_aicac_test_roles'][ $role_key ];
	}
	if ( ! function_exists( 'get_role' ) ) {
		return null;
	}
	$role = get_role( $role_key );
	return is_object( $role ) ? $role : null;
}

/**
 * @param object $role Role-like object.
 */
function handl_aicac_uninstall_role_remove_cap( $role, string $cap ): void {
	if ( is_object( $role ) && method_exists( $role, 'remove_cap' ) ) {
		$role->remove_cap( $cap );
		return;
	}
	if ( is_object( $role ) && isset( $role->capabilities ) && is_array( $role->capabilities ) ) {
		unset( $role->capabilities[ $cap ] );
	}
}

/**
 * Uploads basedir for uninstall file cleanup (test harness may override).
 */
function handl_aicac_uninstall_uploads_basedir(): string {
	if ( isset( $GLOBALS['handl_aicac_test_uploads_basedir'] ) && is_string( $GLOBALS['handl_aicac_test_uploads_basedir'] ) && '' !== $GLOBALS['handl_aicac_test_uploads_basedir'] ) {
		return rtrim( $GLOBALS['handl_aicac_test_uploads_basedir'], '/\\' );
	}
	if ( ! function_exists( 'wp_upload_dir' ) ) {
		return '';
	}
	$uploads = wp_upload_dir();
	if ( ! is_array( $uploads ) || ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
		return '';
	}
	return rtrim( (string) $uploads['basedir'], '/\\' );
}

/**
 * Remove uploads/handl-aicac-siem/ (SIEM activity log folder).
 */
function handl_aicac_uninstall_remove_siem_dir(): void {
	$base = handl_aicac_uninstall_uploads_basedir();
	if ( '' === $base ) {
		return;
	}
	$dir = $base . '/handl-aicac-siem';
	if ( is_dir( $dir ) ) {
		handl_aicac_uninstall_rm_rf( $dir );
	}
}

/**
 * Remove uploads/handl-aicac/ when empty after other cleanup.
 */
function handl_aicac_uninstall_remove_empty_uploads_root(): void {
	$base = handl_aicac_uninstall_uploads_basedir();
	if ( '' === $base ) {
		return;
	}
	$dir = $base . '/handl-aicac';
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$items = scandir( $dir );
	if ( ! is_array( $items ) ) {
		return;
	}
	$leftover = array_diff( $items, array( '.', '..' ) );
	if ( array() === $leftover ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- uninstall cleanup.
		@rmdir( $dir );
	}
}

/**
 * Delete the planted decoy option named in the canary registry.
 */
function handl_aicac_uninstall_purge_canary_plant(): void {
	$reg = function_exists( 'get_option' ) ? get_option( 'handl_aicac_canary', null ) : null;
	if ( ! is_array( $reg ) ) {
		return;
	}
	$option = isset( $reg['option'] ) ? (string) $reg['option'] : '';
	if ( '' === $option || 0 === strpos( $option, 'handl_aicac_' ) ) {
		return;
	}
	delete_option( $option );
}

/**
 * Honor the stored policy for the current site. Missing option = keep.
 */
function handl_aicac_run_uninstall(): void {
	// Always remove the hardened mu-plugin stub so an orphaned fail-closed
	// guard cannot outlive the plugin without an admin toggle path.
	handl_aicac_uninstall_remove_mu_guard_stub();

	if ( 'purge' !== handl_aicac_uninstall_policy() ) {
		return;
	}
	handl_aicac_uninstall_purge();
}

/**
 * Remove uploads/handl-aicac/rollback-watermark.json (and mu-plugins mirror) when present.
 */
function handl_aicac_uninstall_remove_rollback_watermark(): void {
	$paths = array();
	$base  = handl_aicac_uninstall_uploads_basedir();
	if ( '' !== $base ) {
		$paths[] = $base . '/handl-aicac/rollback-watermark.json';
	}
	$dir = defined( 'WPMU_PLUGIN_DIR' ) ? (string) WPMU_PLUGIN_DIR : '';
	if ( '' === $dir && defined( 'WP_CONTENT_DIR' ) ) {
		$dir = rtrim( (string) WP_CONTENT_DIR, '/\\' ) . '/mu-plugins';
	}
	if ( '' !== $dir ) {
		$paths[] = rtrim( $dir, '/\\' ) . '/rollback-watermark.json';
	}
	foreach ( array_unique( $paths ) as $path ) {
		if ( is_string( $path ) && '' !== $path && is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- uninstall cleanup.
			@unlink( $path );
		}
	}
}

/**
 * Remove uploads/handl-aicac/legal-holds/ snapshot bundles when present.
 */
function handl_aicac_uninstall_remove_legal_holds(): void {
	$base = handl_aicac_uninstall_uploads_basedir();
	if ( '' === $base ) {
		return;
	}
	$dir = $base . '/handl-aicac/legal-holds';
	if ( ! is_dir( $dir ) ) {
		return;
	}
	handl_aicac_uninstall_rm_rf( $dir );
}

/**
 * Recursively delete a directory tree (uninstall cleanup only).
 */
function handl_aicac_uninstall_rm_rf( string $dir ): void {
	// Root itself may be a symlink (hosts remount log folders onto another volume).
	// Unlink the link only — never recurse into the target.
	if ( is_link( $dir ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- uninstall cleanup.
		@unlink( $dir );
		return;
	}
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$items = scandir( $dir );
	if ( ! is_array( $items ) ) {
		return;
	}
	foreach ( $items as $item ) {
		if ( '.' === $item || '..' === $item ) {
			continue;
		}
		$path = $dir . '/' . $item;
		// Never follow directory symlinks into neighbor trees — unlink the link only.
		if ( is_link( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- uninstall cleanup.
			@unlink( $path );
			continue;
		}
		if ( is_dir( $path ) ) {
			handl_aicac_uninstall_rm_rf( $path );
			continue;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- uninstall cleanup.
		@unlink( $path );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- uninstall cleanup.
	@rmdir( $dir );
}

/**
 * Remove wp-content/mu-plugins/handl-aicac-guard.php when present.
 */
function handl_aicac_uninstall_remove_mu_guard_stub(): void {
	$dir = defined( 'WPMU_PLUGIN_DIR' ) ? (string) WPMU_PLUGIN_DIR : '';
	if ( '' === $dir && defined( 'WP_CONTENT_DIR' ) ) {
		$dir = rtrim( (string) WP_CONTENT_DIR, '/\\' ) . '/mu-plugins';
	}
	if ( '' === $dir ) {
		return;
	}
	$path = rtrim( $dir, '/\\' ) . '/handl-aicac-guard.php';
	if ( is_file( $path ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- uninstall cleanup.
		@unlink( $path );
	}
}

/**
 * Run per site on network delete; otherwise once on the current site.
 *
 * @param callable $callback Callback with no arguments.
 */
function handl_aicac_uninstall_foreach_site( $callback ): void {
	if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_sites' ) && function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' ) ) {
		$sites = get_sites( array( 'fields' => 'ids', 'number' => 10000 ) );
		if ( is_array( $sites ) && array() !== $sites ) {
			foreach ( $sites as $site_id ) {
				switch_to_blog( (int) $site_id );
				call_user_func( $callback );
				restore_current_blog();
			}
			return;
		}
	}
	call_user_func( $callback );
}

if ( defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	handl_aicac_uninstall_foreach_site( 'handl_aicac_run_uninstall' );
}

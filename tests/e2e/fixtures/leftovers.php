<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\Redirects
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfredir_like  = '%' . $wpdb->esc_like( 'perfredir' ) . '%';
$perfredir_found = array();
$perfredir_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfredir_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfredir_found[] = $where . ':' . $name;
	}
};

$perfredir_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfredir_sites as $perfredir_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfredir_site );
	}
	$perfredir_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfredir_like ) );
	$perfredir_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfredir_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfredir_hooks ) {
		foreach ( array_keys( (array) $perfredir_hooks ) as $perfredir_hook ) {
			if ( false !== strpos( (string) $perfredir_hook, 'perfredir' ) ) {
				$perfredir_found[] = 'cron:' . $perfredir_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfredir_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfredir' ) . '%' ) );
	$perfredir_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfredir_groups ) ) ) ) {
		$perfredir_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfredir_groups} WHERE slug LIKE %s", $perfredir_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfredir_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfredir_like ) );
}
$perfredir_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfredir_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfredir*' ) as $perfredir_path ) {
	$perfredir_found[] = 'uploads:' . basename( (string) $perfredir_path );
}

$perfredir_found = array_values( array_unique( $perfredir_found ) );
sort( $perfredir_found );
echo wp_json_encode( $perfredir_found );

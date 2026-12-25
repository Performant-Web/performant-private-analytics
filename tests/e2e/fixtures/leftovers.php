<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\PrivateAnalytics
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfanalytics_like  = '%' . $wpdb->esc_like( 'perfanalytics' ) . '%';
$perfanalytics_found = array();
$perfanalytics_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfanalytics_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfanalytics_found[] = $where . ':' . $name;
	}
};

$perfanalytics_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfanalytics_sites as $perfanalytics_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfanalytics_site );
	}
	$perfanalytics_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfanalytics_like ) );
	$perfanalytics_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfanalytics_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfanalytics_hooks ) {
		foreach ( array_keys( (array) $perfanalytics_hooks ) as $perfanalytics_hook ) {
			if ( false !== strpos( (string) $perfanalytics_hook, 'perfanalytics' ) ) {
				$perfanalytics_found[] = 'cron:' . $perfanalytics_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfanalytics_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfanalytics' ) . '%' ) );
	$perfanalytics_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfanalytics_groups ) ) ) ) {
		$perfanalytics_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfanalytics_groups} WHERE slug LIKE %s", $perfanalytics_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfanalytics_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfanalytics_like ) );
}
$perfanalytics_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfanalytics_like ) );
// Our buffer folder is named after the plugin slug, which the prefix pattern doesn't match.
foreach ( array_merge( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfanalytics*' ), (array) glob( wp_upload_dir( null, false )['basedir'] . '/performant-private-analytics' ) ) as $perfanalytics_path ) {
	$perfanalytics_found[] = 'uploads:' . basename( (string) $perfanalytics_path );
}

$perfanalytics_found = array_values( array_unique( $perfanalytics_found ) );
sort( $perfanalytics_found );
echo wp_json_encode( $perfanalytics_found );

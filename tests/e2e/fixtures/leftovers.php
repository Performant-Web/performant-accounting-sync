<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\AccountingSync
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfacct_like  = '%' . $wpdb->esc_like( 'perfacct' ) . '%';
$perfacct_found = array();
$perfacct_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfacct_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfacct_found[] = $where . ':' . $name;
	}
};

$perfacct_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfacct_sites as $perfacct_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfacct_site );
	}
	$perfacct_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfacct_like ) );
	$perfacct_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfacct_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfacct_hooks ) {
		foreach ( array_keys( (array) $perfacct_hooks ) as $perfacct_hook ) {
			if ( false !== strpos( (string) $perfacct_hook, 'perfacct' ) ) {
				$perfacct_found[] = 'cron:' . $perfacct_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfacct_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfacct' ) . '%' ) );
	$perfacct_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfacct_groups ) ) ) ) {
		$perfacct_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfacct_groups} WHERE slug LIKE %s", $perfacct_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfacct_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfacct_like ) );
}
$perfacct_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfacct_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfacct*' ) as $perfacct_path ) {
	$perfacct_found[] = 'uploads:' . basename( (string) $perfacct_path );
}

$perfacct_found = array_values( array_unique( $perfacct_found ) );
sort( $perfacct_found );
echo wp_json_encode( $perfacct_found );

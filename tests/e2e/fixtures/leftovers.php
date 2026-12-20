<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\InternalLinking
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perflinking_like  = '%' . $wpdb->esc_like( 'perflinking' ) . '%';
$perflinking_found = array();
$perflinking_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perflinking_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perflinking_found[] = $where . ':' . $name;
	}
};

$perflinking_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perflinking_sites as $perflinking_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perflinking_site );
	}
	$perflinking_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perflinking_like ) );
	$perflinking_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perflinking_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perflinking_hooks ) {
		foreach ( array_keys( (array) $perflinking_hooks ) as $perflinking_hook ) {
			if ( false !== strpos( (string) $perflinking_hook, 'perflinking' ) ) {
				$perflinking_found[] = 'cron:' . $perflinking_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perflinking_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perflinking' ) . '%' ) );
	$perflinking_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perflinking_groups ) ) ) ) {
		$perflinking_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perflinking_groups} WHERE slug LIKE %s", $perflinking_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perflinking_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perflinking_like ) );
}
$perflinking_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perflinking_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perflinking*' ) as $perflinking_path ) {
	$perflinking_found[] = 'uploads:' . basename( (string) $perflinking_path );
}

$perflinking_found = array_values( array_unique( $perflinking_found ) );
sort( $perflinking_found );
echo wp_json_encode( $perflinking_found );

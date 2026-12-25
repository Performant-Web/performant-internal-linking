<?php
/**
 * Tables and settings are per site (SPEC §11, §12 row §11).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests;

use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Settings;
use WP_UnitTestCase;

/**
 * Two sites keep their own tables and settings; new sites get tables; deleted sites leave nothing.
 *
 * @group multisite
 */
class MultisiteTest extends WP_UnitTestCase {

	/**
	 * Network-active plugins before the test.
	 *
	 * @var array
	 */
	private $active = array();

	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->active = get_site_option( 'active_sitewide_plugins', array() );
		update_site_option( 'active_sitewide_plugins', $this->active + array( plugin_basename( PERFLINKING_FILE ) => time() ) );
		Settings::flush();
	}

	public function tear_down() {
		if ( is_multisite() ) {
			update_site_option( 'active_sitewide_plugins', $this->active );
		}
		Settings::flush();
		parent::tear_down();
	}

	private function has_table( string $name ): bool {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$found    = false !== $wpdb->query( 'DESCRIBE `' . Lifecycle::table( $name ) . '`' ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( $suppress );
		return $found;
	}

	private function count_posts_rows(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Lifecycle::table( 'posts' ) . '`' ); // phpcs:ignore WordPress.DB
	}

	public function test_two_sites_keep_separate_tables_and_settings() {
		$site_two = self::factory()->blog->create();
		Lifecycle::install();
		$default = Settings::get()['link_limit'];

		global $wpdb;
		$wpdb->insert( Lifecycle::table( 'posts' ), array( 'post_id' => 1, 'post_type' => 'post', 'modified' => '2026-01-01 00:00:00' ) ); // phpcs:ignore WordPress.DB, WordPress.Arrays
		$this->assertNotWPError( Settings::save( array( 'link_limit' => $default + 3 ) ) );
		$this->assertSame( 1, $this->count_posts_rows() );
		$this->assertSame( $default + 3, Settings::get()['link_limit'] );

		switch_to_blog( $site_two );
		Settings::flush();
		$this->assertSame( 0, $this->count_posts_rows() );
		$this->assertSame( $default, Settings::get()['link_limit'] );
		restore_current_blog();
		Settings::flush();
	}

	public function test_a_new_site_gets_its_tables() {
		$site_id = self::factory()->blog->create();
		switch_to_blog( $site_id );
		foreach ( Lifecycle::TABLES as $name ) {
			$this->assertTrue( $this->has_table( $name ), $name );
		}
		restore_current_blog();
	}

	public function test_an_older_site_gets_tables_on_first_use() {
		global $wpdb;
		$site_id = self::factory()->blog->create();
		switch_to_blog( $site_id );
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::table( $name ) . '`' ); // phpcs:ignore WordPress.DB
		}
		delete_option( Lifecycle::VERSION_OPTION );
		$this->assertFalse( $this->has_table( 'posts' ) );

		$this->assertTrue( Lifecycle::ensure() );
		foreach ( Lifecycle::TABLES as $name ) {
			$this->assertTrue( $this->has_table( $name ), $name );
		}
		restore_current_blog();
	}

	public function test_a_deleted_site_leaves_nothing() {
		global $wpdb;
		$site_id = self::factory()->blog->create();
		switch_to_blog( $site_id );
		update_option( Settings::OPTION, array( 'link_limit' => 7 ) );
		restore_current_blog();

		$prefix = $wpdb->get_blog_prefix( $site_id );
		wp_delete_site( $site_id );

		$suppress = $wpdb->suppress_errors( true );
		foreach ( Lifecycle::TABLES as $name ) {
			$this->assertFalse( $wpdb->query( "DESCRIBE `{$prefix}perflinking_{$name}`" ), $name ); // phpcs:ignore WordPress.DB
		}
		$wpdb->suppress_errors( $suppress );
		$this->assertSame( array(), $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix . 'perflinking' ) . '%' ) ) ); // phpcs:ignore WordPress.DB
	}
}

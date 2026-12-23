<?php
/**
 * Tests for uninstall: one site's clean-up, "Keep data" and the network walk.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests;

use Performant\InternalLinking\EventLog;
use Performant\InternalLinking\Jobs\Drain;
use Performant\InternalLinking\Jobs\Runner;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Lifecycle\Uninstall;
use Performant\InternalLinking\Settings;
use WP_UnitTestCase;

/**
 * Covers Lifecycle\Uninstall.
 */
class UninstallTest extends WP_UnitTestCase {

	const LINKED = '<p>Read <a href="http://example.org/?p=1">the guide</a> first.</p>';

	public function set_up() {
		parent::set_up();
		delete_site_option( Lifecycle::CLEANED_OPTION );
	}

	public function tear_down() {
		delete_site_option( Lifecycle::CLEANED_OPTION );
		parent::tear_down();
	}

	/**
	 * Fill this site with everything the plugin stores.
	 *
	 * @param bool $keep Whether "Keep data" is on.
	 * @return int The post that holds an inserted link.
	 */
	private function seed( bool $keep = false ): int {
		global $wpdb;
		delete_option( Lifecycle::VERSION_OPTION );
		$this->assertTrue( Lifecycle::install() );
		$post_id = self::factory()->post->create( array( 'post_content' => self::LINKED ) );
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DELETE FROM `' . Lifecycle::table( $name ) . '`' ); // phpcs:ignore WordPress.DB
		}
		$date = '2026-01-01 00:00:00';
		$rows = array(
			'posts'       => array(
				'post_id'  => $post_id,
				'modified' => $date,
			),
			'phrases'     => array(
				'post_id'  => $post_id,
				'source'   => 'title',
				'phrase'   => 'guide',
				'terms'    => 1,
				'key_hash' => md5( 'guide' ),
			),
			'links'       => array(
				'source_id' => $post_id,
				'target_id' => 1,
			),
			'suggestions' => array(
				'target_id' => 1,
				'source_id' => $post_id,
				'source'    => 'title',
				'anchor'    => 'guide',
				'before'    => '',
				'after'     => '',
				'created'   => $date,
			),
			'changes'     => array(
				'source_id' => $post_id,
				'target_id' => 1,
				'anchor'    => 'the guide',
				'url'       => 'http://example.org/?p=1',
				'created'   => $date,
			),
		);
		foreach ( $rows as $name => $row ) {
			$wpdb->insert( Lifecycle::table( $name ), $row ); // phpcs:ignore WordPress.DB
		}
		update_post_meta( $post_id, '_perflinking_keywords', array( 'guide' ) );
		update_post_meta( $post_id, '_perflinking_left_out', '1' );
		update_post_meta( $post_id, '_perflinking_dismissed', array( 1 ) );
		update_option( Settings::OPTION, array( 'link_limit' => 3 ), false );
		update_option( 'perflinking_state', array( 'built' => 1 ), false );
		update_option( 'perflinking_built', '1' );
		update_option( EventLog::OPTION, array( array( 'message' => 'x' ) ), false );
		update_option( Runner::PREFIX . 'index', array( 'running' => false ), false );
		update_option( Settings::KEEP_OPTION, $keep ? '1' : '0', false );
		return $post_id;
	}

	private function table_rows( string $name ): ?int {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$count    = $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Lifecycle::table( $name ) . '`' ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( $suppress );
		return null === $count ? null : (int) $count;
	}

	private function options_left(): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", 'perflinking\_%' ) ); // phpcs:ignore WordPress.DB
	}

	private function meta_left(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", '\_perflinking\_%' ) ); // phpcs:ignore WordPress.DB
	}

	private function assert_clean( int $post_id ): void {
		foreach ( Lifecycle::TABLES as $name ) {
			$this->assertNull( $this->table_rows( $name ), "Table {$name} is left." );
		}
		$this->assertSame( array(), $this->options_left() );
		$this->assertSame( 0, $this->meta_left() );
		$this->assertStringContainsString( 'the guide</a>', get_post( $post_id )->post_content );
	}

	private function assert_kept( int $post_id ): void {
		foreach ( Lifecycle::TABLES as $name ) {
			$this->assertSame( 1, $this->table_rows( $name ), "Table {$name} is gone." );
		}
		$this->assertSame( array( EventLog::OPTION ), $this->options_left() );
		$this->assertSame( 3, $this->meta_left() );
		$this->assertStringContainsString( 'the guide</a>', get_post( $post_id )->post_content );
	}

	public function test_uninstall_removes_everything_but_the_inserted_links() {
		$post_id = $this->seed();
		Uninstall::run();
		$this->assert_clean( $post_id );
	}

	public function test_keep_data_keeps_the_tables_the_meta_and_the_log() {
		$post_id = $this->seed( true );
		Uninstall::run();
		$this->assert_kept( $post_id );
	}

	public function test_the_scheduled_drain_is_gone() {
		$this->seed();
		Drain::schedule();
		$hook = Runner::PREFIX . Drain::NAME;
		$this->assertTrue( wp_next_scheduled( $hook ) || ( function_exists( 'as_next_scheduled_action' ) && as_next_scheduled_action( $hook ) ) );

		Uninstall::run();

		$this->assertFalse( wp_next_scheduled( $hook ) );
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			$this->assertFalse( as_next_scheduled_action( $hook ) );
		}
	}

	/**
	 * Each site is cleaned by its own "Keep data".
	 *
	 * @group multisite
	 */
	public function test_network_walk_honours_each_sites_keep_data() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$kept  = self::factory()->blog->create();
		$other = self::factory()->blog->create();
		$sites = array(
			get_current_blog_id() => false,
			$kept                 => true,
			$other                => false,
		);
		$posts = array();
		foreach ( $sites as $site_id => $keep ) {
			switch_to_blog( $site_id );
			$posts[ $site_id ] = $this->seed( $keep );
			restore_current_blog();
		}

		Uninstall::run();

		foreach ( $sites as $site_id => $keep ) {
			switch_to_blog( $site_id );
			$keep ? $this->assert_kept( $posts[ $site_id ] ) : $this->assert_clean( $posts[ $site_id ] );
			restore_current_blog();
		}
	}

	/**
	 * With the network marked cleaned, no site is visited and the mark goes.
	 *
	 * @group multisite
	 */
	public function test_cleaned_network_skips_the_walk() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		self::factory()->blog->create();
		update_site_option( Lifecycle::CLEANED_OPTION, 1 );
		$visits = 0;
		$count  = static function () use ( &$visits ): void {
			++$visits;
		};
		add_action( 'switch_blog', $count );

		Uninstall::run();

		remove_action( 'switch_blog', $count );
		$this->assertSame( 0, $visits );
		$this->assertFalse( get_site_option( Lifecycle::CLEANED_OPTION ) );
	}
}

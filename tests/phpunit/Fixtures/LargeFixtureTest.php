<?php
/**
 * Tests for the large fixture (SPEC §12 "linking-large").
 *
 * @package Performant\InternalLinking
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery

namespace Performant\InternalLinking\Tests\Fixtures;

use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Text\Extractor;
use Performant\InternalLinking\Text\Normalizer;
use WP_UnitTestCase;

/**
 * Covers LargeFixture at 200 posts.
 */
class LargeFixtureTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
		global $wpdb;
		foreach ( array( 'posts', 'phrases', 'links' ) as $name ) {
			$wpdb->query( 'DELETE FROM ' . Lifecycle::table( $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		}
	}

	/**
	 * Row count of a plugin table.
	 *
	 * @param string $name Table name without prefix.
	 */
	private function rows( string $name ): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table( $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	}

	public function test_creates_posts_and_seeded_rows() {
		global $wpdb;
		$ids = LargeFixture::create( 200 );

		$this->assertSame( 199, $ids['last_id'] - $ids['first_id'] );
		$this->assertSame( 200, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type = 'post' AND ID BETWEEN %d AND %d", $ids['first_id'], $ids['last_id'] ) ) );
		$this->assertSame( 200, $this->rows( 'posts' ) );
		$this->assertSame( 1200, $this->rows( 'phrases' ) );
		$this->assertSame( 2000, $this->rows( 'links' ) );

		$table = Lifecycle::table( 'posts' );
		$links = Lifecycle::table( 'links' );
		$wrong = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} p WHERE p.post_id BETWEEN %d AND %d AND p.in_links <> (SELECT COUNT(*) FROM {$links} l WHERE l.target_id = p.post_id)", $ids['first_id'], $ids['last_id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( '0', $wrong );
		$orphans = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE post_id BETWEEN %d AND %d AND in_links = 0", $ids['first_id'], $ids['last_id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertGreaterThan( 0, (int) $orphans );
	}

	public function test_the_long_post_gives_5000_terms_in_200_runs() {
		$ids       = LargeFixture::create( 200 );
		$extracted = ( new Extractor() )->extract( get_post( $ids['long_id'] )->post_content );
		$normal    = new Normalizer( 'en_US' );
		$terms     = 0;
		foreach ( $extracted['runs'] as $run ) {
			foreach ( $normal->segments( $run['text'] ) as $segment ) {
				$terms += count( $segment );
			}
		}
		$this->assertCount( 200, $extracted['runs'] );
		$this->assertSame( 5000, $terms );
	}

	public function test_create_twice_keeps_the_counts() {
		LargeFixture::create( 200 );
		LargeFixture::create( 200 );
		$this->assertSame( 200, $this->count_fixture_posts() );
		$this->assertSame( 1200, $this->rows( 'phrases' ) );
		$this->assertSame( 2000, $this->rows( 'links' ) );
	}

	public function test_remove_leaves_nothing_and_spares_the_linking_fixture() {
		global $wpdb;
		$other = self::factory()->post->create( array( 'post_title' => 'Rose Pruning Guide' ) );
		LargeFixture::create( 200 );
		LargeFixture::remove();

		$this->assertSame( 0, $this->count_fixture_posts() );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", LargeFixture::META_KEY ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_name LIKE 'large-fixture-%'" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->assertSame( 0, $this->rows( 'posts' ) );
		$this->assertSame( 0, $this->rows( 'phrases' ) );
		$this->assertSame( 0, $this->rows( 'links' ) );
		$this->assertNotNull( get_post( $other ) );
	}

	/**
	 * Posts that carry the fixture meta.
	 */
	private function count_fixture_posts(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", LargeFixture::META_KEY, LargeFixture::META_VALUE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}
}

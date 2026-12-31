<?php
/**
 * Tests for Content\Changes.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Content;

use Performant\InternalLinking\Content\Changes;
use Performant\InternalLinking\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers the changes table access.
 */
class ChangesTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'changes' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	public function test_add_and_get(): void {
		$id  = Changes::add( 3, 4, 'compost heap', 'http://x.test/c/' );
		$row = Changes::get( $id );
		$this->assertSame( 'compost heap', $row['anchor'] );
		$this->assertSame( '3', $row['source_id'] );
		$this->assertNull( $row['undone'] );
		$this->assertNull( Changes::get( $id + 99 ) );
	}

	public function test_page_orders_by_created_then_id_and_holds_fifty(): void {
		global $wpdb;
		for ( $i = 1; $i <= 52; $i++ ) {
			Changes::add( $i, 2, 'a', 'u' );
		}
		$wpdb->query( 'UPDATE ' . Lifecycle::table( 'changes' ) . " SET created = '2026-01-01 00:00:00' WHERE source_id <= 2" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$first = Changes::page( 1, 50 );
		$this->assertCount( 50, $first );
		$this->assertSame( 52, (int) $first[0]['source_id'] );
		$this->assertSame( 3, (int) $first[49]['source_id'] );
		$second = Changes::page( 2, 50 );
		$this->assertSame( array( 2, 1 ), array_map( 'intval', array_column( $second, 'source_id' ) ) );
		$this->assertSame( 52, Changes::total() );
	}

	public function test_removed_kind_round_trip(): void {
		$tag = '<a href="http://x.test/c/" class="keep" title="Compost">';
		$id  = Changes::add( 3, 4, 'compost heap', 'http://x.test/c/', 'removed', $tag, 120 );
		$row = Changes::get( $id );
		$this->assertSame( 'removed', $row['kind'] );
		$this->assertSame( $tag, $row['open_tag'] );
		$this->assertSame( 120, (int) $row['pos'] );
		$this->assertSame( 'compost heap', $row['anchor'] );
		$this->assertSame( 'http://x.test/c/', $row['url'] );
	}

	public function test_added_kind_leaves_the_new_columns_empty(): void {
		$row = Changes::get( Changes::add( 1, 2, 'a', 'u' ) );
		$this->assertSame( 'added', $row['kind'] );
		$this->assertNull( $row['open_tag'] );
		$this->assertNull( $row['pos'] );
	}

	public function test_unknown_kind_is_refused(): void {
		global $wpdb;
		$before = Changes::total();
		try {
			Changes::add( 1, 2, 'a', 'u', 'edited' );
			$this->fail( 'An unknown kind must throw.' );
		} catch ( \InvalidArgumentException $e ) {
			$this->assertSame( $before, Changes::total() );
		}
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table( 'changes' ) . " WHERE kind = 'edited'" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	public function test_mark_undone_sets_the_date(): void {
		$id = Changes::add( 1, 2, 'a', 'u' );
		Changes::mark_undone( $id );
		$this->assertNotNull( Changes::get( $id )['undone'] );
	}
}

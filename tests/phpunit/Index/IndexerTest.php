<?php
/**
 * Tests for the indexer.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Index;

use Performant\InternalLinking\EventLog;
use Performant\InternalLinking\Index\Indexer;
use Performant\InternalLinking\Index\Links;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Tests\Fixtures\LinkingFixture;
use Performant\InternalLinking\Text\Extractor;
use Performant\InternalLinking\Text\Normalizer;
use WP_UnitTestCase;

/**
 * Covers Index\Indexer.
 */
class IndexerTest extends WP_UnitTestCase {

	/**
	 * Fixture ids.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
		global $wpdb;
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DELETE FROM ' . Lifecycle::table( $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		}
		Links::reset_memo();
		// The fixture's "external" link points at example.org, the test site's own host.
		update_option( 'home', 'http://garden.test' );
		$this->set_permalink_structure( '/%postname%/' );
		$this->ids = LinkingFixture::create();
		foreach ( array( 'A', 'B', 'C', 'D', 'E', 'F', 'G' ) as $key ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				Lifecycle::table( 'posts' ),
				array(
					'post_id'   => $this->ids[ $key ],
					'post_type' => get_post_type( $this->ids[ $key ] ),
					'modified'  => '2026-01-01 00:00:00',
					'state'     => 'new',
					'queued'    => 1,
				)
			);
		}
	}

	public function tear_down() {
		EventLog::save(); // Empty the static queue so no event leaks into the next test.
		parent::tear_down();
	}

	private function indexer(): Indexer {
		return new Indexer( new Extractor(), new Normalizer( 'en_US' ) );
	}

	private function row( string $key ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Lifecycle::table( 'posts' ) . ' WHERE post_id = %d', $this->ids[ $key ] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	private function phrases( string $key ): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( 'SELECT CONCAT(source, ":", phrase) FROM ' . Lifecycle::table( 'phrases' ) . ' WHERE post_id = %d ORDER BY id', $this->ids[ $key ] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	private function read_all(): void {
		$indexer = $this->indexer();
		foreach ( $this->ids as $key => $id ) {
			if ( $key <= 'G' ) {
				$indexer->read( $id );
			}
		}
	}

	private function big_post( string $key ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_content' => str_repeat( 'a', 1048577 ) ), array( 'ID' => $this->ids[ $key ] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $this->ids[ $key ] );
	}

	public function test_fixture_is_indexed(): void {
		$before = array();
		foreach ( $this->ids as $key => $id ) {
			$before[ $key ] = get_post( $id )->post_content;
		}
		$this->read_all();
		foreach ( array( 'A', 'B', 'C', 'D', 'E', 'F', 'G' ) as $key ) {
			$row = $this->row( $key );
			$this->assertSame( 'indexed', $row['state'], $key );
			$this->assertSame( '0', $row['queued'], $key );
			$this->assertSame( 'A' === $key || 'D' === $key ? '1' : '0', $row['in_links'], $key );
		}
		$this->assertSame( '2', $this->row( 'B' )['out_internal'] );
		$this->assertSame( '0', $this->row( 'E' )['out_internal'] );
		$this->assertSame( '1', $this->row( 'E' )['out_external'] );
		$this->assertSame( array( 'keyword:pruning rose', 'title:rose pruning guide' ), $this->phrases( 'A' ) );
		$this->assertSame( array( 'seo:compost heap', 'heading:turning heap weekly' ), $this->phrases( 'C' ) );
		$this->assertSame( array(), $this->phrases( 'F' ) );
		$this->assertCount( 3, $this->phrases( 'B' ) );
		foreach ( $this->ids as $key => $id ) {
			clean_post_cache( $id );
			$this->assertSame( $before[ $key ], get_post( $id )->post_content, $key );
		}
	}

	public function test_missing_or_gone_row_does_nothing(): void {
		global $wpdb;
		$this->assertSame( '', $this->indexer()->read( 999999 ) );
		$wpdb->update( Lifecycle::table( 'posts' ), array( 'gone' => 1 ), array( 'post_id' => $this->ids['A'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( '', $this->indexer()->read( $this->ids['A'] ) );
		$this->assertSame( 'new', $this->row( 'A' )['state'] );
	}

	public function test_oversized_post_is_skipped_and_next_is_read(): void {
		$this->big_post( 'A' );
		$this->assertSame( 'skipped', $this->indexer()->read( $this->ids['A'] ) );
		$this->assertSame( 'indexed', $this->indexer()->read( $this->ids['B'] ) );
		$row = $this->row( 'A' );
		$this->assertSame( array( 'skipped', '0' ), array( $row['state'], $row['queued'] ) );
		$this->assertNotNull( $row['indexed'] );
		$this->assertNull( $row['detail'] );

		add_filter( 'perflinking_max_content_bytes', static fn() => 2097152 );
		$this->assertSame( 'indexed', $this->indexer()->read( $this->ids['A'] ) );
	}

	public function test_failure_is_recorded_and_the_next_post_is_read(): void {
		global $wpdb;
		$phrases = Lifecycle::table( 'phrases' );
		$wpdb->query( "RENAME TABLE {$phrases} TO {$phrases}_away" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->suppress_errors( true );
		try {
			$state = $this->indexer()->read( $this->ids['A'] );
		} finally {
			$wpdb->suppress_errors( false );
			$wpdb->query( "RENAME TABLE {$phrases}_away TO {$phrases}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$this->assertSame( 'failed', $state );
		$row = $this->row( 'A' );
		$this->assertSame( 'failed', $row['state'] );
		$this->assertNotSame( '', (string) $row['detail'] );
		$this->assertLessThanOrEqual( 255, strlen( (string) $row['detail'] ) );
		$this->assertSame( '0', $row['queued'] );
		$events = array_filter( EventLog::recent( 10 ), static fn( $e ) => 'index_failed' === $e['type'] );
		$this->assertCount( 1, $events );
		$this->assertSame( array( $this->ids['A'] ), array_values( reset( $events )['ids'] ) );
		$this->assertSame( 'indexed', $this->indexer()->read( $this->ids['B'] ) );
	}

	public function test_remove_clears_everything_naming_the_post(): void {
		global $wpdb;
		$this->read_all();
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Lifecycle::table( 'suggestions' ),
			array(
				'target_id' => $this->ids['C'],
				'source_id' => $this->ids['A'],
				'source'    => 'title',
				'anchor'    => 'x',
				'before'    => '',
				'after'     => '',
				'created'   => '2026-01-01 00:00:00',
			)
		);
		$this->indexer()->remove( $this->ids['A'] );
		$this->assertSame( array(), $this->row( 'A' ) );
		$this->assertSame( array(), $this->phrases( 'A' ) );
		$links = Lifecycle::table( 'links' );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$links} WHERE source_id = %d OR target_id = %d", $this->ids['A'], $this->ids['A'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( '0', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table( 'suggestions' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$this->assertSame( '0', $this->row( 'D' )['in_links'] );
	}
}

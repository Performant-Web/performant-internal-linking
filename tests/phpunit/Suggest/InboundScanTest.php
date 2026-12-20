<?php
/**
 * Tests for the search for one target.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Suggest;

use Performant\InternalLinking\EventLog;
use Performant\InternalLinking\Index\Links;
use Performant\InternalLinking\Jobs\IndexJob;
use Performant\InternalLinking\Jobs\Runner;
use Performant\InternalLinking\Jobs\ScanJob;
use Performant\InternalLinking\Jobs\Store;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Settings;
use Performant\InternalLinking\State;
use Performant\InternalLinking\Suggest\InboundScan;
use Performant\InternalLinking\Tests\Fixtures\LinkingFixture;
use WP_UnitTestCase;

/**
 * Covers Suggest\InboundScan and Jobs\ScanJob.
 */
class InboundScanTest extends WP_UnitTestCase {

	/**
	 * Fixture ids keyed A to I.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
		IndexJob::register();
		ScanJob::register();
		Settings::flush();
		global $wpdb;
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DELETE FROM ' . Lifecycle::table( $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		}
		delete_option( State::OPTION );
		delete_option( 'perflinking_built' );
		delete_option( 'perflinking_job_index' );
		delete_option( 'perflinking_job_scan' );
		Links::reset_memo();
		update_option( 'home', 'http://garden.test' );
		$this->set_permalink_structure( '/%postname%/' );
		$this->ids = LinkingFixture::create();
		$this->assertTrue( IndexJob::start() );
		Runner::run_to_end( 'index' );
	}

	public function tear_down() {
		EventLog::save();
		delete_option( 'perflinking_built' );
		delete_option( 'perflinking_job_index' );
		delete_option( 'perflinking_job_scan' );
		Runner::stop_recurring( 'drain' );
		parent::tear_down();
	}

	private function search( string $key = 'C' ): array {
		$this->assertTrue( InboundScan::start( $this->ids[ $key ] ) );
		Runner::run_to_end( 'scan' );
		return Store::load( 'scan' )['state'];
	}

	private function stored( string $key = 'C' ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Lifecycle::table( 'suggestions' ) . ' WHERE target_id = %d ORDER BY id', $this->ids[ $key ] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Adds posts that mention "compost heap", with indexed rows, the first one the oldest.
	 *
	 * @param int $n How many.
	 * @return int[] Their ids.
	 */
	private function mentions( int $n ): array {
		global $wpdb;
		$ids  = array();
		$base = strtotime( '2025-01-01 00:00:00 UTC' );
		for ( $i = 0; $i < $n; $i++ ) {
			$id = self::factory()->post->create(
				array(
					'post_status'  => 'publish',
					'post_title'   => 'Mention ' . $i,
					'post_content' => '<!-- wp:paragraph --><p>Our compost heap is warm.</p><!-- /wp:paragraph -->',
				)
			);
			$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				Lifecycle::table( 'posts' ),
				array(
					'post_id'   => $id,
					'post_type' => 'post',
					'modified'  => gmdate( 'Y-m-d H:i:s', $base + $i * HOUR_IN_SECONDS ),
					'state'     => 'indexed',
					'queued'    => 0,
				)
			);
			$ids[] = $id;
		}
		return $ids;
	}

	public function test_search_for_c_stores_e_only(): void {
		$before = get_post_field( 'post_content', $this->ids['E'] );
		$state  = $this->search();

		$this->assertSame( 5, $state['read'] );
		$this->assertSame( 6, $state['total'] );
		$this->assertSame( 6, $state['done'] );
		$rows = $this->stored();
		$this->assertCount( 1, $rows );
		$this->assertSame( $this->ids['E'], (int) $rows[0]['source_id'] );
		$this->assertSame( 'compost heap', strtolower( $rows[0]['anchor'] ) );
		$this->assertSame( 'seo', $rows[0]['source'] );
		$this->assertSame( 90, (int) $rows[0]['score'] );
		$this->assertSame( $before, get_post_field( 'post_content', $this->ids['E'] ) );

		$results = InboundScan::results( $this->ids['C'] );
		$this->assertCount( 1, $results );
		$this->assertSame( 'Spring Garden Jobs', $results[0]['title'] );
		$this->assertTrue( $results[0]['can_edit'] );
		$this->assertFalse( Runner::is_running( 'scan' ) );
	}

	public function test_a_second_search_replaces_the_first(): void {
		$this->search();
		$this->search();
		$this->assertCount( 1, $this->stored() );
	}

	public function test_a_dismissed_pair_is_not_read(): void {
		update_post_meta( $this->ids['E'], '_perflinking_dismissed', array( $this->ids['C'] ) );
		$state = $this->search();
		$this->assertSame( 4, $state['read'] );
		$this->assertSame( array(), $this->stored() );
	}

	public function test_results_older_than_seven_days_are_not_returned(): void {
		global $wpdb;
		$this->search();
		$wpdb->query( 'UPDATE ' . Lifecycle::table( 'suggestions' ) . " SET created = '2020-01-01 00:00:00'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$this->assertSame( array(), InboundScan::results( $this->ids['C'] ) );
	}

	public function test_only_the_fifty_best_are_kept(): void {
		$added = $this->mentions( 60 );
		$this->search();

		$results = InboundScan::results( $this->ids['C'] );
		$this->assertCount( 50, $results );
		$kept = array_column( $results, 'source_id' );
		// All score 90: E (modified 2026) first, then the 49 newest of the added posts.
		$this->assertSame( $this->ids['E'], $kept[0] );
		$this->assertSame( array_reverse( array_slice( $added, 11 ) ), array_slice( $kept, 1 ) );
	}

	public function test_a_batch_stops_at_200_posts_and_a_cancel_keeps_the_results(): void {
		$this->mentions( 201 );
		$this->assertTrue( InboundScan::start( $this->ids['C'] ) );
		$this->assertTrue( Runner::run_batch( 'scan', false ) );

		$state = Store::load( 'scan' )['state'];
		$this->assertSame( 200, $state['done'] );
		$this->assertTrue( Runner::is_running( 'scan' ) );
		$this->assertCount( 50, $this->stored() );

		Runner::cancel( 'scan' );
		Runner::run_batch( 'scan', false );
		$this->assertTrue( Runner::status( 'scan' )['cancelled'] );
		$this->assertSame( 200, Store::load( 'scan' )['state']['done'] );
		$this->assertCount( 50, InboundScan::results( $this->ids['C'] ) );
	}

	public function test_an_error_stops_the_search_and_logs_it(): void {
		global $wpdb;
		$this->assertTrue( InboundScan::start( $this->ids['C'] ) );
		$quiet = $wpdb->suppress_errors( true );
		add_filter( 'query', array( $this, 'break_content_query' ) );
		Runner::run_to_end( 'scan' );
		remove_filter( 'query', array( $this, 'break_content_query' ) );
		$wpdb->suppress_errors( $quiet );

		$this->assertFalse( Runner::is_running( 'scan' ) );
		$this->assertNotSame( '', Runner::status( 'scan' )['last_error'] );
		$types = array_column( EventLog::recent( 20 ), 'type' );
		$this->assertSame( 1, count( array_keys( $types, 'scan_failed', true ) ) );
	}

	/**
	 * Breaks the search's content query.
	 *
	 * @param string $query SQL.
	 */
	public function break_content_query( string $query ): string {
		return false !== strpos( $query, 'SELECT ID, post_content' ) ? str_replace( 'post_content', 'no_such_column', $query ) : $query;
	}
}

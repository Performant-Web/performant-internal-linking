<?php
/**
 * Tests for the status header.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests;

use Performant\InternalLinking\Index\Indexer;
use Performant\InternalLinking\Index\Links;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\State;
use Performant\InternalLinking\Status;
use Performant\InternalLinking\Tests\Fixtures\LinkingFixture;
use Performant\InternalLinking\Text\Extractor;
use Performant\InternalLinking\Text\Normalizer;
use WP_UnitTestCase;

/**
 * Covers Status.
 */
class StatusTest extends WP_UnitTestCase {

	/**
	 * Fixture ids.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
		$this->clear();
	}

	public function tear_down() {
		$this->clear();
		remove_all_filters( 'perflinking_max_posts' );
		remove_all_filters( 'perflinking_max_phrases' );
		update_option( 'show_on_front', 'posts' );
		parent::tear_down();
	}

	private function clear(): void {
		global $wpdb;
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DELETE FROM ' . Lifecycle::table( $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		}
		delete_option( State::OPTION );
		delete_option( 'perflinking_built' );
		delete_option( 'perflinking_job_index' );
		delete_option( 'perflinking_job_scan' );
		Status::reset_memo();
	}

	private function index_fixture(): void {
		global $wpdb;
		update_option( 'home', 'http://garden.test' );
		$this->set_permalink_structure( '/%postname%/' );
		Links::reset_memo();
		$this->ids = LinkingFixture::create();
		$indexer   = new Indexer( new Extractor(), new Normalizer( 'en_US' ) );
		foreach ( array( 'A', 'B', 'C', 'D', 'E', 'F', 'G' ) as $key ) {
			$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				Lifecycle::table( 'posts' ),
				array(
					'post_id'   => $this->ids[ $key ],
					'post_type' => 'post',
					'modified'  => '2026-01-01 00:00:00',
					'state'     => 'new',
					'queued'    => 1,
					'left_out'  => get_post_meta( $this->ids[ $key ], '_perflinking_left_out', true ) ? 1 : 0,
				)
			);
		}
		foreach ( array( 'A', 'B', 'C', 'D', 'E', 'F', 'G' ) as $key ) {
			$indexer->read( $this->ids[ $key ] );
		}
		\Performant\InternalLinking\Index\Menus::recompute();
		update_option( 'perflinking_built', 1 );
		State::update(
			array(
				'last_run'  => time(),
				'drain_ran' => time(),
			)
		);
		Status::reset_memo();
	}

	private function set_all( array $data ): void {
		global $wpdb;
		$wpdb->update( Lifecycle::table( 'posts' ), $data, array( 'gone' => 0 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		Status::reset_memo();
	}

	private function built_state( array $state ): void {
		update_option( 'perflinking_built', 1 );
		State::update( $state );
		Status::reset_memo();
	}

	public function test_grey_with_no_index_makes_one_query_at_most(): void {
		global $wpdb;
		$before = $wpdb->num_queries;
		$header = Status::header();
		$this->assertLessThanOrEqual( 1, $wpdb->num_queries - $before );
		$this->assertSame( 'grey', $header['colour'] );
		$this->assertSame( 'No index yet. Build index reads your published posts on this server, a few at a time. Nothing leaves your site.', $header['text'] );
	}

	public function test_red_table_error(): void {
		State::update( array( 'table_error' => 'Boom' ) );
		$header = Status::header();
		$this->assertSame( 'red', $header['colour'] );
		$this->assertSame( "The plugin's tables could not be created: Boom", $header['text'] );
	}

	public function test_amber_background_tasks(): void {
		$this->index_fixture();
		$this->set_all( array( 'queued' => 1 ) );
		State::update( array( 'drain_ran' => time() - 2 * HOUR_IN_SECONDS ) );
		$header = Status::header();
		$this->assertSame( 'amber', $header['colour'] );
		$this->assertSame( 'Background tasks are not running, so 7 changed posts are waiting. Check Site Health → Status, or press Rebuild index.', $header['text'] );
	}

	public function test_running_job_or_fresh_drain_is_not_stale(): void {
		$this->index_fixture();
		$this->set_all( array( 'queued' => 1 ) );
		State::update( array( 'drain_ran' => time() - 2 * HOUR_IN_SECONDS ) );
		update_option( 'perflinking_job_index', array( 'running' => true ) );
		$this->assertSame( 'green', Status::header()['colour'] );
	}

	public function test_amber_failed_links_to_not_read(): void {
		$this->index_fixture();
		global $wpdb;
		$wpdb->update( Lifecycle::table( 'posts' ), array( 'state' => 'failed' ), array( 'post_id' => $this->ids['A'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		Status::reset_memo();
		$header = Status::header();
		$this->assertSame( '1 post could not be read', $header['text'] );
		$this->assertStringContainsString( 'tools.php?page=performant-internal-linking&view=not-read', $header['link'] );
	}

	public function test_amber_last_run_error(): void {
		$this->built_state(
			array(
				'last_result' => 'error',
				'last_error'  => 'Out of memory',
			)
		);
		$this->assertSame( 'The last index run stopped: Out of memory. Press Rebuild index.', Status::header()['text'] );
	}

	public function test_amber_posts_cap(): void {
		$this->index_fixture();
		add_filter( 'perflinking_max_posts', static fn() => 5 );
		$this->set_all( array( 'queued' => 0 ) );
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'posts' ) . ' LIMIT 2' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		State::update( array( 'total' => 7 ) );
		Status::reset_memo();
		$header = Status::header();
		$this->assertSame( '5 of 7 posts are in the index', $header['text'] );
		$this->assertSame( 'Raise the limit with the `perflinking_max_posts` filter.', $header['fix'] );
	}

	public function test_amber_phrases_cap(): void {
		$this->index_fixture();
		$this->assertGreaterThan( 2, (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table( 'phrases' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		add_filter( 'perflinking_max_phrases', static fn() => 2 );
		$header = Status::header();
		$this->assertSame( 'The phrases table is full (2 rows), so newer posts may be missing from suggestions or counts', $header['text'] );
		$this->assertSame( 'Raise the limit with the `perflinking_max_phrases` filter.', $header['fix'] );
	}

	public function test_amber_types_changed(): void {
		$this->built_state( array( 'types_changed' => true ) );
		$this->assertSame( 'Content types changed. Rebuild the index to apply.', Status::header()['text'] );
	}

	public function test_green_on_the_fixture(): void {
		$this->index_fixture();
		$header = Status::header();
		$date   = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), State::get()['last_run'] );
		$this->assertSame( 'green', $header['colour'] );
		$this->assertSame( "Index built {$date}: 7 posts, 4 orphans.", $header['text'] );
	}

	public function test_front_page_is_not_an_orphan(): void {
		$this->index_fixture();
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['G'] );
		Status::reset_memo();
		$this->assertSame( 3, Status::counts()['orphans'] );
		$this->assertStringContainsString( '3 orphans', Status::header()['text'] );
	}

	public function test_green_mentions_waiting_rows(): void {
		$this->index_fixture();
		global $wpdb;
		$wpdb->update( Lifecycle::table( 'posts' ), array( 'queued' => 1 ), array( 'post_id' => $this->ids['A'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		Status::reset_memo();
		$this->assertStringEndsWith( ' 1 waiting to be read.', Status::header()['text'] );
	}

	public function test_red_beats_failed(): void {
		$this->index_fixture();
		$this->set_all( array( 'state' => 'failed' ) );
		State::update( array( 'table_error' => 'x' ) );
		$this->assertSame( 'red', Status::header()['colour'] );
	}

	public function test_failed_beats_types_changed(): void {
		$this->index_fixture();
		$this->set_all( array( 'state' => 'failed' ) );
		State::update( array( 'types_changed' => true ) );
		$this->assertStringContainsString( 'could not be read', Status::header()['text'] );
	}

	public function test_built_index_makes_at_most_five_queries(): void {
		$this->index_fixture();
		global $wpdb;
		wp_cache_delete( State::OPTION, 'options' );
		$before = $wpdb->num_queries;
		Status::header();
		$this->assertLessThanOrEqual( 5, $wpdb->num_queries - $before );
	}
}

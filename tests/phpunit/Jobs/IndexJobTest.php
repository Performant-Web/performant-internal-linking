<?php
/**
 * Tests for the index run.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Jobs;

use Performant\InternalLinking\EventLog;
use Performant\InternalLinking\Index\Links;
use Performant\InternalLinking\Jobs\IndexJob;
use Performant\InternalLinking\Jobs\Runner;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\State;
use Performant\InternalLinking\Tests\Fixtures\LinkingFixture;
use WP_UnitTestCase;

/**
 * Covers Jobs\IndexJob.
 */
class IndexJobTest extends WP_UnitTestCase {

	/**
	 * Fixture ids.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
		IndexJob::register();
		\Performant\InternalLinking\Settings::flush();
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
	}

	public function tear_down() {
		EventLog::save();
		remove_all_filters( 'perflinking_max_posts' );
		delete_option( 'perflinking_built' );
		delete_option( 'perflinking_job_index' );
		delete_option( 'perflinking_job_scan' );
		Runner::stop_recurring( 'drain' );
		parent::tear_down();
	}

	private function run_index(): void {
		$this->assertTrue( IndexJob::start() );
		Runner::run_to_end( 'index' );
	}

	private function table(): string {
		return Lifecycle::table( 'posts' );
	}

	private function rows( string $where = '1=1' ): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $this->table() . ' WHERE ' . $where ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	private function row( string $key ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $this->table() . ' WHERE post_id = %d', $this->ids[ $key ] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	public function test_full_run_on_the_fixture(): void {
		$before = array();
		foreach ( $this->ids as $key => $id ) {
			$before[ $key ] = get_post_field( 'post_content', $id );
		}
		$this->run_index();

		$this->assertSame( 7, $this->rows() );
		$this->assertSame( 7, $this->rows( "state = 'indexed'" ) );
		$this->assertNull( $this->row( 'H' ) );
		$this->assertNull( $this->row( 'I' ) );
		$this->assertSame( '1', get_option( 'perflinking_built' ) );
		$this->assertSame( 1, (int) $this->row( 'D' )['in_menu'] );
		$this->assertSame( 1, (int) $this->row( 'F' )['left_out'] );
		$this->assertSame( 1, (int) $this->row( 'A' )['in_links'] );
		$this->assertNotFalse( wp_next_scheduled( 'perflinking_job_drain' ) );
		$state = State::get();
		$this->assertSame( 'ok', $state['last_result'] );
		$this->assertSame( 7, $state['total'] );
		foreach ( $this->ids as $key => $id ) {
			$this->assertSame( $before[ $key ], get_post_field( 'post_content', $id ) );
		}
	}

	public function test_cap_keeps_the_newest(): void {
		add_filter( 'perflinking_max_posts', static fn() => 5 );
		$this->run_index();
		$this->assertSame( 5, $this->rows() );
		$this->assertSame( 7, State::get()['total'] );
		global $wpdb;
		$kept = $wpdb->get_col( 'SELECT post_id FROM ' . $this->table() . ' ORDER BY modified DESC' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$all  = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE ID IN (" . implode( ',', array_map( 'intval', array_intersect_key( $this->ids, array_flip( array( 'A', 'B', 'C', 'D', 'E', 'F', 'G' ) ) ) ) ) . ') ORDER BY post_modified_gmt DESC, ID DESC LIMIT 5' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$this->assertEqualsCanonicalizing( $all, $kept );
	}

	public function test_busy(): void {
		$this->assertTrue( IndexJob::start() );
		$second = IndexJob::start();
		$this->assertWPError( $second );
		$this->assertSame( 'perflinking_busy', $second->get_error_code() );
		Runner::cancel( 'index' );
		Runner::run_batch( 'index', false );

		update_option( 'perflinking_job_scan', array( 'running' => true ) );
		$third = IndexJob::start();
		$this->assertWPError( $third );
		$this->assertSame( 'perflinking_busy', $third->get_error_code() );
	}

	public function test_batch_sizes(): void {
		add_filter( 'perflinking_max_posts', static fn() => 1000 );
		$this->factory()->post->create_many( 520, array( 'post_content' => 'x' ) );
		$this->assertTrue( IndexJob::start() );
		Runner::run_batch( 'index', false );
		$this->assertLessThanOrEqual( 500, $this->rows() );
		$this->assertSame( 500, $this->rows() );
		Runner::run_to_end( 'index' ); // Finish the walk.
		$this->assertGreaterThan( 520, $this->rows() );

		global $wpdb;
		$wpdb->query( 'UPDATE ' . $this->table() . " SET queued = 1, state = 'new'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$this->assertTrue( IndexJob::start() );
		do {
			Runner::run_batch( 'index', false );
		} while ( 'read' !== ( \Performant\InternalLinking\Tests\Jobs\store_state()['step'] ?? '' ) );
		Runner::run_batch( 'index', false );
		$this->assertSame( 50, $this->rows( "state <> 'new'" ) );
	}

	public function test_cancel_in_first_inventory(): void {
		add_filter( 'perflinking_max_posts', static fn() => 1000 );
		$this->factory()->post->create_many( 520, array( 'post_content' => 'x' ) );
		$this->assertTrue( IndexJob::start() );
		Runner::run_batch( 'index', false );
		IndexJob::cancel();
		Runner::run_batch( 'index', false );
		$this->assertFalse( get_option( 'perflinking_built' ) );
		$this->assertSame( 500, $this->rows() );
		$this->run_index();
		$this->assertGreaterThan( 520, $this->rows() );
	}

	public function test_cancel_before_menus_marks_menus_dirty(): void {
		$this->assertTrue( IndexJob::start() );
		Runner::run_batch( 'index', false );
		$this->assertSame( 'menus', \Performant\InternalLinking\Tests\Jobs\store_state()['step'] );
		IndexJob::cancel();
		Runner::run_batch( 'index', false );
		$this->assertTrue( State::get()['menus_dirty'] );
		$this->assertFalse( Runner::is_running( 'index' ) );
	}

	public function test_cancel_during_read_keeps_results(): void {
		$this->assertTrue( IndexJob::start() );
		do {
			Runner::run_batch( 'index', false );
		} while ( 'read' !== \Performant\InternalLinking\Tests\Jobs\store_state()['step'] );
		Runner::run_batch( 'index', false );
		IndexJob::cancel();
		Runner::run_batch( 'index', false );
		$this->assertSame( 7, $this->rows( "state = 'indexed'" ) + $this->rows( 'queued = 1' ) - $this->rows( "state = 'indexed' AND queued = 1" ) );
	}

	public function test_unpublished_post_is_removed(): void {
		$this->run_index();
		wp_update_post(
			array(
				'ID'          => $this->ids['A'],
				'post_status' => 'draft',
			)
		);
		$this->run_index();
		$this->assertNull( $this->row( 'A' ) );
		$this->assertSame( 0, (int) $this->row( 'D' )['in_links'] );
		global $wpdb;
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Lifecycle::table( 'links' ) . ' WHERE source_id = %d OR target_id = %d', $this->ids['A'], $this->ids['A'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}
}

/**
 * The index job's saved state.
 *
 * @return array<string,mixed>
 */
function store_state(): array { // phpcs:ignore
	return \Performant\InternalLinking\Jobs\Store::load( 'index' )['state'];
}

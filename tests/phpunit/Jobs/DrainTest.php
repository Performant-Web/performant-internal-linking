<?php
/**
 * Tests for the drain.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Jobs;

use Performant\InternalLinking\EventLog;
use Performant\InternalLinking\Index\Indexer;
use Performant\InternalLinking\Index\Links;
use Performant\InternalLinking\Jobs\Drain;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Plugin;
use Performant\InternalLinking\State;
use Performant\InternalLinking\Suggest\Ranker;
use Performant\InternalLinking\Tests\Fixtures\LinkingFixture;
use Performant\InternalLinking\Text\Extractor;
use Performant\InternalLinking\Text\Normalizer;
use WP_UnitTestCase;

/**
 * Covers Jobs\Drain.
 */
class DrainTest extends WP_UnitTestCase {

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
		delete_option( State::OPTION );
		delete_option( 'perflinking_job_index' );
		delete_option( 'perflinking_job_scan' );
		update_option( 'perflinking_built', 1 );
		Links::reset_memo();
		update_option( 'home', 'http://garden.test' );
		$this->set_permalink_structure( '/%postname%/' );
		$this->ids = LinkingFixture::create();
		$indexer   = new Indexer( new Extractor(), new Normalizer( 'en_US' ) );
		foreach ( array( 'A', 'B', 'C', 'D', 'E', 'F', 'G' ) as $key ) {
			$this->insert( $this->ids[ $key ], array( 'queued' => 1 ) );
		}
		foreach ( $this->ids as $id ) {
			$indexer->read( $id );
		}
		State::update( array( 'chores_ran' => time() - HOUR_IN_SECONDS ) );
	}

	public function tear_down() {
		EventLog::save();
		delete_option( 'perflinking_built' );
		remove_all_filters( 'perflinking_max_posts' );
		parent::tear_down();
	}

	private function insert( int $id, array $extra = array() ): void {
		global $wpdb;
		$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Lifecycle::table( 'posts' ),
			array_merge(
				array(
					'post_id'   => $id,
					'post_type' => 'post',
					'modified'  => '2026-01-01 00:00:00',
					'state'     => 'new',
				),
				$extra
			)
		);
	}

	private function row( string $key ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Lifecycle::table( 'posts' ) . ' WHERE post_id = %d', $this->ids[ $key ] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	private function set( string $key, array $data ): void {
		global $wpdb;
		$wpdb->update( Lifecycle::table( 'posts' ), $data, array( 'post_id' => $this->ids[ $key ] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function rows( string $table, string $where = '1=1' ): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table( $table ) . ' WHERE ' . $where ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * An old drain time (so the write is a change) and the state read from the database, job options primed.
	 */
	private function cold_state(): void {
		State::update( array( 'drain_ran' => time() - 600 ) );
		wp_cache_delete( State::OPTION, 'options' );
		\Performant\InternalLinking\Jobs\Runner::is_running( 'index' );
		\Performant\InternalLinking\Jobs\Runner::is_running( 'scan' );
	}

	public function test_idle_run_makes_three_queries(): void {
		global $wpdb;
		$this->cold_state();
		$before = $wpdb->num_queries;
		Drain::run();
		$this->assertSame( 3, $wpdb->num_queries - $before );
		$this->assertEqualsWithDelta( time(), State::get()['drain_ran'], 5 );
	}

	public function test_running_index_job_skips_reading(): void {
		global $wpdb;
		update_option( 'perflinking_job_index', array( 'running' => true ) );
		$this->set( 'E', array( 'queued' => 1 ) );
		$this->cold_state();
		$before = $wpdb->num_queries;
		Drain::run();
		$this->assertSame( 2, $wpdb->num_queries - $before );
		$this->assertSame( '1', $this->row( 'E' )['queued'] );
	}

	public function test_queued_row_is_read(): void {
		$old = '2020-01-01 00:00:00';
		$this->set(
			'E',
			array(
				'queued'  => 1,
				'indexed' => $old,
			)
		);
		Drain::run();
		$row = $this->row( 'E' );
		$this->assertSame( 'indexed', $row['state'] );
		$this->assertSame( '0', $row['queued'] );
		$this->assertGreaterThan( $old, $row['indexed'] );
	}

	public function test_gone_row_is_removed(): void {
		$this->set(
			'A',
			array(
				'gone'   => 1,
				'queued' => 1,
			)
		);
		Drain::run();
		$this->assertSame( array(), $this->row( 'A' ) );
		$this->assertSame( 0, $this->rows( 'phrases', 'post_id = ' . $this->ids['A'] ) );
		$this->assertSame( 0, $this->rows( 'links', 'source_id = ' . $this->ids['A'] . ' OR target_id = ' . $this->ids['A'] ) );
		$this->assertSame( '0', $this->row( 'D' )['in_links'] );
	}

	public function test_republished_row_is_read_again(): void {
		$this->set(
			'A',
			array(
				'gone'   => 0,
				'queued' => 1,
			)
		);
		Drain::run();
		$this->assertSame( 'indexed', $this->row( 'A' )['state'] );
		$this->assertGreaterThan( 0, $this->rows( 'phrases', 'post_id = ' . $this->ids['A'] ) );
		$this->assertSame( '1', $this->row( 'A' )['in_links'] );
	}

	public function test_batch_is_fifty_newest(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'posts' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		for ( $i = 1; $i <= 60; $i++ ) {
			$this->insert(
				900000 + $i,
				array(
					'queued'   => 1,
					'modified' => gmdate( 'Y-m-d H:i:s', 1700000000 + $i ),
				)
			);
		}
		Drain::run();
		$this->assertSame( 10, $this->rows( 'posts', 'queued = 1' ) );
		$this->assertSame( 10, $this->rows( 'posts', 'queued = 1 AND post_id <= 900010' ) );
	}

	public function test_daily_chores(): void {
		global $wpdb;
		add_filter(
			'perflinking_max_posts',
			static function () {
				return 5;
			}
		);
		State::update( array( 'chores_ran' => time() - 25 * HOUR_IN_SECONDS ) );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Lifecycle::table( 'suggestions' ),
			array(
				'target_id' => 1,
				'source_id' => 2,
				'source'    => 'title',
				'anchor'    => 'x',
				'before'    => '',
				'after'     => '',
				'created'   => gmdate( 'Y-m-d H:i:s', time() - 8 * DAY_IN_SECONDS ),
			)
		);
		for ( $i = 1; $i <= 2001; $i++ ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				Lifecycle::table( 'changes' ),
				array(
					'source_id' => 1,
					'target_id' => 2,
					'anchor'    => 'a',
					'url'       => 'u',
					'created'   => '2026-01-01 00:00:00',
				)
			);
		}
		$first = (int) $wpdb->get_var( 'SELECT MIN(id) FROM ' . Lifecycle::table( 'changes' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$this->set( 'A', array( 'modified' => '2020-01-01 00:00:00' ) );
		$this->set( 'B', array( 'modified' => '2020-01-02 00:00:00' ) );
		Drain::run();
		$this->assertSame( 0, $this->rows( 'suggestions' ) );
		$this->assertSame( 2000, $this->rows( 'changes' ) );
		$this->assertSame( 0, $this->rows( 'changes', 'id = ' . $first ) );
		$a = $this->row( 'A' );
		$b = $this->row( 'B' );
		// Marked gone and queued by the chores; removal waits for a later run.
		$this->assertSame( array( '1', '1', '1', '1' ), array( $a['gone'], $a['queued'], $b['gone'], $b['queued'] ) );
		$this->assertEqualsWithDelta( time(), State::get()['chores_ran'], 5 );
	}

	public function test_dirty_menus_are_recomputed(): void {
		$this->set( 'D', array( 'in_menu' => 0 ) );
		State::update( array( 'menus_dirty' => true ) );
		Drain::run();
		$this->assertSame( '1', $this->row( 'D' )['in_menu'] );
		$this->assertEmpty( State::get()['menus_dirty'] );
	}

	public function test_boot_hooks_drain_only_when_built(): void {
		$booted = new \ReflectionProperty( Plugin::class, 'booted' );
		$booted->setAccessible( true );
		remove_all_actions( 'perflinking_job_drain' );
		delete_option( 'perflinking_built' );
		$booted->setValue( null, false );
		Plugin::boot();
		$this->assertFalse( has_action( 'perflinking_job_drain' ) );
		update_option( 'perflinking_built', 1 );
		$booted->setValue( null, false );
		Plugin::boot();
		$this->assertNotFalse( has_action( 'perflinking_job_drain', array( Drain::class, 'run' ) ) );
	}

	public function test_activation_schedules_drain_once(): void {
		wp_clear_scheduled_hook( 'perflinking_job_drain' );
		Lifecycle::activate();
		Lifecycle::activate();
		$this->assertNotFalse( wp_next_scheduled( 'perflinking_job_drain' ) );

		$count = 0;
		foreach ( _get_cron_array() as $hooks ) {
			$count += isset( $hooks['perflinking_job_drain'] ) ? 1 : 0;
		}
		$this->assertSame( 1, $count );
	}

	/**
	 * SPEC §8 F3: a link inserted in the editor and saved is counted once the drain has run.
	 */
	public function test_inserted_and_saved_link_is_counted_after_the_drain(): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $user );
		}
		wp_set_current_user( $user );

		$suggestion = $this->suggestion_for( $this->ids['E'], $this->ids['A'] );
		$this->assertNotNull( $suggestion );
		$anchor = $suggestion['anchor'];
		$link   = '<a href="' . get_permalink( $this->ids['A'] ) . '">' . $anchor . '</a>';
		$count  = 0;
		$saved  = str_replace( $anchor, $link, get_post( $this->ids['E'] )->post_content, $count );
		$this->assertSame( 1, $count );

		wp_update_post(
			array(
				'ID'           => $this->ids['E'],
				'post_content' => $saved,
			)
		);
		$this->assertSame( '1', $this->row( 'E' )['queued'] );
		$this->assertSame( '1', $this->row( 'A' )['in_links'] );
		$this->assertSame( '0', $this->row( 'E' )['out_internal'] );

		Drain::run();

		$this->assertSame( '2', $this->row( 'A' )['in_links'] );
		$this->assertSame( '1', $this->row( 'E' )['out_internal'] );
		$this->assertSame( 1, $this->rows( 'links', 'source_id = ' . $this->ids['E'] . ' AND target_id = ' . $this->ids['A'] . ' AND n = 1' ) );
	}

	/**
	 * The suggestion from Ranker for one target, as the panel's request gets it.
	 *
	 * @param int $source_id The post being edited.
	 * @param int $target_id The target to find.
	 * @return array<string,mixed>|null
	 */
	private function suggestion_for( int $source_id, int $target_id ): ?array {
		$source = get_post( $source_id );
		$result = ( new Ranker( new Normalizer( 'en_US' ) ) )->suggest( $source, array( '' => $source->post_content ) );
		foreach ( $result['suggestions'] as $item ) {
			if ( (int) $item['target_id'] === $target_id ) {
				return $item;
			}
		}
		return null;
	}
}

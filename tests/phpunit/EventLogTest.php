<?php
/**
 * Tests for the event log: capped, dated entries by post id.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests;

use Performant\InternalLinking\EventLog;
use WP_UnitTestCase;

/**
 * Covers EventLog.
 */
class EventLogTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		EventLog::reset();
		delete_option( EventLog::OPTION );
	}

	public function tear_down() {
		EventLog::reset();
		delete_option( EventLog::OPTION );
		parent::tear_down();
	}

	private function entry( int $seconds_ago, string $message = 'm' ): array {
		return array(
			't'       => gmdate( 'Y-m-d H:i:s', time() - $seconds_ago ),
			'type'    => 'search',
			'message' => $message,
			'ids'     => array(),
		);
	}

	public function test_three_records_save_once_on_shutdown() {
		update_option( EventLog::OPTION, array(), false ); // an existing option, so the change fires update_option_*.
		$writes = 0;
		add_action(
			'update_option_' . EventLog::OPTION,
			static function () use ( &$writes ) {
				++$writes;
			}
		);

		EventLog::record( 'index_run', 'first', array( 1 ) );
		EventLog::record( 'post_failed', 'second', array( 2, 3 ) );
		EventLog::record( 'insert', 'third' );
		$this->assertSame( 0, $writes, 'Nothing is written before shutdown.' );

		$this->assertNotFalse( has_action( 'shutdown', array( EventLog::class, 'save' ) ) );
		// Calling save() directly: firing do_action( 'shutdown' ) would run core's output-buffer shutdown too.
		EventLog::save();

		$this->assertSame( 1, $writes );
		$stored = get_option( EventLog::OPTION );
		$this->assertCount( 3, $stored );
		$this->assertSame( 'index_run', $stored[0]['type'] );
		$this->assertSame( 'first', $stored[0]['message'] );
		$this->assertSame( array( 1 ), $stored[0]['ids'] );
		$this->assertSame( array( 2, 3 ), $stored[1]['ids'] );
		$this->assertSame( 'insert', $stored[2]['type'] );
		$this->assertSame( array(), $stored[2]['ids'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $stored[0]['t'] );
	}

	public function test_entries_older_than_30_days_are_dropped() {
		update_option( EventLog::OPTION, array( $this->entry( 31 * DAY_IN_SECONDS, 'old' ), $this->entry( 29 * DAY_IN_SECONDS, 'kept' ) ), false );
		EventLog::record( 'search', 'new' );
		EventLog::save();

		$messages = wp_list_pluck( get_option( EventLog::OPTION ), 'message' );
		$this->assertSame( array( 'kept', 'new' ), $messages );
	}

	public function test_cap_keeps_newest_1000_and_drops_oldest_by_t() {
		$seed = array();
		for ( $i = 0; $i < 1000; $i++ ) {
			$seed[] = $this->entry( 1000 - $i, 'seed' . $i );
		}
		update_option( EventLog::OPTION, $seed, false );

		EventLog::record( 'search', 'extra' );
		EventLog::save();

		$stored = get_option( EventLog::OPTION );
		$this->assertCount( 1000, $stored );
		$this->assertSame( 'seed1', $stored[0]['message'] );
		$this->assertSame( 'extra', $stored[999]['message'] );
	}

	public function test_first_record_adds_the_shutdown_hook() {
		$this->assertFalse( has_action( 'shutdown', array( EventLog::class, 'save' ) ) );

		EventLog::record( 'search', 'x' );

		$this->assertNotFalse( has_action( 'shutdown', array( EventLog::class, 'save' ) ) );
	}

	public function test_save_with_nothing_pending_makes_no_query() {
		global $wpdb;
		update_option( EventLog::OPTION, array( $this->entry( 60, 'kept' ) ), false );
		$queries = $wpdb->num_queries;

		EventLog::save();

		$this->assertSame( $queries, $wpdb->num_queries );
		$this->assertSame( array( 'kept' ), wp_list_pluck( get_option( EventLog::OPTION ), 'message' ) );
	}

	public function test_reset_discards_pending_entries_and_the_hook() {
		EventLog::record( 'search', 'leftover' );

		EventLog::reset();

		$this->assertFalse( has_action( 'shutdown', array( EventLog::class, 'save' ) ) );
		$this->assertSame( array(), EventLog::recent( 10 ) );
	}

	public function test_message_is_cut_to_200_characters() {
		EventLog::record( 'search', str_repeat( 'a', 300 ) );
		EventLog::save();

		$this->assertSame( 200, mb_strlen( get_option( EventLog::OPTION )[0]['message'] ) );
	}

	public function test_recent_returns_newest_first() {
		EventLog::record( 'search', 'one' );
		EventLog::record( 'search', 'two' );
		EventLog::record( 'search', 'three' );

		$this->assertSame( array( 'three', 'two' ), wp_list_pluck( EventLog::recent( 2 ), 'message' ) );
		EventLog::save();
	}

	public function test_option_is_not_autoloaded() {
		EventLog::record( 'search', 'x' );
		EventLog::save();

		$this->assertArrayNotHasKey( EventLog::OPTION, wp_load_alloptions() );
	}

	public function test_unreadable_option_reads_as_empty() {
		update_option( EventLog::OPTION, 'not an array', false );
		EventLog::record( 'search', 'fresh' );
		EventLog::save();

		$this->assertSame( array( 'fresh' ), wp_list_pluck( get_option( EventLog::OPTION ), 'message' ) );
	}
}

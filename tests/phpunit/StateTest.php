<?php
/**
 * Tests for the run-state store.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests;

use Performant\InternalLinking\State;
use WP_UnitTestCase;

/**
 * Covers State.
 */
class StateTest extends WP_UnitTestCase {

	public function test_update_merges_keys() {
		State::update( array( 'a' => 1 ) );
		State::update( array( 'b' => 2 ) );
		$this->assertSame(
			array(
				'a' => 1,
				'b' => 2,
			),
			State::get()
		);
		State::update( array( 'a' => null ) );
		$this->assertSame( array( 'b' => 2 ), State::get() );
	}

	public function test_stored_as_json_string_with_autoload_off() {
		global $wpdb;
		State::update( array( 'a' => 1 ) );
		$this->assertSame( '{"a":1}', get_option( State::OPTION ) );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", State::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertNotContains( $autoload, array( 'yes', 'on', 'auto', 'auto-on' ) );
	}

	public function test_corrupt_value_reads_as_empty() {
		update_option( State::OPTION, '{not json', false );
		$this->assertSame( array(), State::get() );
		update_option( State::OPTION, '"str"', false );
		$this->assertSame( array(), State::get() );
	}
}

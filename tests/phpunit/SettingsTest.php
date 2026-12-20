<?php
/**
 * Tests for the settings reader.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests;

use Performant\InternalLinking\Settings;
use WP_UnitTestCase;

/**
 * Covers Settings.
 */
class SettingsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Settings::flush();
	}

	public function test_defaults() {
		delete_option( Settings::OPTION );
		Settings::flush();
		$this->assertSame(
			array(
				'excluded_types' => array(),
				'link_limit'     => 10,
				'ignored'        => array(),
			),
			Settings::get()
		);
	}

	public function test_stored_values_are_read() {
		$stored = array(
			'excluded_types' => array( 'page' ),
			'link_limit'     => '5',
		);
		update_option( Settings::OPTION, $stored, false );
		Settings::flush();
		$this->assertSame( array( 'page' ), Settings::get()['excluded_types'] );
		$this->assertSame( 5, Settings::get()['link_limit'] );
	}

	public function test_read_from_the_database_once() {
		global $wpdb;
		update_option( Settings::OPTION, array( 'link_limit' => 7 ), false );
		wp_cache_flush();
		Settings::flush();
		$before = $wpdb->num_queries;
		Settings::get();
		$first = $wpdb->num_queries;
		Settings::get();
		Settings::get();
		$this->assertGreaterThan( $before, $first );
		$this->assertSame( $first, $wpdb->num_queries );
	}

	public function test_autoload_is_off() {
		global $wpdb;
		update_option( Settings::OPTION, array( 'link_limit' => 7 ), false );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Settings::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertNotContains( $autoload, array( 'yes', 'on', 'auto', 'auto-on' ) );
	}
}

<?php
/**
 * Tests for the settings reader.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests;

use Performant\InternalLinking\Jobs\Runner;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Settings;
use Performant\InternalLinking\State;
use Performant\InternalLinking\Status;
use Performant\InternalLinking\Tests\Fixtures\LinkingFixture;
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

	/**
	 * Every bad field answers 400 naming it.
	 *
	 * @dataProvider bad_saves
	 * @param string              $field Field named.
	 * @param array<string,mixed> $given Arguments.
	 */
	public function test_bad_saves_name_the_field_and_store_nothing( string $field, array $given ): void {
		update_option( Settings::OPTION, array( 'link_limit' => 7 ), false );
		Settings::flush();
		$result = Settings::save( $given );
		$this->assertWPError( $result );
		$this->assertSame( 'perflinking_invalid', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( $field, $result->get_error_data()['field'] );
		$this->assertSame( array( 'link_limit' => 7 ), get_option( Settings::OPTION ) );
	}

	/**
	 * The bad saves.
	 *
	 * @return array<string,array{string,array<string,mixed>}>
	 */
	public static function bad_saves(): array {
		return array(
			'limit 0'      => array( 'link_limit', array( 'link_limit' => 0 ) ),
			'limit 101'    => array( 'link_limit', array( 'link_limit' => 101 ) ),
			'long phrase'  => array( 'ignored', array( 'ignored' => array( str_repeat( 'a', 81 ) ) ) ),
			'201 phrases'  => array( 'ignored', array( 'ignored' => array_map( 'strval', range( 1, 201 ) ) ) ),
			'unknown type' => array( 'excluded_types', array( 'excluded_types' => array( 'nope' ) ) ),
			'every type'   => array( 'excluded_types', array( 'excluded_types' => array( 'post', 'page' ) ) ),
			'bad first'    => array(
				'link_limit',
				array(
					'ignored'    => array( str_repeat( 'a', 81 ) ),
					'link_limit' => 0,
				),
			),
		);
	}

	public function test_valid_save_is_stored_and_read_back(): void {
		global $wpdb;
		$result = Settings::save(
			array(
				'excluded_types' => array( 'page', 'page' ),
				'link_limit'     => 5,
				'ignored'        => array( ' Shipping Policy ', 'shipping policy', '' ),
			)
		);
		$this->assertSame( array( 'page' ), $result['excluded_types'] );
		$this->assertSame( array( 'Shipping Policy' ), Settings::get()['ignored'] );
		$this->assertSame( 5, Settings::get()['link_limit'] );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Settings::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertNotContains( $autoload, array( 'yes', 'on', 'auto', 'auto-on' ) );
	}

	public function test_content_type_change_flags_the_header_only_when_built(): void {
		Lifecycle::ensure();
		delete_option( State::OPTION );
		delete_option( 'perflinking_built' );
		Settings::save( array( 'excluded_types' => array( 'post' ) ) );
		$this->assertEmpty( State::get()['types_changed'] ?? null );

		update_option( 'perflinking_built', '1' );
		Settings::save( array( 'excluded_types' => array( 'post' ) ) );
		$this->assertEmpty( State::get()['types_changed'] ?? null );
		Settings::save( array( 'excluded_types' => array( 'page' ) ) );
		$this->assertNotEmpty( State::get()['types_changed'] );
		Status::reset_memo();
		$this->assertSame( 'Content types changed. Rebuild the index to apply.', Status::header()['text'] );
	}

	public function test_same_list_or_other_field_does_not_flag(): void {
		update_option( 'perflinking_built', '1' );
		Settings::save( array( 'excluded_types' => array( 'post' ) ) );
		State::update( array( 'types_changed' => false ) );
		Settings::save( array( 'excluded_types' => array( 'post' ) ) );
		Settings::save( array( 'link_limit' => 3 ) );
		$this->assertEmpty( State::get()['types_changed'] );
	}

	public function test_only_pages_are_indexed(): void {
		global $wpdb;
		Lifecycle::ensure();
		update_option( 'home', 'http://garden.test' );
		$this->set_permalink_structure( '/%postname%/' );
		$ids = LinkingFixture::create();
		$all = array_values( array_diff( array_filter( get_post_types(), 'is_post_type_viewable' ), array( 'page', 'attachment' ) ) );
		$this->assertNotWPError( Settings::save( array( 'excluded_types' => $all ) ) );
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		rest_get_server()->dispatch( new \WP_REST_Request( 'POST', '/performant-linking/v1/index' ) );
		Runner::run_to_end( 'index' );
		$rows = $wpdb->get_col( 'SELECT post_id FROM ' . Lifecycle::table( 'posts' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$this->assertSame( array( (string) $ids['D'] ), $rows );
	}
}

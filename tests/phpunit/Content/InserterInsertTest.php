<?php
/**
 * Tests for Inserter::insert() (SPEC §8 F5) on the linking fixture.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Content;

use Performant\InternalLinking\Content\Changes;
use Performant\InternalLinking\Content\Inserter;
use Performant\InternalLinking\EventLog;
use Performant\InternalLinking\Index\Links;
use Performant\InternalLinking\Jobs\IndexJob;
use Performant\InternalLinking\Jobs\Runner;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Settings;
use Performant\InternalLinking\State;
use Performant\InternalLinking\Tests\Fixtures\LinkingFixture;
use Performant\InternalLinking\Tests\Fixtures\OurQueries;
use WP_UnitTestCase;

/**
 * Covers the insert and each line of the check table.
 */
class InserterInsertTest extends WP_UnitTestCase {

	/**
	 * Fixture ids keyed A to I.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	/**
	 * An administrator who may use unfiltered HTML.
	 *
	 * @var int
	 */
	private int $admin;

	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
		IndexJob::register();
		Settings::flush();
		global $wpdb;
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DELETE FROM ' . Lifecycle::table( $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		}
		delete_option( State::OPTION );
		delete_option( 'perflinking_built' );
		delete_option( 'perflinking_job_index' );
		Links::reset_memo();
		update_option( 'home', 'http://garden.test' );
		$this->set_permalink_structure( '/%postname%/' );
		$this->ids = LinkingFixture::create();
		$this->assertTrue( IndexJob::start() );
		Runner::run_to_end( 'index' );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $this->admin ); // Only a super admin has unfiltered_html on a network.
		}
		wp_set_current_user( $this->admin );
	}

	public function tear_down() {
		EventLog::save();
		remove_all_filters( 'perflinking_can_edit' );
		remove_all_filters( 'wp_insert_post_data' );
		delete_option( 'perflinking_built' );
		delete_option( 'perflinking_job_index' );
		Runner::stop_recurring( 'drain' );
		parent::tear_down();
	}

	private function content( string $key = 'E' ): string {
		clean_post_cache( $this->ids[ $key ] );
		return (string) get_post_field( 'post_content', $this->ids[ $key ], 'raw' );
	}

	private function insert( string $anchor = 'compost heap', string $source = 'E', string $target = 'C' ) {
		return Inserter::insert( $this->ids[ $source ], $this->ids[ $target ], $anchor );
	}

	private function assert_refused( $result, string $code, int $status ): void {
		$this->assertWPError( $result );
		$this->assertSame( 'perflinking_' . $code, $result->get_error_code() );
		$this->assertSame( $status, $result->get_error_data()['status'] );
	}

	public function test_inserts_the_link_and_records_it(): void {
		$before = $this->content();
		$fired  = array();
		add_action(
			'perflinking_link_inserted',
			static function ( ...$args ) use ( &$fired ) {
				$fired[] = $args;
			},
			10,
			3
		);
		$result = $this->insert();

		$this->assertIsArray( $result );
		$url  = esc_url( get_permalink( $this->ids['C'] ) );
		$open = 'A <a href="' . $url . '">compost heap</a> helps';
		$this->assertSame( str_replace( 'A compost heap helps', $open, $before ), $this->content() );
		$this->assertStringContainsString( '<code>compost heap</code>', $this->content() );
		$this->assertSame( 1, (int) $this->in_links( 'C' ) );
		$this->assertSame( array( array( $result['id'], $this->ids['E'], $this->ids['C'] ) ), $fired );
		$this->assertSame( $url, Changes::get( $result['id'] )['url'] );
		$this->assertSame( 1, Changes::total() );
		$this->assertTrue( $result['revision'] );
		$contents = array_column( wp_get_post_revisions( $this->ids['E'] ), 'post_content' );
		$this->assertContains( $before, $contents );
		$this->assertContains( $this->content(), $contents );
	}

	private function in_links( string $key ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT in_links FROM ' . Lifecycle::table( 'posts' ) . ' WHERE post_id = %d', $this->ids[ $key ] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	public function test_not_tracked_or_left_out_is_404(): void {
		$before = $this->content();
		$this->assert_refused( $this->insert( 'compost heap', 'E', 'F' ), 'not_found', 404 );
		$this->assert_refused( $this->insert( 'compost heap', 'F', 'C' ), 'not_found', 404 );
		$this->assert_refused( Inserter::insert( $this->ids['E'], 999999, 'x' ), 'not_found', 404 );
		$this->assertSame( $before, $this->content() );
	}

	public function test_cannot_edit(): void {
		$before = $this->content();
		add_filter( 'perflinking_can_edit', '__return_false' );
		$this->assert_refused( $this->insert(), 'cannot_edit', 409 );
		$this->assertSame( $before, $this->content() );
	}

	public function test_locked_by_another_user(): void {
		$before = $this->content();
		$other  = self::factory()->user->create( array( 'role' => 'editor' ) );
		update_post_meta( $this->ids['E'], '_edit_lock', time() . ':' . $other );
		$this->assert_refused( $this->insert(), 'locked', 409 );
		$this->assertSame( $before, $this->content() );
	}

	public function test_already_linked(): void {
		$this->assertIsArray( $this->insert() );
		$once = $this->content();
		$this->assert_refused( $this->insert(), 'already_linked', 409 );
		$this->assertSame( $once, $this->content() );
	}

	public function test_limit(): void {
		wp_update_post(
			array(
				'ID'           => $this->ids['E'],
				'post_content' => $this->content() . '<p><a href="' . get_permalink( $this->ids['A'] ) . '">guide</a></p>',
			)
		);
		Settings::save( array( 'link_limit' => 1 ) );
		$before = $this->content();
		$this->assert_refused( $this->insert(), 'limit', 409 );
		$this->assertSame( $before, $this->content() );
	}

	public function test_text_changed(): void {
		wp_update_post(
			array(
				'ID'           => $this->ids['E'],
				'post_content' => str_replace( 'A compost heap', 'A compost bin', $this->content() ),
			)
		);
		$before = $this->content();
		$this->assert_refused( $this->insert(), 'text_changed', 409 );
		$this->assertSame( $before, $this->content() );
	}

	public function test_would_strip_for_an_author_but_not_an_administrator(): void {
		$iframe = '<iframe src="https://example.org/v"></iframe>';
		wp_update_post(
			array(
				'ID'           => $this->ids['E'],
				'post_content' => $this->content() . $iframe,
			)
		);
		$before = $this->content();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assert_refused( $this->insert(), 'would_strip', 409 );
		$this->assertSame( $before, $this->content() );

		wp_set_current_user( $this->admin );
		$this->assertIsArray( $this->insert() );
		$this->assertStringContainsString( $iframe, $this->content() );
	}

	public function test_save_failure_restores_the_content(): void {
		$before = $this->content();
		$once   = true;
		add_filter(
			'wp_insert_post_data',
			static function ( $data ) use ( &$once ) {
				if ( $once && 'post' === $data['post_type'] ) {
					$once                  = false;
					$data['post_content'] .= '<!-- changed -->';
				}
				return $data;
			}
		);
		$this->assert_refused( $this->insert(), 'save_failed', 500 );
		$this->assertSame( $before, $this->content() );
		$this->assertSame( 0, Changes::total() );
	}

	public function test_revisions_off_still_inserts(): void {
		add_filter( 'wp_revisions_to_keep', '__return_zero' );
		$result = $this->insert();
		remove_filter( 'wp_revisions_to_keep', '__return_zero' );
		$this->assertIsArray( $result );
		$this->assertFalse( $result['revision'] );
	}

	public function test_query_and_http_budget(): void {
		$http = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$http ) {
				++$http;
				return $pre;
			}
		);
		list( $result, $insert_queries ) = OurQueries::measure( fn() => $this->insert() );
		$this->assertIsArray( $result );
		$this->assertLessThanOrEqual( 30, $insert_queries, sprintf( 'the insert: %d of ours', $insert_queries ) );

		list( $undone, $undo_queries ) = OurQueries::measure( static fn() => Inserter::undo( $result['id'] ) );
		$this->assertIsArray( $undone );
		$this->assertLessThanOrEqual( 30, $undo_queries, sprintf( 'the undo: %d of ours', $undo_queries ) );
		$this->assertSame( 0, $http );
	}
}

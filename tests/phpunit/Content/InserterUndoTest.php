<?php
/**
 * Tests for Inserter::undo() (SPEC §8 F5, Undo) on the linking fixture.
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
use WP_UnitTestCase;

/**
 * Covers the undo and each of its refusals.
 */
class InserterUndoTest extends WP_UnitTestCase {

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
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
	}

	public function tear_down() {
		EventLog::save();
		remove_all_filters( 'perflinking_can_edit' );
		delete_option( 'perflinking_built' );
		delete_option( 'perflinking_job_index' );
		Runner::stop_recurring( 'drain' );
		parent::tear_down();
	}

	private function content(): string {
		clean_post_cache( $this->ids['E'] );
		return (string) get_post_field( 'post_content', $this->ids['E'], 'raw' );
	}

	private function insert(): int {
		$result = Inserter::insert( $this->ids['E'], $this->ids['C'], 'compost heap' );
		$this->assertIsArray( $result );
		return $result['id'];
	}

	private function in_links(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT in_links FROM ' . Lifecycle::table( 'posts' ) . ' WHERE post_id = %d', $this->ids['C'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	private function assert_refused( $result, string $code ): void {
		$this->assertWPError( $result );
		$this->assertSame( 'perflinking_' . $code, $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
	}

	public function test_undo_restores_the_content_byte_for_byte(): void {
		$before = $this->content();
		$id     = $this->insert();
		$this->assertSame( 1, $this->in_links() );
		$fired = array();
		add_action(
			'perflinking_link_removed',
			static function ( ...$args ) use ( &$fired ) {
				$fired[] = $args;
			}
		);
		$result = Inserter::undo( $id );
		$this->assertIsArray( $result );
		$this->assertSame( $id, $result['id'] );
		$this->assertSame( Changes::get( $id )['undone'], $result['undone'] );
		$this->assertSame( $before, $this->content() );
		$this->assertSame( 0, $this->in_links() );
		$this->assertSame( array( array( $id ) ), $fired );
		$this->assert_refused( Inserter::undo( $id ), 'already_undone' );
	}

	public function test_unknown_change_is_404(): void {
		$result = Inserter::undo( 999999 );
		$this->assertWPError( $result );
		$this->assertSame( 404, $result->get_error_data()['status'] );
	}

	public function test_link_removed_by_hand_is_not_found_with_revisions(): void {
		$id   = $this->insert();
		$hand = preg_replace( '#<a href="[^"]*">compost heap</a>#', 'compost heap', $this->content() );
		wp_update_post(
			array(
				'ID'           => $this->ids['E'],
				'post_content' => wp_slash( $hand ),
			)
		);
		$result = Inserter::undo( $id );
		$this->assert_refused( $result, 'link_not_found' );
		$this->assertStringContainsString( 'revision.php?revision=', $result->get_error_data()['revisions'] );
		$this->assertSame( $hand, $this->content() );
		$this->assertEmpty( Changes::get( $id )['undone'] );
	}

	public function test_locked_and_cannot_edit(): void {
		$id     = $this->insert();
		$linked = $this->content();
		add_filter( 'perflinking_can_edit', '__return_false' );
		$this->assert_refused( Inserter::undo( $id ), 'cannot_edit' );
		remove_all_filters( 'perflinking_can_edit' );
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		update_post_meta( $this->ids['E'], '_edit_lock', time() . ':' . $other );
		$this->assert_refused( Inserter::undo( $id ), 'locked' );
		$this->assertSame( $linked, $this->content() );
	}

	public function test_revisions_off_round_trip(): void {
		$before = $this->content();
		add_filter( 'wp_revisions_to_keep', '__return_zero' );
		$id = $this->insert();
		$this->assertIsArray( Inserter::undo( $id ) );
		remove_filter( 'wp_revisions_to_keep', '__return_zero' );
		$this->assertSame( $before, $this->content() );
	}

	public function test_query_string_url_round_trip(): void {
		$this->set_permalink_structure( '' );
		$before = $this->content();
		$id     = $this->insert();
		$this->assertStringContainsString( '&#038;', Changes::get( $id )['url'] . '&#038;' );
		$this->assertIsArray( Inserter::undo( $id ) );
		$this->assertSame( $before, $this->content() );
	}

	public function test_ampersand_in_the_url_round_trip(): void {
		$before = $this->content();
		add_filter(
			'post_link',
			static function ( $url ) {
				return $url . '?a=1&b=2';
			}
		);
		$id = $this->insert();
		$this->assertStringContainsString( '&#038;b=2', $this->content() );
		$this->assertIsArray( Inserter::undo( $id ) );
		$this->assertSame( $before, $this->content() );
	}

	public function test_query_and_http_budget(): void {
		$id    = $this->insert();
		$http  = 0;
		$ours  = 0;
		$count = static function ( $sql ) use ( &$ours ) {
			if ( false !== strpos( $sql, 'perflinking_' ) ) {
				++$ours;
			}
			return $sql;
		};
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$http ) {
				++$http;
				return $pre;
			}
		);
		add_filter( 'query', $count );
		$this->assertIsArray( Inserter::undo( $id ) );
		remove_filter( 'query', $count );
		$this->assertSame( 0, $http );
		$this->assertLessThanOrEqual( 30, $ours );
	}
}

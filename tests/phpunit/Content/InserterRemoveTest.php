<?php
/**
 * Tests for Inserter::remove() and the Undo of a removal (SPEC §8 F5, Remove link) on the linking fixture.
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
 * B links to A twice; each test removes from B.
 */
class InserterRemoveTest extends WP_UnitTestCase {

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

	private function content( string $key = 'B' ): string {
		clean_post_cache( $this->ids[ $key ] );
		return (string) get_post_field( 'post_content', $this->ids[ $key ], 'raw' );
	}

	private function set_content( string $content ): void {
		wp_update_post(
			array(
				'ID'           => $this->ids['B'],
				'post_content' => wp_slash( $content ),
			)
		);
	}

	private function remove() {
		return Inserter::remove( $this->ids['B'], $this->ids['A'] );
	}

	private function in_links(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT in_links FROM ' . Lifecycle::table( 'posts' ) . ' WHERE post_id = %d', $this->ids['A'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	private function revisions(): int {
		return count( wp_get_post_revisions( $this->ids['B'], array( 'fields' => 'ids' ) ) );
	}

	private function assert_refused( $result, string $code, int $status = 409 ): void {
		$this->assertWPError( $result );
		$this->assertSame( 'perflinking_' . $code, $result->get_error_code() );
		$this->assertSame( $status, $result->get_error_data()['status'] );
	}

	public function test_removes_the_first_link_and_undo_puts_it_back(): void {
		$before = $this->content();
		$this->assertSame( 1, $this->in_links() );
		$result = $this->remove();
		$this->assertIsArray( $result );
		$this->assertSame( 'guide', $result['anchor'] );
		$this->assertTrue( $result['revision'] );
		$expected = preg_replace( '#<a href="[^"]*">guide</a>#', 'guide', $before, 1 );
		$this->assertSame( $expected, $this->content() );
		$this->assertSame( 1, $this->in_links(), 'one link to A is left in B' );
		$this->assertGreaterThanOrEqual( 2, $this->revisions() );
		$change = Changes::get( $result['id'] );
		$this->assertSame( 'removed', $change['kind'] );
		$this->assertSame( '<a href="' . get_permalink( $this->ids['A'] ) . '">', $change['open_tag'] );
		$this->assertSame( strpos( $before, '<a ' ), (int) $change['pos'] );

		$fired = array();
		add_action(
			'perflinking_link_inserted',
			static function ( ...$args ) use ( &$fired ) {
				$fired[] = $args;
			},
			10,
			3
		);
		$undone = Inserter::undo( $result['id'] );
		$this->assertIsArray( $undone );
		$this->assertSame( $before, $this->content() );
		$this->assertSame( 1, $this->in_links() );
		$this->assertNotEmpty( Changes::get( $result['id'] )['undone'] );
		$this->assertSame( array( array( $result['id'], $this->ids['B'], $this->ids['A'] ) ), $fired );
		$this->assert_refused( Inserter::undo( $result['id'] ), 'already_undone' );
	}

	public function test_not_found_for_untracked_posts(): void {
		$before = $this->content();
		$this->assert_refused( Inserter::remove( 999999, $this->ids['A'] ), 'not_found', 404 );
		$this->assert_refused( Inserter::remove( $this->ids['B'], 999999 ), 'not_found', 404 );
		global $wpdb;
		$wpdb->update( Lifecycle::table( 'posts' ), array( 'gone' => 1 ), array( 'post_id' => $this->ids['A'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assert_refused( $this->remove(), 'not_found', 404 );
		$this->assertSame( $before, $this->content() );
	}

	public function test_a_left_out_source_can_still_have_a_link_removed(): void {
		global $wpdb;
		$wpdb->update( Lifecycle::table( 'posts' ), array( 'left_out' => 1 ), array( 'post_id' => $this->ids['B'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertIsArray( $this->remove() );
	}

	public function test_cannot_edit(): void {
		$before = $this->content();
		add_filter( 'perflinking_can_edit', '__return_false' );
		$this->assert_refused( $this->remove(), 'cannot_edit' );
		$this->assertSame( $before, $this->content() );
	}

	public function test_locked(): void {
		$before = $this->content();
		$other  = self::factory()->user->create( array( 'role' => 'editor' ) );
		update_post_meta( $this->ids['B'], '_edit_lock', time() . ':' . $other );
		$this->assert_refused( $this->remove(), 'locked' );
		$this->assertSame( $before, $this->content() );
	}

	public function test_not_linked_reads_the_source_again(): void {
		$this->set_content( '<p>No links here.</p>' );
		$before = $this->content();
		$this->assertSame( 1, $this->in_links() );
		$this->assert_refused( $this->remove(), 'not_linked' );
		$this->assertSame( $before, $this->content() );
		$this->assertSame( 0, $this->in_links() );
	}

	public function test_cannot_remove_without_a_closer_or_with_long_words(): void {
		$url = get_permalink( $this->ids['A'] );
		$this->set_content( '<p>See <a href="' . $url . '">unclosed words' );
		$before = $this->content();
		$this->assert_refused( $this->remove(), 'cannot_remove' );
		$this->assertSame( $before, $this->content() );

		$this->set_content( '<p><a href="' . $url . '">' . str_repeat( 'x', 256 ) . '</a></p>' );
		$before = $this->content();
		$this->assert_refused( $this->remove(), 'cannot_remove' );
		$this->assertSame( $before, $this->content() );
	}

	public function test_would_strip(): void {
		$this->set_content( $this->content() . '<p><iframe src="https://example.org/"></iframe></p>' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$before = $this->content();
		$this->assert_refused( $this->remove(), 'would_strip' );
		$this->assertSame( $before, $this->content() );
	}

	public function test_save_failed_puts_the_earlier_content_back(): void {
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
		$this->assert_refused( $this->remove(), 'save_failed', 500 );
		$this->assertSame( $before, $this->content() );
	}

	public function test_undo_after_the_words_were_edited_changes_nothing(): void {
		$result = $this->remove();
		$this->set_content( str_replace( 'guide', 'manual', $this->content() ) );
		$before = $this->content();
		$undo   = Inserter::undo( $result['id'] );
		$this->assert_refused( $undo, 'words_not_found' );
		$this->assertSame( $before, $this->content() );
		$this->assertEmpty( Changes::get( $result['id'] )['undone'] );
	}

	public function test_undo_refuses_when_the_words_are_now_inside_a_link(): void {
		$result = $this->remove();
		$this->set_content( '<p>Start <a href="https://example.org/">with our guide</a>, then.</p>' );
		$pos = strpos( $this->content(), 'with our guide' );
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Lifecycle::table( 'changes' ),
			array(
				'anchor' => 'guide',
				'pos'    => $pos + 9,
			),
			array( 'id' => $result['id'] )
		);
		$before = $this->content();
		$this->assert_refused( Inserter::undo( $result['id'] ), 'words_not_found' );
		$this->assertSame( $before, $this->content() );
	}

	public function test_works_with_revisions_off(): void {
		add_filter( 'wp_revisions_to_keep', '__return_zero' );
		$before = $this->content();
		$result = $this->remove();
		$this->assertIsArray( $result );
		$this->assertFalse( $result['revision'] );
		$this->assertIsArray( Inserter::undo( $result['id'] ) );
		$this->assertSame( $before, $this->content() );
	}

	public function test_query_budget_and_no_http(): void {
		$http = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$http ) {
				++$http;
				return $pre;
			}
		);
		list( $result, $remove_queries ) = OurQueries::measure( fn() => $this->remove() );
		$this->assertIsArray( $result );
		$this->assertLessThanOrEqual( 30, $remove_queries, sprintf( 'the removal: %d of ours', $remove_queries ) );
		list( $undone, $undo_queries ) = OurQueries::measure( static fn() => Inserter::undo( $result['id'] ) );
		$this->assertIsArray( $undone );
		$this->assertLessThanOrEqual( 30, $undo_queries, sprintf( 'the undo: %d of ours', $undo_queries ) );
		$this->assertSame( 0, $http );
	}
}

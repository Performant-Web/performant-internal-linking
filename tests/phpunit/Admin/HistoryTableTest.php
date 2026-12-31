<?php
/**
 * Tests for the History tab (SPEC §8 F5).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Admin;

use Performant\InternalLinking\Admin\Screen;
use Performant\InternalLinking\Content\Changes;
use Performant\InternalLinking\Content\Inserter;
use Performant\InternalLinking\Jobs\IndexJob;
use Performant\InternalLinking\Jobs\Runner;
use Performant\InternalLinking\Index\Links;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\State;
use Performant\InternalLinking\Tests\Fixtures\LinkingFixture;
use WP_UnitTestCase;

/**
 * Covers the History tab: rows, Undo state, paging and the query budget.
 */
class HistoryTableTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'changes' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		delete_option( State::OPTION );
		delete_option( 'perflinking_built' );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		Screen::menu();
	}

	public function tear_down() {
		$_GET = array();
		parent::tear_down();
	}

	private function render( array $get = array() ): string {
		$_GET = array_merge( array( 'tab' => 'history' ), $get );
		ob_start();
		Screen::render();
		return (string) ob_get_clean();
	}

	/**
	 * Add $count changes between two posts, one second apart.
	 *
	 * @param int $count How many.
	 * @return array<int,int> Unused.
	 */
	private function changes( int $count ): array {
		global $wpdb;
		$source = self::factory()->post->create( array( 'post_title' => 'Source post' ) );
		$target = self::factory()->post->create( array( 'post_title' => 'Target post' ) );
		$base   = strtotime( '2026-01-01 00:00:00 UTC' );
		$values = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$values[] = $wpdb->prepare( '(%d,%d,%s,%s,%s)', $source, $target, 'anchor ' . $i, 'http://x.test/', gmdate( 'Y-m-d H:i:s', $base + $i ) );
		}
		$wpdb->query( 'INSERT INTO ' . Lifecycle::table( 'changes' ) . ' (source_id,target_id,anchor,url,created) VALUES ' . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array();
	}

	public function test_removed_line_and_empty_state(): void {
		$this->assertStringContainsString( 'No links added or removed from here yet.', $this->render() );

		$this->changes( 1 );
		global $wpdb;
		$table = Lifecycle::table( 'changes' );
		$wpdb->query( "UPDATE {$table} SET kind = 'removed'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$html = $this->render();
		$this->assertStringContainsString( 'Removed', $html );
		$this->assertStringNotContainsString( '>Added', $html );
		$this->assertStringContainsString( 'data-perflinking-history-undo=', $html );

		$wpdb->query( "UPDATE {$table} SET undone = '2026-01-02 00:00:00'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$html = $this->render();
		$this->assertMatchesRegularExpression( '/Undone \S+/', $html );
		$this->assertStringNotContainsString( 'data-perflinking-history-undo', $html );
	}

	public function test_an_insert_shows_one_row_and_undo_marks_it(): void {
		IndexJob::register();
		Links::reset_memo();
		update_option( 'home', 'http://garden.test' );
		$this->set_permalink_structure( '/%postname%/' );
		$ids = LinkingFixture::create();
		$this->assertTrue( IndexJob::start() );
		Runner::run_to_end( 'index' );
		$result = Inserter::insert( $ids['E'], $ids['C'], 'compost heap' );
		$this->assertIsArray( $result );

		$html = $this->render();
		$this->assertSame( 1, substr_count( $html, 'data-perflinking-history-status=' ) );
		$this->assertStringContainsString( 'Spring Garden Jobs', $html );
		$this->assertStringContainsString( 'compost heap', $html );
		$this->assertStringContainsString( 'Composting', $html );
		$this->assertStringContainsString( 'Added', $html );
		$this->assertStringContainsString( 'data-perflinking-history-undo="' . $result['id'] . '"', $html );

		$this->assertNotWPError( Inserter::undo( $result['id'] ) );
		$html = $this->render();
		$this->assertMatchesRegularExpression( '/Undone \S+/', $html );
		$this->assertStringNotContainsString( 'data-perflinking-history-undo', $html );
	}

	public function test_deleted_posts_read_deleted(): void {
		$this->changes( 1 );
		global $wpdb;
		$wpdb->query( 'UPDATE ' . Lifecycle::table( 'changes' ) . ' SET source_id = 999999' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$this->assertStringContainsString( '(deleted)', $this->render() );
	}

	public function test_paging_newest_first(): void {
		$this->changes( 51 );
		$page1 = $this->render();
		preg_match_all( '/anchor \d+/', $page1, $m );
		$this->assertCount( 50, $m[0] );
		$this->assertSame( 'anchor 50', $m[0][0] );
		$this->assertSame( 'anchor 1', $m[0][49] );
		preg_match_all( '/anchor \d+/', $this->render( array( 'paged' => 2 ) ), $m );
		$this->assertSame( array( 'anchor 0' ), $m[0] );
	}

	public function test_query_budget_at_2000_changes(): void {
		$this->changes( 2000 );
		$queries = 0;
		$counter = function ( $sql ) use ( &$queries ) {
			++$queries;
			return $sql;
		};
		add_filter( 'query', $counter );
		$this->render();
		remove_filter( 'query', $counter );
		$this->assertLessThanOrEqual( 20, $queries );
	}

	public function test_a_subscriber_gets_no_access(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->expectException( 'WPDieException' );
		$this->render();
	}
}

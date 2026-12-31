<?php
/**
 * Tests for the Links tab (SPEC §8 F4).
 *
 * @package Performant\InternalLinking
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery

namespace Performant\InternalLinking\Tests\Admin;

use Performant\InternalLinking\Admin\LinksQuery;
use Performant\InternalLinking\Admin\Screen;
use Performant\InternalLinking\EventLog;
use Performant\InternalLinking\Index\Links;
use Performant\InternalLinking\Jobs\IndexJob;
use Performant\InternalLinking\Jobs\Runner;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\State;
use Performant\InternalLinking\Status;
use Performant\InternalLinking\Tests\Fixtures\LargeFixture;
use Performant\InternalLinking\Tests\Fixtures\LinkingFixture;
use Performant\InternalLinking\Tests\Timing;
use WP_UnitTestCase;

/**
 * Covers the views, filters, order and query budget of the Links tab.
 */
class ScreenQueryTest extends WP_UnitTestCase {

	/**
	 * Post ids keyed A to I.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
		$_SERVER['REQUEST_URI'] = '/wp-admin/tools.php?page=' . Screen::SLUG;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Screen::menu();
	}

	public function tear_down() {
		$_GET = array();
		EventLog::save();
		delete_option( State::OPTION );
		delete_option( 'perflinking_built' );
		delete_option( 'show_on_front' );
		delete_option( 'page_on_front' );
		Status::reset_memo();
		parent::tear_down();
	}

	private function index_fixture(): void {
		global $wpdb;
		foreach ( array( 'posts', 'phrases', 'links' ) as $name ) {
			$wpdb->query( 'DELETE FROM ' . Lifecycle::table( $name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		update_option( 'home', 'http://garden.test' );
		$this->set_permalink_structure( '/%postname%/' );
		IndexJob::register();
		Links::reset_memo();
		$this->ids = LinkingFixture::create();
		$this->assertTrue( IndexJob::start() );
		Runner::run_to_end( 'index' );
		update_option( 'perflinking_built', '1' );
		Status::reset_memo();
	}

	/**
	 * Render the tab for query arguments; returns the HTML.
	 *
	 * @param array<string,mixed> $get Query arguments.
	 */
	private function render( array $get = array() ): string {
		$_GET = $get;
		ob_start();
		Screen::render();
		return (string) ob_get_clean();
	}

	/**
	 * The letters of the fixture posts listed, in order.
	 *
	 * @param string $html Rendered screen.
	 * @return string[]
	 */
	private function letters( string $html ): array {
		$titles = wp_list_pluck( array_map( 'get_post', $this->ids ), 'post_title' );
		preg_match_all( '/<a class="row-title"[^>]*>(.*?)<\/a>/', $html, $m );
		$flip = array_flip( array_map( 'esc_html', $titles ) );
		return array_map( fn( $t ) => $flip[ $t ] ?? $t, $m[1] );
	}

	/**
	 * Sorted letters of a view.
	 *
	 * @param array<string,mixed> $get Query arguments.
	 * @return string[]
	 */
	private function listed( array $get ): array {
		$letters = $this->letters( $this->render( $get ) );
		sort( $letters );
		return $letters;
	}

	public function test_views_list_the_spec_posts(): void {
		$this->index_fixture();
		$this->assertSame( array( 'B', 'C', 'E', 'G' ), $this->listed( array( 'view' => 'orphans' ) ) );
		$this->assertSame( array( 'C', 'D', 'E', 'F', 'G' ), $this->listed( array( 'view' => 'no-links-out' ) ) );
		$this->assertSame( array( 'F' ), $this->listed( array( 'view' => 'left-out' ) ) );
		$this->assertSame( array( 'B' ), $this->listed( array( 'links_to' => $this->ids['A'] ) ) );
	}

	public function test_a_static_front_page_is_not_an_orphan(): void {
		$this->index_fixture();
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['G'] );
		$this->assertSame( array( 'B', 'C', 'E' ), $this->listed( array( 'view' => 'orphans' ) ) );
	}

	public function test_each_views_count_equals_its_rows(): void {
		$this->index_fixture();
		$counts = Screen::links_table( array() )->view_counts();
		foreach ( LinksQuery::VIEWS as $view ) {
			$html = $this->render( array( 'view' => $view ) );
			$this->assertStringContainsString( '(' . $counts[ $view ] . ')', $html );
			$this->assertCount( $counts[ $view ], $this->letters( $html ), $view );
		}
		$this->assertSame( 4, $counts['orphans'] );
	}

	public function test_default_order_and_sorting(): void {
		$this->index_fixture();
		$order = $this->letters( $this->render() );
		// Zero inbound links first, newest modified first: G, E, C, B (F is left out but has none), then the rest.
		$this->assertSame( array( 'G', 'F', 'E', 'C', 'B' ), array_slice( $order, 0, 5 ) );
		$sorted = array(
			'orderby' => 'words',
			'order'   => 'desc',
		);
		$words  = $this->letters( $this->render( $sorted ) );
		$this->assertSame( 'E', $words[0] );
	}

	public function test_search_and_type_filter(): void {
		$this->index_fixture();
		$this->assertSame( array( 'A' ), $this->listed( array( 's' => 'rose' ) ) );
		$this->assertSame( array( 'D' ), $this->listed( array( 'content_type' => 'page' ) ) );
	}

	public function test_a_post_type_request_argument_is_not_read_by_the_screen(): void {
		$this->index_fixture();
		$this->assertSame( $this->listed( array() ), $this->listed( array( 'post_type' => 'page' ) ) );
	}

	public function test_a_search_keeps_the_sort_and_the_type_filter(): void {
		$this->index_fixture();
		$html = $this->render(
			array(
				's'            => 'rose',
				'orderby'      => 'words',
				'order'        => 'desc',
				'content_type' => 'page',
			)
		);
		$this->assertStringContainsString( '<input type="hidden" name="orderby" value="words">', $html );
		$this->assertStringContainsString( '<input type="hidden" name="order" value="desc">', $html );
		$this->assertStringContainsString( '<input type="hidden" name="content_type" value="page">', $html );
	}

	public function test_the_type_filter_is_named_content_type_not_post_type(): void {
		$this->index_fixture();
		$html = $this->render( array( 'content_type' => 'page' ) );
		$this->assertStringContainsString( '<select name="content_type"', $html );
		$this->assertStringNotContainsString( 'name="post_type"', $html );
	}

	public function test_empty_state_and_the_note(): void {
		$this->index_fixture();
		$html = $this->render( array( 's' => 'zzzz' ) );
		$this->assertStringContainsString( 'No posts here.', $html );
		$this->assertStringContainsString( 'Not counted: links in menus', $html );
	}

	public function test_no_table_before_the_first_index(): void {
		$this->assertStringNotContainsString( 'wp-list-table', $this->render() );
	}

	/**
	 * Queries, rows and server time of the default view with `$count` posts.
	 *
	 * @param int   $count     Posts.
	 * @param float $budget_ms Median server time budget (SPEC §10), judged nightly only.
	 */
	private function budget( int $count, float $budget_ms ): void {
		LargeFixture::create( $count );
		update_option( 'perflinking_built', '1' );
		Status::reset_memo();
		$queries = 0;
		$counter = function ( $sql ) use ( &$queries ) {
			++$queries;
			return $sql;
		};
		add_filter( 'query', $counter );
		$html = $this->render();
		remove_filter( 'query', $counter );
		$this->assertLessThanOrEqual( 20, $queries );
		$this->assertCount( 50, $this->letters_any( $html ) );
		$this->assertStringContainsString( 'tablenav-pages', $html );
		Timing::assert_median_under( $this, fn() => $this->render(), $budget_ms, "Links tab at $count rows" );
	}

	/**
	 * Row titles of a rendered page.
	 *
	 * @param string $html Rendered screen.
	 * @return string[]
	 */
	private function letters_any( string $html ): array {
		preg_match_all( '/<a class="row-title"[^>]*>(.*?)<\/a>/', $html, $m );
		return $m[1];
	}

	public function test_query_budget_at_5000_rows(): void {
		$this->budget( 5000, 300 );
	}

	/**
	 * The same budget at 20,000 rows.
	 *
	 * @group large
	 */
	public function test_query_budget_at_20000_rows(): void {
		$this->budget( 20000, 600 );
	}
}

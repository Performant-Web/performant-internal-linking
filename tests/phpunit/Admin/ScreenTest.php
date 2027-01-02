<?php
/**
 * Tests for the admin screen.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Admin;

use Performant\InternalLinking\Admin\Screen;
use Performant\InternalLinking\Jobs\IndexJob;
use Performant\InternalLinking\Jobs\Runner;
use Performant\InternalLinking\Jobs\ScanJob;
use Performant\InternalLinking\Jobs\Store;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Suggest\InboundScan;
use Performant\InternalLinking\Tests\Fixtures\LinkingFixture;
use Performant\InternalLinking\State;
use WP_UnitTestCase;

/**
 * Covers Screen.
 */
class ScreenTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
		delete_option( State::OPTION );
		delete_option( 'perflinking_built' );
		delete_option( 'perflinking_job_index' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Screen::menu();
	}

	public function tear_down() {
		wp_dequeue_script( Screen::HANDLE );
		wp_deregister_script( Screen::HANDLE );
		delete_option( State::OPTION );
		delete_option( 'perflinking_built' );
		parent::tear_down();
	}

	private function render(): string {
		ob_start();
		Screen::render();
		return (string) ob_get_clean();
	}

	public function test_submenu_exists_under_tools_for_an_administrator(): void {
		global $submenu;
		$slugs = wp_list_pluck( $submenu['tools.php'] ?? array(), 2 );
		$this->assertContains( Screen::SLUG, $slugs );
		$this->assertTrue( current_user_can( 'manage_options' ) );
	}

	public function test_a_subscriber_gets_no_access(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( user_can( get_current_user_id(), \Performant\InternalLinking\Plugin::capability() ) );
		$this->expectException( 'WPDieException' );
		Screen::render();
	}

	public function test_empty_state_offers_build_index(): void {
		$html = $this->render();
		$this->assertStringContainsString( 'No index yet', $html );
		$this->assertStringContainsString( 'Build index', $html );
		$this->assertStringNotContainsString( 'Rebuild index', $html );
		$this->assertStringContainsString( 'data-perflinking-status', $html );
	}

	public function test_built_index_offers_rebuild(): void {
		update_option( 'perflinking_built', '1' );
		$this->assertStringContainsString( 'Rebuild index', $this->render() );
	}

	public function test_script_is_enqueued_on_our_page_only(): void {
		$hook = get_plugin_page_hookname( Screen::SLUG, 'tools.php' );
		Screen::enqueue( 'index.php' );
		Screen::enqueue( 'edit.php' );
		$this->assertFalse( wp_script_is( Screen::HANDLE, 'enqueued' ) );
		Screen::enqueue( $hook );
		$this->assertTrue( wp_script_is( Screen::HANDLE, 'enqueued' ) );
	}

	/**
	 * The inline CSS WordPress holds for the `common` stylesheet.
	 */
	private function common_inline_css(): string {
		return implode( ' ', (array) wp_styles()->get_data( 'common', 'after' ) );
	}

	public function test_hidden_buttons_stay_hidden_on_our_page_only(): void {
		$hook   = get_plugin_page_hookname( Screen::SLUG, 'tools.php' );
		$before = $this->common_inline_css();
		Screen::enqueue( 'index.php' );
		$this->assertSame( $before, $this->common_inline_css() );
		Screen::enqueue( $hook );
		$after = $this->common_inline_css();
		$this->assertStringContainsString( '[data-perflinking-actions] [hidden]', $after );
		$this->assertStringContainsString( 'display: none', $after );
	}

	public function test_table_error_shows_red_line_until_creation_succeeds(): void {
		global $wpdb;
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DROP TEMPORARY TABLE IF EXISTS `' . Lifecycle::table( $name ) . '`' ); // phpcs:ignore WordPress.DB
		}
		delete_option( Lifecycle::VERSION_OPTION );
		$fail = static function ( $query ) {
			return 1 === preg_match( '/^\s*CREATE (TEMPORARY )?TABLE/', $query ) && false !== strpos( $query, 'perflinking_links' ) ? 'CREATE TABLE broken (' : $query;
		};
		add_filter( 'query', $fail, 20 );
		$html = $this->render();
		remove_filter( 'query', $fail, 20 );
		$this->assertStringContainsString( 'inline notice-error', $html );
		$this->assertStringContainsString( 'could not be created', $html );

		$html = $this->render();
		$this->assertStringNotContainsString( 'could not be created', $html );
		$this->assertStringNotContainsString( 'inline notice-error', $html );
	}

	/**
	 * The linking fixture, indexed, and the Links tab open on one target.
	 *
	 * @return array<string,int>
	 */
	private function indexed_fixture(): array {
		IndexJob::register();
		ScanJob::register();
		delete_option( 'perflinking_job_scan' );
		update_option( 'home', 'http://garden.test' );
		$this->set_permalink_structure( '/%postname%/' );
		$ids = LinkingFixture::create();
		$this->assertTrue( IndexJob::start() );
		Runner::run_to_end( 'index' );
		return $ids;
	}

	private function target_page( int $id ): string {
		$_GET = array(
			'page'   => Screen::SLUG,
			'tab'    => 'links',
			'target' => (string) $id,
		);
		$html = $this->render();
		$_GET = array();
		return $html;
	}

	private function search( int $id ): void {
		$this->assertTrue( InboundScan::start( $id ) );
		Runner::run_to_end( 'scan' );
	}

	public function test_target_page_lists_the_result_with_its_actions(): void {
		$ids = $this->indexed_fixture();
		$this->search( $ids['C'] );
		$html = $this->target_page( $ids['C'] );
		$this->assertStringContainsString( 'Posts that could link to', $html );
		$this->assertStringContainsString( 'Spring Garden Jobs', $html );
		$this->assertStringContainsString( '<b>compost heap</b>', strtolower( $html ) );
		$this->assertStringContainsString( 'SEO keyword', $html );
		$this->assertStringContainsString( 'data-perflinking-insert', $html );
		$this->assertStringContainsString( 'Dismiss', $html );
	}

	public function test_target_page_names_the_score_on_each_line(): void {
		global $wpdb;
		$ids = $this->indexed_fixture();
		$this->search( $ids['C'] );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			\Performant\InternalLinking\Lifecycle::table( 'suggestions' ),
			array(
				'source' => 'title',
				'score'  => 80,
			),
			array( 'target_id' => $ids['C'] )
		);
		$html = $this->target_page( $ids['C'] );
		$this->assertStringContainsString( 'Title · Score: 80', $html );
	}

	public function test_target_page_nothing_found_for_g(): void {
		$ids = $this->indexed_fixture();
		$this->search( $ids['G'] );
		$this->assertStringContainsString( 'No post mentions this one&#039;s title, headings or keywords.', $this->target_page( $ids['G'] ) );
	}

	public function test_target_page_never_searched_has_the_search_button(): void {
		$ids  = $this->indexed_fixture();
		$html = $this->target_page( $ids['C'] );
		$this->assertStringContainsString( 'No results stored for this post.', $html );
		$this->assertStringContainsString( 'data-perflinking-scan-start', $html );
	}

	public function test_target_page_before_the_search_has_counted_says_reading_posts(): void {
		$ids = $this->indexed_fixture();
		$this->assertTrue( InboundScan::start( $ids['C'] ) );
		$html = $this->target_page( $ids['C'] );
		$this->assertStringContainsString( 'Reading posts…', $html );
		$this->assertStringNotContainsString( '0 of 0', $html );
		$this->assertStringContainsString( 'data-perflinking-scan-cancel', $html );
	}

	public function test_target_page_with_a_known_total_shows_the_counts(): void {
		$ids = $this->indexed_fixture();
		$this->assertTrue( InboundScan::start( $ids['C'] ) );
		Store::save(
			ScanJob::NAME,
			array(
				'progress' => array(
					'done'  => 3,
					'total' => 10,
				),
			)
		);
		$html = $this->target_page( $ids['C'] );
		$this->assertStringContainsString( 'Reading posts: 3 of 10', $html );
		$this->assertStringContainsString( 'data-perflinking-searching="1"', $html );
		$this->assertStringContainsString( 'data-perflinking-scan-cancel', $html );
	}

	public function test_target_page_for_a_left_out_target(): void {
		$ids = $this->indexed_fixture();
		$this->assertStringContainsString( 'This post is left out of link suggestions.', $this->target_page( $ids['F'] ) );
	}

	public function test_target_page_with_nothing_to_match(): void {
		$this->indexed_fixture();
		$one = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Compost',
			)
		);
		( new \Performant\InternalLinking\Index\Indexer( new \Performant\InternalLinking\Text\Extractor(), \Performant\InternalLinking\Text\Normalizer::for_site() ) )->read( $one );
		$this->assertStringContainsString( 'This post has nothing to match yet.', $this->target_page( $one ) );
	}

	public function test_target_page_without_edit_rights_offers_copy_link(): void {
		$ids = $this->indexed_fixture();
		$this->search( $ids['C'] );
		add_filter( 'perflinking_can_edit', '__return_false' );
		$html = $this->target_page( $ids['C'] );
		remove_filter( 'perflinking_can_edit', '__return_false' );
		$this->assertStringContainsString( 'Copy link', $html );
		$this->assertStringContainsString( 'Edit post', $html );
		$this->assertStringContainsString( 'Made with a page builder: add the link there.', $html );
		$this->assertStringNotContainsString( 'Insert link', $html );
	}

	public function test_target_page_ticks_only_insertable_lines(): void {
		$ids = $this->indexed_fixture();
		$this->search( $ids['C'] );
		$html = $this->target_page( $ids['C'] );
		$this->assertSame( 1, substr_count( $html, 'type="checkbox" data-perflinking-tick' ) );
		$this->assertStringNotContainsString( 'data-perflinking-tick checked', $html );
		$this->assertMatchesRegularExpression( '/data-perflinking-insert-ticked disabled>\s*Insert ticked links \(0\)/', $html );
		$this->assertStringContainsString( 'aria-label="Tick to insert: Spring Garden Jobs"', $html );

		add_filter( 'perflinking_can_edit', '__return_false' );
		$html = $this->target_page( $ids['C'] );
		remove_filter( 'perflinking_can_edit', '__return_false' );
		$this->assertStringNotContainsString( 'data-perflinking-tick', $html );
		$this->assertStringNotContainsString( 'Insert ticked links', $html );
	}

	public function test_target_page_for_an_unknown_target(): void {
		$this->indexed_fixture();
		$this->assertStringContainsString( 'No posts here.', $this->target_page( 999999 ) );
	}

	public function test_target_page_is_forbidden_to_a_subscriber(): void {
		$ids = $this->indexed_fixture();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->expectException( 'WPDieException' );
		$this->target_page( $ids['C'] );
	}

	public function test_remove_link_action_only_in_links_out(): void {
		$ids = $this->indexed_fixture();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		Screen::menu();
		$page = function ( array $get ): string {
			$base = array(
				'page' => Screen::SLUG,
				'tab'  => 'links',
			);
			$_GET = array_merge( $base, $get );
			$html = $this->render();
			$_GET = array();
			return $html;
		};
		$out  = $page( array( 'links_from' => (string) $ids['B'] ) );
		$this->assertStringContainsString( 'data-perflinking-remove="' . $ids['A'] . '"', $out );
		$this->assertStringContainsString( 'data-perflinking-remove-source="' . $ids['B'] . '"', $out );
		$this->assertStringNotContainsString( 'data-perflinking-remove=', $page( array( 'links_to' => (string) $ids['A'] ) ) );
		$this->assertStringNotContainsString( 'data-perflinking-remove=', $page( array() ) );

		$block = function ( $can, $post ) use ( $ids ) {
			return $post->ID === $ids['B'] ? false : $can;
		};
		add_filter( 'perflinking_can_edit', $block, 10, 2 );
		$this->assertStringNotContainsString( 'data-perflinking-remove=', $page( array( 'links_from' => (string) $ids['B'] ) ) );
		remove_filter( 'perflinking_can_edit', $block, 10 );
	}
}

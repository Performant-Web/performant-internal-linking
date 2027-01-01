<?php
/**
 * Tests for the REST routes.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests;

use Performant\InternalLinking\Content\Changes;
use Performant\InternalLinking\Jobs\Drain;
use Performant\InternalLinking\Jobs\IndexJob;
use Performant\InternalLinking\Jobs\Runner;
use Performant\InternalLinking\Jobs\Store;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Settings;
use Performant\InternalLinking\State;
use Performant\InternalLinking\Suggest\Ranker;
use Performant\InternalLinking\Text\Normalizer;
use Performant\InternalLinking\Status;
use Performant\InternalLinking\Tests\Fixtures\LargeFixture;
use Performant\InternalLinking\Tests\Fixtures\LinkingFixture;
use Performant\InternalLinking\Tests\Timing;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers Rest.
 */
class RestTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
		$this->clear();
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$this->clear();
		remove_all_filters( 'perflinking_capability' );
		delete_site_option( Lifecycle::CLEANED_OPTION );
		parent::tear_down();
	}

	private function clear(): void {
		delete_option( State::OPTION );
		delete_option( 'perflinking_built' );
		delete_option( 'perflinking_job_index' );
		delete_option( 'perflinking_job_scan' );
		delete_option( Settings::OPTION );
		delete_option( 'perflinking_keep_data' );
		Settings::flush();
		Status::reset_memo();
	}

	private function call( string $method, string $route ) {
		return rest_get_server()->dispatch( new WP_REST_Request( $method, '/performant-linking/v1' . $route ) );
	}

	public function test_start_twice_then_cancel(): void {
		$first = $this->call( 'POST', '/index' );
		$this->assertSame( 202, $first->get_status() );
		$this->assertSame( array( 'started' => true ), $first->get_data() );
		$this->assertTrue( Runner::is_running( 'index' ) );

		$second = $this->call( 'POST', '/index' );
		$this->assertSame( 409, $second->get_status() );
		$this->assertSame( 'perflinking_busy', $second->get_data()['code'] );

		$cancel = $this->call( 'POST', '/jobs/cancel' );
		$this->assertSame( 200, $cancel->get_status() );
		$this->assertTrue( $cancel->get_data()['cancelled'] );
		Runner::run_to_end( 'index' );
		$this->assertFalse( Runner::is_running( 'index' ) );
	}

	public function test_cancel_with_nothing_running(): void {
		$cancel = $this->call( 'POST', '/jobs/cancel' );
		$this->assertSame( 200, $cancel->get_status() );
		$this->assertFalse( $cancel->get_data()['cancelled'] );
	}

	public function test_status_before_and_after_an_index(): void {
		$data = $this->call( 'GET', '/status' )->get_data();
		$this->assertFalse( $data['built'] );
		$this->assertSame( 'grey', $data['header']['colour'] );
		$this->assertFalse( $data['index']['running'] );
		$this->assertFalse( $data['scan']['running'] );

		update_option( 'home', 'http://garden.test' );
		$this->set_permalink_structure( '/%postname%/' );
		LinkingFixture::create();
		$this->call( 'POST', '/index' );
		Runner::run_to_end( 'index' );
		Status::reset_memo();
		$data = $this->call( 'GET', '/status' )->get_data();
		$this->assertTrue( $data['built'] );
		$this->assertSame( 'green', $data['header']['colour'] );
	}

	/**
	 * Logged out gets 401, a subscriber 403, and nothing starts.
	 *
	 * @dataProvider routes
	 * @param string $method HTTP method.
	 * @param string $route  Route.
	 */
	public function test_logged_out_and_subscriber_are_refused( string $method, string $route ): void {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( $method, $route )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->call( $method, $route )->get_status() );
		$this->assertFalse( Runner::is_running( 'index' ) );
	}

	/**
	 * The three routes.
	 *
	 * @return array<string,array{string,string}>
	 */
	public static function routes(): array {
		return array(
			'index'  => array( 'POST', '/index' ),
			'cancel' => array( 'POST', '/jobs/cancel' ),
			'status' => array( 'GET', '/status' ),
		);
	}

	public function test_capability_filter_lets_an_editor_start(): void {
		add_filter( 'perflinking_capability', static fn() => 'edit_posts' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 202, $this->call( 'POST', '/index' )->get_status() );
	}

	public function test_tables_failure_answers_500_and_starts_nothing(): void {
		delete_option( Lifecycle::VERSION_OPTION );
		update_site_option( Lifecycle::CLEANED_OPTION, 1 );
		$response = $this->call( 'POST', '/index' );
		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'perflinking_tables', $response->get_data()['code'] );
		$this->assertFalse( Runner::is_running( 'index' ) );
	}

	private function save( int $post_id, array $body ) {
		$request = new WP_REST_Request( 'POST', '/performant-linking/v1/post-settings' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( array_merge( array( 'post_id' => $post_id ), $body ) ) );
		return rest_get_server()->dispatch( $request );
	}

	private function indexed(): array {
		update_option( 'home', 'http://garden.test' );
		$this->set_permalink_structure( '/%postname%/' );
		$ids = LinkingFixture::create();
		$this->call( 'POST', '/index' );
		Runner::run_to_end( 'index' );
		return $ids;
	}

	private function row( int $id ): array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT left_out, queued FROM ' . Lifecycle::table( 'posts' ) . ' WHERE post_id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	public function test_keyword_rules_store_nothing(): void {
		$id    = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$cases = array(
			'Use 1 to 6 words'      => array( 'one two three four five six seven' ),
			'10 keywords at most'   => array( 'a1', 'a2', 'a3', 'a4', 'a5', 'a6', 'a7', 'a8', 'a9', 'a10', 'a11' ),
			'80 characters at most' => array( str_repeat( 'x', 81 ) ),
		);
		foreach ( $cases as $message => $keywords ) {
			$response = $this->save( $id, array( 'keywords' => $keywords ) );
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'perflinking_invalid', $response->get_data()['code'] );
			$this->assertSame( $message, $response->get_data()['message'] );
			$this->assertSame( '', get_post_meta( $id, '_perflinking_keywords', true ) );
		}
		$this->assertSame( 'Nothing to save.', $this->save( $id, array() )->get_data()['message'] );
	}

	/**
	 * Each limit itself is allowed: this fails if a rule check is off by one.
	 */
	public function test_keyword_rules_allow_the_limits(): void {
		$id    = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$cases = array(
			'10 keywords'   => array( 'a1', 'a2', 'a3', 'a4', 'a5', 'a6', 'a7', 'a8', 'a9', 'a10' ),
			'80 characters' => array( str_repeat( 'x', 80 ) ),
			'6 words'       => array( 'one two three four five six' ),
		);
		foreach ( $cases as $limit => $keywords ) {
			$response = $this->save( $id, array( 'keywords' => $keywords ) );
			$this->assertSame( 200, $response->get_status(), $limit );
			$this->assertSame( $keywords, get_post_meta( $id, '_perflinking_keywords', true ), $limit );
		}
	}

	public function test_keywords_are_stored_and_drained(): void {
		global $wpdb;
		$ids      = $this->indexed();
		$response = $this->save( $ids['G'], array( 'keywords' => array( ' garden tools ', 'Garden Tools', '' ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'garden tools' ), $response->get_data()['keywords'] );
		$this->assertSame( array( 'garden tools' ), get_post_meta( $ids['G'], '_perflinking_keywords', true ) );
		$this->assertSame( '1', (string) $this->row( $ids['G'] )['queued'] );
		Drain::run();
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Lifecycle::table( 'phrases' ) . " WHERE post_id = %d AND source = 'keyword' AND phrase = 'garden tool'", $ids['G'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$this->assertSame( 1, (int) $found );
	}

	public function test_left_out_on_and_off_keeps_keywords(): void {
		$ids = $this->indexed();
		$this->save( $ids['A'], array( 'keywords' => array( 'rose pruning' ) ) );
		$this->assertSame( 200, $this->save( $ids['A'], array( 'left_out' => true ) )->get_status() );
		$this->assertSame( '1', get_post_meta( $ids['A'], '_perflinking_left_out', true ) );
		$expected = array(
			'left_out' => '1',
			'queued'   => '1',
		);
		$this->assertSame( $expected, $this->row( $ids['A'] ) );
		$this->assertSame( array( 'rose pruning' ), get_post_meta( $ids['A'], '_perflinking_keywords', true ) );
		$this->save( $ids['A'], array( 'left_out' => false ) );
		$this->assertSame( '', get_post_meta( $ids['A'], '_perflinking_left_out', true ) );
		$this->assertSame( '0', (string) $this->row( $ids['A'] )['left_out'] );
	}

	public function test_post_settings_permissions(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$args   = array(
			'post_status' => 'publish',
			'post_author' => $author,
		);
		$id     = self::factory()->post->create( $args );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$this->assertSame( 403, $this->save( $id, array( 'left_out' => true ) )->get_status() );
		$this->assertSame( '', get_post_meta( $id, '_perflinking_left_out', true ) );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->save( $id, array( 'left_out' => true ) )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 404, $this->save( 999999, array( 'left_out' => true ) )->get_status() );
		register_post_type( 'perf_hidden', array( 'public' => false ) );
		$hidden = self::factory()->post->create( array( 'post_type' => 'perf_hidden' ) );
		$this->assertSame( 404, $this->save( $hidden, array( 'left_out' => true ) )->get_status() );
		$this->assertSame( '', get_post_meta( $hidden, '_perflinking_left_out', true ) );
	}

	private function dismiss( string $method, array $params ) {
		$request = new WP_REST_Request( $method, '/performant-linking/v1/dismiss' );
		if ( 'POST' === $method ) {
			$request->set_body_params( $params );
		} else {
			$request->set_query_params( $params );
		}
		return rest_get_server()->dispatch( $request );
	}

	public function test_dismiss_adds_once_and_answers_the_count(): void {
		$ids   = LinkingFixture::create();
		$pair  = array(
			'source_id' => $ids['E'],
			'target_id' => $ids['D'],
		);
		$first = $this->dismiss( 'POST', $pair );
		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( array( 'dismissed' => 1 ), $first->get_data() );
		$again = $this->dismiss( 'POST', $pair );
		$this->assertSame( array( 'dismissed' => 1 ), $again->get_data() );
		$this->assertSame( array( $ids['D'] ), get_post_meta( $ids['E'], '_perflinking_dismissed', true ) );
	}

	public function test_clear_removes_the_list(): void {
		$ids = LinkingFixture::create();
		$this->dismiss(
			'POST',
			array(
				'source_id' => $ids['E'],
				'target_id' => $ids['D'],
			)
		);
		$response = $this->dismiss( 'DELETE', array( 'source_id' => $ids['E'] ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'dismissed' => 0 ), $response->get_data() );
		$this->assertFalse( metadata_exists( 'post', $ids['E'], '_perflinking_dismissed' ) );
	}

	public function test_full_list_drops_the_oldest(): void {
		$ids = LinkingFixture::create();
		update_post_meta( $ids['E'], '_perflinking_dismissed', range( 100000, 100199 ) );
		$response = $this->dismiss(
			'POST',
			array(
				'source_id' => $ids['E'],
				'target_id' => $ids['D'],
			)
		);
		$this->assertSame( array( 'dismissed' => 200 ), $response->get_data() );
		$stored = get_post_meta( $ids['E'], '_perflinking_dismissed', true );
		$this->assertCount( 200, $stored );
		$this->assertSame( 100001, $stored[0] );
		$this->assertSame( $ids['D'], end( $stored ) );
	}

	public function test_dismiss_deletes_the_stored_result_for_that_pair_only(): void {
		global $wpdb;
		$ids   = LinkingFixture::create();
		$table = Lifecycle::table( 'suggestions' );
		$base  = array(
			'source'  => 'title',
			'score'   => 50,
			'anchor'  => 'compost',
			'before'  => '',
			'after'   => '',
			'created' => current_time( 'mysql', true ),
		);
		$pairs = array(
			array( $ids['C'], $ids['E'] ),
			array( $ids['C'], $ids['F'] ),
			array( $ids['D'], $ids['E'] ),
		);
		foreach ( $pairs as $pair ) {
			$row = $base + array(
				'target_id' => $pair[0],
				'source_id' => $pair[1],
			);
			$wpdb->insert( $table, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$this->dismiss(
			'POST',
			array(
				'source_id' => $ids['E'],
				'target_id' => $ids['C'],
			)
		);
		$gone = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE target_id = %d AND source_id = %d", $ids['C'], $ids['E'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( 0, (int) $gone );
		$left = $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( 2, (int) $left );
	}

	public function test_refusals_store_nothing(): void {
		$ids    = LinkingFixture::create();
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$other  = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_author' => $author,
			)
		);
		$pair   = array(
			'source_id' => $ids['E'],
			'target_id' => $ids['D'],
		);
		$cases  = array(
			array( 'logged out', 0, 401, $pair ),
			array( 'subscriber', self::factory()->user->create( array( 'role' => 'subscriber' ) ), 403, $pair ),
			array(
				'another author',
				self::factory()->user->create( array( 'role' => 'author' ) ),
				403,
				array(
					'source_id' => $other,
					'target_id' => $ids['D'],
				),
			),
		);
		foreach ( $cases as list( $label, $user, $status, $params ) ) {
			wp_set_current_user( $user );
			foreach ( array( 'POST', 'DELETE' ) as $method ) {
				$this->assertSame( $status, $this->dismiss( $method, $params )->get_status(), $label . ' ' . $method );
			}
		}
		$this->assertSame( '', get_post_meta( $ids['E'], '_perflinking_dismissed', true ) );
		$this->assertSame( '', get_post_meta( $other, '_perflinking_dismissed', true ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$missing_source = array(
			'source_id' => 999999,
			'target_id' => $ids['D'],
		);
		$this->assertSame( 404, $this->dismiss( 'POST', $missing_source )->get_status() );
		$missing_target = array(
			'source_id' => $ids['E'],
			'target_id' => 999999,
		);
		$this->assertSame( 404, $this->dismiss( 'POST', $missing_target )->get_status() );
		register_post_type( 'perf_hidden', array( 'public' => false ) );
		$hidden = self::factory()->post->create( array( 'post_type' => 'perf_hidden' ) );
		$this->assertSame(
			404,
			$this->dismiss(
				'POST',
				array(
					'source_id' => $hidden,
					'target_id' => $ids['D'],
				)
			)->get_status()
		);
		$this->assertSame( '', get_post_meta( $ids['E'], '_perflinking_dismissed', true ) );
		$this->assertSame( '', get_post_meta( $hidden, '_perflinking_dismissed', true ) );
	}

	private function scan( int $target_id ) {
		$request = new WP_REST_Request( 'POST', '/performant-linking/v1/scan' );
		$request->set_param( 'target_id', $target_id );
		return rest_get_server()->dispatch( $request );
	}

	private function assert_refused( $response, int $status, string $code ): void {
		$this->assertSame( $status, $response->get_status() );
		$this->assertSame( $code, $response->get_data()['code'] );
	}

	public function test_scan_starts_and_a_second_search_or_index_is_busy(): void {
		$ids      = $this->indexed();
		$response = $this->scan( $ids['C'] );
		$this->assertSame( 202, $response->get_status() );
		$this->assertSame( array( 'started' => true ), $response->get_data() );
		$this->assertTrue( Runner::is_running( 'scan' ) );
		$this->assertSame( $ids['C'], $this->call( 'GET', '/status' )->get_data()['scan']['target_id'] );

		// A row already stored for C: a refused search must leave it alone (the busy check runs before the delete).
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Lifecycle::table( 'suggestions' ),
			array(
				'target_id' => $ids['C'],
				'source_id' => $ids['E'],
				'source'    => 'seo',
				'score'     => 90,
				'anchor'    => 'compost heap',
				'before'    => '',
				'after'     => '',
				'created'   => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$this->assert_refused( $this->scan( $ids['C'] ), 409, 'perflinking_busy' );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Lifecycle::table( 'suggestions' ) . ' WHERE target_id = %d', $ids['C'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$this->assert_refused( $this->call( 'POST', '/index' ), 409, 'perflinking_busy' );
	}

	public function test_scan_for_a_target_just_left_out_reads_nothing(): void {
		$ids = $this->indexed();
		$this->assertSame( 200, $this->save( $ids['C'], array( 'left_out' => true ) )->get_status() );
		$response = $this->scan( $ids['C'] );
		$this->assert_refused( $response, 409, 'perflinking_nothing_to_match' );
		$this->assertTrue( $response->get_data()['data']['left_out'] );
		$this->assertFalse( Runner::is_running( 'scan' ) );
		$this->assertSame( array(), Store::load( 'scan' )['state'] );
	}

	public function test_scan_for_a_target_with_no_phrases(): void {
		$ids = $this->indexed();
		// G, "Tool Care", has a two-word title; D's "Shipping Policy" too. A one-word title: make one.
		$id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Mulch',
			)
		);
		$this->call( 'POST', '/index' );
		Runner::run_to_end( 'index' );
		$response = $this->scan( $id );
		$this->assert_refused( $response, 409, 'perflinking_nothing_to_match' );
		$this->assertFalse( $response->get_data()['data']['left_out'] );
		$this->assertSame( 404, $this->scan( $ids['H'] )->get_status() );
	}

	public function test_scan_needs_the_capability(): void {
		$ids = $this->indexed();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->scan( $ids['C'] )->get_status() );
		$this->assertFalse( Runner::is_running( 'scan' ) );
	}

	public function test_scan_before_any_index(): void {
		$ids = $this->indexed();
		delete_option( 'perflinking_built' );
		$this->assert_refused( $this->scan( $ids['C'] ), 409, 'perflinking_no_index' );
	}

	private function settings( array $body ) {
		$request = new WP_REST_Request( 'POST', '/performant-linking/v1/settings' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
		return rest_get_server()->dispatch( $request );
	}

	public function test_settings_partial_save_and_empty_body(): void {
		Settings::flush();
		$stored = array(
			'excluded_types' => array( 'page' ),
			'ignored'        => array( 'x' ),
		);
		update_option( Settings::OPTION, $stored, false );
		Settings::flush();
		$response = $this->settings( array( 'link_limit' => 5 ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 5, $response->get_data()['link_limit'] );
		$this->assertSame( array( 'page' ), $response->get_data()['excluded_types'] );
		$this->assertSame( array( 'x' ), $response->get_data()['ignored'] );

		$empty = $this->settings( array() );
		$this->assertSame( 400, $empty->get_status() );
		$this->assertSame( 'Nothing to save.', $empty->get_data()['message'] );
	}

	public function test_settings_keep_data_on_and_off(): void {
		$this->assertSame( 200, $this->settings( array( 'keep_data' => true ) )->get_status() );
		$this->assertSame( '1', (string) get_option( 'perflinking_keep_data' ) );
		$this->assertFalse( $this->settings( array( 'keep_data' => false ) )->get_data()['keep_data'] );
		$this->assertFalse( get_option( 'perflinking_keep_data' ) );
	}

	public function test_settings_permissions(): void {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->settings( array( 'link_limit' => 5 ) )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->settings( array( 'link_limit' => 5 ) )->get_status() );
	}

	public function test_ignored_phrase_stops_a_suggestion(): void {
		$ids = $this->indexed();
		Drain::run();
		$run = static function () use ( $ids ) {
			$source = get_post( $ids['E'] );
			$result = ( new Ranker( new Normalizer( 'en_US' ) ) )->suggest( $source, array( '' => $source->post_content ) );
			return array_map( 'intval', array_column( $result['suggestions'], 'target_id' ) );
		};
		$this->assertContains( $ids['D'], $run() );
		$this->assertSame( 200, $this->settings( array( 'ignored' => array( 'shipping policy' ) ) )->get_status() );
		$this->assertNotContains( $ids['D'], $run() );
	}

	private function suggestions( string $method, int $id, array $body = array() ) {
		$request = new WP_REST_Request( $method, '/performant-linking/v1/suggestions' );
		$request->set_param( 'post_id', $id );
		if ( $body ) {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( wp_json_encode( $body ) );
		}
		return rest_get_server()->dispatch( $request );
	}

	private function block( string $id, string $content ): array {
		return array(
			'id'      => $id,
			'content' => $content,
		);
	}

	private function blocks_of( int $id ): array {
		preg_match_all( '#<p>.*?</p>#s', get_post( $id )->post_content, $found );
		$blocks = array();
		foreach ( $found[0] as $i => $html ) {
			$blocks[] = array(
				'id'      => 'b' . $i,
				'content' => $html,
			);
		}
		return $blocks;
	}

	public function test_suggestions_post_and_get(): void {
		$ids  = $this->indexed();
		$post = $this->suggestions( 'POST', $ids['E'], array( 'blocks' => $this->blocks_of( $ids['E'] ) ) );
		$this->assertSame( 200, $post->get_status() );
		$data = $post->get_data();
		$this->assertSame( array( $ids['A'], $ids['C'], $ids['D'], $ids['B'] ), array_map( 'intval', array_column( $data['suggestions'], 'target_id' ) ) );
		$this->assertSame( 'insert', $data['mode'] );
		$first = $data['suggestions'][0];
		$this->assertSame( 'b0', $first['block_id'] );
		$this->assertSame( '<p>Good <a href="' . get_permalink( $ids['A'] ) . '">pruning of roses</a> starts with sharp tools.</p>', $first['html'] );
		$this->assertFalse( $data['index']['running'] );

		$get = $this->suggestions( 'GET', $ids['E'] )->get_data();
		$this->assertSame( array_column( $data['suggestions'], 'target_id' ), array_column( $get['suggestions'], 'target_id' ) );
		$this->assertArrayNotHasKey( 'html', $get['suggestions'][0] );
		$this->assertArrayNotHasKey( 'block_id', $get['suggestions'][0] );
		$this->assertSame( 'copy', $get['mode'] );

		add_filter( 'perflinking_can_edit', '__return_false' );
		$copy = $this->suggestions( 'POST', $ids['E'], array( 'blocks' => $this->blocks_of( $ids['E'] ) ) )->get_data();
		remove_all_filters( 'perflinking_can_edit' );
		$this->assertSame( 'copy', $copy['mode'] );
		$this->assertArrayNotHasKey( 'html', $copy['suggestions'][0] );
	}

	public function test_suggestions_more_marks_partial(): void {
		$ids     = $this->indexed();
		$blocks  = $this->blocks_of( $ids['E'] );
		$request = array(
			'blocks' => $blocks,
			'more'   => true,
		);
		$more    = $this->suggestions( 'POST', $ids['E'], $request )->get_data();
		$this->assertTrue( $more['partial'] );
		$whole = $this->suggestions( 'POST', $ids['E'], array( 'blocks' => $blocks ) )->get_data();
		$this->assertFalse( $whole['partial'] );
	}

	public function test_suggestions_errors(): void {
		$page = self::factory()->post->create( array( 'post_type' => 'nav_menu_item' ) );
		$id   = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->assertSame( 404, $this->suggestions( 'GET', $page )->get_status() );
		$this->assertSame( 404, $this->suggestions( 'GET', 999999 )->get_status() );
		$none = $this->suggestions( 'GET', $id );
		$this->assertSame( 409, $none->get_status() );
		$this->assertSame( 'perflinking_no_index', $none->get_data()['code'] );
		$this->assertFalse( $none->get_data()['data']['building'] );
		$this->call( 'POST', '/index' );
		$busy = $this->suggestions( 'GET', $id );
		$this->assertSame( 409, $busy->get_status() );
		$this->assertTrue( $busy->get_data()['data']['building'] );
		$this->call( 'POST', '/jobs/cancel' );
		Runner::run_to_end( 'index' );

		update_option( 'perflinking_built', '1' );
		$big = $this->suggestions( 'POST', $id, array( 'blocks' => array( $this->block( 'a', str_repeat( 'x', 2097153 ) ) ) ) );
		$this->assertSame( 413, $big->get_status() );
		$this->assertSame( 'perflinking_too_large', $big->get_data()['code'] );
		$this->assertSame( 400, $this->suggestions( 'POST', $id, array( 'blocks' => array( 'nope' ) ) )->get_status() );
	}

	public function test_suggestions_block_cap_and_draft(): void {
		$ids    = $this->indexed();
		$draft  = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$blocks = array();
		for ( $i = 0; $i < 1000; $i++ ) {
			$blocks[] = array(
				'id'      => 'n' . $i,
				'content' => '<p>Nothing here.</p>',
			);
		}
		$blocks[] = array(
			'id'      => 'last',
			'content' => '<p>Good pruning of roses starts here.</p>',
		);
		$data     = $this->suggestions( 'POST', $draft, array( 'blocks' => $blocks ) )->get_data();
		$this->assertTrue( $data['partial'] );
		$this->assertSame( array(), $data['suggestions'] );
		$this->assertNull( $data['in_links'] );
		$this->assertNull( $data['out_internal'] );
		$data = $this->suggestions( 'POST', $draft, array( 'blocks' => array_slice( $blocks, 1000 ) ) )->get_data();
		$this->assertNotEmpty( $data['suggestions'] );
		$this->assertNull( $data['in_links'] );
		$this->assertIsInt( $this->suggestions( 'GET', $ids['E'] )->get_data()['in_links'] );
	}

	public function test_suggestions_permissions_store_nothing(): void {
		$ids    = $this->indexed();
		$before = array( get_option( 'alloptions' ), $this->row( $ids['E'] ), get_post_meta( $ids['E'] ) );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->suggestions( 'GET', $ids['E'] )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->suggestions( 'GET', $ids['E'] )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( 403, $this->suggestions( 'POST', $ids['E'], array( 'blocks' => $this->blocks_of( $ids['E'] ) ) )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->suggestions( 'POST', $ids['E'], array( 'blocks' => $this->blocks_of( $ids['E'] ) ) );
		$this->assertSame( $before, array( get_option( 'alloptions' ), $this->row( $ids['E'] ), get_post_meta( $ids['E'] ) ) );
	}

	public function test_suggestions_query_budget(): void {
		global $wpdb;
		$ids = LargeFixture::create();
		update_option( 'perflinking_built', '1' );
		Settings::flush();
		$post   = get_post( $ids['long_id'] );
		$before = $wpdb->num_queries;
		$result = $this->suggestions( 'POST', $post->ID, array( 'blocks' => array( $this->block( 'a', $post->post_content ) ) ) );
		$this->assertSame( 200, $result->get_status() );
		$this->assertLessThanOrEqual( 20, $wpdb->num_queries - $before );
		try {
			Timing::assert_median_under(
				$this,
				fn() => $this->suggestions( 'POST', $post->ID, array( 'blocks' => array( $this->block( 'a', $post->post_content ) ) ) ),
				500,
				'POST /suggestions for the 5,000-term post'
			);
		} finally {
			LargeFixture::remove();
		}
	}

	public function test_post_links_needs_rights_to_edit_the_source(): void {
		$ids    = LinkingFixture::create();
		$run    = function () use ( $ids ) {
			$request = new WP_REST_Request( 'POST', '/performant-linking/v1/links' );
			$request->set_body_params(
				array(
					'source_id' => $ids['E'],
					'target_id' => $ids['C'],
					'anchor'    => 'compost heap',
				)
			);
			return rest_get_server()->dispatch( $request )->get_status();
		};
		$before = get_post_field( 'post_content', $ids['E'], 'raw' );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $run() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $run() );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		add_filter(
			'perflinking_capability',
			static function () {
				return 'read';
			}
		);
		$this->assertSame( 403, $run() );
		clean_post_cache( $ids['E'] );
		$this->assertSame( $before, get_post_field( 'post_content', $ids['E'], 'raw' ) );
	}

	public function test_undo_permissions_change_nothing(): void {
		$ids    = LinkingFixture::create();
		$run    = static function ( int $id ) {
			return rest_get_server()->dispatch( new WP_REST_Request( 'POST', '/performant-linking/v1/changes/' . $id . '/undo' ) )->get_status();
		};
		$before = get_post_field( 'post_content', $ids['E'], 'raw' );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $run( 1 ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 404, $run( 999999 ) );
		clean_post_cache( $ids['E'] );
		$this->assertSame( $before, get_post_field( 'post_content', $ids['E'], 'raw' ) );
	}

	public function test_undo_by_a_user_without_rights_is_403_and_changes_nothing(): void {
		IndexJob::register();
		Settings::flush();
		update_option( 'home', 'http://garden.test' );
		$this->set_permalink_structure( '/%postname%/' );
		$ids = LinkingFixture::create();
		$this->assertTrue( IndexJob::start() );
		Runner::run_to_end( 'index' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$insert = new WP_REST_Request( 'POST', '/performant-linking/v1/links' );
		$insert->set_body_params(
			array(
				'source_id' => $ids['E'],
				'target_id' => $ids['C'],
				'anchor'    => 'compost heap',
			)
		);
		$created = rest_get_server()->dispatch( $insert );
		$this->assertSame( 201, $created->get_status() );
		$id  = $created->get_data()['id'];
		$run = static function () use ( $id ) {
			return rest_get_server()->dispatch( new WP_REST_Request( 'POST', '/performant-linking/v1/changes/' . $id . '/undo' ) )->get_status();
		};
		clean_post_cache( $ids['E'] );
		$linked = get_post_field( 'post_content', $ids['E'], 'raw' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $run() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $run() );
		clean_post_cache( $ids['E'] );
		$this->assertSame( $linked, get_post_field( 'post_content', $ids['E'], 'raw' ) );
		$this->assertEmpty( Changes::get( $id )['undone'] );
	}

	public function test_post_links_answers_201_then_409(): void {
		IndexJob::register();
		Settings::flush();
		update_option( 'home', 'http://garden.test' );
		$this->set_permalink_structure( '/%postname%/' );
		$ids = LinkingFixture::create();
		$this->assertTrue( IndexJob::start() );
		Runner::run_to_end( 'index' );
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $user );
		}
		wp_set_current_user( $user );
		$post = function () use ( $ids ) {
			$request = new WP_REST_Request( 'POST', '/performant-linking/v1/links' );
			$request->set_body_params(
				array(
					'source_id' => $ids['E'],
					'target_id' => $ids['C'],
					'anchor'    => 'compost heap',
				)
			);
			return rest_get_server()->dispatch( $request );
		};

		$first = $post();
		$this->assertSame( 201, $first->get_status() );
		$data = $first->get_data();
		$this->assertArrayHasKey( 'id', $data );
		$this->assertArrayHasKey( 'revision', $data );
		$this->assertStringContainsString( esc_url( get_permalink( $ids['C'] ) ), get_post_field( 'post_content', $ids['E'], 'raw' ) );

		$second = $post();
		$this->assertSame( 409, $second->get_status() );
		$this->assertSame( 'perflinking_already_linked', $second->get_data()['code'] );
	}

	private static function line( int $source_id, string $anchor ): array {
		return array(
			'source_id' => $source_id,
			'anchor'    => $anchor,
		);
	}

	private function batch( int $target_id, array $lines ) {
		$request = new WP_REST_Request( 'POST', '/performant-linking/v1/links/batch' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'target_id' => $target_id,
					'lines'     => $lines,
				)
			)
		);
		return rest_get_server()->dispatch( $request );
	}

	private function raw( int $id ): string {
		clean_post_cache( $id );
		return (string) get_post_field( 'post_content', $id, 'raw' );
	}

	/**
	 * The fixture, indexed, plus a published post holding "compost heap".
	 *
	 * @return array<string,int>
	 */
	private function indexed_with_notes(): array {
		$ids      = $this->indexed();
		$ids['N'] = self::factory()->post->create(
			array(
				'post_title'   => 'Compost notes',
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>Turn the compost heap weekly.</p>\n<!-- /wp:paragraph -->",
			)
		);
		Drain::run();
		return $ids;
	}

	public function test_batch_inserts_each_line_with_its_own_change(): void {
		$ids      = $this->indexed_with_notes();
		$e_before = $this->raw( $ids['E'] );
		$response = $this->batch(
			$ids['C'],
			array(
				self::line( $ids['E'], 'compost heap' ),
				self::line( $ids['N'], 'compost heap' ),
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$results = $response->get_data()['results'];
		$this->assertSame( array( $ids['E'], $ids['N'] ), wp_list_pluck( $results, 'source_id' ) );
		$this->assertSame( array( 201, 201 ), wp_list_pluck( $results, 'status' ) );
		$this->assertNotSame( $results[0]['id'], $results[1]['id'] );
		$this->assertSame( $results[0]['id'], (int) Changes::get( (int) $results[0]['id'] )['id'] );
		$this->assertSame( $ids['E'], (int) Changes::get( (int) $results[0]['id'] )['source_id'] );
		$this->assertSame( $ids['N'], (int) Changes::get( (int) $results[1]['id'] )['source_id'] );

		$undo = $this->call( 'POST', '/changes/' . $results[0]['id'] . '/undo' );
		$this->assertSame( 200, $undo->get_status() );
		$this->assertSame( $e_before, $this->raw( $ids['E'] ) );
		$this->assertStringContainsString( get_permalink( $ids['C'] ), $this->raw( $ids['N'] ) );
	}

	public function test_batch_failing_line_does_not_stop_others(): void {
		$ids      = $this->indexed_with_notes();
		$e_before = $this->raw( $ids['E'] );
		$results  = $this->batch(
			$ids['C'],
			array(
				self::line( $ids['E'], 'compost bin' ),
				self::line( $ids['N'], 'compost heap' ),
			)
		)->get_data()['results'];
		$this->assertSame( 409, $results[0]['status'] );
		$this->assertSame( 'perflinking_text_changed', $results[0]['code'] );
		$this->assertSame( 201, $results[1]['status'] );
		$this->assertSame( $e_before, $this->raw( $ids['E'] ) );
	}

	public function test_batch_caps_and_permissions(): void {
		$ids      = $this->indexed_with_notes();
		$e_before = $this->raw( $ids['E'] );
		$line     = self::line( $ids['E'], 'compost heap' );
		$many     = array();
		for ( $i = 1; $i <= 21; $i++ ) {
			$many[] = self::line( $i, 'compost heap' );
		}
		foreach ( array( $many, array(), array( $line, $line ) ) as $lines ) {
			$response = $this->batch( $ids['C'], $lines );
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
			$this->assertArrayHasKey( 'lines', $response->get_data()['data']['params'] );
		}
		$this->assertSame( $e_before, $this->raw( $ids['E'] ) );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->batch( $ids['C'], array( $line ) )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->batch( $ids['C'], array( $line ) )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		add_filter(
			'perflinking_capability',
			static function () {
				return 'read';
			}
		);
		wp_update_post(
			array(
				'ID'          => $ids['E'],
				'post_author' => 1,
			)
		);
		$e_before = $this->raw( $ids['E'] );
		wp_update_post(
			array(
				'ID'          => $ids['N'],
				'post_author' => get_current_user_id(),
			)
		);
		$results = $this->batch( $ids['C'], array( $line, self::line( $ids['N'], 'compost heap' ) ) )->get_data()['results'];
		$this->assertSame( 403, $results[0]['status'] );
		$this->assertSame( 'rest_forbidden', $results[0]['code'] );
		$this->assertSame( 201, $results[1]['status'] );
		$this->assertSame( $e_before, $this->raw( $ids['E'] ) );
	}

	public function test_batch_rejects_malformed_lines(): void {
		$ids      = $this->indexed_with_notes();
		$e_before = $this->raw( $ids['E'] );
		$source   = $ids['E'];
		$bad      = array(
			array(
				array(
					'source_id' => (string) $source,
					'anchor'    => 'compost heap',
				),
			),
			array( self::line( 0, 'compost heap' ) ),
			array( 'compost heap' ),
			array( array( 'source_id' => $source ) ),
			array( self::line( $source, '' ) ),
			array( self::line( $source, str_repeat( 'a', 256 ) ) ),
			array( 'x' => self::line( $source, 'compost heap' ) ),
		);
		foreach ( $bad as $lines ) {
			$response = $this->batch( $ids['C'], $lines );
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
			$this->assertArrayHasKey( 'lines', $response->get_data()['data']['params'] );
		}
		$this->assertSame( $e_before, $this->raw( $ids['E'] ) );

		// A 255-byte anchor is inside the limit: the request is valid, and the line fails on its own terms.
		$response = $this->batch( $ids['C'], array( self::line( $source, str_repeat( 'a', 255 ) ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertNotSame( 201, $response->get_data()['results'][0]['status'] );
		$this->assertArrayHasKey( 'code', $response->get_data()['results'][0] );
		$this->assertSame( $e_before, $this->raw( $ids['E'] ) );
	}

	public function test_batch_stops_starting_lines_after_20_seconds(): void {
		$ids      = $this->indexed_with_notes();
		$n_before = $this->raw( $ids['N'] );
		\Performant\InternalLinking\Rest\Links::$clock_skew = 20.0;
		try {
			$results = $this->batch(
				$ids['C'],
				array(
					self::line( $ids['E'], 'compost heap' ),
					self::line( $ids['N'], 'compost heap' ),
				)
			)->get_data()['results'];
		} finally {
			\Performant\InternalLinking\Rest\Links::$clock_skew = 0.0;
		}
		$this->assertSame( 201, $results[0]['status'] );
		$this->assertSame( 0, $results[1]['status'] );
		$this->assertSame( 'perflinking_not_started', $results[1]['code'] );
		$this->assertSame( $n_before, $this->raw( $ids['N'] ) );
	}

	private function remove_link( int $source_id, int $target_id ) {
		$request = new WP_REST_Request( 'POST', '/performant-linking/v1/links/remove' );
		$request->set_body_params(
			array(
				'source_id' => $source_id,
				'target_id' => $target_id,
			)
		);
		return rest_get_server()->dispatch( $request );
	}

	public function test_remove_link_answers_201_then_409(): void {
		$ids = $this->indexed();
		$url = '<a href="' . get_permalink( $ids['A'] ) . '"';

		$first = $this->remove_link( $ids['B'], $ids['A'] );
		$this->assertSame( 201, $first->get_status() );
		$data = $first->get_data();
		$this->assertArrayHasKey( 'id', $data );
		$this->assertArrayHasKey( 'revision', $data );
		$this->assertSame( 'guide', $data['anchor'] );
		clean_post_cache( $ids['B'] );
		$this->assertSame( 1, substr_count( get_post_field( 'post_content', $ids['B'], 'raw' ), $url ) );

		$second = $this->remove_link( $ids['B'], $ids['A'] );
		$this->assertSame( 201, $second->get_status() );
		$this->assertSame( 'guide again', $second->get_data()['anchor'] );
		clean_post_cache( $ids['B'] );
		$this->assertSame( 0, substr_count( get_post_field( 'post_content', $ids['B'], 'raw' ), $url ) );

		$third = $this->remove_link( $ids['B'], $ids['A'] );
		$this->assertSame( 409, $third->get_status() );
		$this->assertSame( 'perflinking_not_linked', $third->get_data()['code'] );
	}

	public function test_remove_link_permissions_change_nothing(): void {
		$ids    = $this->indexed();
		$before = get_post_field( 'post_content', $ids['B'], 'raw' );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->remove_link( $ids['B'], $ids['A'] )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->remove_link( $ids['B'], $ids['A'] )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		add_filter(
			'perflinking_capability',
			static function () {
				return 'read';
			}
		);
		$this->assertSame( 403, $this->remove_link( $ids['B'], $ids['A'] )->get_status() );

		clean_post_cache( $ids['B'] );
		$this->assertSame( $before, get_post_field( 'post_content', $ids['B'], 'raw' ) );
	}

	public function test_remove_link_before_any_index(): void {
		$ids    = LinkingFixture::create();
		$before = get_post_field( 'post_content', $ids['B'], 'raw' );

		$response = $this->remove_link( $ids['B'], $ids['A'] );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perflinking_no_index', $response->get_data()['code'] );

		clean_post_cache( $ids['B'] );
		$this->assertSame( $before, get_post_field( 'post_content', $ids['B'], 'raw' ) );
	}

	public function test_undo_of_a_removal(): void {
		$ids    = $this->indexed();
		$before = get_post_field( 'post_content', $ids['B'], 'raw' );
		$id     = $this->remove_link( $ids['B'], $ids['A'] )->get_data()['id'];

		$undo = rest_get_server()->dispatch( new WP_REST_Request( 'POST', '/performant-linking/v1/changes/' . $id . '/undo' ) );
		$this->assertSame( 200, $undo->get_status() );

		clean_post_cache( $ids['B'] );
		$this->assertSame( $before, get_post_field( 'post_content', $ids['B'], 'raw' ) );
	}
}

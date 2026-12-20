<?php
/**
 * Tests for the REST routes.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests;

use Performant\InternalLinking\Jobs\Runner;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\State;
use Performant\InternalLinking\Status;
use Performant\InternalLinking\Tests\Fixtures\LinkingFixture;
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
}

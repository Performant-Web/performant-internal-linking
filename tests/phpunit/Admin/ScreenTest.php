<?php
/**
 * Tests for the admin screen.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Admin;

use Performant\InternalLinking\Admin\Screen;
use Performant\InternalLinking\Lifecycle;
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
}

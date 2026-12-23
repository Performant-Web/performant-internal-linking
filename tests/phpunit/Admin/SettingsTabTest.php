<?php
/**
 * Tests for the Settings tab and the Keep data box.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Admin;

use Performant\InternalLinking\Admin\Screen;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Settings;
use WP_UnitTestCase;

/**
 * Covers SettingsTab through Screen.
 */
class SettingsTabTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
		delete_option( Settings::OPTION );
		delete_option( Settings::KEEP_OPTION );
		Settings::flush();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Screen::menu();
		$_GET['tab'] = 'settings';
	}

	public function tear_down() {
		unset( $_GET['tab'] );
		delete_option( Settings::OPTION );
		delete_option( Settings::KEEP_OPTION );
		Settings::flush();
		parent::tear_down();
	}

	private function render(): string {
		ob_start();
		Screen::render();
		return (string) ob_get_clean();
	}

	public function test_defaults(): void {
		$html = $this->render();
		$this->assertMatchesRegularExpression( '/value="post"[^>]* checked/', $html );
		$this->assertMatchesRegularExpression( '/value="page"[^>]* checked/', $html );
		$this->assertStringNotContainsString( 'value="attachment"', $html );
		$this->assertStringNotContainsString( 'value="revision"', $html );
		$this->assertStringContainsString( 'value="10"', $html );
		$this->assertMatchesRegularExpression( '/<textarea[^>]*><\/textarea>/', $html );
		$this->assertDoesNotMatchRegularExpression( '/data-perflinking-keep[^>]* checked/', $html );
	}

	public function test_stored_values_are_shown(): void {
		$stored = array(
			'excluded_types' => array( 'page' ),
			'link_limit'     => 5,
			'ignored'        => array( 'shipping policy', 'cookies' ),
		);
		update_option( Settings::OPTION, $stored, false );
		update_option( Settings::KEEP_OPTION, 1, false );
		Settings::flush();
		$html = $this->render();
		$this->assertDoesNotMatchRegularExpression( '/value="page"[^>]* checked/', $html );
		$this->assertMatchesRegularExpression( '/value="post"[^>]* checked/', $html );
		$this->assertStringContainsString( 'value="5"', $html );
		$this->assertStringContainsString( "shipping policy\ncookies</textarea>", $html );
		$this->assertMatchesRegularExpression( '/data-perflinking-keep[^>]* checked/', $html );
	}

	public function test_unknown_tab_shows_links_and_foot_is_on_every_tab(): void {
		$_GET['tab'] = 'bogus';
		$html        = $this->render();
		$this->assertStringNotContainsString( 'data-perflinking-settings>', $html );
		$this->assertStringContainsString( 'Keep data when the plugin is deleted', $html );
		$this->assertMatchesRegularExpression( '/nav-tab-active">Links/', $html );
	}

	public function test_a_subscriber_gets_no_access(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->expectException( 'WPDieException' );
		Screen::render();
	}
}

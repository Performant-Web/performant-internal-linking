<?php
/**
 * Tests for the editor panel.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Editor;

use Performant\InternalLinking\Editor\Panel;
use Performant\InternalLinking\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers Panel.
 */
class PanelTest extends WP_UnitTestCase {

	/**
	 * The post being edited.
	 *
	 * @var int
	 */
	private int $post_id;

	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->post_id = self::factory()->post->create( array( 'post_title' => 'E' ) );
		update_post_meta( $this->post_id, '_perflinking_keywords', array( 'alpha', 'beta' ) );
		$GLOBALS['post'] = get_post( $this->post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_dequeue_script( Panel::HANDLE );
		wp_deregister_script( Panel::HANDLE );
		wp_dequeue_script( Panel::LIST_HANDLE );
		wp_deregister_script( Panel::LIST_HANDLE );
	}

	public function tear_down() {
		unset( $GLOBALS['post'] );
		remove_all_filters( 'perflinking_can_edit' );
		remove_all_filters( 'perflinking_post_types' );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	private function inline(): string {
		return (string) wp_scripts()->get_inline_script_data( Panel::HANDLE, 'before' );
	}

	public function test_block_editor_gets_inline_data() {
		set_current_screen( 'post' );
		Panel::enqueue_block();
		$this->assertTrue( wp_script_is( Panel::HANDLE, 'enqueued' ) );
		$this->assertTrue( wp_script_is( Panel::LIST_HANDLE, 'enqueued' ) );
		$this->assertContains( Panel::LIST_HANDLE, wp_scripts()->registered[ Panel::HANDLE ]->deps );
		$json = $this->inline();
		$this->assertStringContainsString( '"keywords":["alpha","beta"]', $json );
		$this->assertStringContainsString( '"leftOut":false', $json );
		$this->assertStringContainsString( '"dismissed":0', $json );
		$this->assertStringContainsString( '"canManage":true', $json );
		$this->assertStringContainsString( '"canEdit":true', $json );
		$this->assertStringContainsString( '"editor":"block"', $json );
		$this->assertStringContainsString( '"postId":' . $this->post_id, $json );
	}

	public function test_can_edit_filter_is_reported() {
		add_filter( 'perflinking_can_edit', '__return_false' );
		set_current_screen( 'post' );
		Panel::enqueue_block();
		$this->assertStringContainsString( '"canEdit":false', $this->inline() );
	}

	public function test_nothing_for_untracked_type() {
		add_filter( 'perflinking_post_types', '__return_empty_array' );
		set_current_screen( 'post' );
		Panel::enqueue_block();
		$this->assertFalse( wp_script_is( Panel::HANDLE, 'enqueued' ) );
		$this->assertFalse( wp_script_is( Panel::LIST_HANDLE, 'enqueued' ) );
	}

	public function test_nothing_for_attachment() {
		$id              = self::factory()->attachment->create();
		$GLOBALS['post'] = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		set_current_screen( 'post' );
		Panel::enqueue_block();
		$this->assertFalse( wp_script_is( Panel::HANDLE, 'enqueued' ) );
	}

	public function test_nothing_on_other_screens() {
		foreach ( array( 'site-editor', 'edit-post', 'dashboard' ) as $screen ) {
			set_current_screen( $screen );
			Panel::enqueue_block();
			$this->assertFalse( wp_script_is( Panel::HANDLE, 'enqueued' ), $screen );
		}
		Panel::enqueue_classic( 'edit.php' );
		Panel::enqueue_classic( 'index.php' );
		$this->assertFalse( wp_script_is( Panel::HANDLE, 'enqueued' ) );
	}

	public function test_nothing_for_user_who_cannot_edit() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		set_current_screen( 'post' );
		Panel::enqueue_block();
		$this->assertFalse( wp_script_is( Panel::HANDLE, 'enqueued' ) );
	}

	public function test_classic_editor_gets_script_and_one_meta_box() {
		add_filter( 'use_block_editor_for_post', '__return_false' );
		set_current_screen( 'post' );
		Panel::enqueue_classic( 'post.php' );
		$this->assertTrue( wp_script_is( Panel::HANDLE, 'enqueued' ) );
		$this->assertStringContainsString( '"editor":"classic"', $this->inline() );

		global $wp_meta_boxes;
		$wp_meta_boxes = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		Panel::add_meta_box( 'post', get_post( $this->post_id ) );
		$this->assertCount( 1, $wp_meta_boxes['post']['side']['default'] );
		$this->assertArrayHasKey( 'perflinking', $wp_meta_boxes['post']['side']['default'] );
		remove_filter( 'use_block_editor_for_post', '__return_false' );
	}

	public function test_no_meta_box_in_block_editor() {
		global $wp_meta_boxes;
		$wp_meta_boxes = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		Panel::add_meta_box( 'post', get_post( $this->post_id ) );
		$this->assertEmpty( $wp_meta_boxes );
	}

	public function test_at_most_one_query() {
		set_current_screen( 'post' );
		get_post_meta( $this->post_id ); // Warm the meta cache as the editor has.
		wp_load_alloptions();
		global $wpdb;
		$before = $wpdb->num_queries;
		Panel::enqueue_block();
		$this->assertLessThanOrEqual( 1, $wpdb->num_queries - $before );
	}
}

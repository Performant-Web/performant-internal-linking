<?php
/**
 * Tests for in_menu.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Index;

use Performant\InternalLinking\Index\Menus;
use Performant\InternalLinking\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers Index\Menus.
 */
class MenusTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'posts' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	private function tracked_page(): int {
		global $wpdb;
		$id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Lifecycle::table( 'posts' ),
			array(
				'post_id'   => $id,
				'post_type' => 'page',
				'modified'  => '2026-01-01 00:00:00',
			)
		);
		return $id;
	}

	private function in_menu( int $id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT in_menu FROM ' . Lifecycle::table( 'posts' ) . ' WHERE post_id = %d', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	public function test_classic_menu(): void {
		$page    = $this->tracked_page();
		$other   = $this->tracked_page();
		$menu_id = wp_create_nav_menu( 'Main' );
		wp_update_nav_menu_item(
			$menu_id,
			0,
			array(
				'menu-item-type'      => 'post_type',
				'menu-item-object'    => 'page',
				'menu-item-object-id' => $page,
				'menu-item-status'    => 'publish',
			)
		);
		Menus::recompute();
		$this->assertSame( 1, $this->in_menu( $page ) );
		$this->assertSame( 0, $this->in_menu( $other ) );
	}

	public function test_navigation_block_and_page_list_and_reset(): void {
		$linked   = $this->tracked_page();
		$via_list = $this->tracked_page();
		$content  = '<!-- wp:navigation-submenu {"label":"x"} --><!-- wp:navigation-link {"kind":"post-type","type":"page","id":' . $linked . '} /--><!-- /wp:navigation-submenu --><!-- wp:page-list /-->';
		$nav      = self::factory()->post->create(
			array(
				'post_type'    => 'wp_navigation',
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);
		Menus::recompute();
		$this->assertSame( 1, $this->in_menu( $linked ) );
		$this->assertSame( 0, $this->in_menu( $via_list ) );

		wp_delete_post( $nav, true );
		Menus::recompute();
		$this->assertSame( 0, $this->in_menu( $linked ) );
	}
}

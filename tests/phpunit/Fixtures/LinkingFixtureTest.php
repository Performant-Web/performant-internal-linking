<?php
/**
 * Tests for the linking fixture (SPEC §12): posts A to I, the primary menu and their dates.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Fixtures;

use WP_UnitTestCase;

/**
 * Covers LinkingFixture.
 */
class LinkingFixtureTest extends WP_UnitTestCase {

	const TITLES = array(
		'Rose Pruning Guide',
		'How to Choose the Best Secateurs for Your Garden',
		'Composting',
		'Shipping Policy',
		'Spring Garden Jobs',
		'Winter Garden Jobs',
		'Tool Care',
		'Pruning Roses in Autumn',
		"Members' Rose Notes",
	);

	public function test_creates_nine_posts_keyed_a_to_i() {
		$ids = LinkingFixture::create();
		$this->assertSame( range( 'A', 'I' ), array_keys( $ids ) );
		foreach ( $ids as $id ) {
			$this->assertIsInt( $id );
			$this->assertGreaterThan( 0, $id );
		}
	}

	public function test_type_status_and_title_of_each_post() {
		$ids      = LinkingFixture::create();
		$expected = array(
			'A' => array( 'post', 'publish', 'Rose Pruning Guide' ),
			'B' => array( 'post', 'publish', 'How to Choose the Best Secateurs for Your Garden' ),
			'C' => array( 'post', 'publish', 'Composting' ),
			'D' => array( 'page', 'publish', 'Shipping Policy' ),
			'E' => array( 'post', 'publish', 'Spring Garden Jobs' ),
			'F' => array( 'post', 'publish', 'Winter Garden Jobs' ),
			'G' => array( 'post', 'publish', 'Tool Care' ),
			'H' => array( 'post', 'draft', 'Pruning Roses in Autumn' ),
			'I' => array( 'post', 'publish', "Members' Rose Notes" ),
		);
		foreach ( $expected as $key => $row ) {
			$post = get_post( $ids[ $key ] );
			$this->assertSame( $row, array( $post->post_type, $post->post_status, $post->post_title ), $key );
		}
	}

	public function test_links_point_at_permalinks_under_postname_structure() {
		$ids = LinkingFixture::create();
		$this->assertSame( '/%postname%/', get_option( 'permalink_structure' ) );

		$a = get_permalink( $ids['A'] );
		$this->assertStringContainsString( 'href="' . $a . '"', get_post( $ids['B'] )->post_content );
		$this->assertSame( 2, substr_count( get_post( $ids['B'] )->post_content, 'href="' . $a . '"' ) );
		$this->assertStringContainsString( 'href="' . get_permalink( $ids['D'] ) . '"', get_post( $ids['A'] )->post_content );
		$this->assertStringContainsString( 'href="' . get_permalink( $ids['C'] ) . '"', get_post( $ids['I'] )->post_content );
		$this->assertStringNotContainsString( '{', get_post( $ids['A'] )->post_content );
		$this->assertStringContainsString( 'href="https://example.org/"', get_post( $ids['E'] )->post_content );
	}

	public function test_post_i_is_password_protected() {
		$ids = LinkingFixture::create();
		$this->assertSame( 'rose', get_post( $ids['I'] )->post_password );
		$this->assertSame( '', get_post( $ids['A'] )->post_password );
	}

	public function test_meta_keys_and_values() {
		$ids = LinkingFixture::create();
		$this->assertSame( array( 'pruning roses' ), get_post_meta( $ids['A'], '_perflinking_keywords', true ) );
		$this->assertSame( 'compost heap', get_post_meta( $ids['C'], '_yoast_wpseo_focuskw', true ) );
		$this->assertSame( '1', get_post_meta( $ids['F'], '_perflinking_left_out', true ) );
	}

	public function test_d_is_the_only_item_of_the_primary_menu() {
		$ids   = LinkingFixture::create();
		$menu  = wp_get_nav_menu_object( 'Primary' );
		$items = wp_get_nav_menu_items( $menu->term_id );
		$this->assertCount( 1, $items );
		$this->assertSame( 'post_type', $items[0]->type );
		$this->assertSame( 'page', $items[0]->object );
		$this->assertSame( $ids['D'], (int) $items[0]->object_id );
	}

	public function test_modified_dates_increase_by_one_day_from_a_to_i() {
		$ids      = LinkingFixture::create();
		$previous = 0;
		foreach ( range( 'A', 'I' ) as $key ) {
			$modified = strtotime( get_post( $ids[ $key ] )->post_modified_gmt . ' UTC' );
			if ( 'A' === $key ) {
				$this->assertSame( strtotime( '2026-01-01 10:00:00 UTC' ), $modified );
			} else {
				$this->assertSame( DAY_IN_SECONDS, $modified - $previous, $key );
			}
			$previous = $modified;
		}
	}

	public function test_creating_twice_leaves_nine_posts_and_one_primary_menu() {
		LinkingFixture::create();
		$ids = LinkingFixture::create();

		global $wpdb;
		foreach ( self::TITLES as $title ) {
			$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('post','page') AND post_title = %s", $title ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->assertSame( 1, (int) $count, $title );
		}

		$menus = array_filter(
			wp_get_nav_menus(),
			static function ( $menu ) {
				return 'Primary' === $menu->name;
			}
		);
		$this->assertCount( 1, $menus );
		$this->assertCount( 1, wp_get_nav_menu_items( reset( $menus )->term_id ) );
		$this->assertSame( array_keys( $ids ), range( 'A', 'I' ) );
	}

	public function test_every_post_is_valid_block_markup() {
		$ids = LinkingFixture::create();
		foreach ( $ids as $key => $id ) {
			foreach ( parse_blocks( get_post( $id )->post_content ) as $block ) {
				$this->assertFalse(
					null === $block['blockName'] && '' !== trim( $block['innerHTML'] ),
					"Post {$key} has a freeform block"
				);
			}
		}
	}
}

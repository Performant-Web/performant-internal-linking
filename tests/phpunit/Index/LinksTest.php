<?php
/**
 * Tests for link classification, resolution and the links table.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Index;

use Performant\InternalLinking\Index\Links;
use Performant\InternalLinking\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers Index\Links.
 */
class LinksTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'posts' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'links' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$this->set_permalink_structure( '/%postname%/' );
		Links::reset_memo();
	}

	private function track( int $id, int $gone = 0 ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Lifecycle::table( 'posts' ),
			array(
				'post_id'   => $id,
				'post_type' => get_post_type( $id ),
				'modified'  => '2026-01-01 00:00:00',
				'gone'      => $gone,
			)
		);
	}

	private function page( string $title, string $status = 'publish' ): int {
		$id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_title'  => $title,
				'post_status' => $status,
			)
		);
		$this->track( $id );
		return $id;
	}

	private function host(): string {
		return (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	private function rows(): array {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT * FROM ' . Lifecycle::table( 'links' ) . ' ORDER BY source_id, target_id', ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	public function test_classify_ignored(): void {
		foreach ( array( 'mailto:a@b.c', 'tel:123', '#top', '', '  ' ) as $href ) {
			$this->assertSame( 'ignored', Links::classify( $href ), $href );
		}
	}

	public function test_classify_internal_and_external(): void {
		$this->assertSame( 'internal', Links::classify( '/shipping-policy/' ) );
		$this->assertSame( 'internal', Links::classify( 'https://WWW.' . $this->host() . '/x/' ) );
		$this->assertSame( 'external', Links::classify( 'https://other.test/x/' ) );
	}

	public function test_classify_respects_home_path(): void {
		$host = $this->host();
		add_filter(
			'home_url',
			function () use ( $host ) {
				return 'https://' . $host . '/site1';
			}
		);
		$this->assertSame( 'external', Links::classify( 'https://' . $host . '/site2/about/' ) );
		$this->assertSame( 'internal', Links::classify( 'https://' . $host . '/site1/about/' ) );
	}

	public function test_resolve(): void {
		$page = $this->page( 'Shipping Policy' );
		$this->assertSame( $page, Links::resolve( '/shipping-policy/', 0 ) );
		$this->assertSame( $page, Links::resolve( 'https://WWW.' . $this->host() . '/shipping-policy/#returns', 0 ) );
		$this->assertSame( 0, Links::resolve( '/shipping-policy/', $page ), 'self link' );
	}

	public function test_resolve_unresolved(): void {
		$upload = wp_get_upload_dir()['baseurl'] . '/2026/01/a.png';
		$this->assertSame( 0, Links::resolve( $upload, 0 ) );
		$draft = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_title'  => 'Hidden Draft',
				'post_status' => 'draft',
			)
		);
		$this->track( $draft );
		$this->assertSame( 0, Links::resolve( '/?page_id=' . $draft, 0 ) );
	}

	public function test_resolve_front_page(): void {
		$front = $this->page( 'Welcome' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );
		$this->assertSame( $front, Links::resolve( home_url( '/' ), 0 ) );
	}

	public function test_replace_counts_and_recount(): void {
		$target = $this->page( 'Target' );
		$a      = $this->page( 'A' );
		$b      = $this->page( 'B' );
		$result = Links::replace( $a, array( '/target/', '/target/#x', 'https://other.test/', '/nowhere/' ) );
		$this->assertSame( 3, $result['out_internal'] );
		$this->assertSame( 1, $result['out_external'] );
		$this->assertSame( array( $target ), $result['targets'] );
		Links::replace( $b, array( '/target/' ) );
		$this->assertSame( 2, (int) $this->rows()[0]['n'] );

		Links::recount( array( $target ) );
		$this->assertSame( '2', $this->in_links( $target ) );
		global $wpdb;
		$wpdb->update( Lifecycle::table( 'posts' ), array( 'gone' => 1 ), array( 'post_id' => $b ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		Links::recount( array( $target ) );
		$this->assertSame( '1', $this->in_links( $target ) );
	}

	public function test_recount_empty_makes_no_query(): void {
		global $wpdb;
		$before = $wpdb->num_queries;
		Links::recount( array() );
		$this->assertSame( $before, $wpdb->num_queries );
	}

	public function test_delete_for_both_directions(): void {
		$a = $this->page( 'A' );
		$b = $this->page( 'B' );
		$c = $this->page( 'C' );
		Links::replace( $a, array( '/b/' ) );
		Links::replace( $b, array( '/c/' ) );
		$this->assertSame( array( $c ), Links::delete_for( $b ) );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_cap_stores_nothing_but_counts(): void {
		$target = $this->page( 'Target' );
		$a      = $this->page( 'A' );
		$b      = $this->page( 'B' );
		Links::replace( $a, array( '/target/' ) );
		add_filter( 'perflinking_max_link_rows', fn() => count( $this->rows() ) );
		$result = Links::replace( $b, array( '/target/' ) );
		$this->assertSame( 1, $result['out_internal'] );
		$this->assertCount( 1, $this->rows() );
	}

	public function test_memo(): void {
		$this->page( 'Target' );
		$calls = 0;
		add_filter(
			'url_to_postid',
			function ( $url ) use ( &$calls ) {
				++$calls;
				return $url;
			}
		);
		Links::resolve( '/target/', 0 );
		Links::resolve( '/target/', 0 );
		$this->assertSame( 1, $calls );
		Links::reset_memo();
		Links::resolve( '/target/', 0 );
		$this->assertSame( 2, $calls );
	}

	private function in_links( int $id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT in_links FROM ' . Lifecycle::table( 'posts' ) . ' WHERE post_id = %d', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}
}

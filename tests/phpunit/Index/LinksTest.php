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
		// A draft gets no posts-table row, so it must not resolve even when the URL reaches url_to_postid().
		$draft = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_title'  => 'Hidden Draft',
				'post_status' => 'draft',
				'post_name'   => 'hidden-draft',
			)
		);
		$this->map_slug_to( 'hidden-draft', $draft );
		$this->assertSame( 0, Links::resolve( '/hidden-draft/', 0 ) );
		// Same URL route for a published page with a row: proves the URL does reach url_to_postid().
		$page = $this->page( 'Published Page' );
		$this->map_slug_to( 'published-page', $page );
		$this->assertSame( $page, Links::resolve( '/published-page/', 0 ) );
	}

	/**
	 * Make url_to_postid() return $id for URLs ending in /$slug/.
	 *
	 * @param string $slug The last path segment, without slashes.
	 * @param int    $id   The post ID to return for it.
	 */
	private function map_slug_to( string $slug, int $id ): void {
		add_filter(
			'url_to_postid',
			function ( $found, $url = '' ) use ( $slug, $id ) {
				$needle = '/' . $slug . '/';
				if ( '' !== $url ) {
					return false !== strpos( $url, $needle ) ? $id : $found;
				}
				// WordPress versions that filter the URL before lookup: send it to the ID by query string.
				return false !== strpos( (string) $found, $needle ) ? home_url( '/?page_id=' . $id ) : $found;
			},
			10,
			2
		);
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

	public function test_cap_stores_what_fits_and_counts(): void {
		$t1 = $this->page( 'T1' );
		$t2 = $this->page( 'T2' );
		$u  = $this->page( 'U' );
		$a  = $this->page( 'A' );
		Links::replace( $u, array( '/t2/' ) );
		$cap = 1;
		add_filter(
			'perflinking_max_link_rows',
			function () use ( &$cap ) {
				return $cap;
			}
		);
		// Room for 1 of U's 2 new pairs: one row is stored, both links are counted.
		$result = Links::replace( $u, array( '/t1/', '/t2/' ) );
		$this->assertSame( 2, $result['out_internal'] );
		$this->assertSame( array( array( $u, $t1 ) ), $this->pairs() );
		$this->assertEqualsCanonicalizing( array( $t1, $t2 ), $result['targets'] );
		// Cap already met by A's row: U's old row is deleted and nothing new is stored.
		$cap = 2;
		Links::replace( $a, array( '/t1/' ) );
		$cap    = 1;
		$result = Links::replace( $u, array( '/t2/' ) );
		$this->assertSame( 1, $result['out_internal'] );
		$this->assertSame( array( array( $a, $t1 ) ), $this->pairs() );
		$this->assertSame( array( $t1 ), $result['targets'] );
	}

	/**
	 * The (source, target) pairs in the links table, in order.
	 *
	 * @return list<array{0:int,1:int}>
	 */
	private function pairs(): array {
		return array_map(
			fn( $row ) => array( (int) $row['source_id'], (int) $row['target_id'] ),
			$this->rows()
		);
	}

	public function test_memo(): void {
		$this->page( 'Target' );
		$calls = 0;
		add_filter(
			'url_to_postid',
			function () use ( &$calls ) {
				++$calls;
				return 0;
			}
		);
		Links::resolve( '/target/', 0 );
		Links::resolve( '/target/', 0 );
		$this->assertSame( 1, $calls );
		Links::reset_memo();
		Links::resolve( '/target/', 0 );
		$this->assertSame( 2, $calls );
	}

	public function tear_down() {
		foreach ( array( 'book', 'manual', 'hidden' ) as $type ) {
			unregister_post_type( $type );
		}
		parent::tear_down();
	}

	public function viewable_type_cases(): array {
		$rows = array();
		foreach ( array( '/%postname%/', '/%year%/%monthnum%/%postname%/' ) as $structure ) {
			foreach ( array( 'post', 'page', 'child_page', 'book', 'manual_child', 'query_var_only', 'fragment_and_query' ) as $kind ) {
				$rows[ $kind . ' ' . $structure ] = array( $structure, $kind );
			}
		}
		return $rows;
	}

	/**
	 * SPEC §15 4 (post types): each kind of viewable post resolves from its own permalink.
	 *
	 * @dataProvider viewable_type_cases
	 * @param string $structure The permalink structure.
	 * @param string $kind      Which kind of post, see create_viewable_case().
	 */
	public function test_resolve_every_kind_of_viewable_type( string $structure, string $kind ): void {
		register_post_type(
			'book',
			array(
				'public'  => true,
				'rewrite' => array( 'slug' => 'books' ),
			)
		);
		register_post_type(
			'manual',
			array(
				'public'       => true,
				'hierarchical' => true,
			)
		);
		register_post_type(
			'hidden',
			array(
				'public'    => true,
				'rewrite'   => false,
				'query_var' => true,
			)
		);
		$this->set_permalink_structure( $structure );

		$id   = $this->create_viewable_case( $kind );
		$href = get_permalink( $id );
		if ( 'fragment_and_query' === $kind ) {
			$href .= '?utm=1#top';
		}
		Links::reset_memo();

		$this->assertSame( $id, Links::resolve( $href, 0 ), $kind . ' ' . $href );
	}

	/**
	 * The tracked post for one case: its type, its parent where the case has one.
	 *
	 * @param string $kind Which kind of post.
	 * @return int The target post ID.
	 */
	private function create_viewable_case( string $kind ): int {
		$types  = array(
			'post'               => 'post',
			'page'               => 'page',
			'child_page'         => 'page',
			'book'               => 'book',
			'manual_child'       => 'manual',
			'query_var_only'     => 'hidden',
			'fragment_and_query' => 'post',
		);
		$parent = 0;
		if ( in_array( $kind, array( 'child_page', 'manual_child' ), true ) ) {
			$parent = self::factory()->post->create(
				array(
					'post_type'   => $types[ $kind ],
					'post_title'  => 'Parent ' . $kind,
					'post_status' => 'publish',
				)
			);
			$this->track( $parent );
		}
		$id = self::factory()->post->create(
			array(
				'post_type'   => $types[ $kind ],
				'post_title'  => 'Target ' . $kind,
				'post_status' => 'publish',
				'post_parent' => $parent,
			)
		);
		$this->track( $id );
		return $id;
	}

	private function in_links( int $id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT in_links FROM ' . Lifecycle::table( 'posts' ) . ' WHERE post_id = %d', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}
}

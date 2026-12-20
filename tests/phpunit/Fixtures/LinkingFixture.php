<?php
/**
 * The linking fixture: the fixed posts A to I of SPEC §12, shared by PHPUnit and the Playwright specs.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Fixtures;

use RuntimeException;
use WP_User;

/**
 * Creates posts A to I and the primary menu. Idempotent: it removes its own posts first.
 */
final class LinkingFixture {

	const PERMALINK_STRUCTURE = '/%postname%/';
	const FIRST_DATE          = '2026-01-01 10:00:00';
	const MENU_NAME           = 'Primary';

	/**
	 * Creates the fixture and returns the post ids keyed A to I.
	 *
	 * @return array<string, int>
	 */
	public static function create(): array {
		update_option( 'permalink_structure', self::PERMALINK_STRUCTURE );
		flush_rewrite_rules();
		self::remove_existing();
		$ids = self::insert_posts();
		self::set_content( $ids );
		self::set_dates( $ids );
		self::create_menu( $ids['D'] );
		return $ids;
	}

	/**
	 * Deletes posts with the fixture's titles and the Primary menu, so a second run starts clean.
	 */
	private static function remove_existing(): void {
		global $wpdb;
		foreach ( self::specs() as $spec ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('post','page') AND post_title = %s", $spec['title'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			foreach ( $ids as $id ) {
				wp_delete_post( (int) $id, true );
			}
		}
		$menu = wp_get_nav_menu_object( self::MENU_NAME );
		if ( $menu ) {
			wp_delete_nav_menu( $menu->term_id );
		}
	}

	/**
	 * Inserts the nine posts with empty content, so every id exists before any link is written.
	 *
	 * @return array<string, int>
	 * @throws RuntimeException When a post cannot be created.
	 */
	private static function insert_posts(): array {
		$author = self::author();
		$ids    = array();
		foreach ( self::specs() as $key => $spec ) {
			$id = wp_insert_post(
				array(
					'post_type'     => $spec['type'],
					'post_status'   => $spec['status'],
					'post_title'    => $spec['title'],
					'post_author'   => $author,
					'post_password' => $spec['password'],
					'post_content'  => '',
				)
			);
			if ( ! $id || is_wp_error( $id ) ) {
				throw new RuntimeException( 'Could not create a fixture post.' );
			}
			$ids[ $key ] = (int) $id;
			foreach ( $spec['meta'] as $meta_key => $value ) {
				add_post_meta( $id, $meta_key, $value, true );
			}
		}
		return $ids;
	}

	/**
	 * Writes each post's content once the permalinks are known. Direct writes keep the markup exact.
	 *
	 * @param array<string, int> $ids Post ids keyed A to I.
	 */
	private static function set_content( array $ids ): void {
		global $wpdb;
		$links = array();
		foreach ( $ids as $key => $id ) {
			$links[ '{' . $key . '}' ] = get_permalink( $id );
		}
		foreach ( self::specs() as $key => $spec ) {
			$wpdb->update( $wpdb->posts, array( 'post_content' => strtr( $spec['content'], $links ) ), array( 'ID' => $ids[ $key ] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			clean_post_cache( $ids[ $key ] );
		}
	}

	/**
	 * Gives A to I one day each, so "most recently modified" has one order. WordPress sets the modified
	 * date on every save, so this runs after the last one.
	 *
	 * @param array<string, int> $ids Post ids keyed A to I.
	 */
	private static function set_dates( array $ids ): void {
		global $wpdb;
		$first = strtotime( self::FIRST_DATE . ' UTC' );
		$index = 0;
		foreach ( $ids as $id ) {
			$date = gmdate( 'Y-m-d H:i:s', $first + $index * DAY_IN_SECONDS );
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->posts,
				array(
					'post_date'         => $date,
					'post_date_gmt'     => $date,
					'post_modified'     => $date,
					'post_modified_gmt' => $date,
				),
				array( 'ID' => $id )
			);
			clean_post_cache( $id );
			++$index;
		}
	}

	/**
	 * Creates the Primary menu with one item, D, and assigns it to the primary location.
	 *
	 * @param int $page_id The id of post D.
	 * @throws RuntimeException When the menu cannot be created.
	 */
	private static function create_menu( int $page_id ): void {
		$menu_id = wp_create_nav_menu( self::MENU_NAME );
		if ( is_wp_error( $menu_id ) ) {
			throw new RuntimeException( 'Could not create the Primary menu.' );
		}
		wp_update_nav_menu_item(
			$menu_id,
			0,
			array(
				'menu-item-type'      => 'post_type',
				'menu-item-object'    => 'page',
				'menu-item-object-id' => $page_id,
				'menu-item-status'    => 'publish',
			)
		);
		$locations            = get_theme_mod( 'nav_menu_locations', array() );
		$locations['primary'] = $menu_id;
		set_theme_mod( 'nav_menu_locations', $locations );
	}

	/**
	 * The first administrator, who authors every fixture post. Creates one when the site has none.
	 *
	 * @return int
	 * @throws RuntimeException When no administrator exists and none can be created.
	 */
	private static function author(): int {
		$admins = get_users(
			array(
				'role'    => 'administrator',
				'number'  => 1,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'fields'  => 'ID',
			)
		);
		if ( $admins ) {
			return (int) $admins[0];
		}
		$id = wp_insert_user(
			array(
				'user_login' => 'linking_fixture_admin',
				'user_pass'  => wp_generate_password(),
				'user_email' => 'linking-fixture@example.org',
			)
		);
		if ( is_wp_error( $id ) ) {
			throw new RuntimeException( 'Could not create an administrator for the fixture.' );
		}
		( new WP_User( $id ) )->set_role( 'administrator' );
		return (int) $id;
	}

	/**
	 * The nine posts of SPEC §12. Content holds {A} to {I} where a permalink goes.
	 *
	 * @return array<string, array{type: string, status: string, title: string, password: string, content: string, meta: array<string, mixed>}>
	 */
	private static function specs(): array {
		return array(
			'A' => self::spec( 'post', 'publish', 'Rose Pruning Guide', self::p( 'Read the <a href="{D}">delivery terms</a> before ordering.' ), array( '_perflinking_keywords' => array( 'pruning roses' ) ) ),
			'B' => self::spec( 'post', 'publish', 'How to Choose the Best Secateurs for Your Garden', self::p( 'Start with our <a href="{A}">guide</a>, then read the <a href="{A}">guide again</a>.' ) ),
			'C' => self::spec( 'post', 'publish', 'Composting', self::heading( 'Turning the heap weekly' ) . self::p( 'Mix green and brown waste.' ), array( '_yoast_wpseo_focuskw' => 'compost heap' ) ),
			'D' => self::spec( 'page', 'publish', 'Shipping Policy', self::p( 'Orders leave within three days.' ) ),
			'E' => self::spec( 'post', 'publish', 'Spring Garden Jobs', self::content_e() ),
			'F' => self::spec( 'post', 'publish', 'Winter Garden Jobs', self::p( 'Rose pruning guide and compost heap notes.' ), array( '_perflinking_left_out' => '1' ) ),
			'G' => self::spec( 'post', 'publish', 'Tool Care', self::p( 'Keep secateurs sharp.' ) ),
			'H' => self::spec( 'post', 'draft', 'Pruning Roses in Autumn', self::p( 'Cut back in October.' ) ),
			'I' => self::spec( 'post', 'publish', "Members' Rose Notes", self::p( 'See <a href="{C}">composting</a>.' ), array(), 'rose' ),
		);
	}

	/**
	 * Builds one spec row.
	 *
	 * @param string               $type     Post type.
	 * @param string               $status   Post status.
	 * @param string               $title    Post title.
	 * @param string               $content  Block markup, with {A} to {I} placeholders.
	 * @param array<string, mixed> $meta    Post meta to add.
	 * @param string               $password Post password, empty when none.
	 * @return array{type: string, status: string, title: string, password: string, content: string, meta: array<string, mixed>}
	 */
	private static function spec( string $type, string $status, string $title, string $content, array $meta = array(), string $password = '' ): array {
		return array(
			'type'     => $type,
			'status'   => $status,
			'title'    => $title,
			'content'  => $content,
			'meta'     => $meta,
			'password' => $password,
		);
	}

	/**
	 * Paragraph block.
	 *
	 * @param string $html Inner HTML of the paragraph.
	 */
	private static function p( string $html ): string {
		return '<!-- wp:paragraph --><p>' . $html . '</p><!-- /wp:paragraph -->';
	}

	/**
	 * Heading block (h2).
	 *
	 * @param string $text Heading text.
	 */
	private static function heading( string $text ): string {
		return '<!-- wp:heading --><h2 class="wp-block-heading">' . $text . '</h2><!-- /wp:heading -->';
	}

	/**
	 * Content of post E: three paragraphs, an h2 and a code block.
	 */
	private static function content_e(): string {
		return self::p( 'Good pruning of roses starts with sharp tools.' )
			. self::p( 'Before you choose the best secateurs, read our shipping policy.' )
			. self::p( 'A compost heap helps, and <a href="https://example.org/">the RHS</a> agrees.' )
			. self::heading( 'Rose pruning guide for beginners' )
			. '<!-- wp:code --><pre class="wp-block-code"><code>compost heap</code></pre><!-- /wp:code -->';
	}
}

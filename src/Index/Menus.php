<?php
/**
 * Which posts are in a menu.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Index;

use Performant\InternalLinking\Lifecycle;

/**
 * SPEC §8 F1 "In a menu". Classic menus and the first 100 navigation posts; Page List blocks,
 * widgets, templates and patterns are not read. Clearing menus_dirty is the caller's job.
 */
final class Menus {

	const NAVIGATION_LIMIT = 100;

	/**
	 * Recompute in_menu on every row.
	 */
	public static function recompute(): void {
		global $wpdb;
		$table = Lifecycle::table( 'posts' );
		$wpdb->query( "UPDATE {$table} SET in_menu = 0 WHERE in_menu <> 0" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		self::throw_on_error();

		$ids = array_unique( array_merge( self::classic_ids(), self::block_ids() ) );
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$list = implode( ',', array_map( 'intval', $chunk ) );
			$wpdb->query( "UPDATE {$table} SET in_menu = 1 WHERE post_id IN ({$list})" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			self::throw_on_error();
		}
	}

	/**
	 * Targets of published classic menu items that point at a post.
	 *
	 * @return list<int>
	 */
	private static function classic_ids(): array {
		global $wpdb;
		$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT DISTINCT o.meta_value FROM {$wpdb->posts} i
			JOIN {$wpdb->postmeta} o ON o.post_id = i.ID AND o.meta_key = '_menu_item_object_id'
			JOIN {$wpdb->postmeta} t ON t.post_id = i.ID AND t.meta_key = '_menu_item_type' AND t.meta_value = 'post_type'
			WHERE i.post_type = 'nav_menu_item' AND i.post_status = 'publish'" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		return array_values( array_filter( array_map( 'intval', (array) $rows ) ) );
	}

	/**
	 * Post IDs linked by navigation-link blocks in the first published navigation posts.
	 *
	 * @return list<int>
	 */
	private static function block_ids(): array {
		global $wpdb;
		$contents = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE post_type = 'wp_navigation' AND post_status = 'publish' ORDER BY ID ASC LIMIT %d", self::NAVIGATION_LIMIT )
		);
		$ids      = array();
		foreach ( (array) $contents as $content ) {
			self::collect( parse_blocks( (string) $content ), $ids );
		}
		return array_values( $ids );
	}

	/**
	 * Gather post IDs from navigation-link blocks, recursively.
	 *
	 * @param array<int|string,array<string,mixed>> $blocks Parsed blocks.
	 * @param int[]                                 $ids IDs found, by reference.
	 */
	private static function collect( array $blocks, array &$ids ): void {
		foreach ( $blocks as $block ) {
			$attrs = (array) ( $block['attrs'] ?? array() );
			if ( 'core/navigation-link' === ( $block['blockName'] ?? '' ) && 'post-type' === ( $attrs['kind'] ?? '' ) && ! empty( $attrs['id'] ) ) {
				$ids[] = (int) $attrs['id'];
			}
			self::collect( (array) ( $block['innerBlocks'] ?? array() ), $ids );
		}
	}

	/**
	 * Surface a database error to the job runner.
	 *
	 * @throws \RuntimeException With the database's message.
	 */
	private static function throw_on_error(): void {
		global $wpdb;
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}
}

<?php
/**
 * The record of links the plugin added (SPEC §8 F5, §14 changes table).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Content;

use Performant\InternalLinking\Lifecycle;

/**
 * One row per inserted link, kept so Undo can remove exactly that link. The table keeps 2,000 rows.
 */
final class Changes {

	const CAP   = 2000;
	const KINDS = array( 'added', 'removed' );

	/**
	 * Records an inserted or removed link.
	 *
	 * @param int         $source_id The post that was changed.
	 * @param int         $target_id The post linked to.
	 * @param string      $anchor    The linked text.
	 * @param string      $url       The href as written in the content.
	 * @param string      $kind      'added' (an insert) or 'removed' (a "Remove link").
	 * @param string|null $open_tag  For 'removed': the exact bytes of the removed opening tag.
	 * @param int|null    $pos       For 'removed': the byte offset where the link's words start after the removal.
	 * @return int The change's id, 0 when it could not be stored.
	 * @throws \InvalidArgumentException When $kind is not one of KINDS.
	 */
	public static function add( int $source_id, int $target_id, string $anchor, string $url, string $kind = 'added', ?string $open_tag = null, ?int $pos = null ): int {
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			throw new \InvalidArgumentException( 'Unknown change kind.' );
		}
		global $wpdb;
		$table = Lifecycle::table( 'changes' );
		$ok    = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$table,
			array(
				'source_id' => $source_id,
				'target_id' => $target_id,
				'anchor'    => $anchor,
				'url'       => $url,
				'created'   => gmdate( 'Y-m-d H:i:s' ),
				'kind'      => $kind,
				'open_tag'  => $open_tag,
				'pos'       => $pos,
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d' )
		);
		if ( ! $ok ) {
			return 0;
		}
		$id = (int) $wpdb->insert_id;
		// Oldest first out; one cheap query that does nothing until the table is full.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d", $id - self::CAP ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $id;
	}

	/**
	 * One change.
	 *
	 * @param int $id The change's id.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		$table = Lifecycle::table( 'changes' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? $row : null;
	}

	/**
	 * Marks a change as undone now.
	 *
	 * @param int $id The change's id.
	 */
	public static function mark_undone( int $id ): void {
		global $wpdb;
		$wpdb->update( Lifecycle::table( 'changes' ), array( 'undone' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $id ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * A page of changes, newest first.
	 *
	 * @param int $page     Page number from 1.
	 * @param int $per_page Rows a page.
	 * @return list<array<string, mixed>>
	 */
	public static function page( int $page, int $per_page = 50 ): array {
		global $wpdb;
		$table  = Lifecycle::table( 'changes' );
		$per    = max( 1, $per_page );
		$offset = max( 0, $page - 1 ) * $per;
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY created DESC, id DESC LIMIT %d OFFSET %d", $per, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $rows ? $rows : array();
	}

	/**
	 * How many changes are stored.
	 */
	public static function total(): int {
		global $wpdb;
		$table = Lifecycle::table( 'changes' );
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}

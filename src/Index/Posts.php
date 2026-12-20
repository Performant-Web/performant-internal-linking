<?php
/**
 * The posts rows and the hooks that mark them.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Index;

use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Settings;
use Performant\InternalLinking\State;

/**
 * Which posts are tracked, the cap, and the save, delete and menu hooks (SPEC §8 F1, §10).
 * A save only marks a row: no content read, no HTTP request, nothing scheduled.
 */
final class Posts {

	const DEFAULT_CAP = 20000;

	/**
	 * Hook up.
	 */
	public static function init(): void {
		add_action( 'wp_after_insert_post', array( self::class, 'on_save' ), 10, 2 );
		add_action( 'deleted_post', array( self::class, 'on_delete' ) );
		add_action( 'wp_update_nav_menu', array( self::class, 'on_menu' ) );
		add_action( 'save_post_wp_navigation', array( self::class, 'on_menu' ) );
	}

	/**
	 * The content types that are tracked.
	 *
	 * @return list<string>
	 */
	public static function tracked_types(): array {
		$types = array();
		foreach ( get_post_types() as $type ) {
			if ( 'attachment' !== $type && is_post_type_viewable( $type ) ) {
				$types[] = $type;
			}
		}
		$types = array_values( array_diff( $types, Settings::get()['excluded_types'] ) );

		/**
		 * Filters the tracked content types, after the owner's setting.
		 *
		 * @param list<string> $types Post type names.
		 */
		$filtered = apply_filters( 'perflinking_post_types', $types );
		return array_values( array_filter( (array) $filtered, 'is_string' ) );
	}

	/**
	 * Whether a post is one we track: published, no password, tracked type.
	 *
	 * @param \WP_Post $post The post.
	 */
	public static function qualifies( \WP_Post $post ): bool {
		return 'publish' === $post->post_status
			&& '' === $post->post_password
			&& in_array( $post->post_type, self::tracked_types(), true );
	}

	/**
	 * The most rows with gone 0 we keep.
	 */
	public static function cap(): int {
		return max( 1, (int) apply_filters( 'perflinking_max_posts', self::DEFAULT_CAP ) );
	}

	/**
	 * Whether the first index run has finished; before that nothing here runs.
	 */
	private static function built(): bool {
		return '1' === (string) get_option( 'perflinking_built' );
	}

	/**
	 * A post was saved: mark its row. At most 4 queries of ours.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    The post.
	 */
	public static function on_save( $post_id, $post ): void {
		if ( ! self::built() ) {
			return;
		}
		$post_id = (int) $post_id;
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! is_post_type_viewable( $post->post_type ) ) {
			return;
		}
		if ( in_array( $post->post_type, Settings::get()['excluded_types'], true ) ) {
			return;
		}

		global $wpdb;
		$table = Lifecycle::table( 'posts' );
		$known = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( "SELECT (SELECT 1 FROM {$table} WHERE post_id = %d) AS has_row, (SELECT COUNT(*) FROM {$table} WHERE gone = 0) AS live", $post_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		if ( ! is_array( $known ) ) {
			return;
		}
		$has_row = null !== $known['has_row'];

		if ( ! self::qualifies( $post ) ) {
			if ( $has_row ) {
				self::mark_gone( $post_id );
			}
			return;
		}

		$row = array(
			'post_type' => $post->post_type,
			'modified'  => $post->post_modified_gmt,
			'queued'    => 1,
			'gone'      => 0,
			'left_out'  => get_post_meta( $post_id, '_perflinking_left_out', true ) ? 1 : 0,
		);
		if ( $has_row ) {
			$wpdb->update( $table, $row, array( 'post_id' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} elseif ( (int) $known['live'] < self::cap() ) {
			$new = array_merge( array( 'post_id' => $post_id ), $row, array( 'state' => 'new' ) );
			$wpdb->insert( $table, $new ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * A post was deleted for good: one write, no read.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function on_delete( $post_id ): void {
		if ( ! self::built() ) {
			return;
		}
		self::mark_gone( (int) $post_id );
	}

	/**
	 * A menu changed: the next index run re-reads the menus.
	 */
	public static function on_menu(): void {
		if ( self::built() ) {
			State::update( array( 'menus_dirty' => true ) );
		}
	}

	/**
	 * Set gone and queued on a row, if there is one.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function mark_gone( int $post_id ): void {
		global $wpdb;
		$table = Lifecycle::table( 'posts' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET gone = 1, queued = 1 WHERE post_id = %d", $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}

<?php
/**
 * The dismissal handlers of the Rest component (SPEC §8 F3, §9).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Rest;

use Performant\InternalLinking\Lifecycle;

/**
 * POST and DELETE /dismiss.
 */
final class Dismiss {

	/**
	 * Most dismissed targets kept per source (SPEC §8 F3).
	 */
	const DISMISSED_LIMIT = 200;

	/**
	 * POST /dismiss: the target is never suggested for the source again, and the stored result for that pair
	 * goes. The list keeps the newest 200; a target already in it stays where it is.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function dismiss( $request ) {
		global $wpdb;
		$source_id = max( 1, (int) $request['source_id'] );
		$target_id = max( 1, (int) $request['target_id'] );
		if ( ! get_post( $target_id ) ) {
			return new \WP_Error( 'perflinking_not_found', __( 'That post is not found.', 'performant-internal-linking' ), array( 'status' => 404 ) );
		}
		$list = self::dismissed_ids( $source_id );
		if ( ! in_array( $target_id, $list, true ) ) {
			$list[] = $target_id;
			$list   = array_slice( $list, -self::DISMISSED_LIMIT );
			update_post_meta( $source_id, '_perflinking_dismissed', $list );
		}
		$table = esc_sql( Lifecycle::table( 'suggestions' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE target_id = %d AND source_id = %d", $target_id, $source_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return new \WP_REST_Response( array( 'dismissed' => count( $list ) ), 200 );
	}

	/**
	 * DELETE /dismiss: the source's dismissed targets are restored.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response
	 */
	public static function clear_dismissed( $request ): \WP_REST_Response {
		delete_post_meta( max( 1, (int) $request['source_id'] ), '_perflinking_dismissed' );
		return new \WP_REST_Response( array( 'dismissed' => 0 ), 200 );
	}

	/**
	 * The dismissed target ids of a post, oldest first.
	 *
	 * @param int $post_id The source post.
	 * @return list<int>
	 */
	public static function dismissed_ids( int $post_id ): array {
		$stored = get_post_meta( $post_id, '_perflinking_dismissed', true );
		return is_array( $stored ) ? array_values( array_map( 'intval', $stored ) ) : array();
	}
}

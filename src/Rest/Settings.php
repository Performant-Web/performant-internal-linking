<?php
/**
 * The settings handlers of the Rest component (SPEC §8, §9).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Rest;

use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Settings as PluginSettings;

/**
 * POST /settings and POST /post-settings.
 */
final class Settings {

	/**
	 * POST /settings: the Settings tab and "Keep data". Only the arguments given change.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function save_settings( $request ) {
		$saved = PluginSettings::save( (array) $request->get_json_params() + (array) $request->get_body_params() );
		return is_wp_error( $saved ) ? $saved : new \WP_REST_Response( $saved, 200 );
	}

	/**
	 * POST /post-settings: the post's keywords and "Leave this post out". Only the arguments given change.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function post_settings( $request ) {
		global $wpdb;
		$post_id = max( 1, (int) $request['post_id'] );
		$has_kw  = $request->has_param( 'keywords' );
		$has_out = $request->has_param( 'left_out' );
		if ( ! $has_kw && ! $has_out ) {
			return new \WP_Error( 'perflinking_invalid', __( 'Nothing to save.', 'performant-internal-linking' ), array( 'status' => 400 ) );
		}
		$keywords = null;
		if ( $has_kw ) {
			$keywords = self::clean_keywords( (array) $request['keywords'] );
			if ( is_wp_error( $keywords ) ) {
				return $keywords;
			}
		}
		if ( null !== $keywords ) {
			if ( $keywords ) {
				update_post_meta( $post_id, '_perflinking_keywords', $keywords );
			} else {
				delete_post_meta( $post_id, '_perflinking_keywords' );
			}
		}
		if ( $has_out ) {
			if ( (bool) $request['left_out'] ) {
				update_post_meta( $post_id, '_perflinking_left_out', '1' );
			} else {
				delete_post_meta( $post_id, '_perflinking_left_out' );
			}
		}
		$left_out = '1' === (string) get_post_meta( $post_id, '_perflinking_left_out', true );
		$table    = Lifecycle::table( 'posts' );
		$updated  = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET left_out = %d, queued = 1 WHERE post_id = %d", $left_out ? 1 : 0, $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( false === $updated ) {
			return new \WP_Error( 'perflinking_error', __( 'The index could not be updated. Save again.', 'performant-internal-linking' ), array( 'status' => 500 ) );
		}
		$stored = get_post_meta( $post_id, '_perflinking_keywords', true );
		return new \WP_REST_Response(
			array(
				'keywords' => is_array( $stored ) ? array_values( $stored ) : array(),
				'left_out' => $left_out,
			),
			200
		);
	}

	/**
	 * Trim, drop empty and repeated keywords, then check the rules in order.
	 *
	 * @param array<mixed> $given The keywords as sent.
	 * @return list<string>|\WP_Error
	 */
	private static function clean_keywords( array $given ) {
		$seen = array();
		$list = array();
		foreach ( $given as $keyword ) {
			$keyword = trim( (string) $keyword );
			$folded  = mb_strtolower( $keyword );
			if ( '' === $keyword || isset( $seen[ $folded ] ) ) {
				continue;
			}
			$seen[ $folded ] = true;
			$list[]          = $keyword;
		}
		if ( count( $list ) > 10 ) {
			return self::invalid_keyword( __( '10 keywords at most', 'performant-internal-linking' ), '' );
		}
		foreach ( $list as $keyword ) {
			if ( mb_strlen( $keyword ) > 80 ) {
				return self::invalid_keyword( __( '80 characters at most', 'performant-internal-linking' ), $keyword );
			}
		}
		foreach ( $list as $keyword ) {
			$words = count( (array) preg_split( '/\s+/u', $keyword ) );
			if ( $words > 6 ) {
				return self::invalid_keyword( __( 'Use 1 to 6 words', 'performant-internal-linking' ), $keyword );
			}
		}
		return $list;
	}

	/**
	 * A 400 that names the field and the keyword.
	 *
	 * @param string $message The rule that was broken.
	 * @param string $keyword The keyword, or empty for the count.
	 */
	private static function invalid_keyword( string $message, string $keyword ): \WP_Error {
		return new \WP_Error(
			'perflinking_invalid',
			$message,
			array(
				'status'  => 400,
				'field'   => 'keywords',
				'keyword' => $keyword,
			)
		);
	}
}

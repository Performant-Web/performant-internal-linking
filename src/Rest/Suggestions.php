<?php
/**
 * The two /suggestions handlers of the Rest component (SPEC §8 F3, §9).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Rest;

use Performant\InternalLinking\Content\Inserter;
use Performant\InternalLinking\EventLog;
use Performant\InternalLinking\Index\Posts;
use Performant\InternalLinking\Jobs\IndexJob;
use Performant\InternalLinking\Jobs\Runner;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Rest;
use Performant\InternalLinking\Suggest\Ranker;

/**
 * POST and GET /suggestions. Nothing in a request is stored.
 */
final class Suggestions {

	/**
	 * Largest request body, in bytes (SPEC §13), and most blocks used (SPEC §8 F3).
	 */
	const MAX_BODY   = 2097152;
	const MAX_BLOCKS = 1000;

	/**
	 * Whether the blocks argument is a list of { id, content } strings.
	 *
	 * @param mixed $value The argument.
	 */
	public static function valid_blocks( $value ): bool {
		if ( ! is_array( $value ) || array_values( $value ) !== $value ) {
			return false;
		}
		foreach ( $value as $block ) {
			if ( ! is_array( $block ) || ! is_string( $block['id'] ?? null ) || ! is_string( $block['content'] ?? null ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * POST /suggestions: suggestions for the editor's blocks. Nothing in the request is stored.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function suggest_blocks( $request ) {
		$blocks = (array) $request['blocks'];
		$texts  = array();
		foreach ( array_slice( $blocks, 0, self::MAX_BLOCKS ) as $block ) {
			$texts[ $block['id'] ] = $block['content'];
		}
		$partial = (bool) $request['more'] || count( $blocks ) > self::MAX_BLOCKS;
		return self::suggestions( $request, $texts, $partial, true );
	}

	/**
	 * GET /suggestions: suggestions from the saved content, copy only.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function suggest_saved( $request ) {
		$post = get_post( (int) $request['post_id'] );
		return self::suggestions( $request, array( '' => $post ? $post->post_content : '' ), false, false );
	}

	/**
	 * The checks and the answer shared by both /suggestions routes.
	 *
	 * @param \WP_REST_Request     $request The request.
	 * @param array<string,string> $texts   Block id (or '') to HTML.
	 * @param bool                 $partial Whether the texts are only part of the post.
	 * @param bool                 $blocks  Whether the texts are the editor's blocks.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function suggestions( $request, array $texts, bool $partial, bool $blocks ) {
		global $wpdb;
		if ( strlen( (string) $request->get_body() ) > self::MAX_BODY ) {
			return new \WP_Error( 'perflinking_too_large', __( 'That is too much text to check at once.', 'performant-internal-linking' ), array( 'status' => 413 ) );
		}
		$post = get_post( (int) $request['post_id'] );
		if ( ! $post || ! in_array( $post->post_type, Posts::tracked_types(), true ) ) {
			return new \WP_Error( 'perflinking_not_found', __( 'That post is not tracked.', 'performant-internal-linking' ), array( 'status' => 404 ) );
		}
		$index = Runner::status( IndexJob::NAME );
		if ( '1' !== (string) get_option( 'perflinking_built' ) ) {
			$no_index = array(
				'status'   => 409,
				'building' => $index['running'],
			);
			return new \WP_Error( 'perflinking_no_index', __( "The link index hasn't been built yet.", 'performant-internal-linking' ), $no_index );
		}
		try {
			$result = ( new Ranker() )->suggest( $post, $texts );
		} catch ( \RuntimeException $e ) {
			EventLog::record( 'post_failed', 'Suggestions failed', array( $post->ID ) );
			return new \WP_Error( 'perflinking_error', $e->getMessage(), array( 'status' => 500 ) );
		}
		$result['partial'] = $result['partial'] || $partial;

		$insert = $blocks && Inserter::can_edit( $post );
		$table  = Lifecycle::table( 'posts' );
		$row    = $wpdb->get_row( $wpdb->prepare( "SELECT in_links, out_internal FROM {$table} WHERE post_id = %d AND gone = 0", $post->ID ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$result['suggestions'] = array_map(
			static function ( $item ) use ( $texts, $blocks, $insert ) {
				$key = (string) $item['key'];
				$out = array_diff_key( $item, array_flip( array( 'key', 'start', 'end' ) ) );
				if ( $blocks ) {
					$out['block_id'] = $key;
				}
				if ( $insert ) {
					$out['html'] = Inserter::wrap( (string) $texts[ $key ], (int) $item['start'], (int) $item['end'], (string) $item['url'] );
				}
				return $out;
			},
			$result['suggestions']
		);
		return new \WP_REST_Response(
			$result + array(
				'mode'         => $insert ? 'insert' : 'copy',
				'dismissed'    => count( Rest::dismissed_ids( $post->ID ) ),
				'in_links'     => $row ? (int) $row['in_links'] : null,
				'out_internal' => $row ? (int) $row['out_internal'] : null,
				'index'        => array(
					'running'  => $index['running'],
					'progress' => $index['progress'],
				),
			),
			200
		);
	}
}

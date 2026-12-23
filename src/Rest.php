<?php
/**
 * The REST routes (SPEC §9).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking;

use Performant\InternalLinking\Content\Changes;
use Performant\InternalLinking\Content\Inserter;
use Performant\InternalLinking\Index\Posts;
use Performant\InternalLinking\Jobs\IndexJob;
use Performant\InternalLinking\Jobs\Runner;
use Performant\InternalLinking\Jobs\ScanJob;
use Performant\InternalLinking\Suggest\InboundScan;
use Performant\InternalLinking\Suggest\Ranker;

/**
 * Index start, cancel and status. Every route needs the plugin capability (CORE C4); a missing or bad
 * nonce makes WordPress treat the request as logged out, so it gets 401.
 */
final class Rest {

	const NAMESPACE = 'performant-linking/v1';

	/**
	 * Most dismissed targets kept per source (SPEC §8 F3).
	 */
	const DISMISSED_LIMIT = 200;

	/**
	 * Largest request body for /suggestions, in bytes (SPEC §13), and most blocks used (SPEC §8 F3).
	 */
	const MAX_BODY   = 2097152;
	const MAX_BLOCKS = 1000;

	/**
	 * Hook the routes.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Register the routes.
	 */
	public static function routes(): void {
		$routes = array(
			'/index'       => array( 'POST', 'start_index' ),
			'/jobs/cancel' => array( 'POST', 'cancel' ),
			'/status'      => array( 'GET', 'status' ),
		);
		foreach ( $routes as $path => list( $method, $callback ) ) {
			register_rest_route(
				self::NAMESPACE,
				$path,
				array(
					'methods'             => $method,
					'callback'            => array( self::class, $callback ),
					'permission_callback' => array( self::class, 'can' ),
				)
			);
		}
		register_rest_route(
			self::NAMESPACE,
			'/scan',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'start_scan' ),
				'permission_callback' => array( self::class, 'can' ),
				'args'                => array( 'target_id' => self::id_arg() ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/dismiss',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'dismiss' ),
					'permission_callback' => array( self::class, 'can_edit_source' ),
					'args'                => array(
						'source_id' => self::id_arg(),
						'target_id' => self::id_arg(),
					),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( self::class, 'clear_dismissed' ),
					'permission_callback' => array( self::class, 'can_edit_source' ),
					'args'                => array(
						'source_id' => self::id_arg(),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/links',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'insert_link' ),
				'permission_callback' => array( self::class, 'can_insert' ),
				'args'                => array(
					'source_id' => self::id_arg(),
					'target_id' => self::id_arg(),
					'anchor'    => array(
						'required'          => true,
						'type'              => 'string',
						'validate_callback' => static function ( $value ) {
							return is_string( $value ) && strlen( $value ) >= 1 && strlen( $value ) <= 255;
						},
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/changes/(?P<id>\\d+)/undo',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'undo_change' ),
				'permission_callback' => array( self::class, 'can_undo' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/suggestions',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'suggest_blocks' ),
					'permission_callback' => array( self::class, 'can_edit_post' ),
					'args'                => array(
						'post_id' => self::id_arg(),
						'blocks'  => array(
							'required'          => true,
							'validate_callback' => array( self::class, 'valid_blocks' ),
						),
						'more'    => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				array(
					'methods'             => 'GET',
					'callback'            => array( self::class, 'suggest_saved' ),
					'permission_callback' => array( self::class, 'can_edit_post' ),
					'args'                => array( 'post_id' => self::id_arg() ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/settings',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'save_settings' ),
				'permission_callback' => array( self::class, 'can' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/post-settings',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'post_settings' ),
				'permission_callback' => array( self::class, 'can_edit_post' ),
				'args'                => array(
					'post_id'  => array(
						'required'          => true,
						'type'              => 'integer',
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
					),
					'keywords' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'left_out' => array( 'type' => 'boolean' ),
				),
			)
		);
	}

	/**
	 * Permission for the routes about one post: its editor. A post that is missing or not of a tracked type
	 * is a 404 for anyone who is logged in.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return bool|\WP_Error
	 */
	public static function can_edit_post( $request ) {
		return self::may_edit( (int) $request['post_id'] );
	}

	/**
	 * Permission for the dismissal routes: the editor of the source post.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return bool|\WP_Error
	 */
	public static function can_edit_source( $request ) {
		return self::may_edit( (int) $request['source_id'] );
	}

	/**
	 * Permission for POST /links (F5 check 1): our capability and edit_post for the source.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return bool
	 */
	public static function can_insert( $request ): bool {
		if ( ! self::can() ) {
			return false;
		}
		return current_user_can( 'edit_post', (int) $request['source_id'] );
	}

	/**
	 * Permission for POST /changes/<id>/undo: the change is loaded first, as only it names the source.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return bool|\WP_Error
	 */
	public static function can_undo( $request ) {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$change = Changes::get( (int) $request['id'] );
		if ( ! $change || ! get_post( (int) $change['source_id'] ) ) {
			return new \WP_Error( 'perflinking_not_found', __( 'That change does not exist.', 'performant-internal-linking' ), array( 'status' => 404 ) );
		}
		return self::can() && current_user_can( 'edit_post', (int) $change['source_id'] );
	}

	/**
	 * POST /changes/<id>/undo: removes the one link the change recorded.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function undo_change( $request ) {
		$result = Inserter::undo( (int) $request['id'] );
		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * POST /links: inserts one link into the source's content.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function insert_link( $request ) {
		$result = Inserter::insert( (int) $request['source_id'], (int) $request['target_id'], (string) $request['anchor'] );
		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 201 );
	}

	/**
	 * Logged out is 401, a missing or untracked post is 404, and otherwise the user's edit_post right.
	 *
	 * @param int $post_id The post.
	 * @return bool|\WP_Error
	 */
	private static function may_edit( int $post_id ) {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_type, Posts::tracked_types(), true ) ) {
			return new \WP_Error( 'perflinking_not_found', __( 'That post is not tracked.', 'performant-internal-linking' ), array( 'status' => 404 ) );
		}
		return current_user_can( 'edit_post', $post->ID );
	}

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
	private static function dismissed_ids( int $post_id ): array {
		$stored = get_post_meta( $post_id, '_perflinking_dismissed', true );
		return is_array( $stored ) ? array_values( array_map( 'intval', $stored ) ) : array();
	}

	/**
	 * A required positive integer id argument.
	 *
	 * @return array<string,mixed>
	 */
	private static function id_arg(): array {
		return array(
			'required'          => true,
			'type'              => 'integer',
			'minimum'           => 1,
			'sanitize_callback' => 'absint',
		);
	}

	/**
	 * POST /settings: the Settings tab and "Keep data". Only the arguments given change.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function save_settings( $request ) {
		$saved = Settings::save( (array) $request->get_json_params() + (array) $request->get_body_params() );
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
				'dismissed'    => count( self::dismissed_ids( $post->ID ) ),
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

	/**
	 * Permission check shared by every route.
	 */
	public static function can(): bool {
		return current_user_can( Plugin::capability() );
	}

	/**
	 * POST /index.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function start_index() {
		$started = IndexJob::start();
		if ( is_wp_error( $started ) ) {
			if ( 'perflinking_busy' === $started->get_error_code() ) {
				return new \WP_Error( 'perflinking_busy', __( 'An index run or a search is going. Try again when it has finished.', 'performant-internal-linking' ), array( 'status' => 409 ) );
			}
			return $started;
		}
		return new \WP_REST_Response( array( 'started' => true ), 202 );
	}

	/**
	 * POST /scan: start the search for the posts that could link to a target (SPEC §8 F5).
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function start_scan( $request ) {
		$started = InboundScan::start( (int) $request['target_id'] );
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		return new \WP_REST_Response( array( 'started' => true ), 202 );
	}

	/**
	 * POST /jobs/cancel.
	 */
	public static function cancel(): \WP_REST_Response {
		$cancelled = false;
		if ( Runner::is_running( IndexJob::NAME ) ) {
			IndexJob::cancel();
			$cancelled = true;
		} elseif ( Runner::is_running( 'scan' ) ) {
			Runner::cancel( 'scan' );
			$cancelled = true;
		}
		return new \WP_REST_Response( array( 'cancelled' => $cancelled ), 200 );
	}

	/**
	 * GET /status.
	 */
	public static function status(): \WP_REST_Response {
		$index = Runner::status( IndexJob::NAME );
		$scan  = Runner::status( ScanJob::NAME );
		return new \WP_REST_Response(
			array(
				'built'  => '1' === (string) get_option( 'perflinking_built' ),
				'header' => Status::header(),
				'index'  => array(
					'running'    => $index['running'],
					'progress'   => $index['progress'],
					'cancelled'  => $index['cancelled'],
					'last_error' => $index['last_error'],
				),
				'scan'   => array(
					'running'   => $scan['running'],
					'progress'  => $scan['progress'],
					'target_id' => (int) ( Jobs\Store::load( ScanJob::NAME )['state']['target_id'] ?? 0 ),
				),
			),
			200
		);
	}
}

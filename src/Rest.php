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
use Performant\InternalLinking\Rest\Dismiss;
use Performant\InternalLinking\Rest\Jobs;
use Performant\InternalLinking\Rest\Links;
use Performant\InternalLinking\Rest\Settings;
use Performant\InternalLinking\Rest\Suggestions;

/**
 * Index start, cancel and status. Every route needs the plugin capability (CORE C4); a missing or bad
 * nonce makes WordPress treat the request as logged out, so it gets 401.
 */
final class Rest {

	const NAMESPACE = 'performant-linking/v1';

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
					'callback'            => array( Jobs::class, $callback ),
					'permission_callback' => array( self::class, 'can' ),
				)
			);
		}
		register_rest_route(
			self::NAMESPACE,
			'/scan',
			array(
				'methods'             => 'POST',
				'callback'            => array( Jobs::class, 'start_scan' ),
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
					'callback'            => array( Dismiss::class, 'dismiss' ),
					'permission_callback' => array( self::class, 'can_edit_source' ),
					'args'                => array(
						'source_id' => self::id_arg(),
						'target_id' => self::id_arg(),
					),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( Dismiss::class, 'clear_dismissed' ),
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
			'/links/batch',
			array(
				'methods'             => 'POST',
				'callback'            => array( Links::class, 'insert_batch' ),
				'permission_callback' => array( self::class, 'can' ),
				'args'                => array(
					'target_id' => self::id_arg(),
					'lines'     => array(
						'required'          => true,
						'validate_callback' => array( Links::class, 'valid_lines' ),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/links/remove',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'remove_link' ),
				'permission_callback' => array( self::class, 'can_insert' ),
				'args'                => array(
					'source_id' => self::id_arg(),
					'target_id' => self::id_arg(),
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
					'callback'            => array( Suggestions::class, 'suggest_blocks' ),
					'permission_callback' => array( self::class, 'can_edit_post' ),
					'args'                => array(
						'post_id' => self::id_arg(),
						'blocks'  => array(
							'required'          => true,
							'validate_callback' => array( Suggestions::class, 'valid_blocks' ),
						),
						'more'    => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				array(
					'methods'             => 'GET',
					'callback'            => array( Suggestions::class, 'suggest_saved' ),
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
				'callback'            => array( Settings::class, 'save_settings' ),
				'permission_callback' => array( self::class, 'can' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/post-settings',
			array(
				'methods'             => 'POST',
				'callback'            => array( Settings::class, 'post_settings' ),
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
	 * POST /links/remove: unwraps one link from the source's content (SPEC §8 F5, Remove link). The index must
	 * exist first, as the rows that check the post are built by it.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function remove_link( $request ) {
		if ( '1' !== (string) get_option( 'perflinking_built' ) ) {
			return new \WP_Error( 'perflinking_no_index', __( 'Build the index first.', 'performant-internal-linking' ), array( 'status' => 409 ) );
		}
		$result = Inserter::remove( (int) $request['source_id'], (int) $request['target_id'] );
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
	 * Permission check shared by every route.
	 */
	public static function can(): bool {
		return current_user_can( Plugin::capability() );
	}
}

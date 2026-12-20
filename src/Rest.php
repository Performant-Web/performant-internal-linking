<?php
/**
 * The REST routes (SPEC §9).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking;

use Performant\InternalLinking\Jobs\IndexJob;
use Performant\InternalLinking\Jobs\Runner;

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
					'callback'            => array( self::class, $callback ),
					'permission_callback' => array( self::class, 'can' ),
				)
			);
		}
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
		$scan  = Runner::status( 'scan' );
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
					'running'  => $scan['running'],
					'progress' => $scan['progress'],
				),
			),
			200
		);
	}
}

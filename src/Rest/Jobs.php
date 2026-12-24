<?php
/**
 * The index and scan job handlers of the Rest component (SPEC §8, §9).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Rest;

use Performant\InternalLinking\Jobs\IndexJob;
use Performant\InternalLinking\Jobs\Runner;
use Performant\InternalLinking\Jobs\ScanJob;
use Performant\InternalLinking\Jobs\Store;
use Performant\InternalLinking\Status;
use Performant\InternalLinking\Suggest\InboundScan;

/**
 * POST /index, POST /scan, POST /jobs/cancel and GET /status.
 */
final class Jobs {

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
					'target_id' => (int) ( Store::load( ScanJob::NAME )['state']['target_id'] ?? 0 ),
				),
			),
			200
		);
	}
}

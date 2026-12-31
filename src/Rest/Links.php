<?php
/**
 * The batch insert handler of the Rest component (SPEC §7 v0.3, §9).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Rest;

use Performant\InternalLinking\Content\Inserter;

/**
 * POST /links/batch: up to 20 lines for one target, each inserted exactly as one POST /links.
 */
final class Links {

	const MAX_LINES = 20;

	/**
	 * Seconds after which no new line is started.
	 */
	const TIME_LIMIT = 20;

	/**
	 * Test seam: seconds added to the elapsed time, so a test can move the start back without sleeping.
	 *
	 * @var float
	 */
	public static $clock_skew = 0.0;

	/**
	 * Whether `lines` is 1 to 20 objects of a distinct source_id (an integer of 1 or more) and an anchor of
	 * 1 to 255 bytes.
	 *
	 * @param mixed $lines The value.
	 */
	public static function valid_lines( $lines ): bool {
		if ( ! is_array( $lines ) || array_values( $lines ) !== $lines || count( $lines ) < 1 || count( $lines ) > self::MAX_LINES ) {
			return false;
		}
		$seen = array();
		foreach ( $lines as $line ) {
			if ( ! is_array( $line ) || ! isset( $line['source_id'], $line['anchor'] ) ) {
				return false;
			}
			$id = $line['source_id'];
			if ( ! is_int( $id ) || $id < 1 || isset( $seen[ $id ] ) ) {
				return false;
			}
			$seen[ $id ] = true;
			if ( ! is_string( $line['anchor'] ) || strlen( $line['anchor'] ) < 1 || strlen( $line['anchor'] ) > 255 ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * POST /links/batch: one result per line, in order. A failing line does not stop the others.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response
	 */
	public static function insert_batch( $request ): \WP_REST_Response {
		$started   = microtime( true );
		$target_id = (int) $request['target_id'];
		$results   = array();
		foreach ( array_values( (array) $request['lines'] ) as $i => $line ) {
			$source_id = (int) $line['source_id'];
			if ( $i > 0 && ( microtime( true ) - $started ) + self::$clock_skew >= self::TIME_LIMIT ) {
				$results[] = array(
					'source_id' => $source_id,
					'status'    => 0,
					'code'      => 'perflinking_not_started',
				);
				continue;
			}
			$results[] = array( 'source_id' => $source_id ) + self::insert_line( $source_id, $target_id, (string) $line['anchor'] );
		}
		return new \WP_REST_Response( array( 'results' => $results ), 200 );
	}

	/**
	 * One line: the user's edit_post for the source, then the Inserter.
	 *
	 * @param int    $source_id The source.
	 * @param int    $target_id The target.
	 * @param string $anchor    The anchor text.
	 * @return array<string,mixed>
	 */
	private static function insert_line( int $source_id, int $target_id, string $anchor ): array {
		if ( ! current_user_can( 'edit_post', $source_id ) ) {
			return array(
				'status' => 403,
				'code'   => 'rest_forbidden',
			);
		}
		$result = Inserter::insert( $source_id, $target_id, $anchor );
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			return array(
				'status'  => is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500,
				'code'    => $result->get_error_code(),
				'message' => $result->get_error_message(),
			);
		}
		return array( 'status' => 201 ) + $result;
	}
}

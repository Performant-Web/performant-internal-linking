<?php
/**
 * Counts the database queries "of ours" while a callable runs (SPEC §10, "What counts as a query of ours").
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Fixtures;

/**
 * A query is ours when its call stack has a frame in the plugin's src/ and none inside the
 * WordPress functions SPEC §10 leaves out for an insert or an undo.
 */
final class OurQueries {

	const EXCLUDED = array( 'wp_update_post', 'wp_insert_post', 'wp_save_post_revision', '_wp_put_post_revision' );

	/**
	 * Runs the callable and returns its result with the count of our queries.
	 *
	 * @param callable $run What to measure.
	 * @return array{0: mixed, 1: int} The callable's result and the count.
	 */
	public static function measure( callable $run ): array {
		$count  = 0;
		$filter = static function ( $sql ) use ( &$count ) {
			if ( self::is_ours( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) ) ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
				++$count;
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		try {
			$result = $run();
		} finally {
			remove_filter( 'query', $filter );
		}
		return array( $result, $count );
	}

	/**
	 * Whether a call stack makes its query ours.
	 *
	 * @param array<int,array<string,mixed>> $frames The stack.
	 * @return bool
	 */
	public static function is_ours( array $frames ): bool {
		$src  = PERFLINKING_DIR . '/src/';
		$ours = false;
		foreach ( $frames as $frame ) {
			if ( isset( $frame['function'] ) && in_array( $frame['function'], self::EXCLUDED, true ) ) {
				return false;
			}
			if ( isset( $frame['file'] ) && 0 === strpos( $frame['file'], $src ) ) {
				$ours = true;
			}
		}
		return $ours;
	}
}

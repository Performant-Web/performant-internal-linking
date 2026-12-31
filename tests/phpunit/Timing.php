<?php
/**
 * Server-time budgets for the nightly run (SPEC §10).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Times a call and asserts its median under a budget. Only the nightly run (bin/check --full
 * sets PERFLINKING_TIMING=1) judges time; elsewhere the time part is skipped, never failed.
 */
final class Timing {

	public const SKIP_REASON = 'server time is judged nightly (SPEC §10)';

	/**
	 * Whether this run judges server time.
	 */
	public static function judged(): bool {
		return '1' === getenv( 'PERFLINKING_TIMING' );
	}

	/**
	 * Median of timed calls, after one warm-up call, in milliseconds.
	 *
	 * @param callable $call Call to time.
	 * @param int      $runs Timed calls.
	 * @return array{0: float, 1: float[]} The median and every time.
	 */
	public static function median_ms( callable $call, int $runs = 5 ): array {
		$call();
		$times = array();
		for ( $i = 0; $i < $runs; $i++ ) {
			$start = hrtime( true );
			$call();
			$times[] = ( hrtime( true ) - $start ) / 1e6;
		}
		sort( $times );
		return array( $times[ intdiv( $runs, 2 ) ], $times );
	}

	/**
	 * Asserts the median of $call under $budget_ms, or marks the test skipped when time is not judged.
	 *
	 * Call it last in a test: a skip ends the test, so the query and row assertions run first.
	 *
	 * @param TestCase $test      The test.
	 * @param callable $call      Call to time.
	 * @param float    $budget_ms Budget in milliseconds.
	 * @param string   $label     What is timed, for the failure message.
	 */
	public static function assert_median_under( TestCase $test, callable $call, float $budget_ms, string $label ): void {
		if ( ! self::judged() ) {
			$test->markTestSkipped( self::SKIP_REASON );
		}
		list( $median, $times ) = self::median_ms( $call );

		$all = implode( ', ', array_map( fn( $t ) => number_format( $t, 1 ), $times ) );
		// STDERR, not STDOUT: phpunit.xml.dist is strict about output during tests. Not a file write.
		fwrite( STDERR, sprintf( "perflinking timing: %s: median %.1f ms over 5 runs (%s ms); budget %s ms\n", $label, $median, $all, $budget_ms ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		$test->assertLessThan(
			$budget_ms,
			$median,
			sprintf( '%s: median %.1f ms over 5 runs (%s ms); budget %s ms', $label, $median, $all, $budget_ms )
		);
	}
}

<?php
/**
 * The search job (SPEC §8 F5 "Search").
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Jobs;

use Performant\InternalLinking\Suggest\InboundScan;

/**
 * Registers the job named `scan` on the runner; each batch is InboundScan::step().
 */
final class ScanJob {

	const NAME       = 'scan';
	const TIME_LIMIT = 20;

	/**
	 * Register the job (adds a hook only).
	 */
	public static function register(): void {
		Runner::register(
			self::NAME,
			array(
				'callback'   => array( InboundScan::class, 'step' ),
				'time_limit' => self::TIME_LIMIT,
			)
		);
	}
}

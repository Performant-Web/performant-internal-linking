<?php
/**
 * A job's stored record (CORE C5, SPEC §9).
 *
 * @package Performant\InternalLinking\Jobs
 */

namespace Performant\InternalLinking\Jobs;

/**
 * Reads and writes the `perflinking_job_<name>` option. Helper of the Jobs component.
 */
final class Store {

	/**
	 * A job's stored record, with defaults.
	 *
	 * @param string $name Job name.
	 * @return array<string,mixed>
	 */
	public static function load( string $name ): array {
		$stored = get_option( Runner::PREFIX . $name, array() );
		return array_merge(
			array(
				'state'            => array(),
				'progress'         => array(
					'done'  => 0,
					'total' => 0,
				),
				'running'          => false,
				'started'          => 0,
				'finished'         => 0,
				'last_error'       => '',
				'cancelled'        => false,
				'cancel_requested' => false,
				'lock'             => 0,
				'failures'         => 0,
			),
			is_array( $stored ) ? $stored : array()
		);
	}

	/**
	 * Change some fields of the stored record, leaving the rest (so a cancel made meanwhile survives).
	 *
	 * @param string              $name    Job name.
	 * @param array<string,mixed> $changes Fields to set.
	 */
	public static function save( string $name, array $changes ): void {
		update_option( Runner::PREFIX . $name, array_merge( self::load( $name ), $changes ), false );
	}
}

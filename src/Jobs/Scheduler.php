<?php
/**
 * The scheduling backend of the job runner (CORE C5, SPEC §9).
 *
 * @package Performant\InternalLinking\Jobs
 */

namespace Performant\InternalLinking\Jobs;

/**
 * Action Scheduler when it is loaded, WP-Cron otherwise. Helper of the Jobs component.
 */
final class Scheduler {

	const FIVE_MIN = 'perflinking_5min';

	/**
	 * Intervals (seconds) of recurring jobs registered in this request, for the cron schedule list.
	 *
	 * @var array<int,int>
	 */
	private static array $intervals = array( 300 );

	/**
	 * Hook the cron schedule. Called on boot.
	 */
	public static function init(): void {
		add_filter( 'cron_schedules', array( self::class, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected
	}

	/**
	 * Add our recurring schedules to WP-Cron's list.
	 *
	 * @param array<string,array{interval:int,display:string}> $schedules Existing schedules.
	 * @return array<string,array{interval:int,display:string}>
	 */
	public static function cron_schedules( $schedules ) {
		foreach ( self::$intervals as $seconds ) {
			$schedules[ self::schedule_name( $seconds ) ] = array(
				'interval' => $seconds,
				/* translators: %d: seconds */
				'display'  => sprintf( __( 'Every %d seconds', 'performant-internal-linking' ), $seconds ),
			);
		}
		return $schedules;
	}

	/**
	 * Which scheduler is in use: `action-scheduler` or `wp-cron`.
	 */
	public static function backend(): string {
		return function_exists( 'as_schedule_single_action' ) ? 'action-scheduler' : 'wp-cron';
	}

	/**
	 * Schedule one event for a hook, replacing any other pending one.
	 *
	 * @param string $hook Hook.
	 * @param int    $when Unix time.
	 */
	public static function schedule( string $hook, int $when ): void {
		self::unschedule( $hook );
		if ( 'action-scheduler' === self::backend() ) {
			as_schedule_single_action( $when, $hook, array(), Runner::GROUP );
		} else {
			wp_schedule_single_event( $when, $hook );
		}
	}

	/**
	 * Schedule a recurring event, once.
	 *
	 * @param string $hook     Hook.
	 * @param int    $interval Seconds between runs.
	 */
	public static function recurring( string $hook, int $interval ): void {
		if ( ! in_array( $interval, self::$intervals, true ) ) {
			self::$intervals[] = $interval;
		}
		if ( 'action-scheduler' === self::backend() ) {
			if ( ! as_has_scheduled_action( $hook, array(), Runner::GROUP ) ) {
				as_schedule_recurring_action( time(), $interval, $hook, array(), Runner::GROUP );
			}
		} elseif ( ! wp_next_scheduled( $hook ) ) {
			wp_schedule_event( time(), self::schedule_name( $interval ), $hook );
		}
	}

	/**
	 * Remove a hook's pending events.
	 *
	 * @param string $hook Hook.
	 */
	public static function unschedule( string $hook ): void {
		if ( 'action-scheduler' === self::backend() ) {
			as_unschedule_all_actions( $hook, array(), Runner::GROUP );
		}
		wp_clear_scheduled_hook( $hook );
	}

	/**
	 * Unschedule every job event and mark running jobs stopped. Options stay (SPEC §14).
	 */
	public static function deactivate(): void {
		global $wpdb;
		$like  = $wpdb->esc_like( Runner::PREFIX ) . '%';
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( (array) _get_cron_array() as $events ) {
			$names = array_merge( $names, array_filter( array_keys( (array) $events ), static fn( $h ) => str_starts_with( (string) $h, Runner::PREFIX ) ) );
		}
		foreach ( array_unique( $names ) as $hook ) {
			self::unschedule( $hook );
			$name = substr( $hook, strlen( Runner::PREFIX ) );
			if ( Store::load( $name )['running'] ) {
				Store::save(
					$name,
					array(
						'running'  => false,
						'finished' => time(),
						'lock'     => 0,
					)
				);
			}
		}
		if ( 'action-scheduler' === self::backend() ) {
			as_unschedule_all_actions( '', array(), Runner::GROUP );
		}
	}

	/**
	 * The WP-Cron schedule name for an interval.
	 *
	 * @param int $seconds Interval.
	 */
	private static function schedule_name( int $seconds ): string {
		return 300 === $seconds ? self::FIVE_MIN : 'perflinking_' . $seconds . 's';
	}
}

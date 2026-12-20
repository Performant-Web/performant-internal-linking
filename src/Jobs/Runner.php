<?php
/**
 * The job runner: batched, resumable, time-limited jobs (CORE C5, SPEC §9).
 *
 * @package Performant\InternalLinking\Jobs
 */

namespace Performant\InternalLinking\Jobs;

use Performant\InternalLinking\EventLog;
use Throwable;

/**
 * Knows nothing about links. A job is a callback that gets its saved state and a deadline, does a bit of work
 * and returns the new state. Each batch is one scheduled event on the hook `perflinking_job_<name>`, on
 * Action Scheduler when it is loaded and on WP-Cron otherwise. Registering a job only adds a hook: no query
 * and no scheduling on a page load (SPEC §10).
 */
final class Runner {

	const PREFIX       = 'perflinking_job_';
	const GROUP        = 'performant-internal-linking';
	const FIVE_MIN     = 'perflinking_5min';
	const MAX_FAILURES = 3;
	const LOCK_GRACE   = 60;

	/**
	 * Registered jobs: name => array{callback:callable,time_limit:int}.
	 *
	 * @var array<string,array{callback:callable,time_limit:int}>
	 */
	private static array $jobs = array();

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
	 * Register a job. `callback( array $state, float $deadline )` returns
	 * `[ 'state' => array, 'done' => bool, 'progress' => [ 'done' => int, 'total' => int ] ]`.
	 *
	 * @param string              $name Job name.
	 * @param array<string,mixed> $args `callback` and `time_limit` (seconds, default 20).
	 */
	public static function register( string $name, array $args ): void {
		self::$jobs[ $name ] = array(
			'callback'   => $args['callback'],
			'time_limit' => isset( $args['time_limit'] ) ? max( 0, (int) $args['time_limit'] ) : 20,
		);
		add_action( self::PREFIX . $name, static fn() => self::run_batch( $name ) );
	}

	/**
	 * Start a job. False when it isn't registered or is already running.
	 *
	 * @param string              $name  Job name.
	 * @param array<string,mixed> $state Starting state.
	 */
	public static function start( string $name, array $state = array() ): bool {
		if ( ! isset( self::$jobs[ $name ] ) || self::is_running( $name ) ) {
			return false;
		}
		update_option(
			self::PREFIX . $name,
			array(
				'state'            => $state,
				'progress'         => array(
					'done'  => 0,
					'total' => 0,
				),
				'running'          => true,
				'started'          => time(),
				'finished'         => 0,
				'last_error'       => '',
				'cancelled'        => false,
				'cancel_requested' => false,
				'lock'             => 0,
				'failures'         => 0,
			),
			false
		);
		self::schedule( self::PREFIX . $name, time() );
		return true;
	}

	/**
	 * A job's status.
	 *
	 * @param string $name Job name.
	 * @return array{running:bool,progress:array{done:int,total:int},started:int,finished:int,last_error:string,cancelled:bool}
	 */
	public static function status( string $name ): array {
		$job = self::load( $name );
		return array(
			'running'    => (bool) $job['running'],
			'progress'   => $job['progress'],
			'started'    => (int) $job['started'],
			'finished'   => (int) $job['finished'],
			'last_error' => (string) $job['last_error'],
			'cancelled'  => (bool) $job['cancelled'],
		);
	}

	/**
	 * Whether a job is running.
	 *
	 * @param string $name Job name.
	 */
	public static function is_running( string $name ): bool {
		return (bool) self::load( $name )['running'];
	}

	/**
	 * Ask a running job to stop; its next batch sees the flag before doing anything. Not running: nothing.
	 *
	 * @param string $name Job name.
	 */
	public static function cancel( string $name ): void {
		if ( self::is_running( $name ) ) {
			self::save( $name, array( 'cancel_requested' => true ) );
		}
	}

	/**
	 * Run every batch in this process (for WP-CLI), calling $tick( status ) after each.
	 *
	 * @param string        $name Job name.
	 * @param callable|null $tick Called with the status after each batch.
	 * @return array<string,mixed> The final status.
	 */
	public static function run_to_end( string $name, ?callable $tick = null ): array {
		while ( self::is_running( $name ) ) {
			self::run_batch( $name, false );
			if ( $tick ) {
				$tick( self::status( $name ) );
			}
		}
		return self::status( $name );
	}

	/**
	 * Schedule a recurring job (once; a second call adds nothing) and run $callback on each tick.
	 *
	 * @param string   $name     Job name.
	 * @param int      $interval Seconds between runs.
	 * @param callable $callback What to run.
	 */
	public static function recurring( string $name, int $interval, callable $callback ): void {
		$hook = self::PREFIX . $name;
		if ( ! in_array( $interval, self::$intervals, true ) ) {
			self::$intervals[] = $interval;
		}
		add_action( $hook, $callback );

		if ( 'action-scheduler' === self::backend() ) {
			if ( ! as_has_scheduled_action( $hook, array(), self::GROUP ) ) {
				as_schedule_recurring_action( time(), $interval, $hook, array(), self::GROUP );
			}
		} elseif ( ! wp_next_scheduled( $hook ) ) {
			wp_schedule_event( time(), self::schedule_name( $interval ), $hook );
		}
	}

	/**
	 * Stop a recurring job.
	 *
	 * @param string $name Job name.
	 */
	public static function stop_recurring( string $name ): void {
		self::unschedule( self::PREFIX . $name );
	}

	/**
	 * Which scheduler is in use: `action-scheduler` or `wp-cron`.
	 */
	public static function backend(): string {
		return function_exists( 'as_schedule_single_action' ) ? 'action-scheduler' : 'wp-cron';
	}

	/**
	 * Deactivation: unschedule every job event and mark running jobs stopped. Options stay (SPEC §14).
	 */
	public static function deactivate(): void {
		global $wpdb;
		$like  = $wpdb->esc_like( self::PREFIX ) . '%';
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( (array) _get_cron_array() as $events ) {
			$names = array_merge( $names, array_filter( array_keys( (array) $events ), static fn( $h ) => str_starts_with( (string) $h, self::PREFIX ) ) );
		}
		foreach ( array_unique( $names ) as $hook ) {
			self::unschedule( $hook );
			$name = substr( $hook, strlen( self::PREFIX ) );
			if ( self::is_running( $name ) ) {
				self::save(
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
			as_unschedule_all_actions( '', array(), self::GROUP );
		}
	}

	/**
	 * One batch: take the lock, run the callback until the deadline, schedule what comes next.
	 *
	 * @param string $name     Job name.
	 * @param bool   $schedule False when the caller loops itself (run_to_end).
	 */
	public static function run_batch( string $name, bool $schedule = true ): void {
		$job = self::load( $name );
		if ( ! $job['running'] || ! isset( self::$jobs[ $name ] ) ) {
			return;
		}
		$hook  = self::PREFIX . $name;
		$limit = self::$jobs[ $name ]['time_limit'];

		if ( $job['cancel_requested'] ) {
			self::unschedule( $hook );
			self::save(
				$name,
				array(
					'running'   => false,
					'cancelled' => true,
					'finished'  => time(),
					'lock'      => 0,
				)
			);
			return;
		}
		if ( $job['lock'] && time() - (int) $job['lock'] < $limit + self::LOCK_GRACE ) {
			return;
		}

		self::save( $name, array( 'lock' => time() ) );
		if ( $schedule ) {
			// The watchdog: if this batch dies, a later event takes over the stale lock.
			self::schedule( $hook, time() + $limit + self::LOCK_GRACE + 1 );
		}

		$running = self::work( $name, $job, microtime( true ) + $limit );

		self::save( $name, array( 'lock' => 0 ) );
		if ( $schedule ) {
			self::unschedule( $hook );
			if ( $running ) {
				self::schedule( $hook, time() );
			}
		}
	}

	/**
	 * Call the job's callback until it is done, throws, or the deadline passes. At least once.
	 *
	 * @param string              $name     Job name.
	 * @param array<string,mixed> $job      The stored job.
	 * @param float               $deadline microtime() to stop at.
	 * @return bool Whether the job is still running.
	 */
	private static function work( string $name, array $job, float $deadline ): bool {
		$state = $job['state'];
		do {
			try {
				$result = ( self::$jobs[ $name ]['callback'] )( $state, $deadline );
			} catch ( Throwable $e ) {
				return self::fail( $name, (int) $job['failures'] + 1, $e->getMessage() );
			}
			$state = $result['state'];
			$done  = ! empty( $result['done'] );
			$save  = array(
				'state'    => $state,
				'progress' => array(
					'done'  => (int) ( $result['progress']['done'] ?? 0 ),
					'total' => (int) ( $result['progress']['total'] ?? 0 ),
				),
				'failures' => 0,
			);
			if ( $done ) {
				$save['running']  = false;
				$save['finished'] = time();
			}
			self::save( $name, $save );
			$job['failures'] = 0;
			if ( $done ) {
				return false;
			}
			if ( self::load( $name )['cancel_requested'] ) {
				return true; // The next batch stops it.
			}
		} while ( microtime( true ) < $deadline );
		return true;
	}

	/**
	 * Record a failed batch. The saved state is kept; the third failure in a row stops the job.
	 *
	 * @param string $name     Job name.
	 * @param int    $failures Failures in a row, this one included.
	 * @param string $message  The exception message.
	 * @return bool Whether the job is still running.
	 */
	private static function fail( string $name, int $failures, string $message ): bool {
		EventLog::record( 'job_error', $name . ': ' . $message );
		$stop = $failures >= self::MAX_FAILURES;
		self::save(
			$name,
			array(
				'failures'   => $failures,
				'last_error' => $message,
				'running'    => ! $stop,
				'finished'   => $stop ? time() : 0,
			)
		);
		return ! $stop;
	}

	/**
	 * A job's stored record, with defaults.
	 *
	 * @param string $name Job name.
	 * @return array<string,mixed>
	 */
	private static function load( string $name ): array {
		$stored = get_option( self::PREFIX . $name, array() );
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
	private static function save( string $name, array $changes ): void {
		update_option( self::PREFIX . $name, array_merge( self::load( $name ), $changes ), false );
	}

	/**
	 * Schedule one event for a hook, replacing any other pending one.
	 *
	 * @param string $hook Hook.
	 * @param int    $when Unix time.
	 */
	private static function schedule( string $hook, int $when ): void {
		self::unschedule( $hook );
		if ( 'action-scheduler' === self::backend() ) {
			as_schedule_single_action( $when, $hook, array(), self::GROUP );
		} else {
			wp_schedule_single_event( $when, $hook );
		}
	}

	/**
	 * Remove a hook's pending events.
	 *
	 * @param string $hook Hook.
	 */
	private static function unschedule( string $hook ): void {
		if ( 'action-scheduler' === self::backend() ) {
			as_unschedule_all_actions( $hook, array(), self::GROUP );
		}
		wp_clear_scheduled_hook( $hook );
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

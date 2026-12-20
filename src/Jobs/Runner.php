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
	const MAX_FAILURES = 3;
	const LOCK_GRACE   = 60;

	/**
	 * Registered jobs: name => array{callback:callable,time_limit:int}.
	 *
	 * @var array<string,array{callback:callable,time_limit:int}>
	 */
	private static array $jobs = array();

	/**
	 * Hook the cron schedule. Called on boot.
	 */
	public static function init(): void {
		Scheduler::init();
	}

	/**
	 * Register a job. `callback( array $state, float $deadline )` returns
	 * `[ 'state' => array, 'done' => bool, 'progress' => [ 'done' => int, 'total' => int ] ]`, plus
	 * `'yield' => true` to end this batch early (SPEC §10: a batch is a count of items or the time limit).
	 *
	 * @param string              $name Job name.
	 * @param array<string,mixed> $args `callback` and `time_limit` (seconds, default 20).
	 */
	public static function register( string $name, array $args ): void {
		self::$jobs[ $name ] = array(
			'callback'   => $args['callback'],
			'time_limit' => isset( $args['time_limit'] ) ? max( 0, (int) $args['time_limit'] ) : 20,
		);

		$run = static function () use ( $name ): void {
			self::run_batch( $name );
		};
		add_action( self::PREFIX . $name, $run );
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
		Scheduler::schedule( self::PREFIX . $name, time() );
		return true;
	}

	/**
	 * A job's status.
	 *
	 * @param string $name Job name.
	 * @return array{running:bool,progress:array{done:int,total:int},started:int,finished:int,last_error:string,cancelled:bool,locked:bool}
	 */
	public static function status( string $name ): array {
		$job = Store::load( $name );
		return array(
			'running'    => (bool) $job['running'],
			'progress'   => $job['progress'],
			'started'    => (int) $job['started'],
			'finished'   => (int) $job['finished'],
			'last_error' => (string) $job['last_error'],
			'cancelled'  => (bool) $job['cancelled'],
			'locked'     => false,
		);
	}

	/**
	 * Whether a job is running.
	 *
	 * @param string $name Job name.
	 */
	public static function is_running( string $name ): bool {
		return (bool) Store::load( $name )['running'];
	}

	/**
	 * Ask a running job to stop; its next batch sees the flag before doing anything. Not running: nothing.
	 *
	 * @param string $name Job name.
	 */
	public static function cancel( string $name ): void {
		if ( self::is_running( $name ) ) {
			Store::save( $name, array( 'cancel_requested' => true ) );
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
			$ran = self::run_batch( $name, false );
			if ( $tick ) {
				$tick( self::status( $name ) );
			}
			if ( ! $ran ) {
				// Cancelled, or another process holds a fresh lock: don't wait for it (SPEC §6.4).
				$status = self::status( $name );
				return array_merge( $status, array( 'locked' => $status['running'] ) );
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
		add_action( $hook, $callback );
		Scheduler::recurring( $hook, $interval );
	}

	/**
	 * Stop a recurring job.
	 *
	 * @param string $name Job name.
	 */
	public static function stop_recurring( string $name ): void {
		Scheduler::unschedule( self::PREFIX . $name );
	}

	/**
	 * Which scheduler is in use: `action-scheduler` or `wp-cron`.
	 */
	public static function backend(): string {
		return Scheduler::backend();
	}

	/**
	 * Deactivation: unschedule every job event and mark running jobs stopped. Options stay (SPEC §14).
	 */
	public static function deactivate(): void {
		Scheduler::deactivate();
	}

	/**
	 * One batch: take the lock, run the callback until the deadline, schedule what comes next.
	 *
	 * @param string $name     Job name.
	 * @param bool   $schedule False when the caller loops itself (run_to_end).
	 * @return bool True when it took the lock and ran the callback.
	 */
	public static function run_batch( string $name, bool $schedule = true ): bool {
		$job = Store::load( $name );
		if ( ! $job['running'] || ! isset( self::$jobs[ $name ] ) ) {
			return false;
		}
		$hook  = self::PREFIX . $name;
		$limit = self::$jobs[ $name ]['time_limit'];

		if ( $job['cancel_requested'] ) {
			Scheduler::unschedule( $hook );
			Store::save(
				$name,
				array(
					'running'   => false,
					'cancelled' => true,
					'finished'  => time(),
					'lock'      => 0,
				)
			);
			return false;
		}
		if ( $job['lock'] && time() - (int) $job['lock'] < $limit + self::LOCK_GRACE ) {
			return false;
		}

		Store::save( $name, array( 'lock' => time() ) );
		if ( $schedule ) {
			// The watchdog: if this batch dies, a later event takes over the stale lock.
			Scheduler::schedule( $hook, time() + $limit + self::LOCK_GRACE + 1 );
		}

		$running = self::work( $name, $job, microtime( true ) + $limit );

		Store::save( $name, array( 'lock' => 0 ) );
		if ( $schedule ) {
			Scheduler::unschedule( $hook );
			if ( $running ) {
				Scheduler::schedule( $hook, time() );
			}
		}
		return true;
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
			Store::save( $name, $save );
			$job['failures'] = 0;
			if ( $done ) {
				return false;
			}
			if ( ! empty( $result['yield'] ) || Store::load( $name )['cancel_requested'] ) {
				return true; // The next batch continues, or stops a cancelled job.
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
		Store::save(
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
}

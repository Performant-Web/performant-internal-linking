<?php
/**
 * Tests for the job runner.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Jobs;

use Performant\InternalLinking\EventLog;
use Performant\InternalLinking\Jobs\Runner;
use WP_UnitTestCase;

/**
 * Covers Runner.
 */
class RunnerTest extends WP_UnitTestCase {

	/**
	 * Callback invocations.
	 *
	 * @var int
	 */
	private int $calls = 0;

	public function set_up() {
		parent::set_up();
		delete_option( EventLog::OPTION );
		delete_option( 'perflinking_job_t' );
		wp_clear_scheduled_hook( 'perflinking_job_t' );
		$this->calls = 0;
	}

	/**
	 * A job of three batches: state is the batch count.
	 *
	 * @param int           $limit Time limit.
	 * @param callable|null $fail  Returns true for a call number that should throw.
	 */
	private function three( int $limit = 0, ?callable $fail = null ): void {
		Runner::register(
			't',
			array(
				'time_limit' => $limit,
				'callback'   => function ( array $state ) use ( $fail ) {
					++$this->calls;
					if ( $fail && $fail( $this->calls ) ) {
						throw new \RuntimeException( 'boom' );
					}
					$n = ( $state['n'] ?? 0 ) + 1;
					return array(
						'state'    => array( 'n' => $n ),
						'done'     => 3 === $n,
						'progress' => array(
							'done'  => $n,
							'total' => 3,
						),
					);
				},
			)
		);
	}

	private function fire(): void {
		do_action( 'perflinking_job_t' );
	}

	public function test_three_batches_run_to_done() {
		$this->three();
		$this->assertTrue( Runner::start( 't' ) );
		$this->assertFalse( Runner::start( 't' ), 'already running' );
		$this->fire();
		$this->assertSame( 1, Runner::status( 't' )['progress']['done'] );
		$this->assertTrue( Runner::is_running( 't' ) );
		$this->fire();
		$this->fire();
		$status = Runner::status( 't' );
		$this->assertFalse( $status['running'] );
		$this->assertSame( array( 'done' => 3, 'total' => 3 ), $status['progress'] ); // phpcs:ignore
		$this->assertGreaterThan( 0, $status['finished'] );
		$this->assertFalse( wp_next_scheduled( 'perflinking_job_t' ) );
	}

	public function test_unregistered_job_does_not_start() {
		$this->assertFalse( Runner::start( 'nope' ) );
	}

	public function test_cancel_stops_before_next_batch() {
		$this->three();
		Runner::start( 't' );
		$this->fire();
		Runner::cancel( 't' );
		$this->fire();
		$status = Runner::status( 't' );
		$this->assertTrue( $status['cancelled'] );
		$this->assertFalse( $status['running'] );
		$this->assertSame( 1, $this->calls );
		$this->assertFalse( wp_next_scheduled( 'perflinking_job_t' ) );
	}

	public function test_cancel_when_not_running_is_harmless() {
		$this->three();
		Runner::cancel( 't' );
		$this->assertFalse( Runner::status( 't' )['cancelled'] );
	}

	public function test_a_throwing_batch_keeps_state_logs_and_resumes() {
		$this->three( 0, static fn( int $call ): bool => 2 === $call );
		Runner::start( 't' );
		$this->fire();
		$this->fire(); // Throws.
		$status = Runner::status( 't' );
		$this->assertSame( 'boom', $status['last_error'] );
		$this->assertTrue( $status['running'] );
		$this->assertSame( 1, $status['progress']['done'] );
		EventLog::save();
		$log = EventLog::recent( 10 );
		$this->assertCount( 1, $log );
		$this->assertSame( 'job_error', $log[0]['type'] );
		$this->fire();
		$this->fire();
		$this->assertFalse( Runner::is_running( 't' ) );
		$this->assertSame( 3, Runner::status( 't' )['progress']['done'] );
	}

	public function test_three_failures_in_a_row_stop_the_job() {
		$this->three( 0, static fn(): bool => true );
		Runner::start( 't' );
		$this->fire();
		$this->fire();
		$this->assertTrue( Runner::is_running( 't' ) );
		$this->fire();
		$status = Runner::status( 't' );
		$this->assertFalse( $status['running'] );
		$this->assertSame( 'boom', $status['last_error'] );
	}

	public function test_a_fresh_lock_is_respected() {
		$this->three();
		Runner::start( 't' );
		$job         = get_option( 'perflinking_job_t' );
		$job['lock'] = time();
		update_option( 'perflinking_job_t', $job, false );
		$this->fire();
		$this->assertSame( 0, $this->calls );
	}

	public function test_a_lock_older_than_the_limit_and_grace_is_taken_over() {
		$this->three();
		Runner::start( 't' );
		$job         = get_option( 'perflinking_job_t' );
		$job['lock'] = time() - 120;
		update_option( 'perflinking_job_t', $job, false );
		$this->fire();
		$this->assertSame( 1, $this->calls );
	}

	public function test_callback_is_not_called_again_after_the_deadline() {
		Runner::register(
			't',
			array(
				'time_limit' => 0,
				'callback'   => function () {
					++$this->calls;
					return array(
						'state'    => array(),
						'done'     => false,
						'progress' => array(
							'done'  => 0,
							'total' => 5,
						),
					);
				},
			)
		);
		Runner::start( 't' );
		$this->fire();
		$this->assertSame( 1, $this->calls );
	}

	public function test_run_to_end_returns_locked_when_a_fresh_lock_is_held() {
		$this->three();
		Runner::start( 't' );
		$job         = get_option( 'perflinking_job_t' );
		$job['lock'] = time();
		update_option( 'perflinking_job_t', $job, false );
		$status = Runner::run_to_end( 't' );
		$this->assertTrue( $status['locked'] );
		$this->assertTrue( $status['running'] );
		$this->assertSame( 0, $this->calls );
	}

	public function test_run_batch_reports_whether_it_ran() {
		$this->three();
		$this->assertFalse( Runner::run_batch( 't' ), 'not running' );
		Runner::start( 't' );
		$this->assertTrue( Runner::run_batch( 't' ) );
	}

	/**
	 * A job that yields after every call, done on the third.
	 */
	private function yielding(): void {
		Runner::register(
			't',
			array(
				'time_limit' => 20,
				'callback'   => function ( array $state ) {
					++$this->calls;
					$n = ( $state['n'] ?? 0 ) + 1;
					return array(
						'state'    => array( 'n' => $n ),
						'done'     => 3 === $n,
						'yield'    => true,
						'progress' => array(
							'done'  => $n,
							'total' => 3,
						),
					);
				},
			)
		);
	}

	public function test_a_yielding_callback_is_called_once_per_batch() {
		$this->yielding();
		Runner::start( 't' );
		$this->fire();
		$this->assertSame( 1, $this->calls );
		$this->assertNotFalse( wp_next_scheduled( 'perflinking_job_t' ) );
	}

	public function test_run_to_end_finishes_a_job_that_yields_every_call() {
		$this->yielding();
		Runner::start( 't' );
		$final = Runner::run_to_end( 't' );
		$this->assertFalse( $final['running'] );
		$this->assertFalse( $final['locked'] );
		$this->assertSame( 3, $this->calls );
	}

	public function test_run_to_end_ticks_after_each_batch() {
		$this->three();
		Runner::start( 't' );
		$ticks = array();
		$final = Runner::run_to_end(
			't',
			static function ( array $status ) use ( &$ticks ) {
				$ticks[] = $status['progress']['done'];
			}
		);
		$this->assertSame( array( 1, 2, 3 ), $ticks );
		$this->assertFalse( $final['running'] );
	}

	public function test_recurring_schedules_once_with_the_five_minute_schedule() {
		wp_clear_scheduled_hook( 'perflinking_job_drain' );
		Runner::init();
		Runner::recurring( 'drain', 300, static function () {} );
		Runner::recurring( 'drain', 300, static function () {} );
		$this->assertSame( 'perflinking_5min', wp_get_schedule( 'perflinking_job_drain' ) );
		$this->assertCount( 1, _get_cron_array() ? array_filter( array_column( _get_cron_array(), 'perflinking_job_drain' ) ) : array() );
		Runner::stop_recurring( 'drain' );
		$this->assertFalse( wp_next_scheduled( 'perflinking_job_drain' ) );
	}

	public function test_deactivate_unschedules_everything_and_keeps_options() {
		$this->three();
		Runner::start( 't' );
		Runner::init();
		Runner::recurring( 'drain', 300, static function () {} );
		Runner::deactivate();
		$this->assertFalse( wp_next_scheduled( 'perflinking_job_t' ) );
		$this->assertFalse( wp_next_scheduled( 'perflinking_job_drain' ) );
		$this->assertFalse( Runner::is_running( 't' ) );
		$this->assertNotFalse( get_option( 'perflinking_job_t' ) );
	}

	public function test_action_scheduler_backend() {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'Action Scheduler is not loaded.' );
		}
		$this->assertSame( 'action-scheduler', Runner::backend() );
		$this->three();
		Runner::start( 't' );
		$this->assertTrue( as_has_scheduled_action( 'perflinking_job_t', array(), 'performant-internal-linking' ) );
		Runner::run_to_end( 't' );
		$this->assertSame( 3, Runner::status( 't' )['progress']['done'] );
	}

	public function test_backend_is_wp_cron_without_action_scheduler() {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'Action Scheduler is loaded.' );
		}
		$this->assertSame( 'wp-cron', Runner::backend() );
	}
}

<?php
/**
 * The drain: queued rows, menus, and the daily chores.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Jobs;

use Performant\InternalLinking\EventLog;
use Performant\InternalLinking\Index\Indexer;
use Performant\InternalLinking\Index\Links;
use Performant\InternalLinking\Index\Menus;
use Performant\InternalLinking\Index\Posts;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\State;
use Performant\InternalLinking\Text\Extractor;
use Performant\InternalLinking\Text\Normalizer;

/**
 * SPEC §8 F1 "The drain". Every 5 minutes; bounded by 50 rows and a 20 second deadline (SPEC §6.4).
 */
final class Drain {

	const NAME            = 'drain';
	const INTERVAL        = 300;
	const BATCH           = 50;
	const DEADLINE        = 20;
	const CHORE_INTERVAL  = 86400;
	const SUGGESTION_DAYS = 7;
	const PER_TARGET      = 50;
	const MAX_SUGGESTIONS = 5000;
	const MAX_CHANGES     = 2000;
	const MARK_CHUNK      = 1000;

	/**
	 * Schedule the recurring job (once).
	 */
	public static function schedule(): void {
		Runner::recurring( self::NAME, self::INTERVAL, array( self::class, 'run' ) );
	}

	/**
	 * One drain run.
	 */
	public static function run(): void {
		$state   = State::get();
		$changes = array( 'drain_ran' => time() );
		if ( Runner::is_running( 'index' ) || Runner::is_running( 'scan' ) ) {
			State::update( $changes );
			return;
		}
		try {
			self::read_queue();
			if ( ! empty( $state['menus_dirty'] ) ) {
				Menus::recompute();
				$changes['menus_dirty'] = false;
			}
			if ( time() - (int) ( $state['chores_ran'] ?? 0 ) >= self::CHORE_INTERVAL ) {
				self::chores();
				$changes['chores_ran'] = time();
			}
		} catch ( \Throwable $e ) {
			EventLog::record( 'drain_failed', $e->getMessage() );
		}
		State::update( $changes );
	}

	/**
	 * Read or remove the newest queued rows, up to the batch size and the deadline.
	 */
	private static function read_queue(): void {
		global $wpdb;
		$table = Lifecycle::table( 'posts' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, gone FROM {$table} WHERE queued = 1 ORDER BY modified DESC, post_id DESC LIMIT %d", self::BATCH ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $rows ) {
			return;
		}
		$deadline = microtime( true ) + self::DEADLINE;
		$indexer  = new Indexer( new Extractor(), new Normalizer( get_locale() ) );
		Links::reset_memo();
		foreach ( $rows as $row ) {
			if ( microtime( true ) >= $deadline ) {
				return;
			}
			if ( (int) $row->gone ) {
				$indexer->remove( (int) $row->post_id );
			} else {
				$indexer->read( (int) $row->post_id );
			}
		}
	}

	/**
	 * The daily clean-up, each part bounded.
	 */
	private static function chores(): void {
		self::trim_suggestions();
		self::trim_changes();
		self::mark_over_cap();
	}

	/**
	 * Old suggestions, then the per-target and overall caps.
	 */
	private static function trim_suggestions(): void {
		global $wpdb;
		$t = Lifecycle::table( 'suggestions' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE created < %s", gmdate( 'Y-m-d H:i:s', time() - self::SUGGESTION_DAYS * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$targets = $wpdb->get_col( $wpdb->prepare( "SELECT target_id FROM {$t} GROUP BY target_id HAVING COUNT(*) > %d LIMIT 200", self::PER_TARGET ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $targets as $target ) {
			$extra = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE target_id = %d ORDER BY score DESC, created DESC, id DESC LIMIT 18446744073709551615 OFFSET %d", $target, self::PER_TARGET ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $extra ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE id IN (" . implode( ',', array_fill( 0, count( $extra ), '%d' ) ) . ')', $extra ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}

		$over = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t}" ) - self::MAX_SUGGESTIONS; // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $over <= 0 ) {
			return;
		}
		$oldest = $wpdb->get_results( "SELECT target_id, COUNT(*) AS n FROM {$t} GROUP BY target_id ORDER BY MIN(created) ASC, target_id ASC LIMIT 200" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $oldest as $row ) {
			if ( $over <= 0 ) {
				break;
			}
			$wpdb->delete( $t, array( 'target_id' => (int) $row->target_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$over -= (int) $row->n;
		}
	}

	/**
	 * Keep the newest changes rows.
	 */
	private static function trim_changes(): void {
		global $wpdb;
		$t    = Lifecycle::table( 'changes' );
		$over = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t}" ) - self::MAX_CHANGES; // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $over > 0 ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} ORDER BY id ASC LIMIT %d", $over ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/**
	 * Over the posts cap: mark the oldest as gone and queued, so the drain removes them 50 at a time.
	 */
	private static function mark_over_cap(): void {
		global $wpdb;
		$t    = Lifecycle::table( 'posts' );
		$over = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE gone = 0" ) - Posts::cap(); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $over <= 0 ) {
			return;
		}
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$t} WHERE gone = 0 ORDER BY modified ASC, post_id ASC LIMIT %d", min( $over, self::MARK_CHUNK ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $ids ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET gone = 1, queued = 1 WHERE post_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}
}

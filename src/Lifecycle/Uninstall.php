<?php
/**
 * Uninstall: one site's clean-up and the network walk.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Lifecycle;

use Performant\InternalLinking\EventLog;
use Performant\InternalLinking\Jobs\Drain;
use Performant\InternalLinking\Jobs\Runner;
use Performant\InternalLinking\Jobs\Scheduler;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Settings;

/**
 * SPEC §14 uninstall. Each site honours its own "Keep data"; the links the plugin inserted are never touched.
 * Nothing is echoed and a failed step does not stop the rest: uninstall has no screen to report to.
 */
final class Uninstall {

	const BATCH     = 100;
	const POST_META = array( '_perflinking_keywords', '_perflinking_left_out', '_perflinking_dismissed' );

	/**
	 * Clean every site of the network (100 at a time) or this one site.
	 */
	public static function run(): void {
		if ( ! is_multisite() ) {
			self::site();
			return;
		}
		// Set by `wp performant-linking cleanup --network`: the sites are already clean.
		if ( ! get_site_option( Lifecycle::CLEANED_OPTION ) ) {
			self::walk();
		}
		delete_site_option( Lifecycle::CLEANED_OPTION );
	}

	/**
	 * One site's clean-up, on the current site.
	 */
	public static function site(): void {
		$keep = Settings::keep_data();
		self::unschedule();
		self::delete_options( $keep );
		if ( ! $keep ) {
			self::drop_tables();
			foreach ( self::POST_META as $key ) {
				delete_post_meta_by_key( $key );
			}
		}
	}

	/**
	 * Visit each site in id order, a batch of 100 at a time, and clean it.
	 * Without $on_error a site's exception stops the walk, as uninstall always has.
	 *
	 * @param (callable(int[], int): void)|null      $after_batch Gets the batch's site ids and how many sites came before it.
	 * @param (callable(int, \Throwable): void)|null $on_error    Gets a site whose clean-up threw; the walk goes on.
	 * @return int The number of sites visited.
	 */
	public static function walk( ?callable $after_batch = null, ?callable $on_error = null ): int {
		$offset = 0;
		do {
			$ids = array_map(
				'intval',
				get_sites(
					array(
						'fields'  => 'ids',
						'number'  => self::BATCH,
						'offset'  => $offset,
						'orderby' => 'id',
						'order'   => 'ASC',
					)
				)
			);
			foreach ( $ids as $id ) {
				self::visit( $id, $on_error );
			}
			if ( $after_batch && $ids ) {
				$after_batch( $ids, $offset );
			}
			$batch   = count( $ids );
			$offset += $batch;
		} while ( self::BATCH === $batch );
		return $offset;
	}

	/**
	 * Clean one site of the network and switch back.
	 *
	 * @param int                                    $id       The site.
	 * @param (callable(int, \Throwable): void)|null $on_error Gets the exception; without it, it is thrown on.
	 * @throws \Throwable The site's exception, when there is no $on_error.
	 */
	private static function visit( int $id, ?callable $on_error ): void {
		switch_to_blog( $id );
		// Settings memoises per request: read this site's own settings, not the last site's.
		Settings::flush();
		try {
			self::site();
		} catch ( \Throwable $e ) {
			if ( ! $on_error ) {
				throw $e;
			}
			$on_error( $id, $e );
		} finally {
			restore_current_blog();
			Settings::flush();
		}
	}

	/**
	 * Remove every pending job event on both back ends, then our Action Scheduler group's rows.
	 */
	private static function unschedule(): void {
		Scheduler::deactivate();
		Scheduler::unschedule( Runner::PREFIX . Drain::NAME );
		self::delete_action_scheduler_group();
	}

	/**
	 * Delete our group's actions, their log lines and the group row, when Action Scheduler's tables exist.
	 * A pending job is not kept data, so this runs with "Keep data" on too.
	 */
	private static function delete_action_scheduler_group(): void {
		global $wpdb;
		$groups = $wpdb->prefix . 'actionscheduler_groups';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $groups ) ) ) !== $groups ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}
		$group_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT group_id FROM %i WHERE slug = %s', $groups, Runner::GROUP ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $group_id ) {
			return;
		}
		$actions = $wpdb->prefix . 'actionscheduler_actions';
		$logs    = $wpdb->prefix . 'actionscheduler_logs';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DELETE l FROM %i l INNER JOIN %i a ON a.action_id = l.action_id WHERE a.group_id = %d', $logs, $actions, $group_id ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE group_id = %d', $actions, $group_id ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE group_id = %d', $groups, $group_id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Delete every option named perflinking_*, except the event log when "Keep data" is on.
	 *
	 * @param bool $keep Whether this site keeps its data.
	 */
	private static function delete_options( bool $keep ): void {
		global $wpdb;
		$like  = $wpdb->esc_like( 'perflinking_' ) . '%';
		$names = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $names as $name ) {
			if ( $keep && EventLog::OPTION === $name ) {
				continue;
			}
			// delete_option() rather than one DELETE: it keeps the options cache right.
			delete_option( (string) $name );
		}
	}

	/**
	 * Drop the five tables.
	 */
	private static function drop_tables(): void {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Lifecycle::table( $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
		$wpdb->suppress_errors( $suppress );
	}
}

<?php
/**
 * The index run: inventory, menus, read, clean up.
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
 * SPEC §8 F1 "An index run". Each callback call does one bounded chunk then yields, so a batch is
 * 500 posts (inventory), 50 (read, clean up) or the time limit (SPEC §10, §6.4). Never writes content.
 */
final class IndexJob {

	const NAME            = 'index';
	const TIME_LIMIT      = 20;
	const INVENTORY_BATCH = 500;
	const READ_BATCH      = 50;
	const LEFT_OUT_META   = '_perflinking_left_out';

	/**
	 * Register the job (adds a hook only).
	 */
	public static function register(): void {
		Runner::register(
			self::NAME,
			array(
				'callback'   => array( self::class, 'step' ),
				'time_limit' => self::TIME_LIMIT,
			)
		);
	}

	/**
	 * Start an index run.
	 *
	 * @return true|\WP_Error
	 */
	public static function start() {
		if ( ! Lifecycle::ensure() ) {
			$error = (string) ( State::get()['table_error'] ?? '' );
			return new \WP_Error( 'perflinking_tables', $error, array( 'status' => 500 ) );
		}
		if ( Runner::is_running( self::NAME ) || Runner::is_running( 'scan' ) ) {
			return new \WP_Error( 'perflinking_busy', 'Another index run or search is already running.', array( 'status' => 409 ) );
		}
		$first = '1' !== (string) get_option( 'perflinking_built' );
		if ( ! Runner::start( self::NAME, array( 'step' => 'inventory', 'first' => $first, 'cursor' => null, 'position' => 0, 'qualifying' => 0, 'failed' => 0, 'done' => 0, 'total' => 0 ) ) ) { // phpcs:ignore Universal.Arrays.MultipleStatementAlignment, WordPress.Arrays.ArrayDeclarationSpacing
			return new \WP_Error( 'perflinking_busy', 'Another index run or search is already running.', array( 'status' => 409 ) );
		}
		EventLog::record( 'index_started' );
		return true;
	}

	/**
	 * Cancel a run. Rows already read keep their results; queued ones are left for the drain.
	 */
	public static function cancel(): void {
		$job = Store::load( self::NAME );
		if ( $job['running'] && 'menus' === ( $job['state']['step'] ?? '' ) ) {
			State::update( array( 'menus_dirty' => true ) );
		}
		Runner::cancel( self::NAME );
	}

	/**
	 * One callback call of the job.
	 *
	 * @param array<string,mixed> $state    The saved state.
	 * @param float               $deadline microtime() to stop at.
	 * @return array<string,mixed>
	 * @throws \Throwable Whatever a step throws, after it is noted in the run state.
	 */
	public static function step( array $state, float $deadline ): array {
		try {
			switch ( $state['step'] ?? 'inventory' ) {
				case 'inventory':
					$state = self::inventory( $state );
					break;
				case 'menus':
					Menus::recompute();
					State::update( array( 'menus_dirty' => false ) );
					$state['step'] = 'read';
					break;
				case 'read':
					$state = self::read( $state, $deadline );
					break;
				default:
					return self::clean_up( $state );
			}
		} catch ( \Throwable $e ) {
			State::update(
				array(
					'last_result' => 'error',
					'last_error'  => $e->getMessage(),
				)
			);
			throw $e;
		}
		return self::result( $state, false );
	}

	/**
	 * The runner's answer: state, done flag, progress.
	 *
	 * @param array<string,mixed> $state The job state.
	 * @param bool                $done  Whether the run is over.
	 * @return array<string,mixed>
	 */
	private static function result( array $state, bool $done ): array {
		$reading = in_array( $state['step'], array( 'read', 'cleanup' ), true );
		return array(
			'state'    => $state,
			'done'     => $done,
			'yield'    => true,
			'progress' => array(
				'done'  => $reading ? (int) $state['done'] : 0,
				'total' => $reading ? (int) $state['total'] : (int) $state['qualifying'],
			),
		);
	}

	/**
	 * Step 1: one chunk of the keyset walk over wp_posts.
	 *
	 * @param array<string,mixed> $state The job state.
	 * @return array<string,mixed>
	 */
	private static function inventory( array $state ): array {
		global $wpdb;
		$types = Posts::tracked_types();
		$types = $types ? $types : array( '' );
		$where = array( "post_status = 'publish'", "post_password = ''", 'post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')' );
		$args  = $types;
		if ( is_array( $state['cursor'] ) ) {
			$where[] = '(post_modified_gmt < %s OR (post_modified_gmt = %s AND ID < %d))';
			array_push( $args, $state['cursor'][0], $state['cursor'][0], $state['cursor'][1] );
		}
		$args[] = self::INVENTORY_BATCH;
		$sql    = "SELECT ID, post_type, post_modified_gmt FROM {$wpdb->posts} WHERE " . implode( ' AND ', $where ) . ' ORDER BY post_modified_gmt DESC, ID DESC LIMIT %d';
		$posts  = $wpdb->get_results( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

		$cap  = Posts::cap();
		$keep = array();
		$over = array();
		foreach ( $posts as $post ) {
			if ( (int) $state['position'] < $cap ) {
				$keep[] = $post;
			} else {
				$over[] = (int) $post->ID;
			}
			++$state['position'];
		}
		self::upsert( $keep );
		self::mark_over_cap( $over );
		$state['qualifying'] += count( $posts );

		if ( count( $posts ) >= self::INVENTORY_BATCH ) {
			$last            = end( $posts );
			$state['cursor'] = array( $last->post_modified_gmt, (int) $last->ID );
			return $state;
		}
		self::finish_inventory( $state );
		$state['step']   = 'menus';
		$state['cursor'] = null;
		return $state;
	}

	/**
	 * Insert or update the rows of one chunk, in one statement.
	 *
	 * @param array<int,\stdClass> $posts Rows of wp_posts.
	 */
	private static function upsert( array $posts ): void {
		global $wpdb;
		if ( ! $posts ) {
			return;
		}
		$ids      = array_map( static fn( $p ) => (int) $p->ID, $posts );
		$left_out = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( self::LEFT_OUT_META ), $ids ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$flagged  = array();
		foreach ( $left_out as $meta ) {
			if ( $meta->meta_value ) {
				$flagged[ (int) $meta->post_id ] = true;
			}
		}
		$values = array();
		foreach ( $posts as $post ) {
			$values[] = $wpdb->prepare( "(%d, %s, %s, 'new', 1, 0, %d)", $post->ID, $post->post_type, $post->post_modified_gmt, isset( $flagged[ (int) $post->ID ] ) ? 1 : 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		$table = Lifecycle::table( 'posts' );
		$wpdb->query( "INSERT INTO {$table} (post_id, post_type, modified, state, queued, gone, left_out) VALUES " . implode( ',', $values ) . ' ON DUPLICATE KEY UPDATE post_type = VALUES(post_type), modified = VALUES(modified), left_out = VALUES(left_out), gone = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
	}

	/**
	 * Posts past the cap get no row; an existing one is marked gone.
	 *
	 * @param array<int,int> $ids Post ids.
	 */
	private static function mark_over_cap( array $ids ): void {
		global $wpdb;
		if ( $ids ) {
			$table = Lifecycle::table( 'posts' );
			$wpdb->query( "UPDATE {$table} SET gone = 1, queued = 1 WHERE post_id IN (" . implode( ',', $ids ) . ')' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		}
	}

	/**
	 * The walk ended: mark rows whose post no longer qualifies, then set the flags.
	 *
	 * @param array<string,mixed> $state The job state.
	 */
	private static function finish_inventory( array $state ): void {
		global $wpdb;
		$table = Lifecycle::table( 'posts' );
		$types = Posts::tracked_types();
		$types = $types ? $types : array( '' );
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} r LEFT JOIN {$wpdb->posts} p ON p.ID = r.post_id AND p.post_status = 'publish' AND p.post_password = '' AND p.post_type IN ({$in}) SET r.gone = 1, r.queued = 1 WHERE r.gone = 0 AND p.ID IS NULL", $types ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		$changes = array( 'total' => (int) $state['qualifying'] );
		if ( ! empty( $state['first'] ) ) {
			$changes['drain_ran'] = time();
		}
		State::update( $changes );
		update_option( 'perflinking_built', '1', true );
		if ( ! empty( $state['first'] ) ) {
			Drain::schedule();
		}
	}

	/**
	 * Step 3: read the newest queued rows, up to 50 or the deadline.
	 *
	 * @param array<string,mixed> $state    The job state.
	 * @param float               $deadline microtime() to stop at.
	 * @return array<string,mixed>
	 */
	private static function read( array $state, float $deadline ): array {
		global $wpdb;
		$table = Lifecycle::table( 'posts' );
		if ( empty( $state['read_started'] ) ) {
			$wpdb->query( "UPDATE {$table} SET queued = 1 WHERE gone = 0" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$state['total']        = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE gone = 0" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$state['done']         = 0;
			$state['read_started'] = true;
		}
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$table} WHERE queued = 1 AND gone = 0 ORDER BY modified DESC, post_id DESC LIMIT %d", self::READ_BATCH ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $ids ) {
			$state['step'] = 'cleanup';
			return $state;
		}
		$indexer = new Indexer( new Extractor(), new Normalizer( get_locale() ) );
		Links::reset_memo();
		foreach ( $ids as $id ) {
			if ( 'failed' === $indexer->read( (int) $id ) ) {
				++$state['failed'];
			}
			++$state['done'];
			if ( microtime( true ) >= $deadline ) {
				break;
			}
		}
		return $state;
	}

	/**
	 * Step 4: remove gone rows, 50 per call; finish when none are left.
	 *
	 * @param array<string,mixed> $state The job state.
	 * @return array<string,mixed>
	 */
	private static function clean_up( array $state ): array {
		global $wpdb;
		$table = Lifecycle::table( 'posts' );
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$table} WHERE gone = 1 ORDER BY post_id ASC LIMIT %d", self::READ_BATCH ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $ids ) {
			$indexer = new Indexer( new Extractor(), new Normalizer( get_locale() ) );
			foreach ( $ids as $id ) {
				$indexer->remove( (int) $id );
			}
			$state['step'] = 'cleanup';
			return self::result( $state, false );
		}
		State::update(
			array(
				'last_run'      => time(),
				'last_result'   => 'ok',
				'last_error'    => null,
				'types_changed' => false,
			)
		);
		EventLog::record( 'index_done', '', array() );
		return self::result( $state, true );
	}
}

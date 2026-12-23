<?php
/**
 * The search for the posts that could link to one target, and its stored results (SPEC §8 F5 "Search").
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Suggest;

use Performant\InternalLinking\EventLog;
use Performant\InternalLinking\Jobs\IndexJob;
use Performant\InternalLinking\Jobs\Runner;
use Performant\InternalLinking\Jobs\ScanJob;
use Performant\InternalLinking\Jobs\Store;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Settings;

/**
 * Walks the posts table by post_id, 200 rows or the time limit per batch (SPEC §10), and keeps the best
 * match per source, then the 50 best per target. Reads stored content only; never writes it.
 */
final class InboundScan {

	const BATCH = 200;
	const KEEP  = 50;
	const DAYS  = 7;

	/**
	 * Start a search for a target: the checks of SPEC §9 in order, then the target's old results go.
	 *
	 * @param int $target_id The target.
	 * @return true|\WP_Error
	 */
	public static function start( int $target_id ) {
		global $wpdb;
		$posts = Lifecycle::table( 'posts' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT left_out, gone FROM {$posts} WHERE post_id = %d", $target_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row || (int) $row['gone'] ) {
			return new \WP_Error( 'perflinking_not_found', __( 'That post is not tracked.', 'performant-internal-linking' ), array( 'status' => 404 ) );
		}
		if ( '1' !== (string) get_option( 'perflinking_built' ) ) {
			return new \WP_Error( 'perflinking_no_index', __( 'Build the index first.', 'performant-internal-linking' ), array( 'status' => 409 ) );
		}
		$left_out = (bool) (int) $row['left_out'];
		if ( $left_out || ! self::has_phrases( $target_id ) ) {
			$message = $left_out
				? __( 'This post is left out of link suggestions.', 'performant-internal-linking' )
				: __( 'This post has nothing to match yet. Add keywords to it in the editor, then search again.', 'performant-internal-linking' );
			return new \WP_Error(
				'perflinking_nothing_to_match',
				$message,
				array(
					'status'   => 409,
					'left_out' => $left_out,
				)
			);
		}
		$busy = new \WP_Error( 'perflinking_busy', __( 'An index run or a search is going. Try again when it has finished.', 'performant-internal-linking' ), array( 'status' => 409 ) );
		if ( Runner::is_running( IndexJob::NAME ) || Runner::is_running( ScanJob::NAME ) ) {
			return $busy;
		}
		$table = Lifecycle::table( 'suggestions' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE target_id = %d", $target_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$posts} WHERE gone = 0 AND post_id <> %d", $target_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$state = array(
			'target_id' => $target_id,
			'cursor'    => 0,
			'done'      => 0,
			'read'      => 0,
			'found'     => 0,
			'total'     => $total,
		);
		return Runner::start( ScanJob::NAME, $state ) ? true : $busy;
	}

	/**
	 * One batch. An error stops the search and keeps the results so far (F5 states table).
	 *
	 * @param array<string,mixed> $state    The saved state.
	 * @param float               $deadline microtime() to stop at.
	 * @return array<string,mixed>
	 */
	public static function step( array $state, float $deadline ): array {
		$done = false;
		try {
			$done = self::batch( $state, $deadline );
		} catch ( \Throwable $e ) {
			Store::save( ScanJob::NAME, array( 'last_error' => $e->getMessage() ) );
			EventLog::record( 'scan_failed', $e->getMessage(), array( (int) $state['target_id'] ) );
			$done = true;
		}
		self::trim( (int) $state['target_id'] );
		return array(
			'state'    => $state,
			'done'     => $done,
			'yield'    => true,
			'progress' => array(
				'done'  => (int) $state['done'],
				'total' => (int) $state['total'],
			),
		);
	}

	/**
	 * The stored results for a target, newer than 7 days, best first.
	 *
	 * @param int $target_id The target.
	 * @return list<array<string,mixed>>
	 */
	public static function results( int $target_id ): array {
		global $wpdb;
		$table = Lifecycle::table( 'suggestions' );
		$posts = Lifecycle::table( 'posts' );
		$since = gmdate( 'Y-m-d H:i:s', time() - self::DAYS * DAY_IN_SECONDS );
		$sql   = "SELECT s.source_id, s.source, s.score, s.anchor, s.`before`, s.`after`, s.created, p.modified FROM {$table} s INNER JOIN {$posts} p ON p.post_id = s.source_id WHERE s.target_id = %d AND s.created >= %s ORDER BY s.score DESC, p.modified DESC, s.source_id ASC";
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( $sql, $target_id, $since ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		_prime_post_caches( array_map( 'intval', array_column( $rows, 'source_id' ) ), false, false );
		$out = array();
		foreach ( $rows as $row ) {
			$post  = get_post( (int) $row['source_id'] );
			$out[] = array(
				'source_id' => (int) $row['source_id'],
				'title'     => $post ? get_the_title( $post ) : '',
				'modified'  => (string) $row['modified'],
				'source'    => (string) $row['source'],
				'score'     => (int) $row['score'],
				'anchor'    => (string) $row['anchor'],
				'before'    => (string) $row['before'],
				'after'     => (string) $row['after'],
				'created'   => (string) $row['created'],
				'can_edit'  => $post && (bool) apply_filters( 'perflinking_can_edit', true, $post ),
			);
		}
		return $out;
	}

	/**
	 * Reads up to 200 rows from the cursor, or until the deadline.
	 *
	 * @param array<string,mixed> $state    The job state, updated in place.
	 * @param float               $deadline microtime() to stop at.
	 * @return bool Whether the walk is over.
	 * @throws \RuntimeException On a database error.
	 */
	private static function batch( array &$state, float $deadline ): bool {
		$target = (int) $state['target_id'];
		$rows   = self::rows( $target, (int) $state['cursor'] );
		$wanted = array_keys( array_filter( $rows ) );
		$texts  = self::contents( $wanted );
		$gone   = self::dismissed( $wanted );
		$ranker = new Ranker();
		$passed = 0;
		foreach ( $rows as $post_id => $eligible ) {
			if ( $passed > 0 && microtime( true ) >= $deadline ) {
				return false;
			}
			if ( $eligible && isset( $texts[ $post_id ] ) && ! in_array( $target, $gone[ $post_id ] ?? array(), true ) ) {
				++$state['read'];
				$best = $ranker->best_for_target( array( '' => $texts[ $post_id ] ), $target );
				if ( $best ) {
					self::store( $target, $post_id, $best );
					$state['found'] = (int) ( $state['found'] ?? 0 ) + 1;
				}
			}
			$state['cursor'] = $post_id;
			++$state['done'];
			++$passed;
		}
		return count( $rows ) < self::BATCH;
	}

	/**
	 * The next rows after the cursor, each with whether the SQL rules let it be read.
	 *
	 * @param int $target The target.
	 * @param int $cursor The last post_id passed.
	 * @return array<int,bool>
	 * @throws \RuntimeException On a database error.
	 */
	private static function rows( int $target, int $cursor ): array {
		global $wpdb;
		$posts = Lifecycle::table( 'posts' );
		$links = Lifecycle::table( 'links' );
		$limit = (int) Settings::get()['link_limit'];
		$sql   = "SELECT p.post_id, ( p.left_out = 0 AND p.state = 'indexed' AND p.out_internal < %d AND l.source_id IS NULL ) AS ok FROM {$posts} p LEFT JOIN {$links} l ON l.source_id = p.post_id AND l.target_id = %d WHERE p.gone = 0 AND p.post_id <> %d AND p.post_id > %d ORDER BY p.post_id ASC LIMIT %d";
		$found = $wpdb->get_results( $wpdb->prepare( $sql, $limit, $target, $target, $cursor, self::BATCH ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		self::check( $found );
		$out = array();
		foreach ( $found as $row ) {
			$out[ (int) $row['post_id'] ] = (bool) (int) $row['ok'];
		}
		return $out;
	}

	/**
	 * Stored content of the given posts, in one query.
	 *
	 * @param int[] $ids Post ids.
	 * @return array<int,string>
	 * @throws \RuntimeException On a database error.
	 */
	private static function contents( array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$found = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE ID IN ({$marks})", $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		self::check( $found );
		return array_column( $found, 'post_content', 'ID' );
	}

	/**
	 * Each post's dismissed targets, in one query.
	 *
	 * @param int[] $ids Post ids.
	 * @return array<int,list<int>>
	 * @throws \RuntimeException On a database error.
	 */
	private static function dismissed( array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$found = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_perflinking_dismissed' AND post_id IN ({$marks})", $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		self::check( $found );
		$out = array();
		foreach ( $found as $row ) {
			$list                         = maybe_unserialize( $row['meta_value'] );
			$out[ (int) $row['post_id'] ] = is_array( $list ) ? array_values( array_map( 'intval', $list ) ) : array();
		}
		return $out;
	}

	/**
	 * Store one source's best match.
	 *
	 * @param int                 $target  The target.
	 * @param int                 $source  The source post.
	 * @param array<string,mixed> $best    The match fields.
	 * @throws \RuntimeException On a database error.
	 */
	private static function store( int $target, int $source, array $best ): void {
		global $wpdb;
		$table = Lifecycle::table( 'suggestions' );
		$sql   = "INSERT INTO {$table} (target_id, source_id, source, score, anchor, `before`, `after`, created) VALUES (%d, %d, %s, %d, %s, %s, %s, %s) ON DUPLICATE KEY UPDATE source = VALUES(source), score = VALUES(score), anchor = VALUES(anchor), `before` = VALUES(`before`), `after` = VALUES(`after`), created = VALUES(created)";
		$args  = array( $target, $source, $best['source'], $best['score'], mb_substr( $best['anchor'], 0, 255 ), mb_substr( $best['before'], 0, 255 ), mb_substr( $best['after'], 0, 255 ), gmdate( 'Y-m-d H:i:s' ) );
		if ( false === $wpdb->query( $wpdb->prepare( $sql, $args ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			throw new \RuntimeException( $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}

	/**
	 * Keep the target's 50 best rows: score, then the source's modified (newest first), then source id.
	 * Runs after every batch, so a cancel or an error leaves no more than 50.
	 *
	 * @param int $target The target.
	 */
	private static function trim( int $target ): void {
		global $wpdb;
		$table = Lifecycle::table( 'suggestions' );
		$posts = Lifecycle::table( 'posts' );
		$sql   = "SELECT s.id FROM {$table} s LEFT JOIN {$posts} p ON p.post_id = s.source_id WHERE s.target_id = %d ORDER BY s.score DESC, p.modified DESC, s.source_id ASC LIMIT 18446744073709551615 OFFSET %d";
		$extra = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $target, self::KEEP ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		if ( $extra ) {
			$wpdb->query( "DELETE FROM {$table} WHERE id IN (" . implode( ',', $extra ) . ')' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/**
	 * Whether the target has phrase rows.
	 *
	 * @param int $target_id The target.
	 */
	public static function has_phrases( int $target_id ): bool {
		global $wpdb;
		$table = Lifecycle::table( 'phrases' );
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE post_id = %d LIMIT 1", $target_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Throws when the last query failed.
	 *
	 * @param mixed $rows What the query returned.
	 * @throws \RuntimeException With the database's message.
	 */
	private static function check( $rows ): void {
		global $wpdb;
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			throw new \RuntimeException( $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}
}

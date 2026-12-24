<?php
/**
 * The event log: a capped, dated list of what the plugin did, by post id (CORE C6, SPEC §9).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking;

/**
 * Entries are `{ t, type, message, ids }`. Only post ids and short fixed messages go in: never a title,
 * URL, phrase or anchor, so the log is safe to show and to copy into diagnostics (SPEC §9, F6).
 *
 * Entries are buffered in memory and saved once at shutdown, so a request that records nothing
 * adds no hook and makes no query. Saving drops entries older than 30 days, then keeps the newest 1,000.
 * Two requests that save at shutdown at the same moment are best-effort: one may lose its entries
 * (read, merge, write). That is accepted for a log.
 */
final class EventLog {

	const OPTION      = 'perflinking_log';
	const MAX_ENTRIES = 1000;
	const MAX_DAYS    = 30;
	const MAX_MESSAGE = 200;

	/**
	 * Entries recorded in this request, not yet saved.
	 *
	 * @var list<array{t:string,type:string,message:string,ids:array<int,int>}>
	 */
	private static array $pending = array();

	/**
	 * Add an entry. The message is cut to 200 characters; ids are stored as integers.
	 *
	 * @param string         $type    One of: index_run, index_failed, post_failed, search, scan_failed, insert, undo, job_error.
	 * @param string         $message A short fixed message, never post content.
	 * @param array<int,int> $ids     Post ids the entry is about.
	 */
	public static function record( string $type, string $message = '', array $ids = array() ): void {
		if ( array() === self::$pending ) {
			add_action( 'shutdown', array( self::class, 'save' ) );
		}
		self::$pending[] = array(
			't'       => gmdate( 'Y-m-d H:i:s' ),
			'type'    => $type,
			'message' => mb_substr( $message, 0, self::MAX_MESSAGE ),
			'ids'     => array_map( 'intval', $ids ),
		);
	}

	/**
	 * The newest entries, newest first.
	 *
	 * @param int $n How many to return.
	 * @return list<array{t:string,type:string,message:string,ids:array<int,int>}>
	 */
	public static function recent( int $n ): array {
		$all = array_reverse( self::merged() );
		return array_slice( $all, 0, max( 0, $n ) );
	}

	/**
	 * Drop the pending entries and the shutdown hook. For tests, which share this static buffer.
	 *
	 * @internal
	 */
	public static function reset(): void {
		remove_action( 'shutdown', array( self::class, 'save' ) );
		self::$pending = array();
	}

	/**
	 * Save the buffered entries, trimmed to 30 days and 1,000 entries. Runs once, at shutdown.
	 */
	public static function save(): void {
		remove_action( 'shutdown', array( self::class, 'save' ) );
		$entries = self::merged();

		self::$pending = array();

		$cutoff  = gmdate( 'Y-m-d H:i:s', time() - self::MAX_DAYS * DAY_IN_SECONDS );
		$entries = array_values( array_filter( $entries, static fn( array $e ): bool => $e['t'] >= $cutoff ) );
		// usort is stable (PHP 8), so entries with the same time keep the order they were recorded.
		usort( $entries, static fn( array $a, array $b ): int => strcmp( $a['t'], $b['t'] ) );
		$entries = array_slice( $entries, -self::MAX_ENTRIES );

		update_option( self::OPTION, $entries, false );
	}

	/**
	 * Stored entries followed by the pending ones, oldest first. An unreadable option is empty.
	 *
	 * @return list<array{t:string,type:string,message:string,ids:array<int,int>}>
	 */
	private static function merged(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? array_values( $stored ) : array();
		return array_merge( $stored, self::$pending );
	}
}

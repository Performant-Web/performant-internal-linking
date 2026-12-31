<?php
/**
 * The status header and the counts behind it.
 *
* TEMPORARY PROOF (#195): license_key
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking;

use Performant\InternalLinking\Index\Posts;
use Performant\InternalLinking\Jobs\Runner;

/**
 * The first matching line of SPEC §8 F6's table, and the orphan definition (SPEC §8, "Words used below").
 * Texts are plain; the caller escapes.
 */
final class Status {

	const STALE_DRAIN      = HOUR_IN_SECONDS;
	const DEFAULT_PHRASES  = 200000;
	const DEFAULT_LINKROWS = 500000;

	/**
	 * Counts memoised for the request.
	 *
	 * @var array{tracked:int, queued:int, waiting:int, failed:int, orphans:int, skipped:int}|null
	 */
	private static ?array $memo = null;

	/**
	 * Answers of has_row_at() for the request, so the screen and the diagnostics share one query each.
	 *
	 * @var array<string,bool>
	 */
	private static array $row_memo = array();

	/**
	 * Forget the memoised counts.
	 */
	public static function reset_memo(): void {
		self::$memo     = null;
		self::$row_memo = array();
	}

	/**
	 * The counts, from one query on the posts table.
	 *
	 * @return array{tracked:int, queued:int, waiting:int, failed:int, orphans:int, skipped:int}
	 */
	public static function counts(): array {
		if ( null !== self::$memo ) {
			return self::$memo;
		}
		global $wpdb;
		$table = Lifecycle::table( 'posts' );
		$where = self::orphan_where();
		$row   = $wpdb->get_row( "SELECT SUM(gone = 0) AS tracked, SUM(queued = 1) AS queued, SUM(queued = 1 AND gone = 0) AS waiting, SUM(state = 'failed' AND gone = 0) AS failed, SUM(state = 'skipped' AND gone = 0) AS skipped, SUM({$where}) AS orphans FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row   = is_array( $row ) ? $row : array();

		$memo       = array(
			'tracked' => (int) ( $row['tracked'] ?? 0 ),
			'queued'  => (int) ( $row['queued'] ?? 0 ),
			'waiting' => (int) ( $row['waiting'] ?? 0 ),
			'failed'  => (int) ( $row['failed'] ?? 0 ),
			'orphans' => (int) ( $row['orphans'] ?? 0 ),
			'skipped' => (int) ( $row['skipped'] ?? 0 ),
		);
		self::$memo = $memo;
		return $memo;
	}

	/**
	 * The SQL condition for an orphan on the posts table (no alias): tracked, not left out, no inbound
	 * links, not in a menu, and not the static front page or posts page.
	 */
	public static function orphan_where(): string {
		$where = 'gone = 0 AND left_out = 0 AND in_links = 0 AND in_menu = 0';
		if ( 'page' === get_option( 'show_on_front' ) ) {
			$special = array_filter( array( (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) ) );
			if ( $special ) {
				$where .= ' AND post_id NOT IN (' . implode( ',', array_map( 'intval', $special ) ) . ')';
			}
		}
		return $where;
	}

	/**
	 * The status header.
	 *
	 * @return array{colour: string, text: string, fix: string, link: string}
	 */
	public static function header(): array {
		$state = State::get();
		$built = '1' === (string) get_option( 'perflinking_built' );

		if ( '' !== (string) ( $state['table_error'] ?? '' ) ) {
			/* translators: %s: the database error. */
			return self::line( 'red', sprintf( __( "The plugin's tables could not be created: %s", 'performant-internal-linking' ), $state['table_error'] ) );
		}

		// Before the first inventory there are no rows to count.
		$counts = $built ? self::counts() : array(
			'tracked' => 0,
			'queued'  => 0,
			'waiting' => 0,
			'failed'  => 0,
			'orphans' => 0,
			'skipped' => 0,
		);

		$line = self::stale_drain( $state, $counts )
			?? self::failed( $counts )
			?? self::stopped( $state )
			?? ( $built ? self::at_cap( $state, $counts ) : null )
			?? self::types_changed( $state );
		if ( null !== $line ) {
			return $line;
		}
		return $built ? self::green( $state, $counts ) : self::line( 'grey', __( 'No index yet. Build index reads your published posts on this server, a few at a time. Nothing leaves your site.', 'performant-internal-linking' ) );
	}

	/**
	 * Build a header.
	 *
	 * @param string $colour Colour.
	 * @param string $text   Text.
	 * @param string $fix    The fix.
	 * @param string $link   Where to look.
	 * @return array{colour: string, text: string, fix: string, link: string}
	 */
	private static function line( string $colour, string $text, string $fix = '', string $link = '' ): array {
		return array(
			'colour' => $colour,
			'text'   => $text,
			'fix'    => $fix,
			'link'   => $link,
		);
	}

	/**
	 * Line 2: changed posts wait and nothing is draining them.
	 *
	 * @param array<string,mixed> $state  The state.
	 * @param array<string,int>   $counts The counts.
	 * @return array{colour: string, text: string, fix: string, link: string}|null
	 */
	private static function stale_drain( array $state, array $counts ): ?array {
		if ( $counts['queued'] < 1 || Runner::is_running( 'index' ) || Runner::is_running( 'scan' ) ) {
			return null;
		}
		if ( time() - (int) ( $state['drain_ran'] ?? 0 ) <= self::STALE_DRAIN ) {
			return null;
		}
		return self::line(
			'amber',
			sprintf(
				/* translators: %d: number of changed posts. */
				_n(
					'Background tasks are not running, so %d changed post is waiting. Check Site Health → Status, or press Rebuild index.',
					'Background tasks are not running, so %d changed posts are waiting. Check Site Health → Status, or press Rebuild index.',
					$counts['queued'],
					'performant-internal-linking'
				),
				$counts['queued']
			)
		);
	}

	/**
	 * Line 3: posts that could not be read.
	 *
	 * @param array<string,int> $counts The counts.
	 * @return array{colour: string, text: string, fix: string, link: string}|null
	 */
	private static function failed( array $counts ): ?array {
		if ( $counts['failed'] < 1 ) {
			return null;
		}
		/* translators: %d: number of posts. */
		$text = sprintf( _n( '%d post could not be read', '%d posts could not be read', $counts['failed'], 'performant-internal-linking' ), $counts['failed'] );
		return self::line( 'amber', $text, '', admin_url( 'tools.php?page=performant-internal-linking&view=not-read' ) );
	}

	/**
	 * Line 4: the last index run stopped on an error.
	 *
	 * @param array<string,mixed> $state The state.
	 * @return array{colour: string, text: string, fix: string, link: string}|null
	 */
	private static function stopped( array $state ): ?array {
		if ( 'error' !== ( $state['last_result'] ?? '' ) ) {
			return null;
		}
		/* translators: %s: the error. */
		return self::line( 'amber', sprintf( __( 'The last index run stopped: %s. Press Rebuild index.', 'performant-internal-linking' ), (string) ( $state['last_error'] ?? '' ) ) );
	}

	/**
	 * Line 5: a table is at its cap.
	 *
	 * @param array<string,mixed> $state  The state.
	 * @param array<string,int>   $counts The counts.
	 * @return array{colour: string, text: string, fix: string, link: string}|null
	 */
	private static function at_cap( array $state, array $counts ): ?array {
		$total = (int) ( $state['total'] ?? 0 );
		if ( $counts['tracked'] >= Posts::cap() && $total > $counts['tracked'] ) {
			return self::line(
				'amber',
				/* translators: 1: posts in the index, 2: posts on the site. */
				sprintf( __( '%1$d of %2$d posts are in the index', 'performant-internal-linking' ), $counts['tracked'], $total ),
				__( 'Raise the limit with the `perflinking_max_posts` filter.', 'performant-internal-linking' )
			);
		}
		$tables = array(
			'phrases' => array( 'perflinking_max_phrases', self::DEFAULT_PHRASES, __( 'phrases', 'performant-internal-linking' ) ),
			'links'   => array( 'perflinking_max_link_rows', self::DEFAULT_LINKROWS, __( 'links', 'performant-internal-linking' ) ),
		);
		foreach ( $tables as $name => list( $filter, $default, $label ) ) {
			$cap = max( 1, (int) apply_filters( $filter, $default ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
			if ( self::has_row_at( $name, $cap - 1 ) ) {
				return self::line(
					'amber',
					/* translators: 1: phrases or links, 2: the row limit. */
					sprintf( __( 'The %1$s table is full (%2$d rows), so newer posts may be missing from suggestions or counts', 'performant-internal-linking' ), $label, $cap ),
					/* translators: %s: the filter name. */
					sprintf( __( 'Raise the limit with the `%s` filter.', 'performant-internal-linking' ), $filter )
				);
			}
		}
		return null;
	}

	/**
	 * Whether a table has a row at an offset, without counting.
	 *
	 * @param string $table  Table name.
	 * @param int    $offset Offset.
	 */
	private static function has_row_at( string $table, int $offset ): bool {
		global $wpdb;
		$key = $table . ':' . $offset;
		if ( ! isset( self::$row_memo[ $key ] ) ) {
			self::$row_memo[ $key ] = null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1 OFFSET %d', Lifecycle::table( $table ), $offset ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return self::$row_memo[ $key ];
	}

	/**
	 * Line 6: the content types changed.
	 *
	 * @param array<string,mixed> $state The state.
	 * @return array{colour: string, text: string, fix: string, link: string}|null
	 */
	private static function types_changed( array $state ): ?array {
		return empty( $state['types_changed'] ) ? null : self::line( 'amber', __( 'Content types changed. Rebuild the index to apply.', 'performant-internal-linking' ) );
	}

	/**
	 * Line 7: the index is built.
	 *
	 * @param array<string,mixed> $state  The state.
	 * @param array<string,int>   $counts The counts.
	 * @return array{colour: string, text: string, fix: string, link: string}
	 */
	private static function green( array $state, array $counts ): array {
		$when = (int) ( $state['last_run'] ?? 0 ) ? (int) $state['last_run'] : (int) ( $state['drain_ran'] ?? 0 );
		$date = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $when );
		$text = sprintf(
			/* translators: 1: date, 2: posts, 3: orphans. */
			__( 'Index built %1$s: %2$d posts, %3$d orphans.', 'performant-internal-linking' ),
			(string) $date,
			$counts['tracked'],
			$counts['orphans']
		);
		if ( $counts['waiting'] > 0 ) {
			/* translators: %d: number of posts. */
			$text .= ' ' . sprintf( __( '%d waiting to be read.', 'performant-internal-linking' ), $counts['waiting'] );
		}
		return self::line( 'green', $text );
	}
}

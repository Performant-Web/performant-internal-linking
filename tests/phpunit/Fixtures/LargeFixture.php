<?php
/**
 * The large fixture (SPEC §12 "linking-large"): thousands of minimal posts with their index rows seeded directly.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Fixtures;

use InvalidArgumentException;
use Performant\InternalLinking\Lifecycle;

/**
 * Writes straight to the tables in multi-row INSERTs: no wp_insert_post(), no hooks, no index run.
 * Post number n (1 to count) has id first_id + n - 1.
 */
final class LargeFixture {

	const META_KEY   = '_perflinking_fixture';
	const META_VALUE = 'large';
	const BATCH      = 1000;
	const MIN_COUNT  = 30;
	const BASE_TIME  = '2026-01-01 00:00:00';
	const LINKS_EACH = 10;
	const LONG_WORDS = 25;
	const LONG_PARAS = 200;

	/**
	 * Garden words: no filler words, none ending in a plural "s", so Normalizer keeps each as one term.
	 */
	const WORDS = 'rose tulip daisy lily orchid fern moss ivy hedge lawn shed trowel spade rake hoe fork pot basket bench pond path gate fence latch arbor border meadow herb basil thyme mint sage parsley chive carrot radish pea bean leek onion beet kale squash apple pear plum cherry peach grape berry';

	/**
	 * Removes any earlier large fixture, then creates `$count` posts with their rows.
	 *
	 * @param int $count Number of posts, at least MIN_COUNT.
	 * @return array{first_id:int, last_id:int, long_id:int}
	 * @throws InvalidArgumentException When the count is too small for the link rules.
	 */
	public static function create( int $count = 20000 ): array {
		if ( $count < self::MIN_COUNT ) {
			throw new InvalidArgumentException( 'The large fixture needs at least ' . (int) self::MIN_COUNT . ' posts.' ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		global $wpdb;
		Lifecycle::ensure();
		self::remove();
		$first = 1 + (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$last  = $first + $count - 1;
		$now   = current_time( 'mysql', true );

		foreach ( array_chunk( range( 1, $count ), self::BATCH ) as $numbers ) {
			$posts = array();
			$meta  = array();
			$rows  = array();
			foreach ( $numbers as $n ) {
				$id      = $first + $n - 1;
				$long    = $id === $last;
				$content = $long ? self::long_content() : self::short_content( $n );
				$words   = $long ? self::LONG_WORDS * self::LONG_PARAS : str_word_count( wp_strip_all_tags( $content ) );
				$date    = gmdate( 'Y-m-d H:i:s', strtotime( self::BASE_TIME . ' UTC' ) + $n * MINUTE_IN_SECONDS );
				$posts[] = self::post_values( $id, $n, $date, $content );
				$meta[]  = '(' . $id . ",'" . self::META_KEY . "','" . self::META_VALUE . "')";
				$rows[]  = '(' . $id . ",'post','" . $date . "','indexed',0,0," . $words . ",10,0,0,'" . $now . "')";
			}
			self::insert( $wpdb->posts, '(ID,post_author,post_date,post_date_gmt,post_content,post_title,post_excerpt,post_status,comment_status,ping_status,post_password,post_name,to_ping,pinged,post_modified,post_modified_gmt,post_content_filtered,post_parent,guid,menu_order,post_type,post_mime_type,comment_count)', $posts );
			self::insert( $wpdb->postmeta, '(post_id,meta_key,meta_value)', $meta );
			self::insert( Lifecycle::table( 'posts' ), '(post_id,post_type,modified,state,queued,gone,words,out_internal,out_external,in_links,indexed)', $rows );
			self::insert( Lifecycle::table( 'phrases' ), '(post_id,source,phrase,terms,pos,key_hash)', self::phrase_rows( $numbers, $first ) );
			self::insert( Lifecycle::table( 'links' ), '(source_id,target_id,n)', self::link_rows( $numbers, $first, $count ) );
		}
		self::set_in_links( $first, $last );
		wp_cache_flush();
		return array(
			'first_id' => $first,
			'last_id'  => $last,
			'long_id'  => $last,
		);
	}

	/**
	 * Deletes every large-fixture post, its meta and its table rows, in batches. Other posts stay.
	 */
	public static function remove(): void {
		global $wpdb;
		$meta = "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT " . self::BATCH;
		while ( true ) {
			$ids = $wpdb->get_col( $wpdb->prepare( $meta, self::META_KEY, self::META_VALUE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $ids ) {
				break;
			}
			$list = implode( ',', array_map( 'intval', $ids ) );
			$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'phrases' ) . " WHERE post_id IN ({$list})" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'posts' ) . " WHERE post_id IN ({$list})" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'links' ) . " WHERE source_id IN ({$list}) OR target_id IN ({$list})" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$list})" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ({$list})" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		wp_cache_flush();
	}

	/**
	 * Runs one multi-row INSERT.
	 *
	 * @param string   $table   Table name.
	 * @param string   $columns Column list in brackets.
	 * @param string[] $values  Row tuples, already escaped.
	 */
	private static function insert( string $table, string $columns, array $values ): void {
		global $wpdb;
		if ( $values ) {
			$wpdb->query( "INSERT INTO {$table} {$columns} VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/**
	 * One wp_posts tuple.
	 *
	 * @param int    $id      Post id.
	 * @param int    $n       Post number.
	 * @param string $date    GMT date, also the local one.
	 * @param string $content Block markup.
	 */
	private static function post_values( int $id, int $n, string $date, string $content ): string {
		$title = esc_sql( self::title( $n ) );
		return '(' . $id . ",0,'{$date}','{$date}','" . esc_sql( $content ) . "','{$title}','','publish','closed','closed','','large-fixture-{$n}','','','{$date}','{$date}','',0,'',0,'post','',0)";
	}

	/**
	 * "Large fixture <n> <word> <word>": two garden words chosen by n.
	 *
	 * @param int $n Post number.
	 */
	private static function title( int $n ): string {
		return 'Large fixture ' . $n . ' ' . self::word( $n ) . ' ' . self::word( intdiv( $n, 50 ) + $n * 7 + 3 );
	}

	/**
	 * A word from the list.
	 *
	 * @param int $i Any index.
	 */
	private static function word( int $i ): string {
		$words = explode( ' ', self::WORDS );
		return $words[ $i % 50 ];
	}

	/**
	 * One paragraph block of about 20 words.
	 *
	 * @param int $n Post number.
	 */
	private static function short_content( int $n ): string {
		return self::paragraph( $n, 20 );
	}

	/**
	 * Paragraph block of `$words` words starting at an offset in the list.
	 *
	 * @param int $offset Where in the list to start.
	 * @param int $words  Word count.
	 */
	private static function paragraph( int $offset, int $words ): string {
		$text = array();
		for ( $i = 0; $i < $words; $i++ ) {
			$text[] = self::word( $offset * 7 + $i );
		}
		return '<!-- wp:paragraph --><p>' . implode( ' ', $text ) . '</p><!-- /wp:paragraph -->';
	}

	/**
	 * The long post: 200 paragraphs of 25 words, 5,000 terms.
	 */
	private static function long_content(): string {
		$out = '';
		for ( $j = 0; $j < self::LONG_PARAS; $j++ ) {
			$out .= self::paragraph( $j, self::LONG_WORDS );
		}
		return $out;
	}

	/**
	 * Six phrase tuples per post: the title phrase once per neighbouring pair, then keyword pairs.
	 * The title has five terms (large, fixture, n, two words), so four pairs and two keywords.
	 *
	 * @param int[] $numbers Post numbers of the batch.
	 * @param int   $first   First id.
	 * @return string[]
	 */
	private static function phrase_rows( array $numbers, int $first ): array {
		$out = array();
		foreach ( $numbers as $n ) {
			$id    = $first + $n - 1;
			$terms = array( 'large', 'fixture', (string) $n, self::word( $n ), self::word( intdiv( $n, 50 ) + $n * 7 + 3 ) );
			$title = implode( ' ', $terms );
			for ( $i = 0; $i < 4; $i++ ) {
				$out[] = '(' . $id . ",'title','{$title}',5,{$i},'" . md5( $terms[ $i ] . ' ' . $terms[ $i + 1 ] ) . "')";
			}
			for ( $i = 1; $i <= 2; $i++ ) {
				$pair  = self::word( $n + 2 * $i ) . ' ' . self::word( $n + 2 * $i + 1 );
				$out[] = '(' . $id . ",'keyword','{$pair}',2,0,'" . md5( $pair ) . "')";
			}
		}
		return $out;
	}

	/**
	 * Ten link tuples per post. Targets are numbers (n * 7 + k * 13) mod count, plus one, for k = 1, 2, ...,
	 * skipping the post itself, repeats and every target whose number is a multiple of ten (the orphans,
	 * which no formula of this shape would otherwise leave) until ten are found.
	 *
	 * @param int[] $numbers Post numbers of the batch.
	 * @param int   $first   First id.
	 * @param int   $count   Number of posts.
	 * @return string[]
	 */
	private static function link_rows( array $numbers, int $first, int $count ): array {
		$out   = array();
		$limit = $count + self::LINKS_EACH;
		foreach ( $numbers as $n ) {
			$seen  = array();
			$found = 0;
			for ( $k = 1; $found < self::LINKS_EACH && $k <= $limit; $k++ ) {
				$target = ( $n * 7 + $k * 13 ) % $count + 1;
				if ( $target === $n || 0 === $target % 10 || isset( $seen[ $target ] ) ) {
					continue;
				}
				$seen[ $target ] = true;
				++$found;
				$out[] = '(' . ( $first + $n - 1 ) . ',' . ( $first + $target - 1 ) . ',1)';
			}
		}
		return $out;
	}

	/**
	 * Sets `in_links` from the links table for the fixture's posts.
	 *
	 * @param int $first First id.
	 * @param int $last  Last id.
	 */
	private static function set_in_links( int $first, int $last ): void {
		global $wpdb;
		$posts = Lifecycle::table( 'posts' );
		$links = Lifecycle::table( 'links' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$posts} p JOIN (SELECT target_id, COUNT(*) AS c FROM {$links} WHERE source_id BETWEEN %d AND %d GROUP BY target_id) l ON l.target_id = p.post_id SET p.in_links = l.c WHERE p.post_id BETWEEN %d AND %d", $first, $last, $first, $last ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}

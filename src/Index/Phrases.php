<?php
/**
 * Build a post's phrases and keep the phrases table.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Index;

use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Text\Normalizer;

/**
 * SPEC §8 F1 "Phrases". Reads no content and hooks nothing: the indexer calls it.
 */
final class Phrases {

	const DEFAULT_CAP = 200000;

	const SCORES = array(
		'keyword' => 100,
		'seo'     => 90,
		'title'   => 80,
		'heading' => 40,
	);

	/**
	 * The phrases of one post, best source first for equal terms.
	 *
	 * @param \WP_Post   $post     The post.
	 * @param string[]   $headings Heading texts from Text\Extractor.
	 * @param Normalizer $n        The normalizer.
	 * @return list<array{source: string, phrase: string, terms: int, pos: int, key_hash: string}>
	 */
	public static function build( \WP_Post $post, array $headings, Normalizer $n ): array {
		if ( '1' === (string) get_post_meta( $post->ID, '_perflinking_left_out', true ) ) {
			return array();
		}
		$candidates = array();
		foreach ( array_slice( self::keywords( $post->ID ), 0, 10 ) as $keyword ) {
			$candidates[] = array( 'keyword', $n->terms( $keyword ), 1, 6 );
		}
		foreach ( self::seo_keywords( $post->ID ) as $keyword ) {
			$candidates[] = array( 'seo', $n->terms( $keyword ), 1, 6 );
		}
		$candidates[] = array( 'title', array_slice( $n->terms( $post->post_title ), 0, 10 ), 2, 10 );
		foreach ( array_slice( $headings, 0, 20 ) as $heading ) {
			$candidates[] = array( 'heading', $n->terms( (string) $heading ), 2, 6 );
		}

		$best = array();
		foreach ( $candidates as list( $source, $terms, $min, $max ) ) {
			$count  = count( $terms );
			$phrase = implode( ' ', $terms );
			if ( $count < $min || $count > $max || strlen( $phrase ) > 255 ) {
				continue;
			}
			if ( 1 === $count && mb_strlen( $terms[0] ) < 3 ) {
				continue;
			}
			if ( ! isset( $best[ $phrase ] ) || self::SCORES[ $source ] > self::SCORES[ $best[ $phrase ][0] ] ) {
				$best[ $phrase ] = array( $source, $terms );
			}
		}

		$rows = array();
		foreach ( $best as $phrase => list( $source, $terms ) ) {
			array_push( $rows, ...self::rows( $source, $phrase, $terms ) );
		}
		return $rows;
	}

	/**
	 * Replaces a post's rows. All of a post's phrases are stored or none, at the cap.
	 *
	 * @param int                                   $post_id The post.
	 * @param array<int, array<string, int|string>> $rows    From build().
	 * @throws \RuntimeException On a database error.
	 */
	public static function replace( int $post_id, array $rows ): void {
		global $wpdb;
		$table = Lifecycle::table( 'phrases' );
		$wpdb->delete( $table, array( 'post_id' => $post_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::check( $wpdb );
		if ( ! $rows ) {
			return;
		}
		$cap = (int) apply_filters( 'perflinking_max_phrases', self::DEFAULT_CAP );
		if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) + count( $rows ) > $cap ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return;
		}
		$values = array();
		foreach ( $rows as $row ) {
			$values[] = $wpdb->prepare( '(%d, %s, %s, %d, %d, %s)', $post_id, $row['source'], $row['phrase'], $row['terms'], $row['pos'], $row['key_hash'] );
		}
		$wpdb->query( "INSERT INTO {$table} (post_id, source, phrase, terms, pos, key_hash) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		self::check( $wpdb );
	}

	/**
	 * Throws when the last query failed.
	 *
	 * @param \wpdb $wpdb The database.
	 * @throws \RuntimeException On an error.
	 */
	private static function check( \wpdb $wpdb ): void {
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}

	/**
	 * The stored keywords: a list of strings, anything else is none.
	 *
	 * @param int $post_id The post.
	 * @return list<string>
	 */
	private static function keywords( int $post_id ): array {
		$value = get_post_meta( $post_id, '_perflinking_keywords', true );
		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : array();
	}

	/**
	 * The SEO plugins' focus keywords, read only: Yoast SEO's first, then Rank Math's, each split at commas.
	 * A part repeated (ignoring case) is dropped, and 5 parts at most are kept. Nothing is written to either key.
	 *
	 * @param int $post_id The post.
	 * @return list<string>
	 */
	private static function seo_keywords( int $post_id ): array {
		$parts = array();
		foreach ( array( '_yoast_wpseo_focuskw', 'rank_math_focus_keyword' ) as $key ) {
			$value = get_post_meta( $post_id, $key, true );
			if ( is_string( $value ) ) {
				$parts = array_merge( $parts, explode( ',', $value ) );
			}
		}
		$seen     = array();
		$keywords = array();
		foreach ( $parts as $part ) {
			$part   = trim( $part );
			$folded = mb_strtolower( $part );
			if ( '' === $part || isset( $seen[ $folded ] ) ) {
				continue;
			}
			$seen[ $folded ] = true;
			$keywords[]      = $part;
			if ( count( $keywords ) === 5 ) {
				break;
			}
		}
		return $keywords;
	}

	/**
	 * Rows for one phrase: a title of four or more terms is stored once per neighbouring pair.
	 *
	 * @param string   $source The source.
	 * @param string   $phrase Terms joined by spaces.
	 * @param string[] $terms  The terms.
	 * @return list<array{source: string, phrase: string, terms: int, pos: int, key_hash: string}>
	 */
	private static function rows( string $source, string $phrase, array $terms ): array {
		$count = count( $terms );
		$make  = static function ( int $pos, string $key ) use ( $source, $phrase, $count ): array {
			return array(
				'source'   => $source,
				'phrase'   => $phrase,
				'terms'    => $count,
				'pos'      => $pos,
				'key_hash' => md5( $key ),
			);
		};
		if ( 1 === $count ) {
			return array( $make( 0, $terms[0] ) );
		}
		if ( 'title' !== $source || $count < 4 ) {
			return array( $make( 0, $terms[0] . ' ' . $terms[1] ) );
		}
		$rows = array();
		for ( $i = 0; $i < $count - 1; $i++ ) {
			$rows[] = $make( $i, $terms[ $i ] . ' ' . $terms[ $i + 1 ] );
		}
		return $rows;
	}
}

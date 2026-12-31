<?php
/**
 * Finds where stored phrases occur in text (SPEC F3 "Matching").
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Suggest;

use Performant\InternalLinking\Index\Phrases;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Text\Normalizer;

/**
 * Plain text matching, no model. It finds every occurrence; the Ranker drops, orders and limits.
 */
final class Matcher {

	const MAX_TERMS  = 5000;
	const MAX_ANCHOR = 120;
	const GROUP      = 1000;

	/**
	 * The normalizer.
	 *
	 * @var Normalizer
	 */
	private $normalizer;

	/**
	 * Constructor.
	 *
	 * @param Normalizer $normalizer The site's normalizer.
	 */
	public function __construct( Normalizer $normalizer ) {
		$this->normalizer = $normalizer;
	}

	/**
	 * Finds every place a stored phrase occurs.
	 *
	 * @param array<int, array{key: string, runs: list<array{text: string, start: int}>}> $texts     Texts, in reading order.
	 * @param int|null                                                                    $target_id Only this target's phrases.
	 * @return array{matches: list<array<string, mixed>>, partial: bool}
	 * @throws \RuntimeException On a database error.
	 */
	public function match( array $texts, ?int $target_id = null ): array {
		list( $units, $partial ) = $this->units( $texts );
		$keys                    = $this->keys( $units );
		if ( ! $keys ) {
			return array(
				'matches' => array(),
				'partial' => $partial,
			);
		}
		$rows    = $this->lookup( array_keys( $keys ), $target_id );
		$matches = array();
		foreach ( $units as $unit ) {
			array_push( $matches, ...$this->scan( $unit, $rows ) );
		}
		return array(
			'matches' => $matches,
			'partial' => $partial,
		);
	}

	/**
	 * Cuts the texts into segments, reading at most 5,000 terms.
	 *
	 * @param array<int, array<string, mixed>> $texts The texts.
	 * @return array{0: list<array<string, mixed>>, 1: bool} Units (one per segment) and whether the rest was left unread.
	 */
	private function units( array $texts ): array {
		$units = array();
		$taken = 0;
		foreach ( $texts as $text ) {
			foreach ( $text['runs'] as $run ) {
				foreach ( $this->normalizer->segments( $run['text'] ) as $segment ) {
					$room = self::MAX_TERMS - $taken;
					if ( count( $segment ) > $room ) {
						if ( $room > 0 ) {
							$units[] = $this->unit( $text['key'], $run, array_slice( $segment, 0, $room ) );
						}
						return array( $units, true );
					}
					$taken  += count( $segment );
					$units[] = $this->unit( $text['key'], $run, $segment );
				}
			}
		}
		return array( $units, false );
	}

	/**
	 * One segment with where it came from.
	 *
	 * @param string                           $key     The text's key.
	 * @param array{text: string, start: int}  $run     Its run.
	 * @param array<int, array<string, mixed>> $segment Terms with offsets in the run.
	 * @return array<string, mixed>
	 */
	private function unit( string $key, array $run, array $segment ): array {
		return array(
			'key'     => $key,
			'run'     => $run,
			'segment' => $segment,
		);
	}

	/**
	 * The distinct hashes of terms and of neighbouring pairs.
	 *
	 * @param array<int, array<string, mixed>> $units Segments.
	 * @return array<string, true>
	 */
	private function keys( array $units ): array {
		$keys = array();
		foreach ( $units as $unit ) {
			$segment = $unit['segment'];
			foreach ( $segment as $i => $word ) {
				$keys[ md5( $word['term'] ) ] = true;
				if ( isset( $segment[ $i + 1 ] ) ) {
					$keys[ md5( $word['term'] . ' ' . $segment[ $i + 1 ]['term'] ) ] = true;
				}
			}
		}
		return $keys;
	}

	/**
	 * Phrase rows by key hash, in groups of 1,000 keys.
	 *
	 * @param string[] $hashes    Key hashes.
	 * @param int|null $target_id Only this target.
	 * @return array<string, list<array<string, mixed>>>
	 * @throws \RuntimeException On a database error.
	 */
	private function lookup( array $hashes, ?int $target_id ): array {
		global $wpdb;
		$table = Lifecycle::table( 'phrases' );
		$found = array();
		foreach ( array_chunk( $hashes, self::GROUP ) as $group ) {
			$marks = implode( ',', array_fill( 0, count( $group ), '%s' ) );
			$args  = $group;
			$sql   = "SELECT post_id, source, phrase, terms, pos, key_hash FROM {$table} WHERE key_hash IN ({$marks})";
			if ( null !== $target_id ) {
				$sql   .= ' AND post_id = %d';
				$args[] = $target_id;
			}
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
				throw new \RuntimeException( $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
			foreach ( $rows as $row ) {
				$found[ $row['key_hash'] ][] = $row;
			}
		}
		return $found;
	}

	/**
	 * The matches in one segment.
	 *
	 * A phrase whose score does not depend on where it is found is reported once, at its first place in
	 * the text, and leaves $rows: the Ranker keeps only the earliest of equal scores for a target, and
	 * a common word would otherwise match once per occurrence per phrase (SPEC §6 4, §10).
	 *
	 * @param array<string, mixed>                            $unit A segment.
	 * @param array<string, array<int, array<string, mixed>>> $rows Phrase rows by key hash; found phrases are removed.
	 * @return list<array<string, mixed>>
	 */
	private function scan( array $unit, array &$rows ): array {
		$segment = $unit['segment'];
		$terms   = array_column( $segment, 'term' );
		$found   = array();
		foreach ( $terms as $i => $term ) {
			$single = md5( $term );
			foreach ( $rows[ $single ] ?? array() as $k => $row ) {
				if ( 1 === (int) $row['terms'] && $row['phrase'] === $term ) {
					$hit     = $this->make( $unit, $row, $i, $i, $row['phrase'], (int) Phrases::SCORES[ $row['source'] ] );
					$found[] = $hit;
					$this->settle( $rows, $single, $k, $hit );
				}
			}
			if ( ! isset( $terms[ $i + 1 ] ) ) {
				continue;
			}
			$pair = md5( $term . ' ' . $terms[ $i + 1 ] );
			foreach ( $rows[ $pair ] ?? array() as $k => $row ) {
				$span = $this->pair_hit( $terms, $i, $row );
				if ( $span ) {
					$hit     = $this->make( $unit, $row, $span[0], $span[1], implode( ' ', array_slice( $terms, $span[0], $span[1] - $span[0] + 1 ) ), $span[2] );
					$found[] = $hit;
					if ( 'title' !== $row['source'] || (int) $row['terms'] < 4 ) {
						$this->settle( $rows, $pair, $k, $hit );
					}
				}
			}
		}
		return $this->finish( $found );
	}

	/**
	 * Stops looking for a phrase row once it has a match that finish() keeps.
	 *
	 * @param array<string, array<int, array<string, mixed>>> $rows  Phrase rows by key hash.
	 * @param string                                          $hash  The row's key hash.
	 * @param int                                             $index The row's place in its list.
	 * @param array<string, mixed>                            $found Its match.
	 */
	private function settle( array &$rows, string $hash, int $index, array $found ): void {
		if ( mb_strlen( $found['anchor'] ) <= self::MAX_ANCHOR ) {
			unset( $rows[ $hash ][ $index ] );
		}
	}

	/**
	 * Checks a phrase against the text around a found pair.
	 *
	 * @param string[]             $terms Segment terms.
	 * @param int                  $i     Position of the pair.
	 * @param array<string, mixed> $row   The phrase row.
	 * @return array{0: int, 1: int, 2: int}|null First and last term position, and the score.
	 */
	private function pair_hit( array $terms, int $i, array $row ): ?array {
		$phrase = explode( ' ', $row['phrase'] );
		$n      = count( $phrase );
		$pos    = (int) $row['pos'];
		$score  = (int) Phrases::SCORES[ $row['source'] ];
		if ( 1 === $n || ( $phrase[ $pos ] ?? '' ) !== $terms[ $i ] || ( $phrase[ $pos + 1 ] ?? '' ) !== $terms[ $i + 1 ] ) {
			return null;
		}
		if ( 'title' !== $row['source'] || $n < 4 ) {
			if ( 0 !== $pos || array_slice( $terms, $i, $n ) !== $phrase ) {
				return null;
			}
			return array( $i, $i + $n - 1, $score );
		}
		$left  = $i;
		$right = $i + 1;
		while ( $left > 0 && $pos - ( $i - $left ) > 0 && $terms[ $left - 1 ] === $phrase[ $pos - ( $i - $left ) - 1 ] ) {
			--$left;
		}
		while ( isset( $terms[ $right + 1 ], $phrase[ $pos + ( $right - $i ) + 1 ] ) && $terms[ $right + 1 ] === $phrase[ $pos + ( $right - $i ) + 1 ] ) {
			++$right;
		}
		$stretch = $right - $left + 1;
		if ( $stretch < max( 3, (int) ceil( $n / 2 ) ) ) {
			return null;
		}
		return array( $left, $right, (int) floor( 80 * $stretch / $n ) );
	}

	/**
	 * One match, or null when its anchor is too long.
	 *
	 * @param array<string, mixed> $unit  The segment.
	 * @param array<string, mixed> $row   The phrase row.
	 * @param int                  $from  First term position.
	 * @param int                  $to    Last term position.
	 * @param string               $terms The matched terms.
	 * @param int                  $score The score.
	 * @return array<string, mixed>
	 */
	private function make( array $unit, array $row, int $from, int $to, string $terms, int $score ): array {
		$first  = $unit['segment'][ $from ]['start'];
		$last   = $unit['segment'][ $to ]['end'];
		$anchor = substr( $unit['run']['text'], $first, $last - $first );
		return array(
			'key'       => $unit['key'],
			'target_id' => (int) $row['post_id'],
			'source'    => $row['source'],
			'score'     => $score,
			'terms'     => $terms,
			'phrase'    => $row['phrase'],
			'start'     => $unit['run']['start'] + $first,
			'end'       => $unit['run']['start'] + $last,
			'anchor'    => $anchor,
		);
	}

	/**
	 * Drops long anchors and repeats, and puts the matches in text order.
	 *
	 * @param list<array<string, mixed>> $found Matches of one segment.
	 * @return list<array<string, mixed>>
	 */
	private function finish( array $found ): array {
		$unique = array();
		foreach ( $found as $match ) {
			if ( mb_strlen( $match['anchor'] ) > self::MAX_ANCHOR ) {
				continue;
			}
			$id            = implode( '|', array( $match['target_id'], $match['source'], $match['phrase'], $match['start'], $match['end'] ) );
			$unique[ $id ] = $match;
		}
		$unique = array_values( $unique );
		usort(
			$unique,
			static function ( $a, $b ) {
				return array( $a['start'], $a['end'] ) <=> array( $b['start'], $b['end'] );
			}
		);
		return $unique;
	}
}

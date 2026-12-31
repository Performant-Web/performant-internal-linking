<?php
/**
 * Chooses the suggestions for one post (SPEC §8 F3 "Choosing").
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Suggest;

use Performant\InternalLinking\Index\Links;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Settings;
use Performant\InternalLinking\Text\Extractor;
use Performant\InternalLinking\Text\Normalizer;

/**
 * Runs the extractor and the matcher, then applies the checks, drop rules, order and limit.
 * It does not touch HTTP and does not build the editor's html.
 */
final class Ranker {

	const DEFAULT_MAX = 10;
	const CONTEXT     = 60;

	/**
	 * The normalizer.
	 *
	 * @var Normalizer
	 */
	private $normalizer;

	/**
	 * The matcher.
	 *
	 * @var Matcher
	 */
	private $matcher;

	/**
	 * Constructor.
	 *
	 * @param Normalizer|null $normalizer The site's normalizer by default.
	 */
	public function __construct( ?Normalizer $normalizer = null ) {
		$this->normalizer = $normalizer ?? Normalizer::for_site();
		$this->matcher    = new Matcher( $this->normalizer );
	}

	/**
	 * Suggestions for one source post.
	 *
	 * @param \WP_Post              $source The post being edited.
	 * @param array<string, string> $texts  Key (block id, or '' for saved content) to HTML.
	 * @return array{state: string, links: int, limit: int, partial: bool, suggestions: list<array<string, mixed>>}
	 * @throws \RuntimeException On a database error.
	 */
	public function suggest( \WP_Post $source, array $texts ): array {
		$limit  = (int) Settings::get()['link_limit'];
		$result = array(
			'state'       => 'ok',
			'links'       => 0,
			'limit'       => $limit,
			'partial'     => false,
			'suggestions' => array(),
		);
		if ( '1' === (string) get_post_meta( $source->ID, '_perflinking_left_out', true ) ) {
			$result['state'] = 'left_out';
			return $result;
		}
		$extractor = new Extractor();
		$extracted = array();
		$hrefs     = array();
		foreach ( $texts as $key => $html ) {
			$one         = $extractor->extract( (string) $html );
			$hrefs       = array_merge( $hrefs, $one['links'] );
			$extracted[] = array(
				'key'  => (string) $key,
				'runs' => $one['runs'],
			);
		}

		$internal        = $this->internal( $hrefs );
		$result['links'] = count( $internal );
		if ( $result['links'] >= $limit ) {
			$result['state'] = 'at_limit';
			return $result;
		}
		$found = $this->matcher->match( $extracted );
		$kept  = $this->drop( $found['matches'], $source, $internal );
		$best  = $this->order( $this->best( $kept, array_keys( $texts ) ), $this->max() );

		$result['partial']     = $found['partial'];
		$result['suggestions'] = $this->filter( $this->fields( $best, $texts ), $source->ID );
		return $result;
	}

	/**
	 * The best match for one target in one source's texts, with F3 drop rules 2 (a link in the texts to the
	 * target's permalink) and 4 (ignored phrases). The search for a target (F5) uses this, so matching is the
	 * same code everywhere (SPEC §9). The caller has applied the rules it can in SQL.
	 *
	 * @param array<string, string> $texts     Key to HTML.
	 * @param int                   $target_id The target.
	 * @return array{source: string, score: int, anchor: string, before: string, after: string}|null
	 */
	public function best_for_target( array $texts, int $target_id ): ?array {
		$extractor = new Extractor();
		$extracted = array();
		$hrefs     = array();
		foreach ( $texts as $key => $html ) {
			$one         = $extractor->extract( (string) $html );
			$hrefs       = array_merge( $hrefs, $one['links'] );
			$extracted[] = array(
				'key'  => (string) $key,
				'runs' => $one['runs'],
			);
		}
		$found = $this->matcher->match( $extracted, $target_id )['matches'];
		if ( ! $found || $this->linked_urls( array( $target_id ), $this->internal( $hrefs ) ) ) {
			return null;
		}
		$ignore = $this->ignored();
		$kept   = array_filter(
			$found,
			static function ( $hit ) use ( $ignore, $target_id ) {
				return (int) $hit['target_id'] === $target_id
					&& ! in_array( $hit['phrase'], $ignore, true )
					&& ! in_array( $hit['terms'], $ignore, true );
			}
		);
		$best   = $this->best( array_values( $kept ), array_keys( $texts ) );
		if ( ! $best ) {
			return null;
		}
		$html = (string) ( $texts[ $best[0]['key'] ] ?? '' );
		return array(
			'source' => (string) $best[0]['source'],
			'score'  => (int) $best[0]['score'],
			'anchor' => (string) $best[0]['anchor'],
		) + $this->context( $html, $best[0] );
	}

	/**
	 * The text around a match: 60 characters each side.
	 *
	 * @param string               $html  The text the match is in.
	 * @param array<string, mixed> $hit  The match.
	 * @return array{before: string, after: string}
	 */
	private function context( string $html, array $hit ): array {
		return array(
			'before' => mb_substr( $this->plain( substr( $html, 0, $hit['start'] ) ), -self::CONTEXT ),
			'after'  => mb_substr( $this->plain( substr( $html, $hit['end'] ) ), 0, self::CONTEXT ),
		);
	}

	/**
	 * The hrefs that point into this site.
	 *
	 * @param string[] $hrefs Every href in the texts.
	 * @return string[]
	 */
	public function internal( array $hrefs ): array {
		return array_values(
			array_filter(
				$hrefs,
				static function ( $href ) {
					return 'internal' === Links::classify( (string) $href );
				}
			)
		);
	}

	/**
	 * The most suggestions to return: 1 to 50.
	 */
	private function max(): int {
		return max( 1, min( 50, (int) apply_filters( 'perflinking_max_suggestions', self::DEFAULT_MAX ) ) );
	}

	/**
	 * Applies drop rules 1 to 4, in order.
	 *
	 * @param list<array<string, mixed>> $matches  Every match.
	 * @param \WP_Post                   $source   The source.
	 * @param string[]                   $internal The internal hrefs in the texts.
	 * @return list<array<string, mixed>> Matches with the target's row added as 'row'.
	 * @throws \RuntimeException On a database error.
	 */
	private function drop( array $matches, \WP_Post $source, array $internal ): array {
		if ( ! $matches ) {
			return array();
		}
		$rows = $this->candidates( array_values( array_unique( array_column( $matches, 'target_id' ) ) ), $source->ID );
		$kept = array();
		foreach ( $matches as $hit ) {
			if ( isset( $rows[ $hit['target_id'] ] ) ) {
				$hit['row'] = $rows[ $hit['target_id'] ];
				$kept[]     = $hit;
			}
		}
		if ( ! $kept ) {
			return array();
		}
		$skip   = array_flip( $this->linked_ids( $source->ID ) );
		$urls   = $this->linked_urls( array_keys( $rows ), $internal );
		$gone   = array_map( 'intval', (array) get_post_meta( $source->ID, '_perflinking_dismissed', true ) );
		$skip  += array_flip( $gone ) + array_flip( $urls );
		$ignore = $this->ignored();
		return array_values(
			array_filter(
				$kept,
				function ( $hit ) use ( $skip, $ignore ) {
					return ! isset( $skip[ $hit['target_id'] ] )
						&& ! in_array( $hit['phrase'], $ignore, true )
						&& ! in_array( $hit['terms'], $ignore, true );
				}
			)
		);
	}

	/**
	 * Rule 1: the posts-table rows of candidates that may be targets, by post id.
	 *
	 * @param int[] $ids       Candidate ids.
	 * @param int   $source_id The source.
	 * @return array<int, array<string, mixed>>
	 * @throws \RuntimeException On a database error.
	 */
	private function candidates( array $ids, int $source_id ): array {
		global $wpdb;
		$table = Lifecycle::table( 'posts' );
		$list  = implode( ',', array_map( 'intval', $ids ) ); // Integers only; prepare() is slow with thousands of placeholders.
		$rows  = $wpdb->get_results( "SELECT post_id, in_links, modified FROM {$table} WHERE gone = 0 AND left_out = 0 AND post_id IN ({$list})", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->check_error( $rows );
		$out = array();
		foreach ( $rows as $row ) {
			if ( (int) $row['post_id'] !== $source_id ) {
				$out[ (int) $row['post_id'] ] = $row;
			}
		}
		return $out;
	}

	/**
	 * Rule 2: targets the source's links-table rows already include.
	 *
	 * @param int $source_id The source.
	 * @return int[]
	 * @throws \RuntimeException On a database error.
	 */
	private function linked_ids( int $source_id ): array {
		global $wpdb;
		$table = Lifecycle::table( 'links' );
		$rows  = $wpdb->get_col( $wpdb->prepare( "SELECT target_id FROM {$table} WHERE source_id = %d", $source_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->check_error( $rows );
		return array_map( 'intval', $rows );
	}

	/**
	 * Rule 2: candidates whose permalink one of the texts' links equals.
	 *
	 * @param int[]    $ids      Candidate ids.
	 * @param string[] $internal Internal hrefs in the texts.
	 * @return int[]
	 */
	public function linked_urls( array $ids, array $internal ): array {
		if ( ! $internal ) {
			return array();
		}
		$wanted = array();
		foreach ( $internal as $href ) {
			$wanted[ $this->bare_url( \WP_Http::make_absolute_url( trim( $href ), home_url( '/' ) ) ) ] = true;
		}
		_prime_post_caches( $ids, false, false );
		$found = array();
		foreach ( $ids as $id ) {
			if ( isset( $wanted[ $this->bare_url( (string) get_permalink( $id ) ) ] ) ) {
				$found[] = $id;
			}
		}
		return $found;
	}

	/**
	 * A URL without scheme, fragment, query string and trailing slash.
	 *
	 * @param string $url URL.
	 */
	private function bare_url( string $url ): string {
		$url = (string) strtok( (string) strtok( $url, '#' ), '?' );
		return strtolower( rtrim( (string) preg_replace( '#^https?://#i', '', $url ), '/' ) );
	}

	/**
	 * Rule 4: the ignored phrases as space-joined terms.
	 *
	 * @return string[]
	 */
	private function ignored(): array {
		$out = array();
		foreach ( Settings::get()['ignored'] as $phrase ) {
			$terms = $this->normalizer->terms( $phrase );
			if ( $terms ) {
				$out[] = implode( ' ', $terms );
			}
		}
		return $out;
	}

	/**
	 * One match per target: the highest score, then the earliest.
	 *
	 * @param list<array<string, mixed>> $matches Kept matches.
	 * @param array<int, int|string>     $keys    Text keys in the order given.
	 * @return list<array<string, mixed>>
	 */
	private function best( array $matches, array $keys ): array {
		$order = array_flip( array_map( 'strval', $keys ) );
		$best  = array();
		foreach ( $matches as $match ) {
			$id = $match['target_id'];
			if ( isset( $best[ $id ] ) ) {
				$a = array( -$match['score'], $order[ $match['key'] ] ?? 0, $match['start'] );
				$b = array( -$best[ $id ]['score'], $order[ $best[ $id ]['key'] ] ?? 0, $best[ $id ]['start'] );
				if ( $a >= $b ) {
					continue;
				}
			}
			$best[ $id ] = $match;
		}
		return array_values( $best );
	}

	/**
	 * The first $limit of the matches by: score desc, target in_links asc, target modified desc, target id asc.
	 * Only the first few are wanted, so it keeps a short sorted list rather than sorting every target.
	 *
	 * @param list<array<string, mixed>> $best  One match per target.
	 * @param int                        $limit How many to keep.
	 * @return list<array<string, mixed>>
	 */
	private function order( array $best, int $limit ): array {
		$before = static function ( $a, $b ) {
			return array( $b['score'], (int) $a['row']['in_links'], $b['row']['modified'], $a['target_id'] )
				<=> array( $a['score'], (int) $b['row']['in_links'], $a['row']['modified'], $b['target_id'] );
		};
		/**
		 * The best so far, in order.
		 *
		 * @var list<array<string, mixed>> $top
		 */
		$top = array();
		foreach ( $best as $hit ) {
			$at = count( $top );
			if ( $at >= $limit && $before( $hit, $top[ $at - 1 ] ) >= 0 ) {
				continue;
			}
			while ( $at > 0 && $before( $hit, $top[ $at - 1 ] ) < 0 ) {
				--$at;
			}
			array_splice( $top, $at, 0, array( $hit ) );
			$top = array_slice( $top, 0, $limit );
		}
		return $top;
	}

	/**
	 * The suggestion fields.
	 *
	 * @param list<array<string, mixed>> $best  The kept matches.
	 * @param array<string, string>      $texts The texts.
	 * @return list<array<string, mixed>>
	 */
	private function fields( array $best, array $texts ): array {
		if ( ! $best ) {
			return array();
		}
		_prime_post_caches( array_column( $best, 'target_id' ), false, false );
		$out = array();
		foreach ( $best as $match ) {
			$html  = (string) ( $texts[ $match['key'] ] ?? '' );
			$out[] = array(
				'target_id' => $match['target_id'],
				'title'     => get_the_title( $match['target_id'] ),
				'url'       => (string) get_permalink( $match['target_id'] ),
				'source'    => $match['source'],
				'score'     => $match['score'],
				'anchor'    => $match['anchor'],
			) + $this->context( $html, $match ) + array(
				'in_links' => (int) $match['row']['in_links'],
				'key'      => $match['key'],
				'start'    => $match['start'],
				'end'      => $match['end'],
			);
		}
		return $out;
	}

	/**
	 * Tags stripped, entities decoded, whitespace runs collapsed.
	 *
	 * @param string $html Part of a text.
	 */
	private function plain( string $html ): string {
		// The markers keep wp_strip_all_tags() from trimming the space next to the anchor.
		$text = wp_strip_all_tags( '|' . mb_scrub( $html ) . '|' );
		$text = html_entity_decode( substr( $text, 1, -1 ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return (string) preg_replace( '/\s+/u', ' ', $text );
	}

	/**
	 * Runs the filter; it may remove or reorder, never add.
	 *
	 * @param list<array<string, mixed>> $items     The suggestions.
	 * @param int                        $source_id The source.
	 * @return list<array<string, mixed>>
	 */
	private function filter( array $items, int $source_id ): array {
		$given    = array_column( $items, 'target_id' );
		$filtered = apply_filters( 'perflinking_suggestions', $items, $source_id );
		if ( ! is_array( $filtered ) ) {
			return $items;
		}
		return array_values(
			array_filter(
				$filtered,
				static function ( $item ) use ( $given ) {
					return is_array( $item ) && isset( $item['target_id'] ) && in_array( $item['target_id'], $given, true );
				}
			)
		);
	}

	/**
	 * Throws when the last query failed.
	 *
	 * @param mixed $rows What the query returned.
	 * @throws \RuntimeException With the database's message.
	 */
	private function check_error( $rows ): void {
		global $wpdb;
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			throw new \RuntimeException( $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}
}

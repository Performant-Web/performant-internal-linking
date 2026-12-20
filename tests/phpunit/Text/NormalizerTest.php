<?php
/**
 * Tests for Text\Normalizer (SPEC F1).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Text;

use Performant\InternalLinking\Text\Normalizer;
use WP_UnitTestCase;

/**
 * Covers terms, segments and word counts.
 */
class NormalizerTest extends WP_UnitTestCase {

	private function en(): Normalizer {
		return new Normalizer( 'en_US' );
	}

	public function test_plural_rules(): void {
		$cases = array(
			'roses'     => 'rose',
			'rose'      => 'rose',
			'policies'  => 'policy',
			'glass'     => 'glass',
			'focus'     => 'focus',
			'boxes'     => 'boxe',
			'plays'     => 'play',
			'secateurs' => 'secateur',
		);
		foreach ( $cases as $in => $out ) {
			$this->assertSame( array( $out ), $this->en()->terms( $in ), $in );
		}
	}

	public function test_terms_english(): void {
		$n = $this->en();
		$this->assertSame( array( 'rose', 'pruning', 'guide' ), $n->terms( 'Rose Pruning Guide' ) );
		$this->assertSame( array( 'choose', 'best', 'secateur', 'garden' ), $n->terms( 'How to Choose the Best Secateurs for Your Garden' ) );
		$this->assertSame( array( 'member', 'rose', 'note' ), $n->terms( 'Members&#8217; Rose Notes' ) );
		$this->assertSame( array( 'rose', 'cafe' ), $n->terms( "Roses\u{2019} Café\u{2019}s" ) );
		$this->assertSame( array(), $n->terms( "it's" ) );
		$this->assertSame( array( 'us' ), $n->terms( 'about us' ) );
		$this->assertSame( array( 'cafe', 'creme' ), $n->terms( 'Café Crème' ) );
		$this->assertSame( array( str_repeat( 'a', 40 ) ), $n->terms( str_repeat( 'a', 45 ) ) );
	}

	public function test_stop_word_file(): void {
		$list  = 'a, about, also, am, an, and, are, as, at, be, been, being, but, by, can, could, did, do, does, for, from, had, has, have, here, how, i, if, in, into, is, it, its, just, me, more, most, my, no, not, of, on, or, our, out, over, should, so, than, that, the, their, them, then, there, these, they, this, those, to, under, up, very, was, we, were, what, when, where, which, who, why, will, with, would, you, your';
		$words = include dirname( __DIR__, 3 ) . '/src/data/stopwords-en.php';
		$this->assertCount( 77, $words );
		$this->assertSame( explode( ', ', $list ), $words );
	}

	public function test_other_locale(): void {
		$n = new Normalizer( 'de_DE' );
		$this->assertSame( array( 'rosen', 'und', 'die', 'garten' ), $n->terms( 'Rosen und die Gärten' ) );
		$filter = static function () {
			return array( 'und', 'die' );
		};
		add_filter( 'perflinking_stop_words', $filter );
		$n = new Normalizer( 'de_DE' );
		remove_filter( 'perflinking_stop_words', $filter );
		$this->assertSame( array( 'rosen', 'garten' ), $n->terms( 'Rosen und die Gärten' ) );
	}

	public function test_other_locale_cuts_at_40_and_keeps_plurals(): void {
		$n = new Normalizer( 'de_DE' );
		$this->assertSame( array( str_repeat( 'a', 40 ) ), $n->terms( str_repeat( 'a', 45 ) ) );
		$this->assertSame( array( 'rosen' ), $n->terms( 'Rosen' ) );
	}

	public function test_segments_split_sentences(): void {
		$segs = $this->en()->segments( 'We sell tools for pruning. Roses are extra.' );
		$this->assertCount( 2, $segs );
		$this->assertSame( 'pruning', end( $segs[0] )['term'] );
		$this->assertSame( 'rose', $segs[1][0]['term'] );
	}

	public function test_segment_offsets_span_filler_words(): void {
		$run  = 'Good pruning of roses starts';
		$segs = $this->en()->segments( $run );
		$this->assertSame( array( 'good', 'pruning', 'rose', 'start' ), array_column( $segs[0], 'term' ) );
		$this->assertSame( 'pruning of roses', substr( $run, $segs[0][1]['start'], $segs[0][2]['end'] - $segs[0][1]['start'] ) );
	}

	public function test_every_break_ends_a_segment(): void {
		foreach ( array( ',', ';', ':', '!', '?', '(', ')', '"', '“', '”', '–', '—', "\n", "\r" ) as $b ) {
			$this->assertCount( 2, $this->en()->segments( "pruning{$b}gardens" ), $b );
		}
	}

	public function test_offsets_point_at_original_bytes(): void {
		$run  = 'naïve café’s pruning';
		$segs = $this->en()->segments( $run );
		$this->assertCount( 3, $segs[0] );
		$words = array( 'naïve', 'café’s', 'pruning' );
		foreach ( $segs[0] as $i => $t ) {
			$this->assertSame( $words[ $i ], substr( $run, $t['start'], $t['end'] - $t['start'] ) );
		}
	}

	public function test_word_count_and_invalid_utf8(): void {
		$this->assertSame( 8, $this->en()->word_count( 'Good pruning of roses starts with sharp tools.' ) );
		$this->assertSame( array( 'ro', 'ses', 'rose' ), $this->en()->terms( "ro\xFFses roses" ) );
		// mb_scrub() turns the bad byte into "?", which ends a segment.
		$run  = "good \xFF pruning";
		$segs = $this->en()->segments( $run );
		$this->assertSame( array( array( 'good' ), array( 'pruning' ) ), array_map( fn( $s ) => array_column( $s, 'term' ), $segs ) );
		$scrubbed = mb_scrub( $run );
		$this->assertSame( array( 0, 4 ), array( $segs[0][0]['start'], $segs[0][0]['end'] ) );
		$this->assertSame( array( 7, 14 ), array( $segs[1][0]['start'], $segs[1][0]['end'] ) );
		$this->assertSame( 'pruning', substr( $scrubbed, 7, 7 ) );
	}
}

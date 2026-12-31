<?php
/**
 * Tests for the matcher.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Suggest;

use Performant\InternalLinking\Index\Indexer;
use Performant\InternalLinking\Index\Links;
use Performant\InternalLinking\Index\Phrases;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Suggest\Matcher;
use Performant\InternalLinking\Tests\Fixtures\LinkingFixture;
use Performant\InternalLinking\Text\Extractor;
use Performant\InternalLinking\Text\Normalizer;
use WP_UnitTestCase;

/**
 * Covers Suggest\Matcher.
 */
class MatcherTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
		global $wpdb;
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DELETE FROM ' . Lifecycle::table( $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		}
		Links::reset_memo();
	}

	private function text( array $runs, string $key = '' ): array {
		return array(
			'key'  => $key,
			'runs' => $runs,
		);
	}

	private function run_of( string $text ): array {
		return array(
			'text'  => $text,
			'start' => 0,
		);
	}

	private function matcher(): Matcher {
		return new Matcher( new Normalizer( 'en_US' ) );
	}

	private function add( string $title, ?array $keywords = null ): int {
		$id = self::factory()->post->create( array( 'post_title' => $title ) );
		if ( null !== $keywords ) {
			update_post_meta( $id, '_perflinking_keywords', $keywords );
		}
		Phrases::replace( $id, Phrases::build( get_post( $id ), array(), new Normalizer( 'en_US' ) ) );
		return $id;
	}

	/**
	 * Matches a paragraph's text.
	 *
	 * @param string   $html   Inner HTML of the paragraph.
	 * @param int|null $target Only this target.
	 * @return array{0: array, 1: string} The result and the content.
	 */
	private function match_html( string $html, ?int $target = null ): array {
		$content = '<p>' . $html . '</p>';
		$runs    = ( new Extractor() )->extract( $content )['runs'];
		return array( $this->matcher()->match( array( $this->text( $runs ) ), $target ), $content );
	}

	public function test_fixture_matches_saved_content_of_e(): void {
		global $wpdb;
		update_option( 'home', 'http://garden.test' );
		$this->set_permalink_structure( '/%postname%/' );
		$ids = LinkingFixture::create();
		foreach ( array( 'A', 'B', 'C', 'D', 'E', 'F', 'G' ) as $key ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				Lifecycle::table( 'posts' ),
				array(
					'post_id'   => $ids[ $key ],
					'post_type' => get_post_type( $ids[ $key ] ),
					'modified'  => '2026-01-01 00:00:00',
					'state'     => 'new',
					'queued'    => 1,
				)
			);
			( new Indexer( new Extractor(), new Normalizer( 'en_US' ) ) )->read( $ids[ $key ] );
		}
		$runs   = ( new Extractor() )->extract( get_post( $ids['E'] )->post_content )['runs'];
		$result = $this->matcher()->match( array( $this->text( $runs ) ) );
		$got    = array();
		foreach ( $result['matches'] as $m ) {
			$got[ array_search( $m['target_id'], $ids, true ) ] = array( $m['source'], $m['score'], $m['anchor'] );
		}
		ksort( $got );
		$this->assertFalse( $result['partial'] );
		$this->assertSame(
			array(
				'A' => array( 'keyword', 100, 'pruning of roses' ),
				'B' => array( 'title', 60, 'choose the best secateurs' ),
				'C' => array( 'seo', 90, 'compost heap' ),
				'D' => array( 'title', 80, 'shipping policy' ),
			),
			$got
		);
		$this->assertCount( 4, $result['matches'] );
	}

	public function test_segments_and_offsets(): void {
		$a = $this->add( 'Unrelated Heading', array( 'pruning roses' ) );

		list( $r ) = $this->match_html( 'We sell tools for pruning. Roses are extra.' );
		$this->assertSame( array(), $r['matches'] );
		list( $r, $c ) = $this->match_html( 'We sell tools for pruning roses.' );
		$this->assertCount( 1, $r['matches'] );
		$m = $r['matches'][0];
		$this->assertSame( array( $a, 'pruning roses' ), array( $m['target_id'], $m['anchor'] ) );
		$this->assertSame( 'pruning roses', substr( $c, $m['start'], $m['end'] - $m['start'] ) );
		list( $r ) = $this->match_html( 'pruning <em>roses</em>' );
		$this->assertSame( array(), $r['matches'] );
		list( $r, $c ) = $this->match_html( 'pruning <em>roses</em> and pruning roses' );
		$this->assertCount( 1, $r['matches'] );
		$this->assertSame( strrpos( $c, 'pruning roses' ), $r['matches'][0]['start'] );
	}

	public function test_long_titles(): void {
		$this->add( 'Amber Birch Cedar Dahlia Elder Fennel' );
		list( $r ) = $this->match_html( 'See birch cedar here.' );
		$this->assertSame( array(), $r['matches'] );
		list( $r ) = $this->match_html( 'See birch cedar dahlia here.' );
		$this->assertCount( 1, $r['matches'] );
		$this->assertSame( 40, $r['matches'][0]['score'] );
		$this->assertSame( 'birch cedar dahlia', $r['matches'][0]['terms'] );

		$this->add( 'Garlic Hazel Iris Jasmine Kale Lotus Mango Nettle Olive Pansy Quince Rue' );
		list( $r ) = $this->match_html( 'Garlic hazel iris jasmine here.' );
		$this->assertSame( array(), $r['matches'] );
		list( $r ) = $this->match_html( 'Garlic hazel iris jasmine kale here.' );
		$this->assertCount( 1, $r['matches'] );
		$this->assertSame( 40, $r['matches'][0]['score'] );
	}

	public function test_entities_shortcodes_and_long_anchors(): void {
		$this->add( 'Other One', array( 'pruning roses' ) );
		$this->add( 'Other Two', array( 'gallery' ) );
		list( $r ) = $this->match_html( 'pruning &amp; roses' );
		$this->assertSame( array(), $r['matches'] );
		list( $r ) = $this->match_html( '[gallery ids="1"]' );
		$this->assertSame( array(), $r['matches'] );
		list( $r ) = $this->match_html( 'pruning ' . str_repeat( 'the ', 27 ) . 'roses' );
		$this->assertSame( array(), $r['matches'] );
		list( $r ) = $this->match_html( 'pruning ' . str_repeat( 'the ', 26 ) . 'roses' );
		$this->assertCount( 1, $r['matches'] );
	}

	public function test_target_filter(): void {
		$a = $this->add( 'Other One', array( 'pruning roses' ) );
		$this->add( 'Other Two', array( 'compost' ) );
		list( $r ) = $this->match_html( 'pruning roses and compost' );
		$this->assertCount( 2, $r['matches'] );
		list( $r ) = $this->match_html( 'pruning roses and compost', $a );
		$this->assertSame( array( $a ), array_column( $r['matches'], 'target_id' ) );
	}

	public function test_a_phrase_that_occurs_again_is_reported_once_at_its_first_place(): void {
		$a         = $this->add( 'Other One', array( 'compost' ) );
		$b         = $this->add( 'Pruning Roses', array() );
		list( $r ) = $this->match_html( 'compost first, pruning roses next, then compost and pruning roses again' );
		$this->assertSame( array( $a, $b ), array_column( $r['matches'], 'target_id' ) );
		$this->assertSame( array( 3, 18 ), array_column( $r['matches'], 'start' ) );
	}

	/**
	 * A text of n distinct terms.
	 *
	 * @param int $n How many.
	 */
	private function terms_text( int $n ): array {
		$words = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$words[] = 't' . $i;
		}
		return array( $this->text( array( $this->run_of( implode( ' ', $words ) ) ), 'b1' ) );
	}

	public function test_term_limit_and_queries(): void {
		$this->add( 'Other One', array( 't100' ) );
		$this->add( 'Other Two', array( 't5500' ) );
		$result = $this->matcher()->match( $this->terms_text( 6000 ) );
		$this->assertTrue( $result['partial'] );
		$this->assertSame( array( 't100' ), array_column( $result['matches'], 'anchor' ) );
	}

	public function test_query_budget(): void {
		global $wpdb;
		$before = $wpdb->num_queries;
		$result = $this->matcher()->match( $this->terms_text( 5000 ) );
		$this->assertFalse( $result['partial'] );
		$this->assertLessThanOrEqual( 10, $wpdb->num_queries - $before );
		$before = $wpdb->num_queries;
		$this->assertSame( array(), $this->matcher()->match( array() )['matches'] );
		$this->assertSame( $before, $wpdb->num_queries );
	}
}

<?php
/**
 * Tests for the phrases index.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Index;

use Performant\InternalLinking\Index\Phrases;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Tests\Fixtures\LinkingFixture;
use Performant\InternalLinking\Text\Normalizer;
use WP_UnitTestCase;

/**
 * Covers Index\Phrases.
 */
class PhrasesTest extends WP_UnitTestCase {

	/**
	 * Fixture ids.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'phrases' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$this->ids = LinkingFixture::create();
	}

	private function build( string $key, array $headings = array() ): array {
		return Phrases::build( get_post( $this->ids[ $key ] ), $headings, new Normalizer( 'en_US' ) );
	}

	private function make_post( string $title, $keywords = null ): \WP_Post {
		$id = self::factory()->post->create( array( 'post_title' => $title ) );
		if ( null !== $keywords ) {
			update_post_meta( $id, '_perflinking_keywords', $keywords );
		}
		return get_post( $id );
	}

	private function row_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table( 'phrases' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	public function test_a_gives_keyword_and_title(): void {
		$rows = $this->build( 'A' );
		$this->assertSame( array( 'keyword', 'pruning rose' ), array( $rows[0]['source'], $rows[0]['phrase'] ) );
		$this->assertSame( array( 'title', 'rose pruning guide', 3, 0 ), array( $rows[1]['source'], $rows[1]['phrase'], $rows[1]['terms'], $rows[1]['pos'] ) );
		$this->assertSame( md5( 'rose pruning' ), $rows[1]['key_hash'] );
		$this->assertCount( 2, $rows );
	}

	public function test_b_title_is_stored_per_pair(): void {
		$rows = $this->build( 'B' );
		$this->assertCount( 3, $rows );
		$keys = array( md5( 'choose best' ), md5( 'best secateur' ), md5( 'secateur garden' ) );
		foreach ( $rows as $i => $row ) {
			$this->assertSame( 'choose best secateur garden', $row['phrase'] );
			$this->assertSame( 4, $row['terms'] );
			$this->assertSame( $i, $row['pos'] );
			$this->assertSame( $keys[ $i ], $row['key_hash'] );
		}
	}

	public function test_c_gives_seo_and_heading_and_no_title(): void {
		$rows = $this->build( 'C', array( 'Turning the heap weekly' ) );
		$this->assertCount( 2, $rows );
		$this->assertSame( array( 'seo', 'compost heap', 0, md5( 'compost heap' ) ), array( $rows[0]['source'], $rows[0]['phrase'], $rows[0]['pos'], $rows[0]['key_hash'] ) );
		$this->assertSame( array( 'heading', 'turning heap weekly' ), array( $rows[1]['source'], $rows[1]['phrase'] ) );
	}

	/**
	 * A post with the given SEO meta and a one-word title, so it has no title phrase.
	 *
	 * @param array<string, mixed> $meta Meta key => value.
	 */
	private function make_seo_post( array $meta ): \WP_Post {
		$post = $this->make_post( 'Sheds' );
		foreach ( $meta as $key => $value ) {
			update_post_meta( $post->ID, $key, $value );
		}
		return get_post( $post->ID );
	}

	/**
	 * The phrases of the seo source, in stored order.
	 *
	 * @param array<int, array<string, int|string>> $rows From build().
	 * @return string[]
	 */
	private function seo_phrases( array $rows ): array {
		return array_values( array_column( array_filter( $rows, fn( $row ) => 'seo' === $row['source'] ), 'phrase' ) );
	}

	public function test_rank_math_gives_five_seo_phrases(): void {
		$post = $this->make_seo_post( array( 'rank_math_focus_keyword' => 'garden shed, tool rack, , potting bench, seed tray, cold frame, raised bed' ) );
		$rows = Phrases::build( $post, array(), new Normalizer( 'en_US' ) );
		$this->assertSame( array( 'garden shed', 'tool rack', 'potting bench', 'seed tray', 'cold frame' ), $this->seo_phrases( $rows ) );
	}

	public function test_yoast_and_rank_math_share_one_list_without_repeats(): void {
		$post = $this->make_seo_post(
			array(
				'_yoast_wpseo_focuskw'    => 'garden shed',
				'rank_math_focus_keyword' => 'garden shed, tool rack, , potting bench, seed tray, cold frame, raised bed',
			)
		);
		$rows = Phrases::build( $post, array(), new Normalizer( 'en_US' ) );
		$this->assertSame( array( 'garden shed', 'tool rack', 'potting bench', 'seed tray', 'cold frame' ), $this->seo_phrases( $rows ) );
	}

	public function test_seo_part_of_seven_terms_is_not_stored(): void {
		$post = $this->make_seo_post( array( '_yoast_wpseo_focuskw' => 'one two three four five six seven, tool rack' ) );
		$rows = Phrases::build( $post, array(), new Normalizer( 'en_US' ) );
		$this->assertSame( array( 'tool rack' ), $this->seo_phrases( $rows ) );
	}

	public function test_seo_equal_to_keyword_keeps_keyword_only(): void {
		$post = $this->make_seo_post(
			array(
				'_perflinking_keywords' => array( 'rose pruning' ),
				'_yoast_wpseo_focuskw'  => 'Rose Pruning',
			)
		);
		$rows = Phrases::build( $post, array(), new Normalizer( 'en_US' ) );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'keyword', $rows[0]['source'] );
	}

	public function test_no_seo_meta_gives_no_seo_row(): void {
		$post = $this->make_seo_post( array( '_yoast_wpseo_focuskw' => array( 'garden shed' ) ) );
		$this->assertSame( array(), $this->seo_phrases( Phrases::build( $post, array(), new Normalizer( 'en_US' ) ) ) );
		$post = $this->make_post( 'Garden tips' );
		$this->assertSame( array(), $this->seo_phrases( Phrases::build( $post, array(), new Normalizer( 'en_US' ) ) ) );
	}

	public function test_left_out_post_with_seo_meta_gives_none(): void {
		$post = $this->make_seo_post(
			array(
				'_perflinking_left_out' => '1',
				'_yoast_wpseo_focuskw'  => 'garden shed',
			)
		);
		$this->assertSame( array(), Phrases::build( $post, array(), new Normalizer( 'en_US' ) ) );
	}

	public function test_build_writes_no_meta(): void {
		$post   = $this->make_seo_post( array( '_yoast_wpseo_focuskw' => 'garden shed' ) );
		$before = get_post_meta( $post->ID );
		Phrases::build( $post, array(), new Normalizer( 'en_US' ) );
		$this->assertSame( $before, get_post_meta( $post->ID ) );
	}

	public function test_left_out_gives_none(): void {
		$this->assertSame( array(), $this->build( 'F', array( 'Some heading here' ) ) );
	}

	public function test_g_title(): void {
		$rows = $this->build( 'G' );
		$this->assertSame( 'tool care', $rows[0]['phrase'] );
	}

	public function test_keyword_equal_to_title_keeps_keyword_only(): void {
		$rows = Phrases::build( $this->make_post( 'Rose Pruning', array( 'rose pruning' ) ), array(), new Normalizer( 'en_US' ) );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'keyword', $rows[0]['source'] );
	}

	public function test_long_title_stores_ten_terms(): void {
		$post = $this->make_post( 'alpha bravo charlie delta echo foxtrot golf hotel india juliet kilo lima' );
		$rows = Phrases::build( $post, array(), new Normalizer( 'en_US' ) );
		$this->assertCount( 9, $rows );
		$this->assertSame( 10, $rows[0]['terms'] );
	}

	public function test_out_of_range_phrases_are_not_stored(): void {
		$post = $this->make_post( 'Winners', array( 'one two three four five six seven', 'about us', 'invalid' ) );
		$rows = Phrases::build( $post, array(), new Normalizer( 'en_US' ) );
		$this->assertSame( array( 'invalid' ), array_column( $rows, 'phrase' ) );
		$post = $this->make_post( 'Winners', 'not a list' );
		$this->assertSame( array(), Phrases::build( $post, array(), new Normalizer( 'en_US' ) ) );
	}

	public function test_cap_stores_all_or_none(): void {
		$rows = $this->build( 'B' );
		Phrases::replace( $this->ids['G'], $this->build( 'G' ) );
		$cb = fn() => $this->row_count() + 1;
		add_filter( 'perflinking_max_phrases', $cb );
		Phrases::replace( $this->ids['B'], $rows );
		remove_filter( 'perflinking_max_phrases', $cb );
		$this->assertSame( 1, $this->row_count() );
	}

	public function test_replace_swaps_and_empty_removes(): void {
		Phrases::replace( $this->ids['B'], $this->build( 'B' ) );
		Phrases::replace( $this->ids['B'], $this->build( 'B' ) );
		$this->assertSame( 3, $this->row_count() );
		Phrases::replace( $this->ids['B'], array() );
		$this->assertSame( 0, $this->row_count() );
	}
}

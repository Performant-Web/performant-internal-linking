<?php
/**
 * Tests for Content\Inserter (SPEC F3): the link wrap and the perflinking_can_edit answer.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Content;

use InvalidArgumentException;
use Performant\InternalLinking\Content\Inserter;
use WP_UnitTestCase;

/**
 * Covers the byte-range wrap, its escaping and the edit permission filter.
 */
class InserterTest extends WP_UnitTestCase {

	/**
	 * Wraps the first occurrence of a needle.
	 *
	 * @param string $html   Post content.
	 * @param string $needle Text to link.
	 * @param string $url    Target permalink.
	 * @return string
	 */
	private function wrap_first( string $html, string $needle, string $url ): string {
		$start = strpos( $html, $needle );
		return Inserter::wrap( $html, $start, $start + strlen( $needle ), $url );
	}

	public function test_wraps_the_byte_range_and_nothing_else(): void {
		$html   = 'Good pruning of roses starts with sharp tools.';
		$url    = 'https://example.org/pruning/';
		$result = $this->wrap_first( $html, 'pruning of roses', $url );

		$this->assertSame(
			'Good <a href="https://example.org/pruning/">pruning of roses</a> starts with sharp tools.',
			$result
		);
		$stripped = str_replace( array( '<a href="https://example.org/pruning/">', '</a>' ), '', $result );
		$this->assertSame( $html, $stripped );
	}

	public function test_wraps_the_second_occurrence_and_keeps_markup(): void {
		$html   = 'pruning <em>roses</em> and pruning roses';
		$start  = strrpos( $html, 'pruning roses' );
		$result = Inserter::wrap( $html, $start, $start + strlen( 'pruning roses' ), 'https://example.org/a/' );

		$this->assertSame( 'pruning <em>roses</em> and <a href="https://example.org/a/">pruning roses</a>', $result );
	}

	public function test_escapes_the_url_with_esc_url(): void {
		$html   = 'Read the guide today.';
		$url    = 'https://example.org/?a=1&b="x"';
		$result = $this->wrap_first( $html, 'guide', $url );

		$this->assertSame( 'Read the <a href="' . esc_url( $url ) . '">guide</a> today.', $result );
		$this->assertStringNotContainsString( '"x"', $result );
	}

	public function test_anchor_has_exactly_one_attribute(): void {
		$result = $this->wrap_first( 'Plain words here.', 'words', 'https://example.org/w/' );

		$this->assertMatchesRegularExpression( '/<a href="[^"]+">words<\/a>/', $result );
		$this->assertSame( 1, preg_match_all( '/<a\s[^>]*>/', $result ) );
		$this->assertSame( 1, substr_count( $result, '=' ) );
	}

	public function test_wraps_a_multibyte_anchor_on_its_byte_range(): void {
		$html   = 'A Rosé pruning guide.';
		$result = $this->wrap_first( $html, 'Rosé pruning', 'https://example.org/rose/' );

		$this->assertSame( 'A <a href="https://example.org/rose/">Rosé pruning</a> guide.', $result );
	}

	public function test_rejects_out_of_range_and_empty_ranges(): void {
		$html = 'short text';

		$this->expectException( InvalidArgumentException::class );
		Inserter::wrap( $html, -1, 3, 'https://example.org/' );
	}

	public function test_rejects_end_past_the_string(): void {
		$this->expectException( InvalidArgumentException::class );
		Inserter::wrap( 'short', 0, 6, 'https://example.org/' );
	}

	public function test_rejects_empty_range(): void {
		$this->expectException( InvalidArgumentException::class );
		Inserter::wrap( 'short', 2, 2, 'https://example.org/' );
	}

	public function test_can_edit_is_true_by_default(): void {
		$post = self::factory()->post->create_and_get();

		$this->assertTrue( Inserter::can_edit( $post ) );
	}

	public function test_can_edit_follows_the_filter_for_that_post(): void {
		$post  = self::factory()->post->create_and_get();
		$other = self::factory()->post->create_and_get();
		$seen  = array();
		add_filter(
			'perflinking_can_edit',
			static function ( $can, $p ) use ( $post, &$seen ) {
				$seen[] = $p->ID;
				return $p->ID === $post->ID ? false : $can;
			},
			10,
			2
		);

		$this->assertFalse( Inserter::can_edit( $post ) );
		$this->assertTrue( Inserter::can_edit( $other ) );
		$this->assertSame( array( $post->ID, $other->ID ), $seen );
	}

	public function test_can_edit_and_wrap_make_no_query(): void {
		global $wpdb;
		$post = self::factory()->post->create_and_get();

		$before = $wpdb->num_queries;
		Inserter::can_edit( $post );
		Inserter::wrap( 'Good pruning.', 5, 12, 'https://example.org/' );

		$this->assertSame( $before, $wpdb->num_queries );
	}
}

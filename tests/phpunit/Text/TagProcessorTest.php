<?php
/**
 * Tests the tag processor's token spans and raw text (SPEC §15.1).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Text;

use Performant\InternalLinking\Text\TagProcessor;
use WP_UnitTestCase;

/**
 * Covers Text\TagProcessor on the WordPress version the suite runs on.
 */
class TagProcessorTest extends WP_UnitTestCase {

	/**
	 * Walks every token. Checks each text token's span against its raw text, and collects what the walk saw.
	 *
	 * @param string $html The document.
	 * @return array{texts: string[], rebuilt: string} The raw text of every text token, and the tokens' spans joined in order.
	 */
	private function walk( string $html ): array {
		$processor = new TagProcessor( $html );
		$texts     = array();
		$rebuilt   = '';
		while ( $processor->next_token() ) {
			$span = $processor->token_span();
			$this->assertNotNull( $span );
			$rebuilt .= substr( $html, $span['start'], $span['length'] );
			if ( '#text' === $processor->get_token_type() ) {
				$raw = $processor->raw_text();
				$this->assertSame( substr( $html, $span['start'], $span['length'] ), $raw );
				$texts[] = $raw;
			} else {
				$this->assertNull( $processor->raw_text() );
				$this->assertNull( $processor->text_span() );
			}
		}
		$this->assertNull( $processor->token_span() );
		$this->assertNull( $processor->raw_text() );
		return array(
			'texts'   => $texts,
			'rebuilt' => $rebuilt,
		);
	}

	public function test_block_content_spans_cover_the_document_byte_for_byte() {
		$html   = "<!-- wp:paragraph -->\n<p>Hello <em>big</em> <strong>world</strong> <a href=\"/x\">link</a>.</p>\n<!-- /wp:paragraph -->\n";
		$result = $this->walk( $html );

		$this->assertSame( $html, $result['rebuilt'] );
		$this->assertSame( array( "\n", 'Hello ', 'big', ' ', 'world', ' ', 'link', '.', "\n", "\n" ), $result['texts'] );
	}

	public function test_entities_are_kept_raw_and_modifiable_text_is_decoded() {
		$html      = '<p>Tom &amp; Jerry &#8217;s&nbsp;x</p>';
		$processor = new TagProcessor( $html );
		$this->assertTrue( $processor->next_token() );
		$this->assertTrue( $processor->next_token() );
		$this->assertSame( '#text', $processor->get_token_type() );
		$this->assertSame( 'Tom &amp; Jerry &#8217;s&nbsp;x', $processor->raw_text() );
		$this->assertSame( "Tom & Jerry \u{2019}s\u{a0}x", $processor->get_modifiable_text() );
		$this->assertSame( $processor->raw_text(), substr( $html, $processor->text_span()['start'], $processor->text_span()['length'] ) );
	}

	public function test_offsets_are_bytes_not_characters() {
		$html      = '<p>Café — naïve ’quotes’</p>';
		$processor = new TagProcessor( $html );
		$this->assertTrue( $processor->next_token() );
		$this->assertTrue( $processor->next_token() );
		$span = $processor->text_span();
		$this->assertSame( strpos( $html, 'Café' ), $span['start'] );
		$this->assertSame( strlen( 'Café — naïve ’quotes’' ), $span['length'] );
		$this->assertSame( 'Café — naïve ’quotes’', $processor->raw_text() );
	}

	public function test_script_style_and_textarea_contents_are_not_text_tokens() {
		$html   = '<script>var a = "<b>x</b>";</script><style>p { color: red; }</style><textarea>a &amp; <i>b</i></textarea>';
		$result = $this->walk( $html );

		$this->assertSame( $html, $result['rebuilt'] );
		$this->assertSame( array(), $result['texts'] );
	}

	public function test_malformed_html_does_not_throw() {
		$html   = '<p>Unclosed <b>bold stray < text';
		$result = $this->walk( $html );

		$this->assertNotEmpty( $result['texts'] );
	}

	public function test_a_thousand_text_tokens_are_walked_without_the_bookmark_limit() {
		$html   = str_repeat( '<span>x</span>', 1000 );
		$result = $this->walk( $html );

		$this->assertCount( 1000, $result['texts'] );
		$this->assertSame( $html, $result['rebuilt'] );
	}
}

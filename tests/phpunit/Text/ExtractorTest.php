<?php
/**
 * Tests for Text\Extractor (SPEC F1).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Text;

use Performant\InternalLinking\Text\Extractor;
use WP_UnitTestCase;

/**
 * Covers eligible runs, links and headings.
 */
class ExtractorTest extends WP_UnitTestCase {

	private function para( string $inner ): string {
		return "<!-- wp:paragraph -->\n<p>" . $inner . "</p>\n<!-- /wp:paragraph -->\n";
	}

	/**
	 * Extract and check the offset invariant.
	 *
	 * @param string $content Post content.
	 * @return array<string,mixed>
	 */
	private function run_of( string $content ): array {
		$result = ( new Extractor() )->extract( $content );
		foreach ( $result['runs'] as $run ) {
			$this->assertSame( $run['text'], substr( $content, $run['start'], strlen( $run['text'] ) ) );
		}
		return $result;
	}

	/**
	 * The run texts of some content.
	 *
	 * @param string $content Post content.
	 * @return array<int,string>
	 */
	private function texts( string $content ): array {
		return array_column( $this->run_of( $content )['runs'], 'text' );
	}

	public function test_fixture_e(): void {
		$content = $this->para( 'Good pruning of roses starts with sharp tools.' )
			. "<!-- wp:heading -->\n<h2>Rose pruning guide for beginners</h2>\n<!-- /wp:heading -->\n"
			. $this->para( 'Before you choose the best secateurs, read our shipping policy.' )
			. "<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>prune( roses );</code></pre>\n<!-- /wp:code -->\n"
			. $this->para( 'A compost heap helps, and <a href="https://example.org/">a friend</a> agrees.' );
		$result  = $this->run_of( $content );
		$this->assertSame(
			array(
				'Good pruning of roses starts with sharp tools.',
				'Before you choose the best secateurs, read our shipping policy.',
				'A compost heap helps, and ',
				' agrees.',
			),
			array_column( $result['runs'], 'text' )
		);
		$this->assertSame( array( 'https://example.org/' ), $result['links'] );
		$this->assertSame( array( 'Rose pruning guide for beginners' ), $result['headings'] );
		$this->assertTrue( $result['has_blocks'] );
	}

	public function test_whitespace_only_run_is_not_returned(): void {
		$content = "<!-- wp:paragraph --><p>   </p><!-- /wp:paragraph -->\n\n<!-- wp:paragraph --><p>Rose care</p><!-- /wp:paragraph -->";
		$result  = $this->run_of( $content );
		$this->assertCount( 1, $result['runs'] );
		$this->assertSame( 'Rose care', $result['runs'][0]['text'] );
		$this->assertSame( strpos( $content, 'Rose care' ), $result['runs'][0]['start'] );
	}

	public function test_blocks(): void {
		$this->assertSame( array( 'In a quote' ), $this->texts( "<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\"><!-- wp:paragraph --><p>In a quote</p><!-- /wp:paragraph --></blockquote>\n<!-- /wp:quote -->" ) );
		$this->assertSame( array(), $this->texts( '<!-- wp:html --><div>Raw</div><!-- /wp:html -->' ) );
		$this->assertSame( array(), $this->texts( '<!-- wp:button --><div><a class="x">Click</a></div><!-- /wp:button -->' ) );
		$this->assertSame( array(), $this->texts( '<!-- wp:paragraph --><p><button>Go</button></p><!-- /wp:paragraph -->' ) );
		$this->assertSame( array(), $this->texts( '<!-- wp:paragraph --><p><label>Name</label></p><!-- /wp:paragraph -->' ) );
		$this->assertSame( array(), $this->texts( '<!-- wp:image --><figure><img src="a.png"/><figcaption>Cap</figcaption></figure><!-- /wp:image -->' ) );
		$this->assertSame( array(), $this->texts( '<!-- wp:code --><pre><code>x</code></pre><!-- /wp:code -->' ) );
		$this->assertSame( array(), $this->texts( '<!-- wp:heading --><h2>Head</h2><!-- /wp:heading -->' ) );
	}

	public function test_nested_list_items(): void {
		$content = '<!-- wp:list --><ul><!-- wp:list-item --><li>One<!-- wp:list --><ul><!-- wp:list-item --><li>Two</li><!-- /wp:list-item --></ul><!-- /wp:list --></li><!-- /wp:list-item --></ul><!-- /wp:list -->';
		$this->assertSame( array( 'One', 'Two' ), $this->texts( $content ) );
	}

	public function test_self_closing_block_pushes_nothing(): void {
		$content = '<!-- wp:paragraph --><p>A</p><!-- /wp:paragraph --><!-- wp:separator /--><!-- wp:paragraph --><p>B</p><!-- /wp:paragraph -->';
		$this->assertSame( array( 'A', 'B' ), $this->texts( $content ) );
	}

	public function test_classic_content(): void {
		$this->assertSame( array( 'Plain text here' ), $this->texts( 'Plain text here' ) );
		$this->assertSame( array( 'pruning ', 'roses', ' now' ), $this->texts( 'pruning <em>roses</em> now' ) );
	}

	public function test_inline_tags_split_runs(): void {
		$this->assertSame( array( 'pruning ', 'roses' ), $this->texts( 'pruning <em>roses</em>' ) );
	}

	public function test_entities_and_shortcodes(): void {
		$this->assertSame( array( 'ham ', ' eggs' ), $this->texts( 'ham &amp; eggs' ) );
		$this->assertSame( array( 'See ', ' end' ), $this->texts( 'See [gallery ids="1"] end' ) );
		$this->assertSame( array( 'Keep this ' ), $this->texts( 'Keep this [broken and the rest' ) );
	}

	public function test_multibyte_offsets(): void {
		$this->assertSame( array( 'Café crème ', ' naïve' ), $this->texts( '<p>Café crème &amp; naïve</p>' ) );
	}

	public function test_headings_and_links(): void {
		$content = '';
		for ( $i = 1; $i <= 25; $i++ ) {
			$content .= "<h2>H$i</h2>";
		}
		$this->assertCount( 20, $this->run_of( $content )['headings'] );

		$result = $this->run_of( '<h2>Rose <em>pruning</em> &amp; care</h2><a name="x">n</a><a href="/y">y</a>' );
		$this->assertSame( array( 'Rose pruning & care' ), $result['headings'] );
		$this->assertSame( array( '/y' ), $result['links'] );
		$this->assertFalse( $result['has_blocks'] );
	}

	public function test_empty_and_malformed(): void {
		$this->assertSame(
			array(
				'runs'       => array(),
				'links'      => array(),
				'headings'   => array(),
				'has_blocks' => false,
			),
			( new Extractor() )->extract( '' )
		);
		$this->assertSame( array( 'ok ' ), $this->texts( 'ok <a href="x' ) );
	}
}

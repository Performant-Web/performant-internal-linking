<?php
/**
 * WordPress's HTML tag processor, extended with the byte span and raw bytes of the current token.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Text;

use WP_HTML_Tag_Processor;

/**
 * Text\Extractor reads post content through this class. It never changes the document.
 *
 * The span comes from a bookmark, which WordPress already keeps for each token. The bookmark is released
 * straight away, so a walk over any number of tokens never reaches WordPress's limit on bookmarks.
 */
class TagProcessor extends WP_HTML_Tag_Processor {

	private const BOOKMARK = 'perflinking_token';

	/**
	 * The current token's start offset and length, in bytes of the document.
	 *
	 * @return array{start: int, length: int}|null Null when there is no current token.
	 */
	public function token_span(): ?array {
		if ( null === $this->get_token_type() || ! $this->set_bookmark( self::BOOKMARK ) ) {
			return null;
		}

		$span = $this->bookmarks[ self::BOOKMARK ];
		$this->release_bookmark( self::BOOKMARK );

		return array(
			'start'  => $span->start,
			'length' => $span->length,
		);
	}

	/**
	 * The current token's span, when it is a text node.
	 *
	 * @return array{start: int, length: int}|null Null when the current token is not `#text`.
	 */
	public function text_span(): ?array {
		return '#text' === $this->get_token_type() ? $this->token_span() : null;
	}

	/**
	 * The current text node exactly as it is written, entities included.
	 *
	 * @return string|null Null when the current token is not `#text`.
	 */
	public function raw_text(): ?string {
		$span = $this->text_span();
		if ( null === $span ) {
			return null;
		}

		return substr( $this->html, $span['start'], $span['length'] );
	}
}

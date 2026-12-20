<?php
/**
 * Reads one post's content once: eligible text runs, link targets and headings.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Text;

/**
 * Pure: no database, no hooks. Never throws on malformed HTML; it returns what was read before the processor stopped.
 */
class Extractor {

	private const BLOCKED_TAGS = array( 'A', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'CODE', 'PRE', 'SCRIPT', 'STYLE', 'TEXTAREA', 'BUTTON', 'LABEL', 'FIGCAPTION' );

	private const ELIGIBLE_BLOCKS = array( 'core/paragraph', 'core/list-item' );

	private const MAX_HEADINGS = 20;

	/**
	 * Walk the content once.
	 *
	 * @param string $content Post content.
	 * @return array{runs: list<array{text: string, start: int}>, links: list<string>, headings: list<string>, has_blocks: bool}
	 */
	public function extract( string $content ): array {
		$has_blocks = str_contains( $content, '<!-- wp:' );
		$runs       = array();
		$links      = array();
		$headings   = array();
		$open       = array();
		$blocks     = array();
		$heading    = null;

		$processor = new TagProcessor( $content );
		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();

			if ( '#comment' === $type ) {
				$this->track_block( $blocks, $processor->get_modifiable_text() );
			} elseif ( '#tag' === $type ) {
				$name   = $processor->get_tag();
				$closer = $processor->is_tag_closer();
				if ( in_array( $name, self::BLOCKED_TAGS, true ) ) {
					$open[ $name ] = max( 0, ( $open[ $name ] ?? 0 ) + ( $closer ? -1 : 1 ) );
				}
				if ( 'A' === $name && ! $closer ) {
					$href = $processor->get_attribute( 'href' );
					if ( is_string( $href ) ) {
						$links[] = $href;
					}
				}
				if ( 'H2' === $name || 'H3' === $name ) {
					if ( $closer ) {
						if ( null !== $heading && count( $headings ) < self::MAX_HEADINGS ) {
							$headings[] = $heading;
						}
						$heading = null;
					} else {
						$heading = '';
					}
				}
			} elseif ( '#text' === $type ) {
				if ( null !== $heading ) {
					$heading .= $processor->get_modifiable_text();
				}
				if ( $this->eligible( $open, $blocks, $has_blocks ) ) {
					$span = $processor->text_span();
					if ( null !== $span ) {
						$this->add_runs( $runs, $processor->raw_text() ?? '', $span['start'] );
					}
				}
			}
		}

		return array(
			'runs'       => $runs,
			'links'      => $links,
			'headings'   => $headings,
			'has_blocks' => $has_blocks,
		);
	}

	/**
	 * Push or pop the open-block stack from a comment's text.
	 *
	 * @param array<int,string> $blocks  Open block names, innermost last.
	 * @param string            $comment Comment text.
	 */
	private function track_block( array &$blocks, string $comment ): void {
		$comment = trim( $comment );
		if ( str_starts_with( $comment, '/wp:' ) ) {
			array_pop( $blocks );
			return;
		}
		if ( ! str_starts_with( $comment, 'wp:' ) ) {
			return;
		}
		if ( str_ends_with( $comment, '/' ) ) {
			return;
		}
		$name = substr( $comment, 3 );
		$name = substr( $name, 0, strcspn( $name, " \t\r\n" ) );
		if ( ! str_contains( $name, '/' ) ) {
			$name = 'core/' . $name;
		}
		$blocks[] = $name;
	}

	/**
	 * Whether text at this point may be linked.
	 *
	 * @param array<string,int> $open       Open counters of the blocked tags.
	 * @param array<int,string> $blocks     Open block names.
	 * @param bool              $has_blocks Whether the content has blocks at all.
	 */
	private function eligible( array $open, array $blocks, bool $has_blocks ): bool {
		if ( array_sum( $open ) > 0 ) {
			return false;
		}
		if ( ! $has_blocks ) {
			return true;
		}
		return array() !== $blocks && in_array( end( $blocks ), self::ELIGIBLE_BLOCKS, true );
	}

	/**
	 * Split one raw text node at entities and `[`…`]` spans.
	 *
	 * @param list<array{text: string, start: int}> $runs  Runs so far.
	 * @param string                                $raw   Raw text node.
	 * @param int                                   $start Its byte offset.
	 */
	private function add_runs( array &$runs, string $raw, int $start ): void {
		$length = strlen( $raw );
		$from   = 0;
		$i      = 0;
		while ( $i < $length ) {
			$skip_to = null;
			$char    = $raw[ $i ];
			if ( '[' === $char ) {
				$close   = strpos( $raw, ']', $i );
				$skip_to = false === $close ? $length : $close + 1;
			} elseif ( '&' === $char ) {
				$n = strspn( $raw, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789#', $i + 1 );
				if ( $n > 0 && ( $raw[ $i + 1 + $n ] ?? '' ) === ';' ) {
					$skip_to = $i + $n + 2;
				}
			}
			if ( null === $skip_to ) {
				++$i;
				continue;
			}
			$this->push_run( $runs, substr( $raw, $from, $i - $from ), $start + $from );
			$i    = $skip_to;
			$from = $skip_to;
		}
		$this->push_run( $runs, substr( $raw, $from ), $start + $from );
	}

	/**
	 * Add a run unless it is empty or only whitespace (nothing to link, and the gaps between blocks).
	 *
	 * @param list<array{text: string, start: int}> $runs  Runs so far.
	 * @param string                                $text  Run text.
	 * @param int                                   $start Byte offset.
	 */
	private function push_run( array &$runs, string $text, int $start ): void {
		if ( '' === trim( $text ) ) {
			return;
		}
		$runs[] = array(
			'text'  => $text,
			'start' => $start,
		);
	}
}

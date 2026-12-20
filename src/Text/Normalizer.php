<?php
/**
 * Turns text into terms (SPEC F1): lower-case, no accents, no apostrophes, filler words and plurals for English.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Text;

/**
 * Pure text work: no database, one filter (`perflinking_stop_words`).
 */
class Normalizer {

	private const MAX_WORD = 40;

	/**
	 * Characters that end a segment.
	 */
	private const BREAKS = '/[.,;:!?()"\x{201C}\x{201D}\x{2013}\x{2014}\r\n]+/u';

	/**
	 * Whether the English steps apply.
	 *
	 * @var bool
	 */
	private $english;

	/**
	 * Filler words, normalised, as array keys.
	 *
	 * @var array<string, true>
	 */
	private $stop;

	/**
	 * Builds a normalizer for a locale.
	 *
	 * @param string $locale A WordPress locale such as en_US.
	 */
	public function __construct( string $locale ) {
		$this->english = 0 === strpos( strtolower( $locale ), 'en' );
		$words         = $this->english ? (array) include dirname( __DIR__ ) . '/data/stopwords-en.php' : array();
		$words         = apply_filters( 'perflinking_stop_words', $words, $locale );
		$this->stop    = array();
		foreach ( is_array( $words ) ? $words : array() as $word ) {
			foreach ( $this->split( (string) $word ) as $part ) {
				$this->stop[ $part[0] ] = true;
			}
		}
	}

	/**
	 * A normalizer for this site's locale.
	 *
	 * @return self
	 */
	public static function for_site(): self {
		return new self( get_locale() );
	}

	/**
	 * Terms of a title, heading or keyword.
	 *
	 * @param string $text Text that may hold tags and entities.
	 * @return string[] The terms in order.
	 */
	public function terms( string $text ): array {
		$text = html_entity_decode( wp_strip_all_tags( mb_scrub( $text ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return $this->to_terms( $this->split( $text ) );
	}

	/**
	 * A post's text run cut into segments of terms with the byte offsets of their words.
	 *
	 * @param string $run One run from Text\Extractor.
	 * @return array<int, array<int, array{term: string, start: int, end: int}>>
	 */
	public function segments( string $run ): array {
		$run      = mb_scrub( $run );
		$segments = array();
		$pieces   = preg_split( self::BREAKS, $run, -1, PREG_SPLIT_OFFSET_CAPTURE );
		foreach ( false === $pieces ? array() : $pieces as $piece ) {
			$segment = array();
			foreach ( $this->words( $piece[0] ) as $word ) {
				$start = $piece[1] + $word[1];
				$end   = $start + strlen( $word[0] );
				foreach ( $this->to_terms( $this->split( $word[0] ) ) as $term ) {
					$segment[] = compact( 'term', 'start', 'end' );
				}
			}
			if ( $segment ) {
				$segments[] = $segment;
			}
		}
		return $segments;
	}

	/**
	 * Number of words, filler words included.
	 *
	 * @param string $run One run of text.
	 * @return int
	 */
	public function word_count( string $run ): int {
		return count( $this->words( mb_scrub( $run ) ) );
	}

	/**
	 * Words as written: letters, digits and apostrophes, with their byte offsets.
	 *
	 * @param string $text Valid UTF-8.
	 * @return array<int, array{0: string, 1: int}>
	 */
	private function words( string $text ): array {
		preg_match_all( '/[\p{L}\p{N}\'\x{2019}]+/u', $text, $found, PREG_OFFSET_CAPTURE );
		return $found[0];
	}

	/**
	 * Lower-cases, removes accents, splits at non-letters. Each part notes whether it held an apostrophe.
	 *
	 * @param string $text Valid UTF-8.
	 * @return array<int, array{0: string, 1: bool}> Word and whether it had an apostrophe.
	 */
	private function split( string $text ): array {
		$text  = remove_accents( mb_strtolower( $text ) );
		$parts = preg_split( '/[^\p{L}\p{N}\'\x{2019}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$parts = false === $parts ? array() : $parts;
		$out   = array();
		foreach ( $parts as $part ) {
			$plain = str_replace( array( "'", "\u{2019}" ), '', $part );
			if ( '' !== $plain ) {
				$out[] = array( $plain, $plain !== $part );
			}
		}
		return $out;
	}

	/**
	 * Applies the cut, filler words and plural rule to split words.
	 *
	 * @param array<int, array{0: string, 1: bool}> $words From split().
	 * @return string[]
	 */
	private function to_terms( array $words ): array {
		$terms = array();
		foreach ( $words as list( $word, $had_apostrophe ) ) {
			$word = mb_substr( $word, 0, self::MAX_WORD );
			if ( isset( $this->stop[ $word ] ) ) {
				continue;
			}
			// A possessive such as "members'" is left as written: it is not a plain plural.
			$terms[] = $this->english && ! $had_apostrophe ? $this->singular( $word ) : $word;
		}
		return $terms;
	}

	/**
	 * Removes a simple plural ending by the first rule that fits.
	 *
	 * @param string $word A lower-case word.
	 * @return string
	 */
	private function singular( string $word ): string {
		if ( mb_strlen( $word ) < 4 ) {
			return $word;
		}
		if ( preg_match( '/[^ae]ies$/u', $word ) ) {
			return mb_substr( $word, 0, -3 ) . 'y';
		}
		if ( preg_match( '/[^aeo]es$/u', $word ) ) {
			return mb_substr( $word, 0, -1 );
		}
		if ( preg_match( '/[^us]s$/u', $word ) ) {
			return mb_substr( $word, 0, -1 );
		}
		return $word;
	}
}

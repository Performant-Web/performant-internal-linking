<?php
/**
 * Wraps a matched byte range of post content in a link (SPEC F3, F5) and answers whether the plugin may edit a post.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Content;

use InvalidArgumentException;
use WP_Post;

/**
 * Pure string work plus one filter. Nothing is stored here: writing to a post is F5's job.
 */
class Inserter {

	/**
	 * Wraps the bytes from $start to $end in an anchor to $url. Nothing else in the string changes.
	 *
	 * The bytes come from the matcher's offsets on the post's own content; $url is the target's permalink,
	 * never request data, and is escaped here so the attribute cannot break out.
	 *
	 * @param string $html  Post content.
	 * @param int    $start First byte of the anchor text.
	 * @param int    $end   One past the last byte of the anchor text.
	 * @param string $url   Target permalink.
	 * @return string
	 * @throws InvalidArgumentException When the range is empty or outside the content.
	 */
	public static function wrap( string $html, int $start, int $end, string $url ): string {
		if ( $start < 0 || $end > strlen( $html ) || $end <= $start ) {
			throw new InvalidArgumentException( 'Link range is outside the content or empty.' );
		}
		return substr( $html, 0, $start )
			. '<a href="' . esc_url( $url ) . '">'
			. substr( $html, $start, $end - $start )
			. '</a>'
			. substr( $html, $end );
	}

	/**
	 * Whether the plugin may edit this post. Only the `perflinking_can_edit` filter decides; the default is yes.
	 *
	 * @param WP_Post $post The post to change.
	 * @return bool
	 */
	public static function can_edit( WP_Post $post ): bool {
		return (bool) apply_filters( 'perflinking_can_edit', true, $post );
	}
}

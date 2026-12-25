<?php
/**
 * Test-only: revisions off for posts (tests/e2e/undo.spec.ts), so Insert and Undo run without them.
 * Copied into mu-plugins while the spec needs it. tests/ never ships (.distignore).
 *
 * @package Performant\InternalLinking
 */

add_filter(
	'wp_revisions_to_keep',
	static function ( $num, $post ) {
		return $post instanceof WP_Post && 'post' === $post->post_type ? 0 : $num;
	},
	100,
	2
);

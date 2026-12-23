<?php
/**
 * Test-only: copy-only mode (tests/e2e/suggestions.spec.ts). The option `perflinking_test_copy_only` is
 * `classic` (no block editor) or `cannot-edit` (the plugin must not edit). tests/ never ships (.distignore).
 *
 * @package Performant\InternalLinking
 */

$perflinking_test_mode = get_option( 'perflinking_test_copy_only' );
if ( 'classic' === $perflinking_test_mode ) {
	add_filter( 'use_block_editor_for_post', '__return_false', 100 );
} elseif ( 'cannot-edit' === $perflinking_test_mode ) {
	add_filter( 'perflinking_can_edit', '__return_false' );
}

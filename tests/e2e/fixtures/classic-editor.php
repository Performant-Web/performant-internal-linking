<?php
/**
 * Test-only: makes every post open in the classic editor (tests/e2e/keywords.spec.ts).
 * tests/ never ships (.distignore).
 *
 * @package Performant\InternalLinking
 */

add_filter( 'use_block_editor_for_post', '__return_false', 100 );

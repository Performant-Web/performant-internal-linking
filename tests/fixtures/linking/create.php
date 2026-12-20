<?php
/**
 * Creates the linking fixture (SPEC §12) on the dev site and prints the id map as JSON.
 *
 * Run: bin/dev wp eval-file wp-content/plugins/performant-internal-linking/tests/fixtures/linking/create.php
 *
 * @package Performant\InternalLinking
 */

use Performant\InternalLinking\Tests\Fixtures\LinkingFixture;

if ( 0 !== strpos( get_locale(), 'en' ) ) {
	WP_CLI::error( 'The linking fixture needs an English locale (en_US); this site uses ' . get_locale() . '.' );
}

require_once __DIR__ . '/../../phpunit/Fixtures/LinkingFixture.php';

WP_CLI::line( wp_json_encode( LinkingFixture::create() ) );

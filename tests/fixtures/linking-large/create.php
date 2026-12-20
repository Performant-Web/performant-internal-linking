<?php
/**
 * Creates (or removes) the large linking fixture (SPEC §12) on the dev site.
 *
 * Run: bin/dev wp eval-file wp-content/plugins/performant-internal-linking/tests/fixtures/linking-large/create.php [<count>|remove]
 * The count defaults to 20000. Prints the first, last and long post ids as JSON.
 *
 * @package Performant\InternalLinking
 */

use Performant\InternalLinking\Tests\Fixtures\LargeFixture;

require_once __DIR__ . '/../../phpunit/Fixtures/LargeFixture.php';

$perflinking_arg = isset( $args[0] ) ? (string) $args[0] : '';

if ( 'remove' === $perflinking_arg ) {
	LargeFixture::remove();
	WP_CLI::success( 'The large fixture is removed.' );
} else {
	$perflinking_start = microtime( true );
	WP_CLI::line( wp_json_encode( LargeFixture::create( '' === $perflinking_arg ? 20000 : (int) $perflinking_arg ) ) );
	WP_CLI::line( sprintf( 'Done in %.1f seconds.', microtime( true ) - $perflinking_start ) );
}

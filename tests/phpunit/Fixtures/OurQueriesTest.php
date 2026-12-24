<?php
/**
 * Tests for the OurQueries helper.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Fixtures;

use Performant\InternalLinking\Settings;
use WP_UnitTestCase;

/**
 * Covers OurQueries.
 */
class OurQueriesTest extends WP_UnitTestCase {

	public function test_one_get_option_miss_from_src_counts_one(): void {
		delete_option( 'perflinking_keep_data' );
		wp_cache_flush();
		wp_load_alloptions(); // So the miss below is the one query.
		list( , $count ) = OurQueries::measure(
			static function () {
				return Settings::keep_data();
			}
		);
		$this->assertSame( 1, $count );
	}

	public function test_a_query_from_the_test_file_counts_zero(): void {
		global $wpdb;
		list( , $count ) = OurQueries::measure(
			static function () use ( $wpdb ) {
				return $wpdb->get_var( 'SELECT 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		);
		$this->assertSame( 0, $count );
	}

	public function test_frames_in_src_count_and_wp_update_post_frames_do_not(): void {
		$src = array( 'file' => PERFLINKING_DIR . '/src/Content/Inserter.php' );
		$this->assertTrue( OurQueries::is_ours( array( array( 'function' => 'get_option' ), $src ) ) );
		$this->assertFalse( OurQueries::is_ours( array( array( 'function' => 'get_option' ) ) ) );
		$this->assertFalse( OurQueries::is_ours( array( array( 'function' => 'wp_insert_post' ), $src ) ) );
	}
}

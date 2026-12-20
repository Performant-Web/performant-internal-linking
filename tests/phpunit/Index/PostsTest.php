<?php
/**
 * Tests for the posts rows and their hooks.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Index;

use Performant\InternalLinking\Index\Posts;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Settings;
use Performant\InternalLinking\State;
use WP_UnitTestCase;

/**
 * Covers Index\Posts.
 */
class PostsTest extends WP_UnitTestCase {

	/**
	 * Requests seen by pre_http_request.
	 *
	 * @var int
	 */
	private int $http_calls = 0;

	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'posts' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		delete_option( 'perflinking_built' );
		delete_option( Settings::OPTION );
		Settings::flush();
		$this->http_calls = 0;
		add_filter(
			'pre_http_request',
			function ( $pre ) {
				++$this->http_calls;
				return $pre;
			}
		);
	}

	private function built(): void {
		update_option( 'perflinking_built', 1 );
	}

	private function row( int $id ): ?array {
		global $wpdb;
		$t = Lifecycle::table( 'posts' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE post_id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Change columns of a posts row.
	 *
	 * @param int   $id      Post ID.
	 * @param array $columns Column values.
	 */
	private function patch_row( int $id, array $columns ): void {
		global $wpdb;
		$wpdb->update( Lifecycle::table( 'posts' ), $columns, array( 'post_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Change a post's status, without our hook running.
	 *
	 * @param int    $id     Post ID.
	 * @param string $status New status.
	 */
	private function set_status( int $id, string $status ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => $status ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $id );
	}

	private function count_queries( callable $work ): int {
		global $wpdb;
		$before = $wpdb->num_queries;
		$work();
		return $wpdb->num_queries - $before;
	}

	/**
	 * Create a post with the hooks off, then fire the save hook alone.
	 *
	 * @param array $args Post fields.
	 */
	private function save( array $args = array() ): int {
		remove_action( 'wp_after_insert_post', array( Posts::class, 'on_save' ), 10 );
		$id = self::factory()->post->create( $args + array( 'post_status' => 'publish' ) );
		add_action( 'wp_after_insert_post', array( Posts::class, 'on_save' ), 10, 2 );
		$this->fire( $id );
		return $id;
	}

	private function fire( int $id ): int {
		$post = get_post( $id );
		return $this->count_queries( fn() => Posts::on_save( $id, $post ) );
	}

	public function test_nothing_before_the_first_run() {
		$id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->assertNull( $this->row( $id ) );
		$this->assertSame( 0, $this->fire( $id ) );
		$this->assertNull( $this->row( $id ) );
		$this->assertSame( 0, $this->count_queries( fn() => Posts::on_delete( $id ) ) );
		$this->assertSame( 0, $this->count_queries( fn() => Posts::on_menu() ) );
	}

	public function test_new_post_gets_a_row_and_resaves_queue_it() {
		$this->built();
		$id  = $this->save();
		$row = $this->row( $id );
		$this->assertSame( 'new', $row['state'] );
		$this->assertSame( '1', $row['queued'] );
		$this->patch_row( $id, array( 'queued' => 0 ) );
		$queries = $this->fire( $id );
		$this->assertLessThanOrEqual( 4, $queries );
		$this->assertSame( '1', $this->row( $id )['queued'] );
	}

	public function test_new_post_costs_at_most_four_queries() {
		$this->built();
		Settings::flush();
		wp_cache_flush();
		remove_action( 'wp_after_insert_post', array( Posts::class, 'on_save' ), 10 );
		$id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		add_action( 'wp_after_insert_post', array( Posts::class, 'on_save' ), 10, 2 );
		Settings::flush();
		wp_cache_delete( Settings::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$this->assertLessThanOrEqual( 4, $this->fire( $id ) );
	}

	public function test_revisions_and_autosaves_cost_nothing() {
		$this->built();
		$id       = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$revision = self::factory()->post->create(
			array(
				'post_type'   => 'revision',
				'post_parent' => $id,
				'post_status' => 'inherit',
				'post_name'   => $id . '-revision-v1',
			)
		);
		$autosave = self::factory()->post->create(
			array(
				'post_type'   => 'revision',
				'post_parent' => $id,
				'post_status' => 'inherit',
				'post_name'   => $id . '-autosave-v1',
			)
		);
		$this->assertSame( 0, $this->fire( $revision ) );
		$this->assertSame( 0, $this->fire( $autosave ) );
	}

	public function test_excluded_type_makes_at_most_one_query_and_no_row() {
		$this->built();
		update_option( Settings::OPTION, array( 'excluded_types' => array( 'page' ) ), false );
		Settings::flush();
		wp_cache_delete( Settings::OPTION, 'options' );
		$id = $this->save( array( 'post_type' => 'page' ) );
		$this->assertNull( $this->row( $id ) );
		Settings::flush();
		wp_cache_delete( Settings::OPTION, 'options' );
		$this->assertLessThanOrEqual( 1, $this->fire( $id ) );
	}

	public function test_posts_that_do_not_qualify_get_no_row() {
		$this->built();
		$this->assertNull( $this->row( $this->save( array( 'post_status' => 'draft' ) ) ) );
		$this->assertNull( $this->row( $this->save( array( 'post_status' => 'private' ) ) ) );
		$future = array(
			'post_status' => 'future',
			'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
		);
		$this->assertNull( $this->row( $this->save( $future ) ) );
		$this->assertNull( $this->row( $this->save( array( 'post_password' => 'secret' ) ) ) );
	}

	public function test_moved_to_draft_is_gone_and_restoring_keeps_the_row() {
		$this->built();
		$id = $this->save();
		$ok = array(
			'queued' => 0,
			'state'  => 'ok',
		);
		$this->patch_row( $id, $ok );
		$this->set_status( $id, 'draft' );
		$this->fire( $id );
		$row = $this->row( $id );
		$this->assertSame( '1', $row['gone'] );
		$this->assertSame( '1', $row['queued'] );

		$this->patch_row( $id, array( 'queued' => 0 ) );
		$this->set_status( $id, 'publish' );
		$this->fire( $id );
		$row = $this->row( $id );
		$this->assertSame( '0', $row['gone'] );
		$this->assertSame( '1', $row['queued'] );
		$this->assertSame( 'ok', $row['state'] );
	}

	public function test_cap_stops_new_rows() {
		$this->built();
		add_filter( 'perflinking_max_posts', fn() => 2 );
		$this->save();
		$this->save();
		$third = $this->save();
		$this->assertNull( $this->row( $third ) );
	}

	public function test_cap_is_at_least_one() {
		add_filter( 'perflinking_max_posts', fn() => 0 );
		$this->assertSame( 1, Posts::cap() );
	}

	public function test_delete_is_one_query() {
		$this->built();
		$id = $this->save();
		$this->patch_row( $id, array( 'queued' => 0 ) );
		$this->assertSame( 1, $this->count_queries( fn() => Posts::on_delete( $id ) ) );
		$row = $this->row( $id );
		$this->assertSame( '1', $row['gone'] );
		$this->assertSame( '1', $row['queued'] );
	}

	public function test_menu_change_sets_menus_dirty() {
		$this->built();
		do_action( 'wp_update_nav_menu', 5 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$this->assertTrue( State::get()['menus_dirty'] );
	}

	public function test_nothing_scheduled_and_no_http() {
		$this->built();
		$id   = $this->save();
		$cron = _get_cron_array();
		Posts::on_delete( $id );
		Posts::on_menu();
		$this->assertSame( 0, $this->http_calls );
		$this->assertSame( $cron, _get_cron_array() );
	}

	public function test_tracked_types() {
		$types = Posts::tracked_types();
		$this->assertContains( 'post', $types );
		$this->assertContains( 'page', $types );
		$this->assertNotContains( 'attachment', $types );
		$this->assertNotContains( 'revision', $types );
		$this->assertNotContains( 'nav_menu_item', $types );
	}

	public function test_tracked_types_include_product_with_woocommerce() {
		if ( ! post_type_exists( 'product' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded.' );
		}
		$this->assertContains( 'product', Posts::tracked_types() );
	}

	public function test_tracked_types_filter_and_setting() {
		update_option( Settings::OPTION, array( 'excluded_types' => array( 'page' ) ), false );
		Settings::flush();
		$this->assertNotContains( 'page', Posts::tracked_types() );
		add_filter( 'perflinking_post_types', fn( $t ) => array_merge( $t, array( 'page' ) ) );
		$this->assertContains( 'page', Posts::tracked_types() );
	}
}

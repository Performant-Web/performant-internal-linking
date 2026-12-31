<?php
/**
 * Tests for the lifecycle: tables, install, ensure, per-site tables.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests;

use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\State;
use WP_UnitTestCase;

/**
 * Covers Lifecycle.
 */
class LifecycleTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( Lifecycle::VERSION_OPTION );
		delete_option( State::OPTION );
		delete_site_option( Lifecycle::CLEANED_OPTION );
		// The suite's temporary tables outlive a test: start each one without ours.
		global $wpdb;
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DROP TEMPORARY TABLE IF EXISTS `' . Lifecycle::table( $name ) . '`' ); // phpcs:ignore WordPress.DB
		}
	}

	private function columns( string $table ): array {
		global $wpdb;
		return $wpdb->get_col( "DESCRIBE `{$table}`" ); // phpcs:ignore WordPress.DB
	}

	private function indexes( string $table ): array {
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB
			$out[ $row['Key_name'] ][ (int) $row['Seq_in_index'] ] = $row['Column_name'];
		}
		return array_map(
			static function ( $cols ) {
				ksort( $cols );
				return implode( ',', $cols );
			},
			$out
		);
	}

	public function test_install_creates_the_tables_and_is_idempotent() {
		$this->assertTrue( Lifecycle::install() );
		$this->assertTrue( Lifecycle::install() );

		$this->assertSame(
			array( 'post_id', 'post_type', 'modified', 'state', 'detail', 'queued', 'gone', 'left_out', 'in_menu', 'words', 'out_internal', 'out_external', 'in_links', 'indexed' ),
			$this->columns( Lifecycle::table( 'posts' ) )
		);
		$this->assertSame( array( 'id', 'post_id', 'source', 'phrase', 'terms', 'pos', 'key_hash' ), $this->columns( Lifecycle::table( 'phrases' ) ) );
		$this->assertSame( array( 'source_id', 'target_id', 'n' ), $this->columns( Lifecycle::table( 'links' ) ) );
		$this->assertSame(
			array( 'id', 'target_id', 'source_id', 'source', 'score', 'anchor', 'before', 'after', 'created' ),
			$this->columns( Lifecycle::table( 'suggestions' ) )
		);
		$this->assertSame( array( 'id', 'source_id', 'target_id', 'anchor', 'url', 'created', 'undone', 'kind', 'open_tag', 'pos' ), $this->columns( Lifecycle::table( 'changes' ) ) );

		$this->assertEqualsCanonicalizing(
			array( 'PRIMARY' => 'post_id', 'queued_modified' => 'queued,modified', 'gone' => 'gone', 'state' => 'state', 'post_type' => 'post_type', 'in_links_modified' => 'in_links,modified', 'out_internal' => 'out_internal', 'words' => 'words', 'left_out' => 'left_out' ), // phpcs:ignore
			$this->indexes( Lifecycle::table( 'posts' ) )
		);
		$this->assertEqualsCanonicalizing( array( 'PRIMARY' => 'id', 'key_hash' => 'key_hash', 'post_id' => 'post_id' ), $this->indexes( Lifecycle::table( 'phrases' ) ) ); // phpcs:ignore
		$this->assertEqualsCanonicalizing( array( 'PRIMARY' => 'source_id,target_id', 'target_id' => 'target_id' ), $this->indexes( Lifecycle::table( 'links' ) ) ); // phpcs:ignore
		$this->assertEqualsCanonicalizing( array( 'PRIMARY' => 'id', 'target_source' => 'target_id,source_id', 'target_score' => 'target_id,score', 'created' => 'created' ), $this->indexes( Lifecycle::table( 'suggestions' ) ) ); // phpcs:ignore
		$this->assertEqualsCanonicalizing( array( 'PRIMARY' => 'id', 'created' => 'created', 'source_id' => 'source_id' ), $this->indexes( Lifecycle::table( 'changes' ) ) ); // phpcs:ignore

		$this->assertSame( 2, (int) get_option( Lifecycle::VERSION_OPTION ) );
		$this->assertArrayHasKey( Lifecycle::VERSION_OPTION, wp_load_alloptions( true ) );
	}

	public function test_failed_create_is_recorded_then_cleared_by_ensure() {
		$fail = static function ( $query ) {
			return 1 === preg_match( '/^\s*CREATE (TEMPORARY )?TABLE/', $query ) && false !== strpos( $query, 'perflinking_links' ) ? 'CREATE TABLE broken (' : $query;
		};
		add_filter( 'query', $fail, 20 );
		$this->assertFalse( Lifecycle::install() );
		remove_filter( 'query', $fail, 20 );

		$state = State::get();
		$this->assertNotEmpty( $state['table_error'] );
		$this->assertLessThanOrEqual( 255, strlen( $state['table_error'] ) );
		$this->assertFalse( get_option( Lifecycle::VERSION_OPTION ) );

		$this->assertTrue( Lifecycle::ensure() );
		$this->assertArrayNotHasKey( 'table_error', State::get() );
		$this->assertSame( 2, (int) get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_version_2_adds_the_change_kind_columns() {
		global $wpdb;
		$table = Lifecycle::table( 'changes' );
		// The version 1 table, as an install before this change left it, with one row.
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "CREATE TABLE `{$table}` (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, source_id BIGINT UNSIGNED NOT NULL, target_id BIGINT UNSIGNED NOT NULL, anchor VARCHAR(255) NOT NULL, url TEXT NOT NULL, created DATETIME NOT NULL, undone DATETIME NULL, PRIMARY KEY (id), KEY created (created), KEY source_id (source_id))" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "INSERT INTO `{$table}` (source_id, target_id, anchor, url, created) VALUES (1, 2, 'a', 'u', '2026-01-01 00:00:00')" ); // phpcs:ignore WordPress.DB
		update_option( Lifecycle::VERSION_OPTION, 1, true );

		Lifecycle::maybe_upgrade();

		$this->assertSame(
			array( 'id', 'source_id', 'target_id', 'anchor', 'url', 'created', 'undone', 'kind', 'open_tag', 'pos' ),
			$this->columns( $table )
		);
		$row = $wpdb->get_row( "SELECT kind, open_tag, pos FROM `{$table}`", ARRAY_A ); // phpcs:ignore WordPress.DB
		$this->assertSame( 'added', $row['kind'] );
		$this->assertNull( $row['open_tag'] );
		$this->assertNull( $row['pos'] );
		$this->assertSame( 2, (int) get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_ensure_makes_no_query_when_installed() {
		global $wpdb;
		Lifecycle::install();
		$before = $wpdb->num_queries;
		$this->assertTrue( Lifecycle::ensure() );
		$this->assertSame( $before, $wpdb->num_queries );
	}

	public function test_cleaned_network_creates_nothing() {
		update_site_option( Lifecycle::CLEANED_OPTION, 1 );
		$this->assertFalse( Lifecycle::ensure() );
		$this->assertFalse( Lifecycle::install() );
		$this->assertFalse( get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_activate_clears_cleaned() {
		update_site_option( Lifecycle::CLEANED_OPTION, 1 );
		Lifecycle::activate( false );
		$this->assertFalse( get_site_option( Lifecycle::CLEANED_OPTION ) );
		$this->assertSame( 2, (int) get_option( Lifecycle::VERSION_OPTION ) );
	}
}

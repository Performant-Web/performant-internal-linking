<?php
/**
 * Tests for the WP-CLI commands.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests;

use Performant\InternalLinking\Cli;
use Performant\InternalLinking\EventLog;
use Performant\InternalLinking\Index\Links;
use Performant\InternalLinking\Jobs\IndexJob;
use Performant\InternalLinking\Jobs\Runner;
use Performant\InternalLinking\Jobs\ScanJob;
use Performant\InternalLinking\Jobs\Store;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Settings;
use Performant\InternalLinking\State;
use Performant\InternalLinking\Status;
use Performant\InternalLinking\Tests\Fixtures\LinkingFixture;
use WP_CLI;
use WP_CLI_Exit;
use WP_UnitTestCase;

/**
 * Covers Cli: output, exit codes and the first-use table install.
 */
class CliTest extends WP_UnitTestCase {

	const BUILD_FIRST = 'Build the index first: wp performant-linking index';

	/**
	 * Fixture ids keyed A to I.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
		IndexJob::register();
		ScanJob::register();
		Settings::flush();
		global $wpdb;
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DELETE FROM ' . Lifecycle::table( $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		}
		delete_option( State::OPTION );
		delete_option( 'perflinking_built' );
		delete_option( 'perflinking_job_index' );
		delete_option( 'perflinking_job_scan' );
		Links::reset_memo();
		Status::reset_memo();
		WP_CLI::reset();
		update_option( 'home', 'http://garden.test' );
		$this->set_permalink_structure( '/%postname%/' );
		$this->ids = LinkingFixture::create();
	}

	public function tear_down() {
		EventLog::save();
		delete_option( 'perflinking_built' );
		delete_option( 'perflinking_job_index' );
		delete_option( 'perflinking_job_scan' );
		parent::tear_down();
	}

	/**
	 * Build the index through the job runner, as the screen would.
	 */
	private function build(): void {
		$this->assertTrue( IndexJob::start() );
		Runner::run_to_end( 'index' );
		WP_CLI::reset();
	}

	/**
	 * Run a command and return its exit code.
	 *
	 * @param string              $method The Cli method.
	 * @param string[]            $args   Positional arguments.
	 * @param array<string,mixed> $flags  Flags.
	 */
	private function run_cli( string $method, array $args = array(), array $flags = array() ): int {
		try {
			( new Cli() )->$method( $args, $flags );
		} catch ( WP_CLI_Exit $e ) {
			return $e->getCode();
		}
		return 0;
	}

	/**
	 * The ids of the rows of the last table printed.
	 *
	 * @param string $column The column.
	 * @return int[]
	 */
	private function column( string $column ): array {
		return array_map( 'intval', array_column( end( WP_CLI::$tables )['rows'], $column ) );
	}

	private function assert_error( string $message ): void {
		$this->assertContains( 'Error: ' . $message, WP_CLI::$lines );
	}

	public function test_list_orphans_prints_the_ten_columns_in_id_order(): void {
		$this->build();
		$this->assertSame( 0, $this->run_cli( 'list', array(), array( 'view' => 'orphans', 'format' => 'csv' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		$table = end( WP_CLI::$tables );
		$this->assertSame( 'csv', $table['format'] );
		$this->assertSame( array( 'id', 'type', 'title', 'in_links', 'out_internal', 'out_external', 'words', 'in_menu', 'left_out', 'state' ), $table['fields'] );
		$expect = array( $this->ids['B'], $this->ids['C'], $this->ids['E'], $this->ids['G'] );
		sort( $expect );
		$this->assertSame( $expect, $this->column( 'id' ) );
	}

	public function test_list_refuses_an_unknown_view_or_format_and_ignores_an_unknown_type(): void {
		$this->build();
		$this->assertSame( 2, $this->run_cli( 'list', array(), array( 'view' => 'bogus' ) ) );
		$this->assert_error( 'Unknown --view: bogus. Use one of: all, orphans, no-links-out, left-out, not-read.' );
		$this->assertSame( 2, $this->run_cli( 'list', array(), array( 'format' => 'xml' ) ) );
		$this->assert_error( 'Unknown --format: xml. Use one of: table, json, csv.' );
		WP_CLI::reset();
		$this->assertSame( 0, $this->run_cli( 'list', array(), array( 'post_type' => 'nonesuch' ) ) );
		$this->assertSame( array(), end( WP_CLI::$tables )['rows'] );
	}

	public function test_suggest_prints_the_rankers_order(): void {
		$this->build();
		$this->assertSame( 0, $this->run_cli( 'suggest', array( (string) $this->ids['E'] ) ) );
		$this->assertSame( array( 'target_id', 'target_title', 'source', 'score', 'anchor' ), end( WP_CLI::$tables )['fields'] );
		$this->assertSame( array( $this->ids['A'], $this->ids['C'], $this->ids['D'], $this->ids['B'] ), $this->column( 'target_id' ) );
	}

	public function test_suggest_exits_2_for_a_missing_or_draft_post(): void {
		$this->build();
		$this->assertSame( 2, $this->run_cli( 'suggest', array( '999999' ) ) );
		$this->assert_error( 'Post 999999 is not a tracked post.' );
		$this->assertSame( 2, $this->run_cli( 'suggest', array( (string) $this->ids['H'] ) ) );
	}

	public function test_inbound_prints_results_and_changes_no_post(): void {
		$this->build();
		// Four more posts score 90 against C, like E. They are created oldest first, so
		// id order and modified order differ: the modified tie-break is what is checked.
		// Two share a modified date, so source_id breaks that tie.
		$oldest = $this->add_mention( '2025-02-01 00:00:00' );
		$newer  = $this->add_mention( '2025-04-01 00:00:00' );
		$first  = $this->add_mention( '2025-03-01 00:00:00' );
		$second = $this->add_mention( '2025-03-01 00:00:00' );
		$before = $this->contents();

		$this->assertSame( 0, $this->run_cli( 'inbound', array( (string) $this->ids['C'] ) ) );
		$this->assertSame( array( 'source_id', 'source_title', 'source', 'score', 'anchor' ), end( WP_CLI::$tables )['fields'] );
		$this->assertNotEmpty( end( WP_CLI::$tables )['rows'] );
		// Score descending, then modified descending, then source_id ascending.
		$this->assertSame( array( $this->ids['E'], $newer, $first, $second, $oldest ), $this->column( 'source_id' ) );
		$this->assertSame( $before, $this->contents() );
	}

	/**
	 * Adds a published post that mentions "compost heap" and is indexed, modified on the given date.
	 *
	 * @param string $modified The post's modified date, UTC.
	 * @return int Its id.
	 */
	private function add_mention( string $modified ): int {
		global $wpdb;
		$id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Mention ' . $modified,
				'post_content' => '<!-- wp:paragraph --><p>Our compost heap is warm.</p><!-- /wp:paragraph -->',
			)
		);
		$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Lifecycle::table( 'posts' ),
			array(
				'post_id'   => $id,
				'post_type' => 'post',
				'modified'  => $modified,
				'state'     => 'indexed',
				'queued'    => 0,
			)
		);
		return $id;
	}

	public function test_inbound_exits_1_for_a_left_out_post_and_2_for_an_unknown_one(): void {
		$this->build();
		$this->assertSame( 1, $this->run_cli( 'inbound', array( (string) $this->ids['F'] ) ) );
		$this->assert_error( 'This post is left out of link suggestions.' );
		$this->assertSame( 2, $this->run_cli( 'inbound', array( '999999' ) ) );
	}

	public function test_commands_before_any_index_say_to_build_it(): void {
		foreach ( array( 'list', 'suggest', 'inbound' ) as $method ) {
			WP_CLI::reset();
			$args = 'list' === $method ? array() : array( (string) $this->ids['A'] );
			$this->assertSame( 1, $this->run_cli( $method, $args ), $method );
			$this->assert_error( self::BUILD_FIRST );
		}
	}

	public function test_index_and_inbound_refuse_while_a_search_is_going(): void {
		$this->build();
		$this->assertTrue( Runner::start( 'scan', array( 'target_id' => $this->ids['A'] ) ) );
		$index_before = Store::load( 'index' );
		$this->assertSame( 1, $this->run_cli( 'index' ) );
		$this->assert_error( Cli::BUSY );
		WP_CLI::reset();
		$this->assertSame( 1, $this->run_cli( 'inbound', array( (string) $this->ids['A'] ) ) );
		$this->assert_error( Cli::BUSY );
		$this->assertSame( $index_before, Store::load( 'index' ) );
	}

	public function test_index_reports_the_counts_and_ticks_the_bar(): void {
		$this->assertSame( 0, $this->run_cli( 'index' ) );
		$this->assertNotEmpty( WP_CLI::$ticks );
		$this->assertMatchesRegularExpression( '/^Success: Index built: \d+ posts, 4 orphans\.$/', end( WP_CLI::$lines ) );
	}

	public function test_index_exits_1_when_a_post_could_not_be_read(): void {
		global $wpdb;
		$phrases = Lifecycle::table( 'phrases' );
		$wpdb->query( "RENAME TABLE {$phrases} TO {$phrases}_away" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->suppress_errors( true );
		try {
			$code = $this->run_cli( 'index' );
		} finally {
			$wpdb->suppress_errors( false );
			$wpdb->query( "RENAME TABLE {$phrases}_away TO {$phrases}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$this->assertSame( 1, $code );
		$this->assertStringContainsString( 'could not be read. See: wp performant-linking list --view=not-read', implode( "\n", WP_CLI::$lines ) );
	}

	public function test_first_use_creates_the_tables(): void {
		global $wpdb;
		delete_option( Lifecycle::VERSION_OPTION );
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::table( $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		}
		$this->assertSame( 1, $this->run_cli( 'list' ) );
		$this->assert_error( self::BUILD_FIRST );
		$this->assertNotEmpty( get_option( Lifecycle::VERSION_OPTION ) );
		$this->assertNotFalse( $wpdb->query( $wpdb->prepare( 'DESCRIBE %i', Lifecycle::table( 'posts' ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Every fixture post's content, by id.
	 *
	 * @return array<string,string>
	 */
	private function contents(): array {
		$out = array();
		foreach ( $this->ids as $key => $id ) {
			$out[ $key ] = (string) get_post_field( 'post_content', $id );
		}
		return $out;
	}
}

<?php
/**
 * Tests for the diagnostics block.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests;

use Performant\InternalLinking\Admin\Screen;
use Performant\InternalLinking\EventLog;
use Performant\InternalLinking\Index\Indexer;
use Performant\InternalLinking\Index\Links;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Settings;
use Performant\InternalLinking\State;
use Performant\InternalLinking\Status;
use Performant\InternalLinking\Status\Diagnostics;
use Performant\InternalLinking\Tests\Fixtures\LinkingFixture;
use Performant\InternalLinking\Text\Extractor;
use Performant\InternalLinking\Text\Normalizer;
use WP_UnitTestCase;

/**
 * Covers Status\Diagnostics.
 */
class DiagnosticsTest extends WP_UnitTestCase {

	/**
	 * Fixture ids.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
		global $wpdb;
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DELETE FROM ' . Lifecycle::table( $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		}
		delete_option( EventLog::OPTION );
		delete_option( Settings::OPTION );
		Settings::flush();
		update_option( 'home', 'http://garden.test' );
		$this->set_permalink_structure( '/%postname%/' );
		Links::reset_memo();
		$this->ids = LinkingFixture::create();
		$indexer   = new Indexer( new Extractor(), new Normalizer( 'en_US' ) );
		foreach ( array( 'A', 'B', 'C', 'D', 'E', 'F', 'G' ) as $key ) {
			$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				Lifecycle::table( 'posts' ),
				array(
					'post_id'   => $this->ids[ $key ],
					'post_type' => 'post',
					'modified'  => '2026-01-01 00:00:00',
					'state'     => 'new',
					'queued'    => 1,
					'left_out'  => get_post_meta( $this->ids[ $key ], '_perflinking_left_out', true ) ? 1 : 0,
				)
			);
		}
		foreach ( array( 'A', 'B', 'C', 'D', 'E', 'F', 'G' ) as $key ) {
			$indexer->read( $this->ids[ $key ] );
		}
		\Performant\InternalLinking\Index\Menus::recompute();
		update_option( 'perflinking_built', 1 );
		State::update(
			array(
				'last_run'  => time(),
				'drain_ran' => time(),
				'total'     => 9,
			)
		);
		Status::reset_memo();
	}

	public function tear_down() {
		EventLog::save();
		remove_all_filters( 'perflinking_max_phrases' );
		delete_option( 'perflinking_built' );
		delete_option( State::OPTION );
		delete_option( Settings::OPTION );
		delete_option( EventLog::OPTION );
		Settings::flush();
		Status::reset_memo();
		parent::tear_down();
	}

	/**
	 * Fields as label => value.
	 *
	 * @return array<string,string>
	 */
	private function map(): array {
		return wp_list_pluck( Diagnostics::fields(), 'value', 'label' );
	}

	public function test_labels_in_order_and_counts_match_status(): void {
		add_filter( 'perflinking_max_phrases', static fn() => 5 );
		$labels = wp_list_pluck( Diagnostics::fields(), 'label' );
		$this->assertSame(
			array( 'Plugin version', 'WordPress', 'PHP', 'Database', 'Web server', 'Site', 'Multisite', 'Active theme', 'Active plugins', 'Job runner', 'WP-Cron disabled', 'Next drain', 'Last index run', 'Last drain run', 'Index run or search going', 'Tracked posts', 'Total posts', 'Orphans', 'Waiting', 'Failed', 'Skipped', 'Table rows', 'seo phrases', 'Content types excluded', 'Link limit', 'Ignored phrases', 'Keep data', 'Locale', 'English word list', 'Status', 'Log' ),
			$labels
		);
		$counts = Status::counts();
		$f      = $this->map();
		$this->assertSame( (string) $counts['tracked'], $f['Tracked posts'] );
		$this->assertSame( '4', $f['Orphans'] );
		$this->assertSame( (string) $counts['skipped'], $f['Skipped'] );
		$this->assertMatchesRegularExpression( '/posts \d+ of \d+\nphrases \d+ of 5\nlinks \d+ of \d+\nsuggestions \d+\nchanges \d+/', $f['Table rows'] );
		$this->assertGreaterThanOrEqual( 1, (int) $f['seo phrases'] );
	}

	public function test_skipped_count(): void {
		global $wpdb;
		$wpdb->update( Lifecycle::table( 'posts' ), array( 'state' => 'skipped' ), array( 'post_id' => $this->ids['A'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		Status::reset_memo();
		$this->assertSame( 1, Status::counts()['skipped'] );
	}

	public function test_settings_and_nothing_personal(): void {
		update_option(
			Settings::OPTION,
			array(
				'excluded_types' => array( 'page' ),
				'link_limit'     => 5,
				'ignored'        => array( 'secret phrase one', 'secret phrase two' ),
			)
		);
		Settings::flush();
		$f = $this->map();
		$this->assertSame( 'page', $f['Content types excluded'] );
		$this->assertSame( '5', $f['Link limit'] );
		$this->assertSame( '2', $f['Ignored phrases'] );
		$text = Diagnostics::text();
		$this->assertStringNotContainsString( 'secret phrase', $text );
		$this->assertSame( 'http://garden.test', $f['Site'] );
		global $wpdb;
		$needles = array( 'pruning roses', 'compost heap', 'garden.test/' );
		foreach ( $this->ids as $id ) {
			$needles[] = get_the_title( $id );
			$needles[] = get_permalink( $id );
		}
		$needles = array_merge( $needles, $wpdb->get_col( 'SELECT phrase FROM ' . Lifecycle::table( 'phrases' ) . ' LIMIT 200' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		foreach ( array_filter( $needles ) as $needle ) {
			$this->assertStringNotContainsString( (string) $needle, $text );
		}
	}

	public function test_english_word_list_follows_locale(): void {
		add_filter( 'locale', static fn() => 'de_DE' );
		$this->assertSame( 'no', $this->map()['English word list'] );
		remove_all_filters( 'locale' );
		add_filter( 'locale', static fn() => 'en_US' );
		$this->assertSame( 'yes', $this->map()['English word list'] );
		remove_all_filters( 'locale' );
	}

	public function test_log_is_scrubbed_and_limited_to_the_newest_20(): void {
		update_option( EventLog::OPTION, array(), false );
		EventLog::record( 'job_error', "Table full near 'shipping policy'" );
		for ( $i = 1; $i <= 25; $i++ ) {
			EventLog::record( 'search', 'entry ' . $i );
		}
		$log = explode( "\n", $this->map()['Log'] );
		$this->assertCount( 20, $log );
		$this->assertStringEndsWith( 'entry 25', $log[0] );
		$this->assertStringEndsWith( 'entry 6', $log[19] );
		EventLog::save();
		EventLog::record( 'job_error', "Table full near 'shipping policy'" );
		$first = explode( "\n", $this->map()['Log'] )[0];
		$this->assertStringEndsWith( "near '…'", $first );
		$this->assertStringNotContainsString( 'shipping policy', Diagnostics::text() );
	}

	public function test_tables_not_created(): void {
		global $wpdb;
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::table( $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		}
		delete_option( Lifecycle::VERSION_OPTION );
		Status::reset_memo();
		$this->assertSame( 'not created', $this->map()['Table rows'] );
		Lifecycle::ensure();
	}

	public function test_site_health_has_the_same_fields(): void {
		$info = Diagnostics::site_health( array() );
		$this->assertArrayHasKey( 'performant-internal-linking', $info );
		$fields = array_values( $info['performant-internal-linking']['fields'] );
		$this->assertSame( wp_list_pluck( Diagnostics::fields(), 'value', 'label' ), wp_list_pluck( $fields, 'value', 'label' ) );
	}

	public function test_screen_shows_the_block_on_both_tabs(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Screen::menu();
		foreach ( array( 'links', 'settings' ) as $tab ) {
			$_GET['tab'] = $tab;
			ob_start();
			Screen::render();
			$html = (string) ob_get_clean();
			$this->assertStringContainsString( 'id="perflinking-diagnostics"', $html );
			$this->assertMatchesRegularExpression( '/<textarea[^>]*readonly/', $html );
			$this->assertStringContainsString( esc_textarea( Diagnostics::text() ), $html );
		}
		unset( $_GET['tab'] );
	}
}

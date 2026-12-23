<?php
/**
 * Tests for `wp performant-linking cleanup --network`.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests;

use Performant\InternalLinking\Cli\Cleanup;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Settings;
use WP_CLI;
use WP_CLI_Exit;
use WP_UnitTestCase;

/**
 * Covers Cli\Cleanup: arguments, exit codes, each site's "Keep data" and the cleaned mark.
 */
class CleanupTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_site_option( Lifecycle::CLEANED_OPTION );
		Settings::flush();
		WP_CLI::reset();
	}

	public function tear_down() {
		delete_site_option( Lifecycle::CLEANED_OPTION );
		Settings::flush();
		parent::tear_down();
	}

	/**
	 * Run the command and return its exit code.
	 *
	 * @param array<string,mixed> $flags Flags.
	 */
	private function run_cli( array $flags ): int {
		try {
			( new Cleanup() )( array(), $flags );
		} catch ( WP_CLI_Exit $e ) {
			return $e->getCode();
		}
		return 0;
	}

	/**
	 * Give the current site its tables, a row in each, and options.
	 *
	 * @param bool $keep Whether "Keep data" is on.
	 */
	private function seed( bool $keep ): void {
		global $wpdb;
		delete_option( Lifecycle::VERSION_OPTION );
		$this->assertTrue( Lifecycle::install() );
		$wpdb->insert( Lifecycle::table( 'links' ), array( 'source_id' => 1, 'target_id' => 2 ) ); // phpcs:ignore WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing
		update_option( Settings::OPTION, array( 'link_limit' => 3 ), false );
		update_option( 'perflinking_built', '1' );
		update_option( Settings::KEEP_OPTION, $keep ? '1' : '0', false );
	}

	/**
	 * Whether the current site still has its five tables. The test suite makes them temporary, so
	 * a SELECT tells rather than SHOW TABLES.
	 */
	private function has_tables(): bool {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$found    = 0;
		foreach ( Lifecycle::TABLES as $name ) {
			$found += null === $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Lifecycle::table( $name ) . '`' ) ? 0 : 1; // phpcs:ignore WordPress.DB
		}
		$wpdb->suppress_errors( $suppress );
		$this->assertContains( $found, array( 0, 5 ), 'Some tables are left, some gone.' );
		return 5 === $found;
	}

	private function has_options(): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", 'perflinking\_%' ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Three sites with data; the keys are site ids, the values their "Keep data".
	 *
	 * @param bool $third Site 3's "Keep data".
	 * @return array<int,bool>
	 */
	private function network( bool $third = false ): array {
		$sites = array(
			get_current_blog_id()           => false,
			self::factory()->blog->create() => true,
			self::factory()->blog->create() => $third,
		);
		foreach ( $sites as $site_id => $keep ) {
			switch_to_blog( $site_id );
			$this->seed( $keep );
			restore_current_blog();
		}
		return $sites;
	}

	/**
	 * Each site is cleaned by its own "Keep data", then the network is marked cleaned.
	 *
	 * @group multisite
	 */
	public function test_network_cleanup_honours_each_sites_keep_data(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$sites = $this->network();
		$count = get_sites( array( 'count' => true ) );

		$this->assertSame( 0, $this->run_cli( array( 'network' => true, 'yes' => true ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing

		foreach ( $sites as $site_id => $keep ) {
			switch_to_blog( $site_id );
			$this->assertSame( $keep, $this->has_tables(), "Site {$site_id}'s tables." );
			if ( ! $keep ) {
				$this->assertFalse( $this->has_options(), "Site {$site_id}'s options." );
			}
			restore_current_blog();
		}
		$this->assertSame( 1, (int) get_site_option( Lifecycle::CLEANED_OPTION ) );
		$this->assertSame( array(), WP_CLI::$confirms );
		$this->assertContains( "Cleaned sites 1–{$count} of {$count}.", WP_CLI::$lines );
		$this->assertContains( "Success: Removed the plugin's data from {$count} sites. Delete the plugin now, or deactivate and activate it again to use it.", WP_CLI::$lines );

		// While the network is marked cleaned no site gets tables; activating again clears the mark.
		switch_to_blog( array_key_last( $sites ) );
		$this->assertFalse( Lifecycle::install() );
		$this->assertFalse( $this->has_tables() );
		restore_current_blog();
		Lifecycle::activate();
		$this->assertFalse( get_site_option( Lifecycle::CLEANED_OPTION ) );
	}

	/**
	 * Without --yes the person is asked first.
	 *
	 * @group multisite
	 */
	public function test_network_cleanup_asks_first(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$count = get_sites( array( 'count' => true ) );
		$this->assertSame( 0, $this->run_cli( array( 'network' => true ) ) );
		$this->assertSame( array( "Remove the plugin's data from all {$count} sites of this network? Sites with \"Keep data\" ticked keep their tables. This cannot be undone." ), WP_CLI::$confirms );
	}

	/**
	 * Site 3 keeps its data and site 1 doesn't, whatever the order: each site's setting is read afresh.
	 *
	 * @group multisite
	 */
	public function test_each_site_reads_its_own_setting(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$sites = $this->network( true );
		Settings::keep_data(); // Site 1's answer, read first.

		$this->assertSame( 0, $this->run_cli( array( 'network' => true, 'yes' => true ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing

		foreach ( $sites as $site_id => $keep ) {
			switch_to_blog( $site_id );
			$this->assertSame( $keep, $this->has_tables(), "Site {$site_id}'s tables." );
			restore_current_blog();
		}
	}

	/**
	 * With the network already cleaned, no site is visited.
	 *
	 * @group multisite
	 */
	public function test_already_cleaned_network_is_not_walked(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		self::factory()->blog->create();
		update_site_option( Lifecycle::CLEANED_OPTION, 1 );
		$visits = 0;
		$count  = static function () use ( &$visits ): void {
			++$visits;
		};
		add_action( 'switch_blog', $count );

		$code = $this->run_cli( array( 'network' => true, 'yes' => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing

		remove_action( 'switch_blog', $count );
		$this->assertSame( 0, $code );
		$this->assertSame( 0, $visits );
		$this->assertContains( "Success: The plugin's data was already removed from this network.", WP_CLI::$lines );
	}

	/**
	 * A site that throws is reported; the others are cleaned, the mark isn't set, the exit is 1.
	 *
	 * @group multisite
	 */
	public function test_a_failing_site_is_reported_and_the_mark_not_set(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$sites  = $this->network();
		$broken = array_key_last( $sites );
		$throw  = static function ( $value ) use ( $broken ) {
			if ( get_current_blog_id() === $broken ) {
				throw new \RuntimeException( 'Database went away.' );
			}
			return $value;
		};
		add_filter( 'pre_option_' . Settings::KEEP_OPTION, $throw );

		$code = $this->run_cli( array( 'network' => true, 'yes' => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing

		remove_filter( 'pre_option_' . Settings::KEEP_OPTION, $throw );
		$this->assertSame( 1, $code );
		$this->assertContains( "Warning: Site {$broken}: Database went away.", WP_CLI::$lines );
		$this->assertContains( 'Error: 1 sites could not be cleaned. Run the command again.', WP_CLI::$lines );
		$this->assertFalse( get_site_option( Lifecycle::CLEANED_OPTION ) );
		$this->assertSame( get_main_site_id(), get_current_blog_id() );
		switch_to_blog( get_main_site_id() );
		$this->assertFalse( $this->has_tables() );
		restore_current_blog();
	}

	public function test_without_network_it_refuses(): void {
		$this->assertSame( 2, $this->run_cli( array( 'yes' => true ) ) );
		$this->assertContains( "Error: Add --network: this command removes the plugin's data from every site of the network.", WP_CLI::$lines );
	}

	public function test_on_a_single_site_it_refuses_and_deletes_nothing(): void {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only.' );
		}
		$this->seed( false );
		$this->assertSame( 2, $this->run_cli( array( 'network' => true, 'yes' => true ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		$this->assertContains( 'Error: This command is for a multisite network. On a single site, delete the plugin from the Plugins screen.', WP_CLI::$lines );
		$this->assertTrue( $this->has_tables() );
		$this->assertTrue( $this->has_options() );
	}
}

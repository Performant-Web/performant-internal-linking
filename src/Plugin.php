<?php
/**
 * Plugin entry point.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * The capability every screen and route needs (SPEC §8).
	 */
	public static function capability(): string {
		return (string) apply_filters( 'perflinking_capability', 'manage_options' );
	}

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Lifecycle::register();
		Jobs\Runner::init();
		Jobs\IndexJob::register();
		Jobs\ScanJob::register();
		Index\Posts::init();
		Rest::register();
		if ( is_admin() ) {
			Admin\Screen::register();
			Editor\Panel::register();
			add_filter( 'debug_information', array( Status\Diagnostics::class, 'site_health' ) );
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'performant-linking', Cli::class );
			\WP_CLI::add_command( 'performant-linking cleanup', Cli\Cleanup::class );
		}
		// Read from the autoloaded options so an absent flag costs no query (SPEC §10); the flag is saved autoloaded.
		$autoloaded = wp_load_alloptions();
		if ( '1' === (string) ( $autoloaded['perflinking_built'] ?? '' ) ) {
			add_action( Jobs\Runner::PREFIX . Jobs\Drain::NAME, array( Jobs\Drain::class, 'run' ) );
		}

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perflinking_loaded' );
	}
}

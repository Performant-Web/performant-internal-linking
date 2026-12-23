<?php
/**
 * WP-CLI: `wp performant-linking cleanup --network` (SPEC §8 F6, §14).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Cli;

use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Lifecycle\Uninstall;

/**
 * Removes the plugin's data from every site of a network, for a network too large for uninstall to finish.
 * Exit 0: finished, or already done. Exit 1: a site could not be cleaned. Exit 2: no --network, or not a network.
 */
final class Cleanup {

	/**
	 * Remove the plugin's data from every site of the network, 100 sites at a time.
	 *
	 * Each site honours its own "Keep data". Links the plugin inserted stay in the posts.
	 * Run it before deleting the plugin on a large network.
	 *
	 * ## OPTIONS
	 *
	 * --network
	 * : Required: the command works on every site of the network.
	 *
	 * [--yes]
	 * : Don't ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-linking cleanup --network
	 *
	 * @param string[]            $args       Positional arguments (none).
	 * @param array<string,mixed> $assoc_args Flags.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		if ( empty( $assoc_args['network'] ) ) {
			$this->halt( "Add --network: this command removes the plugin's data from every site of the network." );
		}
		if ( ! is_multisite() ) {
			$this->halt( 'This command is for a multisite network. On a single site, delete the plugin from the Plugins screen.' );
		}
		if ( get_site_option( Lifecycle::CLEANED_OPTION ) ) {
			\WP_CLI::success( "The plugin's data was already removed from this network." );
			return;
		}
		$total = (int) get_sites( array( 'count' => true ) );
		\WP_CLI::confirm( "Remove the plugin's data from all {$total} sites of this network? Sites with \"Keep data\" ticked keep their tables. This cannot be undone.", $assoc_args );

		$failed = 0;
		$done   = Uninstall::walk(
			static function ( array $ids, int $before ) use ( $total ): void {
				\WP_CLI::line( sprintf( 'Cleaned sites %1$d–%2$d of %3$d.', $before + 1, $before + count( $ids ), $total ) );
			},
			static function ( int $id, \Throwable $e ) use ( &$failed ): void {
				++$failed;
				\WP_CLI::warning( "Site {$id}: " . $e->getMessage() );
			}
		);
		if ( $failed ) {
			\WP_CLI::error( "{$failed} sites could not be cleaned. Run the command again." );
			return;
		}
		update_site_option( Lifecycle::CLEANED_OPTION, 1 );
		\WP_CLI::success( "Removed the plugin's data from {$done} sites. Delete the plugin now, or deactivate and activate it again to use it." );
	}

	/**
	 * Refuse a value we check: exit 2 (SPEC F6).
	 *
	 * @param string $message What to do instead.
	 * @return never
	 */
	private function halt( string $message ): void {
		\WP_CLI::error( $message, false );
		\WP_CLI::halt( 2 );
		exit( 2 ); // Never reached: halt() exits.
	}
}

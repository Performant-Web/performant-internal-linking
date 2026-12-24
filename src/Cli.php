<?php
/**
 * WP-CLI: a person at the shell has our capability (SPEC §8 F6).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking;

use Performant\InternalLinking\Admin\LinksQuery;
use Performant\InternalLinking\Jobs\IndexJob;
use Performant\InternalLinking\Jobs\Runner;
use Performant\InternalLinking\Jobs\ScanJob;
use Performant\InternalLinking\Jobs\Store;
use Performant\InternalLinking\Suggest\InboundScan;
use Performant\InternalLinking\Suggest\Ranker;

/**
 * Manage internal links from the command line. Matching is the same code the screens use.
 * Exit 0: finished. Exit 1: a run stopped on an error, a state refused it, or no index yet. Exit 2: a bad post id, --view or --format.
 */
final class Cli {

	const FORMATS = array( 'table', 'json', 'csv' );
	const BUSY    = 'An index run or a search is going. Try again when it has finished.';

	/**
	 * Build the index: read every published post on this server. Nothing leaves the site.
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-linking index
	 */
	public function index(): void {
		$this->ensure_tables();
		$started = IndexJob::start();
		if ( is_wp_error( $started ) ) {
			$this->fail( 'perflinking_busy' === $started->get_error_code() ? self::BUSY : $started->get_error_message() );
		}
		$bar    = null;
		$last   = 0;
		$status = Runner::run_to_end(
			IndexJob::NAME,
			static function ( array $status ) use ( &$bar, &$last ): void {
				$total = (int) $status['progress']['total'];
				$done  = (int) $status['progress']['done'];
				if ( null === $bar ) {
					$bar = \WP_CLI\Utils\make_progress_bar( 'Indexing', max( 1, $total ) );
				}
				$bar->tick( max( 0, $done - $last ) );
				$last = $done;
			}
		);
		if ( $bar ) {
			$bar->finish();
		}
		if ( '' !== $status['last_error'] ) {
			$this->fail( $status['last_error'] );
		}
		if ( $status['running'] ) {
			$this->fail( self::BUSY );
		}
		$failed = (int) ( Store::load( IndexJob::NAME )['state']['failed'] ?? 0 );
		if ( $failed > 0 ) {
			$this->fail( sprintf( '%d posts could not be read. See: wp performant-linking list --view=not-read', $failed ) );
		}
		Status::reset_memo();
		$counts = Status::counts();
		\WP_CLI::success( sprintf( 'Index built: %d posts, %d orphans.', $counts['tracked'], $counts['orphans'] ) );
	}

	/**
	 * List the indexed posts with their link counts, by post id.
	 *
	 * ## OPTIONS
	 *
	 * [--view=<view>]
	 * : One of all, orphans, no-links-out, left-out, not-read.
	 * ---
	 * default: all
	 * ---
	 *
	 * [--post_type=<type>]
	 * : Only this post type.
	 *
	 * [--format=<format>]
	 * : One of table, json, csv.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-linking list --view=orphans --format=csv
	 *
	 * @param string[]            $args       Positional arguments (none).
	 * @param array<string,mixed> $assoc_args Flags.
	 */
	public function list( $args = array(), $assoc_args = array() ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$view = (string) ( $assoc_args['view'] ?? 'all' );
		if ( ! in_array( $view, LinksQuery::VIEWS, true ) ) {
			$this->usage( 'view', $view, LinksQuery::VIEWS );
		}
		$format = $this->format( $assoc_args );
		$this->ready();
		global $wpdb;
		$where = LinksQuery::view_where( $view );
		$type  = (string) ( $assoc_args['post_type'] ?? '' );
		if ( '' !== $type ) {
			$where .= $wpdb->prepare( ' AND p.post_type = %s', $type );
		}
		$sql  = 'SELECT p.post_id AS id, p.post_type AS type, t.post_title AS title, p.in_links, p.out_internal, p.out_external, p.words, p.in_menu, p.left_out, p.state FROM ' . Lifecycle::table( 'posts' ) . " p JOIN {$wpdb->posts} t ON t.ID = p.post_id WHERE {$where} ORDER BY p.post_id ASC";
		$rows = (array) $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		\WP_CLI\Utils\format_items( $format, $rows, array( 'id', 'type', 'title', 'in_links', 'out_internal', 'out_external', 'words', 'in_menu', 'left_out', 'state' ) );
	}

	/**
	 * Suggest links to add in one post, from its saved content.
	 *
	 * ## OPTIONS
	 *
	 * <post-id>
	 * : The post to suggest links for.
	 *
	 * [--format=<format>]
	 * : One of table, json, csv.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-linking suggest 42
	 *
	 * @param string[]            $args       The post id.
	 * @param array<string,mixed> $assoc_args Flags.
	 */
	public function suggest( $args = array(), $assoc_args = array() ): void {
		$format = $this->format( $assoc_args );
		$this->ready();
		$id   = $this->tracked( (string) ( $args[0] ?? '' ) );
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post ) {
			$this->not_tracked( $id );
		}
		$result = array( 'suggestions' => array() );
		try {
			$result = ( new Ranker() )->suggest( $post, array( '' => $post->post_content ) );
		} catch ( \RuntimeException $e ) {
			$this->fail( $e->getMessage() );
		}
		if ( ! $result['suggestions'] ) {
			\WP_CLI::line( sprintf( 'No suggestions for post %d.', $id ) );
			return;
		}
		$rows = array();
		foreach ( $result['suggestions'] as $s ) {
			$rows[] = array(
				'target_id'    => $s['target_id'],
				'target_title' => $s['title'],
				'source'       => $s['source'],
				'score'        => $s['score'],
				'anchor'       => $s['anchor'],
			);
		}
		\WP_CLI\Utils\format_items( $format, $rows, array( 'target_id', 'target_title', 'source', 'score', 'anchor' ) );
	}

	/**
	 * Find posts that could link to one post. Stores the results as the screen's search does; changes no post.
	 *
	 * ## OPTIONS
	 *
	 * <post-id>
	 * : The post that would be linked to.
	 *
	 * [--format=<format>]
	 * : One of table, json, csv.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-linking inbound 42
	 *
	 * @param string[]            $args       The post id.
	 * @param array<string,mixed> $assoc_args Flags.
	 */
	public function inbound( $args = array(), $assoc_args = array() ): void {
		$format = $this->format( $assoc_args );
		$this->ready();
		$id      = $this->tracked( (string) ( $args[0] ?? '' ) );
		$started = InboundScan::start( $id );
		if ( is_wp_error( $started ) ) {
			'perflinking_not_found' === $started->get_error_code() ? $this->not_tracked( $id ) : $this->fail( $started->get_error_message() );
		}
		$status = Runner::run_to_end( ScanJob::NAME );
		if ( '' !== $status['last_error'] ) {
			$this->fail( $status['last_error'] );
		}
		if ( $status['running'] ) {
			$this->fail( self::BUSY );
		}
		$rows = array();
		foreach ( InboundScan::results( $id ) as $r ) {
			$rows[] = array(
				'source_id'    => $r['source_id'],
				'source_title' => $r['title'],
				'source'       => $r['source'],
				'score'        => $r['score'],
				'anchor'       => $r['anchor'],
			);
		}
		if ( ! $rows ) {
			\WP_CLI::line( sprintf( 'No posts could link to post %d.', $id ) );
			return;
		}
		\WP_CLI\Utils\format_items( $format, $rows, array( 'source_id', 'source_title', 'source', 'score', 'anchor' ) );
	}

	/**
	 * The tables exist, or exit 1 with the stored error (SPEC §11).
	 */
	private function ensure_tables(): void {
		if ( ! Lifecycle::ensure() ) {
			$this->fail( (string) ( State::get()['table_error'] ?? '' ) );
		}
	}

	/**
	 * Tables exist and an index has been built, or exit 1.
	 */
	private function ready(): void {
		$this->ensure_tables();
		if ( '1' !== (string) get_option( 'perflinking_built' ) ) {
			$this->fail( 'Build the index first: wp performant-linking index' );
		}
	}

	/**
	 * A post id that has a live row in the posts table, or exit 2.
	 *
	 * @param string $given The argument.
	 * @return int
	 */
	private function tracked( string $given ): int {
		global $wpdb;
		$id = ctype_digit( $given ) ? (int) $given : 0;
		if ( $id && null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE post_id = %d AND gone = 0', Lifecycle::table( 'posts' ), $id ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return $id;
		}
		$this->not_tracked( $id );
	}

	/**
	 * Exit 2: not a tracked post.
	 *
	 * @param int $id The id.
	 * @return never
	 */
	private function not_tracked( int $id ): void {
		$this->halt( sprintf( 'Post %d is not a tracked post.', $id ) );
	}

	/**
	 * The validated --format.
	 *
	 * @param array<string,mixed> $assoc_args Flags.
	 */
	private function format( array $assoc_args ): string {
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( ! in_array( $format, self::FORMATS, true ) ) {
			$this->usage( 'format', $format, self::FORMATS );
		}
		return $format;
	}

	/**
	 * Exit 2: an unknown flag value.
	 *
	 * @param string   $flag  The flag.
	 * @param string   $value What was given.
	 * @param string[] $valid Allowed values.
	 * @return never
	 */
	private function usage( string $flag, string $value, array $valid ): void {
		$this->halt( sprintf( 'Unknown --%1$s: %2$s. Use one of: %3$s.', $flag, $value, implode( ', ', $valid ) ) );
	}

	/**
	 * Print an error and exit 1.
	 *
	 * @param string $message The message.
	 * @return never
	 */
	private function fail( string $message ): void {
		\WP_CLI::error( $message );
		exit( 1 ); // Never reached: error() exits. Tells static analysis so.
	}

	/**
	 * Print an error and exit 2.
	 *
	 * @param string $message The message.
	 * @return never
	 */
	private function halt( string $message ): void {
		\WP_CLI::error( $message, false );
		\WP_CLI::halt( 2 );
		exit( 2 ); // Never reached: halt() exits.
	}
}

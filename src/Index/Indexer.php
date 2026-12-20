<?php
/**
 * Read one post into the index, and remove a gone one.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Index;

use Performant\InternalLinking\EventLog;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Text\Extractor;
use Performant\InternalLinking\Text\Normalizer;

/**
 * SPEC §8 F1 "Reading one post". No job, no scheduling: the index run and the drain call it. Never writes content.
 */
final class Indexer {

	const DEFAULT_MAX_BYTES = 1048576;

	/**
	 * The content reader.
	 *
	 * @var Extractor
	 */
	private Extractor $extractor;

	/**
	 * The normalizer for the site's locale.
	 *
	 * @var Normalizer
	 */
	private Normalizer $normalizer;

	/**
	 * Build an indexer.
	 *
	 * @param Extractor  $extractor  The content reader.
	 * @param Normalizer $normalizer The normalizer for the site's locale.
	 */
	public function __construct( Extractor $extractor, Normalizer $normalizer ) {
		$this->extractor  = $extractor;
		$this->normalizer = $normalizer;
	}

	/**
	 * Read one post.
	 *
	 * @param int $post_id Post ID.
	 * @return string The row's new state, or '' when there is no live row.
	 */
	public function read( int $post_id ): string {
		global $wpdb;
		$table = Lifecycle::table( 'posts' );
		$gone  = $wpdb->get_var( $wpdb->prepare( "SELECT gone FROM {$table} WHERE post_id = %d", $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( null === $gone || 0 !== (int) $gone ) {
			return '';
		}
		try {
			return $this->index( $post_id );
		} catch ( \Throwable $e ) {
			$message = (string) $e->getMessage();
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$table,
				array(
					'state'  => 'failed',
					'detail' => mb_substr( $message, 0, 255 ),
					'queued' => 0,
				),
				array( 'post_id' => $post_id )
			);
			EventLog::record( 'index_failed', $message, array( $post_id ) );
			return 'failed';
		}
	}

	/**
	 * Remove a gone post and everything that names it.
	 *
	 * @param int $post_id Post ID.
	 * @throws \RuntimeException On a database error.
	 */
	public function remove( int $post_id ): void {
		global $wpdb;
		$targets = Links::delete_for( $post_id );
		$wpdb->delete( Lifecycle::table( 'phrases' ), array( 'post_id' => $post_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->throw_on_error();
		$suggestions = Lifecycle::table( 'suggestions' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$suggestions} WHERE source_id = %d OR target_id = %d", $post_id, $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->throw_on_error();
		$wpdb->delete( Lifecycle::table( 'posts' ), array( 'post_id' => $post_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->throw_on_error();
		Links::recount( $targets );
	}

	/**
	 * The work of read(), which may throw.
	 *
	 * @param int $post_id Post ID.
	 * @return string The new state.
	 * @throws \RuntimeException When the post is gone or a query fails.
	 */
	private function index( int $post_id ): string {
		global $wpdb;
		$table = Lifecycle::table( 'posts' );
		$post  = get_post( $post_id );
		if ( ! $post ) {
			throw new \RuntimeException( 'The post no longer exists.' );
		}
		$now = gmdate( 'Y-m-d H:i:s' );

		$max = (int) apply_filters( 'perflinking_max_content_bytes', self::DEFAULT_MAX_BYTES );
		if ( strlen( $post->post_content ) > $max ) {
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$table,
				array(
					'state'   => 'skipped',
					'queued'  => 0,
					'indexed' => $now,
					'detail'  => null,
				),
				array( 'post_id' => $post_id )
			);
			return 'skipped';
		}

		$read  = $this->extractor->extract( $post->post_content );
		$links = Links::replace( $post_id, $read['links'] );
		Phrases::replace( $post_id, Phrases::build( $post, $read['headings'], $this->normalizer ) );

		$words = 0;
		foreach ( $read['runs'] as $run ) {
			$words += $this->normalizer->word_count( $run['text'] );
		}
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$table,
			array(
				'words'        => $words,
				'out_internal' => min( $links['out_internal'], 65535 ),
				'out_external' => min( $links['out_external'], 65535 ),
				'indexed'      => $now,
				'state'        => 'indexed',
				'detail'       => null,
				'queued'       => 0,
			),
			array( 'post_id' => $post_id )
		);
		$this->throw_on_error();
		Links::recount( $links['targets'] );
		return 'indexed';
	}

	/**
	 * Turn a database error into an exception.
	 *
	 * @throws \RuntimeException With the database's message.
	 */
	private function throw_on_error(): void {
		global $wpdb;
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}
}

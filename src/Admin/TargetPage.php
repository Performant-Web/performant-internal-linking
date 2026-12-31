<?php
/**
 * One target's page on our screen: the search for posts that could link to it, and its results (SPEC §8 F5).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Admin;

use Performant\InternalLinking\Jobs\ScanJob;
use Performant\InternalLinking\Jobs\Store;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Suggest\InboundScan;

/**
 * Renders the page for `&target=<id>`; `assets/admin.js` starts the search, polls it and runs the line actions.
 */
final class TargetPage {

	/**
	 * The requested target id, or 0.
	 */
	public static function requested(): int {
		return isset( $_GET['target'] ) ? absint( wp_unslash( $_GET['target'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- a read-only view.
	}

	/**
	 * Print the page.
	 *
	 * @param int $target_id The target.
	 */
	public static function render( int $target_id ): void {
		global $wpdb;
		$posts = Lifecycle::table( 'posts' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT left_out FROM {$posts} WHERE post_id = %d AND gone = 0", $target_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$back  = admin_url( 'tools.php?page=' . Screen::SLUG . '&tab=links' );
		if ( ! $row || ! get_post( $target_id ) ) {
			echo '<p>' . esc_html__( 'No posts here.', 'performant-internal-linking' ) . ' <a href="' . esc_url( $back ) . '">' . esc_html__( 'Back to the Links tab', 'performant-internal-linking' ) . '</a></p>';
			return;
		}
		$title = get_the_title( $target_id );
		$edit  = get_edit_post_link( $target_id );
		echo '<h2>' . esc_html__( 'Posts that could link to', 'performant-internal-linking' ) . ' ';
		echo $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
		echo '</h2><p><a href="' . esc_url( $back ) . '">' . esc_html__( 'Back to the Links tab', 'performant-internal-linking' ) . '</a></p>';

		$job     = Store::load( ScanJob::NAME );
		$mine    = (int) ( $job['state']['target_id'] ?? 0 ) === $target_id;
		$running = $mine && $job['running'];
		$scan    = isset( $_GET['scan'] ) && '1' === $_GET['scan']; // phpcs:ignore WordPress.Security.NonceVerification -- starts a search through the REST route, which checks the nonce.
		$attrs   = ' data-perflinking-target="' . (int) $target_id . '"' . ( $scan && ! $running ? ' data-perflinking-autoscan="1"' : '' ) . ( $running ? ' data-perflinking-searching="1"' : '' );
		echo '<div' . $attrs . '>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from integers and constants.
		echo '<div data-perflinking-target-notice class="notice notice-error inline" role="alert" hidden></div>';
		if ( $running ) {
			self::searching( $job );
		} elseif ( (int) $row['left_out'] ) {
			self::line( __( 'This post is left out of link suggestions.', 'performant-internal-linking' ) );
		} elseif ( ! InboundScan::has_phrases( $target_id ) ) {
			self::line( __( 'This post has nothing to match yet. Add keywords to it in the editor, then search again.', 'performant-internal-linking' ) );
		} else {
			self::results( $target_id, $mine ? $job : array() );
		}
		echo '</div>';
	}

	/**
	 * A plain status line.
	 *
	 * @param string $text The text.
	 */
	private static function line( string $text ): void {
		echo '<p data-perflinking-line>' . esc_html( $text ) . '</p>';
	}

	/**
	 * The progress line and Cancel while the search runs.
	 *
	 * @param array<string,mixed> $job The stored job.
	 */
	private static function searching( array $job ): void {
		$total = (int) ( $job['progress']['total'] ?? 0 );
		// Until the search has counted its posts, a total of 0 would read as "nothing to search".
		$text = $total
			? sprintf( /* translators: 1: posts read, 2: total posts. */ __( 'Reading posts: %1$d of %2$d', 'performant-internal-linking' ), (int) $job['progress']['done'], $total )
			: __( 'Reading posts…', 'performant-internal-linking' );
		echo '<p><span data-perflinking-scan-progress>' . esc_html( $text ) . '</span> <button type="button" class="button" data-perflinking-scan-cancel>' . esc_html__( 'Cancel', 'performant-internal-linking' ) . '</button></p>';
	}

	/**
	 * The stored results under the line that says how the last search ended.
	 *
	 * @param int                 $target_id The target.
	 * @param array<string,mixed> $job       The stored job when it was for this target, else empty.
	 */
	private static function results( int $target_id, array $job ): void {
		$rows     = InboundScan::results( $target_id );
		$finished = $job && (int) $job['finished'] > time() - InboundScan::DAYS * DAY_IN_SECONDS;
		$done     = (int) ( $job['progress']['done'] ?? 0 );
		$total    = (int) ( $job['progress']['total'] ?? 0 );
		if ( $finished && '' !== $job['last_error'] ) {
			/* translators: %s: the error. */
			self::line( sprintf( __( 'The search stopped: %s. Search again.', 'performant-internal-linking' ), $job['last_error'] ) );
		} elseif ( $finished && $job['cancelled'] ) {
			/* translators: 1: posts read, 2: total posts. */
			self::line( sprintf( __( 'Search stopped at %1$d of %2$d.', 'performant-internal-linking' ), $done, $total ) );
		} elseif ( ! $rows && $finished && 0 === (int) ( $job['state']['found'] ?? 1 ) ) {
			self::line( __( 'No post mentions this one\'s title, headings or keywords. Add keywords to it in the editor, then search again.', 'performant-internal-linking' ) );
		} elseif ( ! $rows ) {
			self::line( __( 'No results stored for this post.', 'performant-internal-linking' ) );
		}
		echo '<p><button type="button" class="button' . ( $rows ? '' : ' button-primary' ) . '" data-perflinking-scan-start>' . esc_html__( 'Search', 'performant-internal-linking' ) . '</button></p>';
		if ( ! $rows ) {
			return;
		}
		self::batch_bar( $rows );
		echo '<ul data-perflinking-results>';
		foreach ( $rows as $row ) {
			self::result( $target_id, $row );
		}
		echo '</ul>';
	}

	/**
	 * "Insert ticked links (0)", shown when at least one line may be inserted; `assets/admin.js` keeps the count.
	 *
	 * @param array<int,array<string,mixed>> $rows From InboundScan::results().
	 */
	private static function batch_bar( array $rows ): void {
		if ( ! array_filter( array_column( $rows, 'can_edit' ) ) ) {
			return;
		}
		echo '<p data-perflinking-batch><button type="button" class="button" data-perflinking-insert-ticked disabled>';
		/* translators: %s: the number of ticked lines, in brackets. */
		echo esc_html( sprintf( __( 'Insert ticked links (%s)', 'performant-internal-linking' ), '0' ) );
		echo '</button> <span class="description" data-perflinking-batch-note></span></p>';
	}

	/**
	 * One result line.
	 *
	 * @param int                 $target_id The target.
	 * @param array<string,mixed> $row       From InboundScan::results().
	 */
	private static function result( int $target_id, array $row ): void {
		$labels = array(
			'keyword' => __( 'Keyword', 'performant-internal-linking' ),
			'seo'     => __( 'SEO keyword', 'performant-internal-linking' ),
			'title'   => __( 'Title', 'performant-internal-linking' ),
			'heading' => __( 'Heading', 'performant-internal-linking' ),
		);
		$source = (int) $row['source_id'];
		$edit   = get_edit_post_link( $source );
		$title  = '' === $row['title'] ? __( '(no title)', 'performant-internal-linking' ) : $row['title'];
		echo '<li data-perflinking-line-source="' . (int) $source . '" data-perflinking-anchor="' . esc_attr( $row['anchor'] ) . '">';
		if ( $row['can_edit'] ) {
			/* translators: %s: the title of the post that would get the link. */
			$tick = sprintf( __( 'Tick to insert: %s', 'performant-internal-linking' ), $title );
			echo '<input type="checkbox" data-perflinking-tick aria-label="' . esc_attr( $tick ) . '"> ';
		}
		echo '<strong>' . ( $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title ) ) . '</strong><br>';
		echo '<span data-perflinking-sentence>' . esc_html( $row['before'] ) . '<b>' . esc_html( $row['anchor'] ) . '</b>' . esc_html( $row['after'] ) . '</span><br>';
		/* translators: 1: where the phrase was found, such as Title, 2: the match score */
		$meta = sprintf( __( '%1$s · Score: %2$s', 'performant-internal-linking' ), $labels[ $row['source'] ] ?? $row['source'], number_format_i18n( (int) $row['score'] ) );
		echo '<span class="description">' . esc_html( $meta ) . '</span> ';
		echo '<span data-perflinking-actions-line>';
		if ( $row['can_edit'] ) {
			echo '<button type="button" class="button button-small" data-perflinking-insert>' . esc_html__( 'Insert link', 'performant-internal-linking' ) . '</button> ';
			echo '<button type="button" class="button button-small" data-perflinking-dismiss>' . esc_html__( 'Dismiss', 'performant-internal-linking' ) . '</button>';
		} else {
			$url = get_permalink( $target_id );
			echo '<button type="button" class="button button-small" data-perflinking-copy="' . esc_url( (string) $url ) . '">' . esc_html__( 'Copy link', 'performant-internal-linking' ) . '</button> ';
			if ( $edit ) {
				echo '<a class="button button-small" href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit post', 'performant-internal-linking' ) . '</a> ';
			}
			echo '<em>' . esc_html__( 'Made with a page builder: add the link there.', 'performant-internal-linking' ) . '</em>';
		}
		echo '</span></li>';
	}
}

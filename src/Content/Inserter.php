<?php
/**
 * Wraps a matched byte range of post content in a link (SPEC F3, F5) and answers whether the plugin may edit a post.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Content;

use InvalidArgumentException;
use Performant\InternalLinking\EventLog;
use Performant\InternalLinking\Index\Indexer;
use Performant\InternalLinking\Index\Links;
use Performant\InternalLinking\Index\Posts;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Settings;
use Performant\InternalLinking\Suggest\Matcher;
use Performant\InternalLinking\Suggest\Ranker;
use Performant\InternalLinking\Text\Extractor;
use Performant\InternalLinking\Text\Normalizer;
use Performant\InternalLinking\Text\TagProcessor;
use WP_Error;
use WP_Post;

/**
 * The wrap is pure string work; insert() is F5's one write to a post, after its nine checks.
 */
class Inserter {

	/**
	 * Wraps the bytes from $start to $end in an anchor to $url. Nothing else in the string changes.
	 *
	 * The bytes come from the matcher's offsets on the post's own content; $url is the target's permalink,
	 * never request data, and is escaped here so the attribute cannot break out.
	 *
	 * @param string $html  Post content.
	 * @param int    $start First byte of the anchor text.
	 * @param int    $end   One past the last byte of the anchor text.
	 * @param string $url   Target permalink.
	 * @return string
	 * @throws InvalidArgumentException When the range is empty or outside the content.
	 */
	public static function wrap( string $html, int $start, int $end, string $url ): string {
		if ( $start < 0 || $end > strlen( $html ) || $end <= $start ) {
			throw new InvalidArgumentException( 'Link range is outside the content or empty.' );
		}
		return substr( $html, 0, $start )
			. '<a href="' . esc_url( $url ) . '">'
			. substr( $html, $start, $end - $start )
			. '</a>'
			. substr( $html, $end );
	}

	/**
	 * Whether the plugin may edit this post. Only the `perflinking_can_edit` filter decides; the default is yes.
	 *
	 * @param WP_Post $post The post to change.
	 * @return bool
	 */
	public static function can_edit( WP_Post $post ): bool {
		return (bool) apply_filters( 'perflinking_can_edit', true, $post );
	}

	/**
	 * Inserts one link into the source's stored content (SPEC §8 F5, checks 2 to 9).
	 *
	 * The caller has done check 1 (the user's rights).
	 *
	 * @param int    $source_id The post to change.
	 * @param int    $target_id The post to link to.
	 * @param string $anchor    The words to link, byte for byte as the search found them.
	 * @return array{id: int, revision: bool}|WP_Error
	 */
	public static function insert( int $source_id, int $target_id, string $anchor ) {
		$source = get_post( $source_id );
		$target = get_post( $target_id );
		if ( ! $source || ! $target || ! self::tracked( $source ) || ! self::tracked( $target ) ) {
			return self::error( 'not_found', __( 'That post is not tracked.', 'performant-internal-linking' ), 404 );
		}
		if ( ! self::can_edit( $source ) ) {
			return self::error( 'cannot_edit', __( 'This post is made with a page builder. Add the link there.', 'performant-internal-linking' ) );
		}
		$locked = self::locked_by( $source_id );
		if ( $locked ) {
			/* translators: %s: a user's display name. */
			return self::error( 'locked', sprintf( __( '%s is editing this post. Try again when they have finished.', 'performant-internal-linking' ), $locked ) );
		}
		$old   = self::stored_content( $source_id );
		$found = self::find( $old, $target_id, $anchor );
		if ( $found instanceof WP_Error ) {
			return $found;
		}
		$permalink   = (string) get_permalink( $target_id );
		$content_new = self::wrap( $old, $found['start'], $found['end'], $permalink );
		$failed      = self::commit( $source_id, $old, $content_new );
		if ( $failed ) {
			return $failed;
		}
		return self::record( $source, $target_id, $anchor, esc_url( $permalink ) );
	}

	/**
	 * Undoes one inserted link (SPEC §8 F5, Undo). The caller has done the user's rights.
	 *
	 * @param int $change_id The change to undo.
	 * @return array{id: int, undone: string}|WP_Error
	 */
	public static function undo( int $change_id ) {
		$change = Changes::get( $change_id );
		$source = $change ? get_post( (int) $change['source_id'] ) : null;
		if ( ! $change || ! $source ) {
			return self::error( 'not_found', __( 'That change does not exist.', 'performant-internal-linking' ), 404 );
		}
		if ( ! empty( $change['undone'] ) ) {
			return self::error( 'already_undone', __( 'This link was already undone.', 'performant-internal-linking' ) );
		}
		if ( ! self::can_edit( $source ) ) {
			return self::error( 'cannot_edit', __( 'This post is made with a page builder. Remove the link there.', 'performant-internal-linking' ) );
		}
		$locked = self::locked_by( $source->ID );
		if ( $locked ) {
			/* translators: %s: a user's display name. */
			return self::error( 'locked', sprintf( __( '%s is editing this post. Try again when they have finished.', 'performant-internal-linking' ), $locked ) );
		}
		if ( 'removed' === ( $change['kind'] ?? 'added' ) ) {
			return self::undo_removal( $change, $source );
		}
		$old   = self::stored_content( $source->ID );
		$spans = self::find_link( $old, (string) $change['url'], (string) $change['anchor'] );
		if ( ! $spans ) {
			return self::link_not_found( $source->ID );
		}
		$content_new = substr( $old, 0, $spans['open_start'] ) . substr( $old, $spans['open_end'], $spans['close_start'] - $spans['open_end'] ) . substr( $old, $spans['close_end'] );
		$failed      = self::commit( $source->ID, $old, $content_new );
		if ( $failed ) {
			return $failed;
		}
		Changes::mark_undone( $change_id );
		( new Indexer( new Extractor(), Normalizer::for_site() ) )->read( $source->ID );
		EventLog::record( 'link_removed', '', array( $source->ID, (int) $change['target_id'] ) );
		do_action( 'perflinking_link_removed', $change_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		return self::undone( $change_id );
	}

	/**
	 * Removes one link from the source's stored content: unwraps the first `a` that resolves to the target (SPEC §8 F5, Remove link).
	 *
	 * The caller has done the user's rights.
	 *
	 * @param int $source_id The post to change.
	 * @param int $target_id The post the link goes to.
	 * @return array{id: int, anchor: string, revision: bool}|WP_Error
	 */
	public static function remove( int $source_id, int $target_id ) {
		$source = get_post( $source_id );
		if ( ! $source || ! self::has_row( $source_id ) || ! self::has_row( $target_id ) ) {
			return self::error( 'not_found', __( 'That post is not tracked.', 'performant-internal-linking' ), 404 );
		}
		if ( ! self::can_edit( $source ) ) {
			return self::error( 'cannot_edit', __( 'This post is made with a page builder. Remove the link there.', 'performant-internal-linking' ) );
		}
		$locked = self::locked_by( $source_id );
		if ( $locked ) {
			/* translators: %s: a user's display name. */
			return self::error( 'locked', sprintf( __( '%s is editing this post. Try again when they have finished.', 'performant-internal-linking' ), $locked ) );
		}
		$old  = self::stored_content( $source_id );
		$open = self::find_resolving( $old, $source_id, $target_id );
		if ( ! $open ) {
			( new Indexer( new Extractor(), Normalizer::for_site() ) )->read( $source_id );
			return self::error( 'not_linked', __( 'This post no longer links there.', 'performant-internal-linking' ) );
		}
		$close = stripos( $old, '</a>', $open['end'] );
		if ( false === $close || $close - $open['end'] > 255 ) {
			return self::error( 'cannot_remove', __( 'This link can\'t be removed from here. Remove it in the editor.', 'performant-internal-linking' ) );
		}
		$anchor      = substr( $old, $open['end'], $close - $open['end'] );
		$content_new = substr( $old, 0, $open['start'] ) . $anchor . substr( $old, $close + 4 );
		$failed      = self::commit( $source_id, $old, $content_new );
		if ( $failed ) {
			return $failed;
		}
		$id = Changes::add( $source_id, $target_id, $anchor, $open['href'], 'removed', substr( $old, $open['start'], $open['end'] - $open['start'] ), $open['start'] );
		( new Indexer( new Extractor(), Normalizer::for_site() ) )->read( $source_id );
		EventLog::record( 'link_removed', '', array( $source_id, $target_id ) );
		do_action( 'perflinking_link_removed', $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		return array(
			'id'       => $id,
			'anchor'   => $anchor,
			'revision' => wp_revisions_enabled( $source ),
		);
	}

	/**
	 * Undo of a removal: puts the opening tag and `</a>` back around the words where they now are.
	 *
	 * @param array<string, mixed> $change The change row.
	 * @param WP_Post              $source The post.
	 * @return array{id: int, undone: string}|WP_Error
	 */
	private static function undo_removal( array $change, WP_Post $source ) {
		$id     = (int) $change['id'];
		$old    = self::stored_content( $source->ID );
		$pos    = (int) $change['pos'];
		$anchor = (string) $change['anchor'];
		if ( '' === $anchor || substr( $old, $pos, strlen( $anchor ) ) !== $anchor || self::inside_anchor( $old, $pos ) ) {
			$error = self::link_not_found( $source->ID );
			$data  = $error->get_error_data();
			return new WP_Error( 'perflinking_words_not_found', __( 'The linked words are no longer where they were. The post\'s revisions hold the earlier versions.', 'performant-internal-linking' ), $data );
		}
		$content_new = substr( $old, 0, $pos ) . $change['open_tag'] . $anchor . '</a>' . substr( $old, $pos + strlen( $anchor ) );
		$failed      = self::commit( $source->ID, $old, $content_new );
		if ( $failed ) {
			return $failed;
		}
		Changes::mark_undone( $id );
		( new Indexer( new Extractor(), Normalizer::for_site() ) )->read( $source->ID );
		EventLog::record( 'link_inserted', '', array( $source->ID, (int) $change['target_id'] ) );
		do_action( 'perflinking_link_inserted', $id, $source->ID, (int) $change['target_id'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		return self::undone( $id );
	}

	/**
	 * The answer of an Undo.
	 *
	 * @param int $change_id The change.
	 * @return array{id: int, undone: string}
	 */
	private static function undone( int $change_id ): array {
		$done = Changes::get( $change_id );
		return array(
			'id'     => $change_id,
			'undone' => $done ? (string) $done['undone'] : gmdate( 'Y-m-d H:i:s' ),
		);
	}

	/**
	 * The first opening `a` tag, in document order, whose href is internal and resolves to the target.
	 *
	 * @param string $html      The content.
	 * @param int    $source_id The post it belongs to.
	 * @param int    $target_id The target.
	 * @return array{start: int, end: int, href: string}|null
	 */
	private static function find_resolving( string $html, int $source_id, int $target_id ): ?array {
		$proc = new TagProcessor( $html );
		while ( $proc->next_token() ) {
			if ( '#tag' !== $proc->get_token_type() || 'A' !== $proc->get_tag() || $proc->is_tag_closer() ) {
				continue;
			}
			$href = $proc->get_attribute( 'href' );
			$span = $proc->token_span();
			if ( ! is_string( $href ) || ! $span || 'internal' !== Links::classify( $href ) || Links::resolve( $href, $source_id ) !== $target_id ) {
				continue;
			}
			return array(
				'start' => $span['start'],
				'end'   => $span['start'] + $span['length'],
				'href'  => $href,
			);
		}
		return null;
	}

	/**
	 * Whether a byte offset lies inside an `a` element.
	 *
	 * @param string $html The content.
	 * @param int    $pos  The offset.
	 */
	private static function inside_anchor( string $html, int $pos ): bool {
		$depth = 0;
		$proc  = new TagProcessor( $html );
		while ( $proc->next_token() ) {
			$span = $proc->token_span();
			if ( ! $span || $span['start'] + $span['length'] > $pos ) {
				break;
			}
			if ( '#tag' === $proc->get_token_type() && 'A' === $proc->get_tag() ) {
				$depth = $proc->is_tag_closer() ? max( 0, $depth - 1 ) : $depth + 1;
			}
		}
		return $depth > 0;
	}

	/**
	 * Whether a post has a live row in the posts table, left out or not.
	 *
	 * @param int $post_id The post.
	 */
	private static function has_row( int $post_id ): bool {
		global $wpdb;
		$table = Lifecycle::table( 'posts' );
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$table} WHERE post_id = %d AND gone = 0", $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * The first `a` whose href is the stored URL and whose content is exactly the stored anchor.
	 *
	 * @param string $html   The content.
	 * @param string $url    The href as stored (escaped).
	 * @param string $anchor The linked text.
	 * @return array{open_start: int, open_end: int, close_start: int, close_end: int}|null
	 */
	private static function find_link( string $html, string $url, string $anchor ): ?array {
		$want = html_entity_decode( $url, ENT_QUOTES | ENT_HTML5 );
		$proc = new TagProcessor( $html );
		while ( $proc->next_token() ) {
			if ( '#tag' !== $proc->get_token_type() || 'A' !== $proc->get_tag() || $proc->is_tag_closer() ) {
				continue;
			}
			if ( $want !== $proc->get_attribute( 'href' ) ) {
				continue;
			}
			$span = $proc->token_span();
			if ( ! $span ) {
				continue;
			}
			$open_end = $span['start'] + $span['length'];
			$close    = $open_end + strlen( $anchor );
			if ( substr( $html, $open_end, strlen( $anchor ) ) === $anchor && 0 === strncasecmp( substr( $html, $close, 4 ), '</a>', 4 ) ) {
				return array(
					'open_start'  => $span['start'],
					'open_end'    => $open_end,
					'close_start' => $close,
					'close_end'   => $close + 4,
				);
			}
		}
		return null;
	}

	/**
	 * 409 link_not_found, with the newest revision's screen when the post has one.
	 *
	 * @param int $post_id The post.
	 */
	private static function link_not_found( int $post_id ): WP_Error {
		$error     = self::error( 'link_not_found', __( 'The link is no longer in the post as it was added. Check the post\'s revisions.', 'performant-internal-linking' ) );
		$revisions = wp_get_post_revisions(
			$post_id,
			array(
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		$newest    = $revisions ? reset( $revisions ) : null;
		if ( $newest ) {
			$error->add_data(
				array(
					'status'    => 409,
					'revisions' => admin_url( 'revision.php?revision=' . absint( $newest instanceof WP_Post ? $newest->ID : $newest ) ),
				)
			);
		}
		return $error;
	}

	/**
	 * Checks 8 and 9: refuses a save that kses would change, makes a revision, saves and reads back.
	 *
	 * @param int    $post_id     The post.
	 * @param string $old         The content before.
	 * @param string $content_new The content to save.
	 */
	private static function commit( int $post_id, string $old, string $content_new ): ?WP_Error {
		if ( ! current_user_can( 'unfiltered_html' ) && wp_unslash( wp_filter_post_kses( wp_slash( $content_new ) ) ) !== $content_new ) {
			return self::error( 'would_strip', __( 'Saving this post from your account would remove markup that only an administrator may use. Ask an administrator to change this link.', 'performant-internal-linking' ) );
		}
		wp_save_post_revision( $post_id );
		return self::save( $post_id, $content_new, $old );
	}

	/**
	 * Check 2's half: a live, kept row in the posts table, and a post that still qualifies.
	 *
	 * @param WP_Post $post The post.
	 */
	private static function tracked( WP_Post $post ): bool {
		global $wpdb;
		$table = Lifecycle::table( 'posts' );
		$row   = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$table} WHERE post_id = %d AND gone = 0 AND left_out = 0", $post->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return null !== $row && Posts::qualifies( $post );
	}

	/**
	 * Check 4: the display name of another user who holds the edit lock, or ''.
	 *
	 * @param int $post_id The post.
	 */
	private static function locked_by( int $post_id ): string {
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		$user_id = wp_check_post_lock( $post_id );
		if ( ! $user_id ) {
			return '';
		}
		$user = get_userdata( (int) $user_id );
		return $user ? $user->display_name : '?';
	}

	/**
	 * The content as stored now, not from a cache.
	 *
	 * @param int $post_id The post.
	 */
	private static function stored_content( int $post_id ): string {
		clean_post_cache( $post_id );
		return (string) get_post_field( 'post_content', $post_id, 'raw' );
	}

	/**
	 * Checks 5 to 7: not already linked, below the limit, and the anchor still matches.
	 *
	 * @param string $content   The content read now.
	 * @param int    $target_id The target.
	 * @param string $anchor    The request's anchor.
	 * @return array{start: int, end: int}|WP_Error
	 */
	private static function find( string $content, int $target_id, string $anchor ) {
		$ranker    = new Ranker();
		$extracted = ( new Extractor() )->extract( $content );
		$internal  = $ranker->internal( $extracted['links'] );
		if ( $ranker->linked_urls( array( $target_id ), $internal ) ) {
			return self::error( 'already_linked', __( 'This post already links there.', 'performant-internal-linking' ) );
		}
		$limit = (int) Settings::get()['link_limit'];
		if ( count( $internal ) >= $limit ) {
			/* translators: 1: number of internal links, 2: the limit. */
			return self::error( 'limit', sprintf( __( 'This post already has %1$d internal links. The limit is %2$d.', 'performant-internal-linking' ), count( $internal ), $limit ) );
		}
		$texts = array(
			array(
				'key'  => '',
				'runs' => $extracted['runs'],
			),
		);
		$best  = null;
		foreach ( ( new Matcher( Normalizer::for_site() ) )->match( $texts, $target_id )['matches'] as $hit ) {
			if ( $hit['anchor'] === $anchor && ( null === $best || $hit['start'] < $best['start'] ) ) {
				$best = $hit;
			}
		}
		if ( ! $best ) {
			return self::error( 'text_changed', __( 'The text has changed since this search. Search again.', 'performant-internal-linking' ) );
		}
		return array(
			'start' => (int) $best['start'],
			'end'   => (int) $best['end'],
		);
	}

	/**
	 * Check 9: saves, reads back, and puts the earlier content back when it is not what was meant.
	 *
	 * @param int    $post_id The post.
	 * @param string $content_new     The content to save.
	 * @param string $old     The content before.
	 * @return WP_Error|null Null when saved.
	 */
	private static function save( int $post_id, string $content_new, string $old ): ?WP_Error {
		$result = wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => wp_slash( $content_new ),
			),
			true
		);
		$read   = self::stored_content( $post_id );
		if ( ! is_wp_error( $result ) && $read === $content_new ) {
			return null;
		}
		if ( $read !== $old ) {
			wp_update_post(
				array(
					'ID'           => $post_id,
					'post_content' => wp_slash( $old ),
				)
			);
		}
		$message = is_wp_error( $result ) ? $result->get_error_message() : __( 'WordPress saved different content from the one meant.', 'performant-internal-linking' );
		return self::error( 'save_failed', $message, 500 );
	}

	/**
	 * What follows a successful save: the change row, the index, the stored suggestion, the log and the action.
	 *
	 * @param WP_Post $source    The post changed.
	 * @param int     $target_id The target.
	 * @param string  $anchor    The linked text.
	 * @param string  $url       The href as written.
	 * @return array{id: int, revision: bool}
	 */
	private static function record( WP_Post $source, int $target_id, string $anchor, string $url ): array {
		global $wpdb;
		$id = Changes::add( $source->ID, $target_id, $anchor, $url );
		( new Indexer( new Extractor(), Normalizer::for_site() ) )->read( $source->ID );
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Lifecycle::table( 'suggestions' ),
			array(
				'target_id' => $target_id,
				'source_id' => $source->ID,
			),
			array( '%d', '%d' )
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		EventLog::record( 'link_inserted', '', array( $source->ID, $target_id ) );
		do_action( 'perflinking_link_inserted', $id, $source->ID, $target_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		return array(
			'id'       => $id,
			'revision' => wp_revisions_enabled( $source ),
		);
	}

	/**
	 * An F5 error.
	 *
	 * @param string $code    The code after `perflinking_`.
	 * @param string $message The message.
	 * @param int    $status  HTTP status.
	 */
	private static function error( string $code, string $message, int $status = 409 ): WP_Error {
		return new WP_Error( 'perflinking_' . $code, $message, array( 'status' => $status ) );
	}
}

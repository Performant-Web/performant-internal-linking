<?php
/**
 * Classify and resolve a post's links, and keep the links table.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Index;

use Performant\InternalLinking\Lifecycle;

/**
 * SPEC §8 F1 "Links". Reads no content and hooks nothing: the indexer calls it.
 */
final class Links {

	const DEFAULT_CAP = 500000;

	/**
	 * Resolved targets per URL, for one batch (SPEC §15.4).
	 *
	 * @var array<string,int>
	 */
	private static array $memo = array();

	/**
	 * Forget the resolved URLs; the index run calls this at the start of each batch.
	 */
	public static function reset_memo(): void {
		self::$memo = array();
	}

	/**
	 * Whether a link is ignored, internal or external.
	 *
	 * @param string $href The href as written.
	 * @return string 'ignored', 'internal' or 'external'.
	 */
	public static function classify( string $href ): string {
		$href = trim( $href );
		if ( '' === $href || '#' === $href[0] ) {
			return 'ignored';
		}
		if ( preg_match( '/^([a-z][a-z0-9+.\-]*):/i', $href, $m ) && ! in_array( strtolower( $m[1] ), array( 'http', 'https' ), true ) ) {
			return 'ignored';
		}
		$home = home_url( '/' );
		$url  = \WP_Http::make_absolute_url( $href, $home );
		$host = self::bare_host( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' === $host || self::bare_host( (string) wp_parse_url( $home, PHP_URL_HOST ) ) !== $host ) {
			return 'external';
		}
		$base = rtrim( (string) wp_parse_url( $home, PHP_URL_PATH ), '/' );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( '' === $base || $path === $base || 0 === strpos( $path, $base . '/' ) ) {
			return 'internal';
		}
		return 'external';
	}

	/**
	 * The tracked post an internal link points to.
	 *
	 * @param string $href      The href.
	 * @param int    $source_id The post the link is in.
	 * @return int Post ID, or 0 when unresolved.
	 */
	public static function resolve( string $href, int $source_id ): int {
		$url = \WP_Http::make_absolute_url( trim( $href ), home_url( '/' ) );
		// The query stays: a post type's query var (`?book=slug`) is its permalink (SPEC §8 F1).
		$url = (string) strtok( $url, '#' );
		// Same site under another case or www.: use the home URL's own host, which url_to_postid() expects.
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$port = wp_parse_url( home_url( '/' ), PHP_URL_PORT );
		$url  = preg_replace( '#^https?://[^/]+#i', (string) strtok( home_url( '/' ), '/' ) . '//' . $home . ( $port ? ':' . $port : '' ), $url );
		$url  = (string) $url;
		if ( ! array_key_exists( $url, self::$memo ) ) {
			self::$memo[ $url ] = self::tracked( self::lookup( $url ) );
		}
		$target = self::$memo[ $url ];
		return $target === $source_id ? 0 : $target;
	}

	/**
	 * Replace a post's rows.
	 *
	 * @param int      $source_id The post.
	 * @param string[] $hrefs     Every link in its content.
	 * @return array{out_internal:int,out_external:int,targets:list<int>}
	 * @throws \RuntimeException On a database error.
	 */
	public static function replace( int $source_id, array $hrefs ): array {
		global $wpdb;
		$table    = Lifecycle::table( 'links' );
		$internal = 0;
		$external = 0;
		$counts   = array();
		foreach ( $hrefs as $href ) {
			$kind = self::classify( (string) $href );
			if ( 'external' === $kind ) {
				++$external;
			} elseif ( 'internal' === $kind ) {
				++$internal;
				$target = self::resolve( (string) $href, $source_id );
				if ( $target > 0 ) {
					$counts[ $target ] = ( $counts[ $target ] ?? 0 ) + 1;
				}
			}
		}

		$targets = self::delete_rows( 'source_id', $source_id );
		$room    = (int) apply_filters( 'perflinking_max_link_rows', self::DEFAULT_CAP ) - (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$counts  = array_slice( $counts, 0, max( 0, $room ), true );
		if ( $counts ) {
			$args = array();
			foreach ( $counts as $target => $n ) {
				array_push( $args, $source_id, $target, min( $n, 65535 ) );
			}
			$marks = implode( ', ', array_fill( 0, count( $counts ), '(%d, %d, %d)' ) );
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (source_id, target_id, n) VALUES {$marks}", $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			self::throw_on_error();
		}
		return array(
			'out_internal' => $internal,
			'out_external' => $external,
			'targets'      => array_values( array_unique( array_merge( $targets, array_keys( $counts ) ) ) ),
		);
	}

	/**
	 * Remove every row where the post is source or target.
	 *
	 * @param int $post_id Post ID.
	 * @return list<int> The targets it had linked to.
	 */
	public static function delete_for( int $post_id ): array {
		$targets = self::delete_rows( 'source_id', $post_id );
		self::delete_rows( 'target_id', $post_id );
		return $targets;
	}

	/**
	 * Set in_links on each target: distinct live tracked sources.
	 *
	 * @param int[] $targets Post IDs.
	 */
	public static function recount( array $targets ): void {
		global $wpdb;
		$posts = Lifecycle::table( 'posts' );
		$links = Lifecycle::table( 'links' );
		foreach ( array_chunk( array_map( 'intval', $targets ), 500 ) as $chunk ) {
			$marks = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$sql   = "UPDATE {$posts} p SET p.in_links = ( SELECT COUNT(*) FROM {$links} l JOIN {$posts} s ON s.post_id = l.source_id AND s.gone = 0 WHERE l.target_id = p.post_id ) WHERE p.post_id IN ({$marks})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( $sql, $chunk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		}
	}

	/**
	 * The post ID for an absolute URL without fragment, 0 if none.
	 *
	 * @param string $url URL, possibly with a query string.
	 */
	private static function lookup( string $url ): int {
		$bare = (string) strtok( $url, '?' );
		$id   = self::query_var_post( (string) wp_parse_url( $url, PHP_URL_QUERY ) );
		if ( $id > 0 ) {
			return $id;
		}
		$home = untrailingslashit( home_url( '/' ) );
		if ( untrailingslashit( $bare ) === $home && 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) > 0 ) {
			return (int) get_option( 'page_on_front' );
		}
		return (int) url_to_postid( $bare );
	}

	/**
	 * The post a public post type's query var names (`?book=slug`), 0 if none.
	 *
	 * It does not read these: a type registered with rewrite false has its permalink only in the query.
	 *
	 * @param string $query The query string, without the '?'.
	 */
	private static function query_var_post( string $query ): int {
		if ( '' === $query ) {
			return 0;
		}
		parse_str( $query, $vars );
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			$var = is_string( $type->query_var ) ? $type->query_var : '';
			if ( '' === $var || empty( $vars[ $var ] ) || ! is_string( $vars[ $var ] ) ) {
				continue;
			}
			$post = get_page_by_path( $vars[ $var ], OBJECT, $type->name );
			return $post ? (int) $post->ID : 0;
		}
		return 0;
	}

	/**
	 * The ID when it is a tracked post (a posts row with gone 0), else 0.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function tracked( int $post_id ): int {
		global $wpdb;
		if ( $post_id <= 0 ) {
			return 0;
		}
		$table = Lifecycle::table( 'posts' );
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$table} WHERE post_id = %d AND gone = 0", $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return null === $found ? 0 : $post_id;
	}

	/**
	 * Delete rows by one column and return the other side's IDs.
	 *
	 * @param string $column 'source_id' or 'target_id'.
	 * @param int    $id     Post ID.
	 * @return list<int>
	 * @throws \RuntimeException On a database error.
	 */
	private static function delete_rows( string $column, int $id ): array {
		global $wpdb;
		$table = Lifecycle::table( 'links' );
		$other = 'source_id' === $column ? 'target_id' : 'source_id';
		$ids   = array_values( array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT {$other} FROM {$table} WHERE {$column} = %d", $id ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE {$column} = %d", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		self::throw_on_error();
		return $ids;
	}

	/**
	 * Turn a database error into an exception.
	 *
	 * @throws \RuntimeException With the database's message.
	 */
	private static function throw_on_error(): void {
		global $wpdb;
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * A host in lower case without one leading www.
	 *
	 * @param string $host Host.
	 */
	private static function bare_host( string $host ): string {
		return (string) preg_replace( '/^www\./', '', strtolower( $host ) );
	}
}

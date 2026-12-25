<?php
/**
 * The Links tab's query (SPEC §8 F4): view counts, the WHERE of a request and the rows of one page.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Admin;

use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Status;

/**
 * A helper of Admin\Screen, beside Admin\LinksTable. Read-only; WP-CLI `list` shares it.
 */
final class LinksQuery {

	const PER_PAGE = 50;
	const VIEWS    = array( 'all', 'orphans', 'no-links-out', 'left-out', 'not-read' );
	const SORTABLE = array(
		'in_links'     => 'in_links',
		'out_internal' => 'out_internal',
		'words'        => 'words',
	);

	/**
	 * The cleaned request.
	 *
	 * @var array<string,mixed>
	 */
	private array $args;

	/**
	 * Counts per view, from one query.
	 *
	 * @var array<string,int>|null
	 */
	private ?array $counts = null;

	/**
	 * Tracked post types present.
	 *
	 * @var string[]|null
	 */
	private ?array $types = null;

	/**
	 * The WHERE clause and whether it narrows beyond the view.
	 *
	 * @var array{0:string, 1:bool}|null
	 */
	private ?array $where = null;

	/**
	 * Clean a raw request into the arguments the query takes.
	 *
	 * The type filter comes in as `content_type`, not `post_type`: WordPress's admin reads
	 * `post_type` on an admin page and fails the screen when it names a type with no menu.
	 *
	 * @param array<string,mixed> $request Raw, unslashed query arguments.
	 * @return array{view:string, post_type:string, s:string, orderby:string, order:string, paged:int, links_to:int, links_from:int}
	 */
	public static function clean( array $request ): array {
		$view    = (string) ( $request['view'] ?? '' );
		$orderby = (string) ( $request['orderby'] ?? '' );
		$sorted  = isset( self::SORTABLE[ $orderby ] );
		$desc    = 'desc' === strtolower( (string) ( $request['order'] ?? '' ) );
		return array(
			'view'       => in_array( $view, self::VIEWS, true ) ? $view : 'all',
			'post_type'  => sanitize_key( (string) ( $request['content_type'] ?? '' ) ),
			's'          => trim( sanitize_text_field( (string) ( $request['s'] ?? '' ) ) ),
			'orderby'    => $sorted ? $orderby : '',
			'order'      => $sorted && $desc ? 'desc' : 'asc',
			'paged'      => max( 1, absint( $request['paged'] ?? 1 ) ),
			'links_to'   => absint( $request['links_to'] ?? 0 ),
			'links_from' => absint( $request['links_from'] ?? 0 ),
		);
	}

	/**
	 * Build the query.
	 *
	 * @param array<string,mixed> $args Cleaned: view, post_type, s, orderby, order, links_to, links_from.
	 */
	public function __construct( array $args ) {
		$this->args = $args;
	}

	/**
	 * Counts per view, from one query.
	 *
	 * @return array<string,int>
	 */
	public function view_counts(): array {
		if ( null === $this->counts ) {
			global $wpdb;
			$table        = Lifecycle::table( 'posts' );
			$where        = Status::orphan_where();
			$row          = $wpdb->get_row( "SELECT SUM(gone = 0) AS v_all, SUM({$where}) AS v_orphans, SUM(gone = 0 AND out_internal = 0) AS v_none, SUM(gone = 0 AND left_out = 1) AS v_left, SUM(gone = 0 AND state IN ('new','skipped','failed')) AS v_unread FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$row          = is_array( $row ) ? $row : array();
			$this->counts = array(
				'all'          => (int) ( $row['v_all'] ?? 0 ),
				'orphans'      => (int) ( $row['v_orphans'] ?? 0 ),
				'no-links-out' => (int) ( $row['v_none'] ?? 0 ),
				'left-out'     => (int) ( $row['v_left'] ?? 0 ),
				'not-read'     => (int) ( $row['v_unread'] ?? 0 ),
			);
		}
		return $this->counts;
	}

	/**
	 * The tracked post types that have rows.
	 *
	 * @return string[]
	 */
	public function types(): array {
		if ( null === $this->types ) {
			global $wpdb;
			$table       = Lifecycle::table( 'posts' );
			$this->types = array_map( 'strval', (array) $wpdb->get_col( "SELECT DISTINCT post_type FROM {$table} WHERE gone = 0 ORDER BY post_type" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return $this->types;
	}

	/**
	 * The SQL condition of a view, on the posts table aliased `p` (the screen and WP-CLI share it).
	 *
	 * @param string $view One of VIEWS; anything else is 'all'.
	 */
	public static function view_where( string $view ): string {
		$orphans = (string) preg_replace( '/\b(gone|left_out|in_links|in_menu|post_id)\b/', 'p.$1', Status::orphan_where() );
		$views   = array(
			'all'          => 'p.gone = 0',
			'orphans'      => $orphans,
			'no-links-out' => 'p.gone = 0 AND p.out_internal = 0',
			'left-out'     => 'p.gone = 0 AND p.left_out = 1',
			'not-read'     => "p.gone = 0 AND p.state IN ('new','skipped','failed')",
		);
		return $views[ $view ] ?? $views['all'];
	}

	/**
	 * How many rows the request matches.
	 */
	public function total(): int {
		global $wpdb;
		list( $where, $narrow ) = $this->where();
		if ( ! $narrow ) {
			return $this->view_counts()[ $this->args['view'] ];
		}
		$table = Lifecycle::table( 'posts' );
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} p JOIN {$wpdb->posts} t ON t.ID = p.post_id WHERE {$where}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * The rows of one page.
	 *
	 * @param int $page     Page, from 1.
	 * @param int $per_page Rows a page.
	 * @return array<int,array<string,mixed>>
	 */
	public function rows( int $page, int $per_page ): array {
		global $wpdb;
		$table  = Lifecycle::table( 'posts' );
		$where  = $this->where()[0];
		$column = self::SORTABLE[ $this->args['orderby'] ] ?? 'in_links';
		$dir    = 'desc' === $this->args['order'] ? 'DESC' : 'ASC';
		$sql    = $wpdb->prepare(
			"SELECT p.post_id, p.post_type, p.state, p.detail, p.left_out, p.in_menu, p.words, p.out_internal, p.out_external, p.in_links, t.post_title FROM {$table} p JOIN {$wpdb->posts} t ON t.ID = p.post_id WHERE {$where} ORDER BY p.{$column} {$dir}, p.modified DESC, p.post_id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$per_page,
			( max( 1, $page ) - 1 ) * $per_page
		);
		return (array) $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * The WHERE clause of the request, and whether it narrows the view beyond the view itself.
	 *
	 * @return array{0:string, 1:bool}
	 */
	private function where(): array {
		if ( null !== $this->where ) {
			return $this->where;
		}
		global $wpdb;
		$links  = Lifecycle::table( 'links' );
		$where  = self::view_where( $this->args['view'] );
		$narrow = false;
		if ( '' !== $this->args['post_type'] && in_array( $this->args['post_type'], $this->types(), true ) ) {
			$where .= $wpdb->prepare( ' AND p.post_type = %s', $this->args['post_type'] );
			$narrow = true;
		}
		if ( '' !== $this->args['s'] ) {
			$where .= $wpdb->prepare( ' AND t.post_title LIKE %s', '%' . $wpdb->esc_like( $this->args['s'] ) . '%' );
			$narrow = true;
		}
		if ( $this->args['links_to'] ) {
			$where .= $wpdb->prepare( " AND p.post_id IN (SELECT source_id FROM {$links} WHERE target_id = %d)", $this->args['links_to'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$narrow = true;
		}
		if ( $this->args['links_from'] ) {
			$where .= $wpdb->prepare( " AND p.post_id IN (SELECT target_id FROM {$links} WHERE source_id = %d)", $this->args['links_from'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$narrow = true;
		}
		$this->where = array( $where, $narrow );
		return $this->where;
	}
}

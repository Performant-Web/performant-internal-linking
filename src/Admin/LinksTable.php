<?php
/**
 * The Links tab's table (SPEC §8 F4): views, filter, search, sort and the rows of one page.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Admin;

use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Status;
use WP_List_Table;

/**
 * A helper of Admin\Screen (CORE C3's list table). Reads the posts table and joins wp_posts for titles.
 */
final class LinksTable extends WP_List_Table {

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
	 * @var array{view:string, post_type:string, s:string, orderby:string, order:string, paged:int, links_to:int, links_from:int}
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
	 * The page shown, clamped to the pages that exist.
	 *
	 * @var int
	 */
	private int $page = 1;

	/**
	 * Build the table for a request.
	 *
	 * @param array<string,mixed> $request Raw, unslashed query arguments.
	 */
	public function __construct( array $request ) {
		parent::__construct(
			array(
				'singular' => 'post',
				'plural'   => 'posts',
				'ajax'     => false,
				'screen'   => 'perflinking_links',
			)
		);
		$view       = (string) ( $request['view'] ?? '' );
		$orderby    = (string) ( $request['orderby'] ?? '' );
		$sorted     = isset( self::SORTABLE[ $orderby ] );
		$desc       = 'desc' === strtolower( (string) ( $request['order'] ?? '' ) );
		$this->args = array(
			'view'       => in_array( $view, self::VIEWS, true ) ? $view : 'all',
			'post_type'  => sanitize_key( (string) ( $request['post_type'] ?? '' ) ),
			's'          => trim( sanitize_text_field( (string) ( $request['s'] ?? '' ) ) ),
			'orderby'    => $sorted ? $orderby : '',
			'order'      => $sorted && $desc ? 'desc' : 'asc',
			'paged'      => max( 1, absint( $request['paged'] ?? 1 ) ),
			'links_to'   => absint( $request['links_to'] ?? 0 ),
			'links_from' => absint( $request['links_from'] ?? 0 ),
		);
	}

	/**
	 * Columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		return array(
			'title'        => __( 'Title', 'performant-internal-linking' ),
			'type'         => __( 'Type', 'performant-internal-linking' ),
			'in_links'     => __( 'Links in', 'performant-internal-linking' ),
			'out_internal' => __( 'Links out', 'performant-internal-linking' ),
			'out_external' => __( 'External', 'performant-internal-linking' ),
			'words'        => __( 'Words', 'performant-internal-linking' ),
			'note'         => __( 'Note', 'performant-internal-linking' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array<string,array{0:string,1:bool}>
	 */
	protected function get_sortable_columns() {
		return array(
			'in_links'     => array( 'in_links', false ),
			'out_internal' => array( 'out_internal', false ),
			'words'        => array( 'words', false ),
		);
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
	 * The view links with their counts.
	 *
	 * @return array<string,string>
	 */
	protected function get_views() {
		$labels = array(
			'all'          => __( 'All', 'performant-internal-linking' ),
			'orphans'      => __( 'Orphans', 'performant-internal-linking' ),
			'no-links-out' => __( 'No links out', 'performant-internal-linking' ),
			'left-out'     => __( 'Left out', 'performant-internal-linking' ),
			'not-read'     => __( 'Not read', 'performant-internal-linking' ),
		);
		$counts = $this->view_counts();
		$views  = array();
		foreach ( $labels as $key => $label ) {
			$views[ $key ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( $this->url( array( 'view' => $key ) ) ),
				$key === $this->args['view'] ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				$counts[ $key ]
			);
		}
		return $views;
	}

	/**
	 * A link to this tab with the given arguments (view only unless more are passed).
	 *
	 * @param array<string,mixed> $extra Arguments to add.
	 */
	public function url( array $extra = array() ): string {
		$base = array(
			'page' => Screen::SLUG,
			'tab'  => 'links',
		);
		return add_query_arg( array_merge( $base, $extra ), admin_url( 'tools.php' ) );
	}

	/**
	 * The heading above a "links to" or "links from" list, or an empty string.
	 */
	public function heading(): string {
		$id = $this->args['links_to'] ? $this->args['links_to'] : $this->args['links_from'];
		if ( ! $id ) {
			return '';
		}
		$title = get_the_title( $id );
		return $this->args['links_to']
			/* translators: %s: a post title. */
			? sprintf( __( 'Posts that link to “%s”', 'performant-internal-linking' ), $title )
			/* translators: %s: a post title. */
			: sprintf( __( 'Posts that “%s” links to', 'performant-internal-linking' ), $title );
	}

	/**
	 * The tracked post types that have rows.
	 *
	 * @return string[]
	 */
	private function types(): array {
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
	 * The WHERE clause of the request, and whether it narrows the view beyond the view itself.
	 *
	 * @return array{0:string, 1:bool}
	 */
	private function where(): array {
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
		return array( $where, $narrow );
	}

	/**
	 * Load the page's rows.
	 */
	public function prepare_items(): void {
		global $wpdb;
		$table  = Lifecycle::table( 'posts' );
		$parts  = $this->where();
		$where  = $parts[0];
		$total  = $parts[1]
			? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} p JOIN {$wpdb->posts} t ON t.ID = p.post_id WHERE {$where}" ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			: $this->view_counts()[ $this->args['view'] ];
		$pages  = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$paged  = min( $this->args['paged'], $pages );
		$column = self::SORTABLE[ $this->args['orderby'] ] ?? 'in_links';
		$dir    = 'desc' === $this->args['order'] ? 'DESC' : 'ASC';
		$sql    = $wpdb->prepare(
			"SELECT p.post_id, p.post_type, p.state, p.detail, p.left_out, p.in_menu, p.words, p.out_internal, p.out_external, p.in_links, t.post_title FROM {$table} p JOIN {$wpdb->posts} t ON t.ID = p.post_id WHERE {$where} ORDER BY p.{$column} {$dir}, p.modified DESC, p.post_id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			self::PER_PAGE,
			( $paged - 1 ) * self::PER_PAGE
		);

		$this->items = (array) $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => self::PER_PAGE,
			)
		);
		$this->page = $paged;
		// One query for the page's posts, so the edit and view links make none.
		_prime_post_caches( array_map( 'intval', wp_list_pluck( $this->items, 'post_id' ) ), false, false );
	}

	/**
	 * The page shown.
	 */
	public function get_pagenum() {
		return $this->page;
	}

	/**
	 * Hidden fields and the type filter above the table.
	 *
	 * @param string $which Top or bottom.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which || count( $this->types() ) < 2 ) {
			return;
		}
		echo '<div class="alignleft actions"><label class="screen-reader-text" for="perflinking-type">' . esc_html__( 'Filter by type', 'performant-internal-linking' ) . '</label>';
		echo '<select name="post_type" id="perflinking-type"><option value="">' . esc_html__( 'All types', 'performant-internal-linking' ) . '</option>';
		foreach ( $this->types() as $type ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $type ), selected( $this->args['post_type'], $type, false ), esc_html( $this->type_label( $type ) ) );
		}
		echo '</select> <input type="submit" class="button" value="' . esc_attr__( 'Filter', 'performant-internal-linking' ) . '"></div>';
	}

	/**
	 * Print the form: views, search, table.
	 */
	public function render(): void {
		echo '<form method="get" action="' . esc_url( admin_url( 'tools.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( Screen::SLUG ) . '"><input type="hidden" name="tab" value="links">';
		echo '<input type="hidden" name="view" value="' . esc_attr( $this->args['view'] ) . '">';
		foreach ( array( 'links_to', 'links_from' ) as $key ) {
			if ( $this->args[ $key ] ) {
				echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . (int) $this->args[ $key ] . '">';
			}
		}
		$this->views();
		$this->search_box( __( 'Search titles', 'performant-internal-linking' ), 'perflinking' );
		$this->display();
		echo '</form>';
		echo '<p class="description">' . esc_html__( "Counted: links in the content of posts. Not counted: links in menus (shown as 'In a menu'), widgets, templates, patterns, the Page List block and custom fields.", 'performant-internal-linking' ) . '</p>';
	}

	/**
	 * The empty state.
	 */
	public function no_items(): void {
		esc_html_e( 'No posts here.', 'performant-internal-linking' );
	}

	/**
	 * Singular label of a post type.
	 *
	 * @param string $type Post type.
	 */
	private function type_label( string $type ): string {
		$object = get_post_type_object( $type );
		return $object ? (string) $object->labels->singular_name : $type;
	}

	/**
	 * Title column with the row actions.
	 *
	 * @param array<string,mixed> $item Row.
	 */
	protected function column_title( $item ): string {
		$id      = (int) $item['post_id'];
		$edit    = get_edit_post_link( $id );
		$title   = '' === (string) $item['post_title'] ? __( '(no title)', 'performant-internal-linking' ) : (string) $item['post_title'];
		$actions = array();
		if ( $edit ) {
			$actions['edit'] = '<a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'performant-internal-linking' ) . '</a>';
		}
		$view = get_permalink( $id );
		if ( $view ) {
			$actions['view'] = '<a href="' . esc_url( $view ) . '">' . esc_html__( 'View', 'performant-internal-linking' ) . '</a>';
		}
		$find            = $this->url(
			array(
				'target' => $id,
				'scan'   => 1,
			)
		);
		$actions['find'] = '<a href="' . esc_url( $find ) . '">' . esc_html__( 'Find posts that could link here', 'performant-internal-linking' ) . '</a>';
		$text            = $edit ? '<a class="row-title" href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
		return '<strong>' . $text . '</strong>' . $this->row_actions( $actions );
	}

	/**
	 * Any other column.
	 *
	 * @param array<string,mixed> $item        Row.
	 * @param string              $column_name Column.
	 */
	protected function column_default( $item, $column_name ): string {
		$id = (int) $item['post_id'];
		switch ( $column_name ) {
			case 'type':
				return esc_html( $this->type_label( (string) $item['post_type'] ) );
			case 'in_links':
				return $this->count_link( (int) $item['in_links'], array( 'links_to' => $id ) );
			case 'out_internal':
				return $this->count_link( (int) $item['out_internal'], array( 'links_from' => $id ) );
			case 'out_external':
			case 'words':
				return (string) (int) $item[ $column_name ];
			case 'note':
				return esc_html( $this->note( $item ) );
		}
		return '';
	}

	/**
	 * A count that opens the list behind it when it isn't zero.
	 *
	 * @param int                 $count Count.
	 * @param array<string,mixed> $args  Query arguments.
	 */
	private function count_link( int $count, array $args ): string {
		return $count > 0 ? '<a href="' . esc_url( $this->url( $args ) ) . '">' . $count . '</a>' : '0';
	}

	/**
	 * The note: menu, left out, and the read state, joined by commas.
	 *
	 * @param array<string,mixed> $item Row.
	 */
	private function note( array $item ): string {
		$parts = array();
		if ( 1 === (int) $item['in_menu'] ) {
			$parts[] = __( 'In a menu', 'performant-internal-linking' );
		}
		if ( 1 === (int) $item['left_out'] ) {
			$parts[] = __( 'Left out', 'performant-internal-linking' );
		}
		if ( 'new' === $item['state'] ) {
			$parts[] = __( 'Not read yet', 'performant-internal-linking' );
		} elseif ( 'skipped' === $item['state'] ) {
			$parts[] = __( 'Too large to read', 'performant-internal-linking' );
		} elseif ( 'failed' === $item['state'] ) {
			$detail = (string) $item['detail'];
			/* translators: %s: why the post could not be read. */
			$parts[] = '' === $detail ? __( 'Could not be read', 'performant-internal-linking' ) : sprintf( __( 'Could not be read: %s', 'performant-internal-linking' ), $detail );
		}
		return implode( ', ', $parts );
	}
}

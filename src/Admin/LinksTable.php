<?php
/**
 * The Links tab's table (SPEC §8 F4): views, filter, search, sort and the rows of one page.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Admin;

use Performant\InternalLinking\Content\Inserter;
use WP_List_Table;

/**
 * A helper of Admin\Screen (CORE C3's list table). Reads the posts table and joins wp_posts for titles.
 */
final class LinksTable extends WP_List_Table {

	/**
	 * The cleaned request.
	 *
	 * @var array{view:string, post_type:string, s:string, orderby:string, order:string, paged:int, links_to:int, links_from:int}
	 */
	private array $args;

	/**
	 * The query.
	 *
	 * @var LinksQuery
	 */
	private LinksQuery $query;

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
		$this->args  = LinksQuery::clean( $request );
		$this->query = new LinksQuery( $this->args );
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
		return $this->query->view_counts();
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

	/** The heading above a "links to" or "links from" list, or an empty string. */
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

	/** Load the page's rows. */
	public function prepare_items(): void {
		$total       = $this->query->total();
		$pages       = max( 1, (int) ceil( $total / LinksQuery::PER_PAGE ) );
		$this->page  = min( $this->args['paged'], $pages );
		$this->items = $this->query->rows( $this->page, LinksQuery::PER_PAGE );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => LinksQuery::PER_PAGE,
			)
		);
		// One query for the page's posts, so the edit and view links make none.
		_prime_post_caches( array_map( 'intval', wp_list_pluck( $this->items, 'post_id' ) ), false, false );
	}

	/** The page shown. */
	public function get_pagenum() {
		return $this->page;
	}

	/**
	 * Hidden fields and the type filter above the table.
	 *
	 * @param string $which Top or bottom.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which || count( $this->query->types() ) < 2 ) {
			return;
		}
		echo '<div class="alignleft actions"><label class="screen-reader-text" for="perflinking-type">' . esc_html__( 'Filter by type', 'performant-internal-linking' ) . '</label>';
		echo '<select name="content_type" id="perflinking-type"><option value="">' . esc_html__( 'All types', 'performant-internal-linking' ) . '</option>';
		foreach ( $this->query->types() as $type ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $type ), selected( $this->args['post_type'], $type, false ), esc_html( $this->type_label( $type ) ) );
		}
		echo '</select> <input type="submit" class="button" value="' . esc_attr__( 'Filter', 'performant-internal-linking' ) . '"></div>';
	}

	/** Print the form: views, search, table. */
	public function render(): void {
		echo '<form method="get" action="' . esc_url( admin_url( 'tools.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( Screen::SLUG ) . '"><input type="hidden" name="tab" value="links">';
		echo '<input type="hidden" name="view" value="' . esc_attr( $this->args['view'] ) . '">';
		foreach ( array( 'links_to', 'links_from' ) as $key ) {
			if ( $this->args[ $key ] ) {
				echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . (int) $this->args[ $key ] . '">';
			}
		}
		// A search keeps the sort and the type filter.
		foreach ( array( 'orderby', 'order' ) as $key ) {
			if ( '' !== $this->args[ $key ] && ( 'order' !== $key || '' !== $this->args['orderby'] ) ) {
				echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $this->args[ $key ] ) . '">';
			}
		}
		if ( '' !== $this->args['post_type'] ) {
			echo '<input type="hidden" name="content_type" value="' . esc_attr( $this->args['post_type'] ) . '">';
		}
		$this->views();
		$this->search_box( __( 'Search titles', 'performant-internal-linking' ), 'perflinking' );
		$this->display();
		echo '</form>';
		echo '<p class="description">' . esc_html__( "Counted: links in the content of posts. Not counted: links in menus (shown as 'In a menu'), widgets, templates, patterns, the Page List block and custom fields.", 'performant-internal-linking' ) . '</p>';
	}

	/** The empty state. */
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
		if ( $this->may_remove() ) {
			$actions['remove'] = '<button type="button" class="button-link" data-perflinking-remove="' . $id . '" data-perflinking-remove-source="' . (int) $this->args['links_from'] . '">' . esc_html__( 'Remove link', 'performant-internal-linking' ) . '</button>';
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
	 * Whether the rows offer "Remove link": only in "Links out", for a user who may edit the source (SPEC §8 F4).
	 */
	private function may_remove(): bool {
		$source = $this->args['links_from'] ? get_post( $this->args['links_from'] ) : null;
		return $source && current_user_can( 'edit_post', $source->ID ) && Inserter::can_edit( $source );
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

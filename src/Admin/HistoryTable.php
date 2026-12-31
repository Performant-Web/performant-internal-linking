<?php
/**
 * The History tab's table (SPEC §8 F5): the links the plugin added, newest first, with Undo.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Admin;

use Performant\InternalLinking\Content\Changes;
use WP_List_Table;

/**
 * A helper of Admin\Screen (CORE C3's list table). The changes table is not part of the index, so it needs no index.
 */
final class HistoryTable extends WP_List_Table {

	const PER_PAGE = 50;

	/**
	 * The page shown, clamped to the pages that exist.
	 *
	 * @var int
	 */
	private int $page;

	/**
	 * Build the table.
	 *
	 * @param array<string,mixed> $request Raw, unslashed query arguments.
	 */
	public function __construct( array $request ) {
		parent::__construct(
			array(
				'singular' => 'change',
				'plural'   => 'changes',
				'ajax'     => false,
				'screen'   => 'perflinking_history',
			)
		);
		$this->page = max( 1, absint( $request['paged'] ?? 1 ) );
	}

	/**
	 * Columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		return array(
			'created' => __( 'Date', 'performant-internal-linking' ),
			'source'  => __( 'Source', 'performant-internal-linking' ),
			'anchor'  => __( 'Anchor', 'performant-internal-linking' ),
			'target'  => __( 'Target', 'performant-internal-linking' ),
			'status'  => __( 'Status', 'performant-internal-linking' ),
		);
	}

	/**
	 * Load the page's rows.
	 */
	public function prepare_items(): void {
		$total       = Changes::total();
		$pages       = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$this->page  = min( $this->page, $pages );
		$this->items = Changes::page( $this->page, self::PER_PAGE );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => self::PER_PAGE,
			)
		);
		$ids = array();
		foreach ( $this->items as $row ) {
			$ids[] = (int) $row['source_id'];
			$ids[] = (int) $row['target_id'];
		}
		// One query for every title, so the links below make none.
		_prime_post_caches( array_values( array_unique( $ids ) ), false, false );
	}

	/**
	 * The page shown.
	 */
	public function get_pagenum() {
		return $this->page;
	}

	/**
	 * Print the table inside the element the Undo buttons are listened for on.
	 */
	public function render(): void {
		echo '<div data-perflinking-history>';
		$this->display();
		echo '</div>';
	}

	/**
	 * The empty state.
	 */
	public function no_items(): void {
		esc_html_e( 'No links added or removed from here yet.', 'performant-internal-linking' );
	}

	/**
	 * Only the table, no nonce field or bulk bar.
	 *
	 * @param string $which Top or bottom.
	 */
	protected function display_tablenav( $which ): void {
		if ( $this->get_pagination_arg( 'total_pages' ) > 1 ) {
			$this->pagination( 'top' === $which ? 'top' : 'bottom' );
		}
	}

	/**
	 * A UTC database time in the site's timezone and format.
	 *
	 * @param string $utc Y-m-d H:i:s in UTC.
	 */
	private function date( string $utc ): string {
		$time = strtotime( $utc . ' UTC' );
		$text = false === $time ? false : wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
		return false === $text ? '' : $text;
	}

	/**
	 * A post's title linking to its editor, or "(deleted)".
	 *
	 * @param int $id The post.
	 */
	private function post_cell( int $id ): string {
		$post = get_post( $id );
		if ( ! $post ) {
			return esc_html__( '(deleted)', 'performant-internal-linking' );
		}
		$title = '' === $post->post_title ? __( '(no title)', 'performant-internal-linking' ) : $post->post_title;
		$edit  = get_edit_post_link( $id );
		return $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
	}

	/**
	 * Cell fallback: the date and the anchor (as text).
	 *
	 * @param array<string,mixed> $item        Row.
	 * @param string              $column_name Column.
	 */
	protected function column_default( $item, $column_name ): string {
		if ( 'created' === $column_name ) {
			return esc_html( $this->date( (string) $item['created'] ) );
		}
		if ( 'anchor' === $column_name ) {
			return esc_html( (string) $item['anchor'] );
		}
		return '';
	}

	/**
	 * Source column.
	 *
	 * @param array<string,mixed> $item Row.
	 */
	protected function column_source( $item ): string {
		return $this->post_cell( (int) $item['source_id'] );
	}

	/**
	 * Target column.
	 *
	 * @param array<string,mixed> $item Row.
	 */
	protected function column_target( $item ): string {
		return $this->post_cell( (int) $item['target_id'] );
	}

	/**
	 * Status column: "Added" or "Removed" with Undo (when the user can edit the source), or "Undone <date>".
	 *
	 * @param array<string,mixed> $item Row.
	 */
	protected function column_status( $item ): string {
		if ( ! empty( $item['undone'] ) ) {
			/* translators: %s: date and time. */
			return esc_html( sprintf( __( 'Undone %s', 'performant-internal-linking' ), $this->date( (string) $item['undone'] ) ) );
		}
		$html = '<span data-perflinking-history-status="' . (int) $item['id'] . '">' . ( 'removed' === ( $item['kind'] ?? 'added' ) ? esc_html__( 'Removed', 'performant-internal-linking' ) : esc_html__( 'Added', 'performant-internal-linking' ) );
		if ( current_user_can( 'edit_post', (int) $item['source_id'] ) ) {
			$html .= ' <button type="button" class="button-link" data-perflinking-history-undo="' . (int) $item['id'] . '">' . esc_html__( 'Undo', 'performant-internal-linking' ) . '</button>';
		}
		return $html . '</span>';
	}
}

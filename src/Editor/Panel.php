<?php
/**
 * The Internal Linking sidebar and meta box in the post editor.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Editor;

use Performant\InternalLinking\Content\Inserter;
use Performant\InternalLinking\Index\Posts;
use Performant\InternalLinking\Plugin;
use WP_Post;

/**
 * Loads editor.js (and editor-suggestions.js) on the editors of tracked content types and adds the classic meta box's frame (SPEC §8 F2, §9).
 */
final class Panel {

	const HANDLE = 'perflinking-editor';

	const LIST_HANDLE = 'perflinking-editor-suggestions';

	/**
	 * Hook in. Only called in wp-admin, so visitors' pages are untouched.
	 */
	public static function register(): void {
		add_action( 'enqueue_block_editor_assets', array( self::class, 'enqueue_block' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_classic' ) );
		add_action( 'add_meta_boxes', array( self::class, 'add_meta_box' ), 10, 2 );
	}

	/**
	 * Block editor: the post editor only, never the site editor.
	 */
	public static function enqueue_block(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base ) {
			return;
		}
		$post = self::editable_post();
		if ( $post ) {
			self::enqueue( $post, 'block' );
		}
	}

	/**
	 * Classic editor: post.php and post-new.php when the block editor is not in use.
	 *
	 * @param string $hook_suffix The admin page.
	 */
	public static function enqueue_classic( $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$post = self::editable_post();
		if ( $post && ! use_block_editor_for_post( $post ) ) {
			self::enqueue( $post, 'classic' );
		}
	}

	/**
	 * Add the one meta box, a frame the script draws into.
	 *
	 * @param string       $post_type The post type.
	 * @param WP_Post|null $post      The post being edited.
	 */
	public static function add_meta_box( $post_type, $post = null ): void {
		if ( ! $post instanceof WP_Post || ! self::allowed( $post ) || use_block_editor_for_post( $post ) ) {
			return;
		}
		add_meta_box(
			'perflinking',
			__( 'Internal Linking', 'performant-internal-linking' ),
			array( self::class, 'render_box' ),
			$post_type,
			'side'
		);
	}

	/**
	 * Print the frame.
	 */
	public static function render_box(): void {
		echo '<div data-perflinking-panel></div>';
	}

	/**
	 * The post being edited, if the panel belongs on it.
	 */
	private static function editable_post(): ?WP_Post {
		$post = get_post();
		return ( $post instanceof WP_Post && self::allowed( $post ) ) ? $post : null;
	}

	/**
	 * Tracked type and a user who may edit the post.
	 *
	 * @param WP_Post $post The post.
	 */
	private static function allowed( WP_Post $post ): bool {
		return in_array( $post->post_type, Posts::tracked_types(), true )
			&& current_user_can( 'edit_post', $post->ID );
	}

	/**
	 * Enqueue the script and style, with the values inline so the panel needs no request.
	 *
	 * @param WP_Post $post   The post.
	 * @param string  $editor `block` or `classic`.
	 */
	private static function enqueue( WP_Post $post, string $editor ): void {
		$deps = array( 'wp-element', 'wp-components', 'wp-data', 'wp-api-fetch', 'wp-i18n' );
		// The suggestions list is its own file; editor.js depends on it.
		wp_enqueue_script( self::LIST_HANDLE, plugins_url( 'assets/editor-suggestions.js', PERFLINKING_FILE ), $deps, PERFLINKING_VERSION, true );
		wp_set_script_translations( self::LIST_HANDLE, 'performant-internal-linking' );
		$deps = array_merge( $deps, array( 'wp-plugins', 'wp-editor', self::LIST_HANDLE ) );
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/editor.js', PERFLINKING_FILE ), $deps, PERFLINKING_VERSION, true );
		wp_set_script_translations( self::HANDLE, 'performant-internal-linking' );
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/editor.css', PERFLINKING_FILE ), array(), PERFLINKING_VERSION );

		$keywords  = get_post_meta( $post->ID, '_perflinking_keywords', true );
		$dismissed = get_post_meta( $post->ID, '_perflinking_dismissed', true );
		$data      = array(
			'postId'    => $post->ID,
			'keywords'  => is_array( $keywords ) ? array_values( array_filter( $keywords, 'is_string' ) ) : array(),
			'leftOut'   => '1' === (string) get_post_meta( $post->ID, '_perflinking_left_out', true ),
			'dismissed' => is_array( $dismissed ) ? count( $dismissed ) : 0,
			'canManage' => current_user_can( Plugin::capability() ),
			'canEdit'   => Inserter::can_edit( $post ),
			'built'     => '1' === (string) ( wp_load_alloptions()['perflinking_built'] ?? '' ),
			'editor'    => $editor,
		);
		wp_add_inline_script( self::HANDLE, 'window.perflinkingPanel = ' . wp_json_encode( $data ) . ';', 'before' );
	}
}

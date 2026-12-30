<?php
/**
 * The Tools → Internal Linking screen: shell, status header and the index button (SPEC §8 F6, §9).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Admin;

use Performant\InternalLinking\Jobs\IndexJob;
use Performant\InternalLinking\Jobs\Runner;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Plugin;
use Performant\InternalLinking\Status;

/**
 * Hooks only admin_menu until our own screen is requested.
 */
final class Screen {

	const SLUG   = 'performant-internal-linking';
	const HANDLE = 'perflinking-admin';

	// !important: buttons.css (same specificity, loaded later) sets display on .button, which would win otherwise.
	const HIDDEN_CSS = '[data-perflinking-actions] [hidden], [data-perflinking-target] [hidden] { display: none !important; }';

	/**
	 * Page hook suffix of our screen, once registered.
	 *
	 * @var string
	 */
	private static string $hook = '';

	/**
	 * Hook the menu.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Add the one submenu under Tools.
	 */
	public static function menu(): void {
		$hook       = add_management_page(
			__( 'Internal Linking', 'performant-internal-linking' ),
			__( 'Internal Linking', 'performant-internal-linking' ),
			Plugin::capability(),
			self::SLUG,
			array( self::class, 'render' )
		);
		self::$hook = is_string( $hook ) ? $hook : '';
	}

	/**
	 * Load the script on our screen only.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public static function enqueue( $hook_suffix ): void {
		if ( '' === self::$hook || self::$hook !== $hook_suffix ) {
			return;
		}
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/admin.js', PERFLINKING_FILE ), array( 'wp-api-fetch', 'wp-i18n' ), PERFLINKING_VERSION, true );
		wp_set_script_translations( self::HANDLE, 'performant-internal-linking' );
		wp_add_inline_style( 'common', self::HIDDEN_CSS );
	}

	/**
	 * Render the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-internal-linking' ), '', array( 'response' => 403 ) );
		}
		Lifecycle::ensure();
		$header  = Status::header();
		$built   = '1' === (string) get_option( 'perflinking_built' );
		$running = Runner::is_running( IndexJob::NAME );
		$classes = array(
			'green' => 'notice-success',
			'amber' => 'notice-warning',
			'red'   => 'notice-error',
		);
		$class   = $classes[ $header['colour'] ] ?? '';
		$tab     = self::tab();
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Internal Linking', 'performant-internal-linking' ); ?></h1>
			<div class="notice inline <?php echo esc_attr( $class ); ?>" data-perflinking-status>
				<p><?php echo esc_html( $header['text'] ); ?></p>
				<?php if ( '' !== $header['fix'] ) : ?>
					<p><?php echo esc_html( $header['fix'] ); ?></p>
				<?php endif; ?>
				<?php if ( '' !== $header['link'] ) : ?>
					<p><a href="<?php echo esc_url( $header['link'] ); ?>"><?php echo esc_html__( 'Show them', 'performant-internal-linking' ); ?></a></p>
				<?php endif; ?>
			</div>
			<p data-perflinking-actions<?php echo $built ? ' data-perflinking-built="1"' : ''; ?><?php echo $running ? ' data-perflinking-running="1"' : ''; ?>>
				<button type="button" class="button button-primary" data-perflinking-build<?php echo $running ? ' hidden' : ''; ?>>
					<?php echo esc_html( $built ? __( 'Rebuild index', 'performant-internal-linking' ) : __( 'Build index', 'performant-internal-linking' ) ); ?>
				</button>
				<span data-perflinking-progress hidden></span>
				<button type="button" class="button" data-perflinking-cancel hidden><?php echo esc_html__( 'Cancel', 'performant-internal-linking' ); ?></button>
			</p>
			<div data-perflinking-notice class="notice-error" role="alert" hidden></div>
			<nav class="nav-tab-wrapper">
				<?php foreach ( self::tabs() as $slug => $label ) : ?>
					<a href="<?php echo esc_url( admin_url( 'tools.php?page=' . self::SLUG . '&tab=' . $slug ) ); ?>" class="nav-tab<?php echo $slug === $tab ? ' nav-tab-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<?php
			if ( 'links' === $tab && $built && TargetPage::requested() ) {
				TargetPage::render( TargetPage::requested() );
			} elseif ( 'history' === $tab ) {
				self::history_tab();
			} elseif ( 'settings' === $tab ) {
				SettingsTab::render();
			} else {
				self::links_tab( $built );
			}
			SettingsTab::render_foot();
			?>
		</div>
		<?php
	}

	/**
	 * The tabs, slug => label.
	 *
	 * @return array<string,string>
	 */
	private static function tabs(): array {
		return array(
			'links'    => __( 'Links', 'performant-internal-linking' ),
			'history'  => __( 'History', 'performant-internal-linking' ),
			'settings' => __( 'Settings', 'performant-internal-linking' ),
		);
	}

	/**
	 * The active tab: `?tab=`, falling back to Links.
	 */
	private static function tab(): string {
		$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a read-only view.
		return isset( self::tabs()[ $tab ] ) ? $tab : 'links';
	}

	/**
	 * The Links tab: the table once an index exists (before that, the status header is the empty state).
	 *
	 * @param bool $built Whether the first inventory has run.
	 */
	private static function links_tab( bool $built ): void {
		if ( ! $built ) {
			return;
		}
		$table = self::links_table( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification -- a read-only view; every value is cleaned in LinksTable.
		$table->prepare_items();
		$heading = $table->heading();
		if ( '' !== $heading ) {
			echo '<h2>' . esc_html( $heading ) . ' <a class="button button-small" href="' . esc_url( $table->url() ) . '">' . esc_html__( 'Show all posts', 'performant-internal-linking' ) . '</a></h2>';
		}
		$table->render();
	}

	/**
	 * The History tab: the changes, whether or not an index exists.
	 */
	private static function history_tab(): void {
		$table = self::history_table( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification -- a read-only view; the page number is cleaned in HistoryTable.
		$table->prepare_items();
		$table->render();
	}

	/**
	 * The History tab's table for a request.
	 *
	 * @param array<string,mixed> $request Unslashed query arguments.
	 */
	public static function history_table( array $request ): HistoryTable {
		if ( ! class_exists( 'WP_List_Table' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		}
		return new HistoryTable( $request );
	}

	/**
	 * The Links tab's table for a request. WP_List_Table is loaded here because core leaves it out of most requests.
	 *
	 * @param array<string,mixed> $request Unslashed query arguments.
	 */
	public static function links_table( array $request ): LinksTable {
		if ( ! class_exists( 'WP_List_Table' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		}
		return new LinksTable( $request );
	}
}

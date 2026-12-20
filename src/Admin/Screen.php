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
			<p data-perflinking-actions<?php echo $running ? ' data-perflinking-running="1"' : ''; ?>>
				<button type="button" class="button button-primary" data-perflinking-build<?php echo $running ? ' hidden' : ''; ?>>
					<?php echo esc_html( $built ? __( 'Rebuild index', 'performant-internal-linking' ) : __( 'Build index', 'performant-internal-linking' ) ); ?>
				</button>
				<span data-perflinking-progress hidden></span>
				<button type="button" class="button" data-perflinking-cancel hidden><?php echo esc_html__( 'Cancel', 'performant-internal-linking' ); ?></button>
			</p>
			<div data-perflinking-notice class="notice-error" role="alert" hidden></div>
			<nav class="nav-tab-wrapper">
				<a href="<?php echo esc_url( admin_url( 'tools.php?page=' . self::SLUG . '&tab=links' ) ); ?>" class="nav-tab nav-tab-active"><?php echo esc_html__( 'Links', 'performant-internal-linking' ); ?></a>
			</nav>
		</div>
		<?php
	}
}

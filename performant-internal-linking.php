<?php
/**
 * Plugin Name:       Performant Internal Linking
 * Description:       Internal link suggestions as you write, an orphan-page report, and one-click links you can undo. No AI, no account, nothing leaves your site.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-internal-linking
 *
 * @package Performant\InternalLinking
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFLINKING_VERSION', '0.1.0' );
define( 'PERFLINKING_FILE', __FILE__ );
define( 'PERFLINKING_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\InternalLinking\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\InternalLinking\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\InternalLinking\Autoloader::register( __DIR__ . '/src' );

register_activation_hook( __FILE__, array( Performant\InternalLinking\Lifecycle::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Performant\InternalLinking\Jobs\Runner::class, 'deactivate' ) );
add_action( 'plugins_loaded', array( Performant\InternalLinking\Plugin::class, 'boot' ) );

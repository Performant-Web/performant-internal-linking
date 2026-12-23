<?php
/**
 * Uninstall: removes what the plugin stored, honouring "Keep data" (SPEC §14, Lifecycle\Uninstall).
 *
 * @package Performant\InternalLinking
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Requirements.php';

// Where the requirements fail the plugin never ran, so there is nothing to remove.
if ( Performant\InternalLinking\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	require_once __DIR__ . '/src/Autoloader.php';
	Performant\InternalLinking\Autoloader::register( __DIR__ . '/src' );
	Performant\InternalLinking\Lifecycle\Uninstall::run();
}

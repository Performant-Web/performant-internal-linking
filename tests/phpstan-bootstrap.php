<?php
/**
 * Constants PHPStan can't see (defined by WordPress at runtime).
 *
 * @package Performant\InternalLinking
 */

require_once __DIR__ . '/stubs/wp-cli.php';

define( 'WP_UNINSTALL_PLUGIN', 'performant-internal-linking/performant-internal-linking.php' );

// Action Scheduler's functions, used only when it is loaded (src/Jobs/*).
// phpcs:disable Universal.Files.SeparateFunctionsFromOO, Squiz.Commenting.FunctionComment, Generic.CodeAnalysis.UnusedFunctionParameter
function as_schedule_single_action( int $timestamp, string $hook, array $args = array(), string $group = '' ): int {
	return 0;
}
function as_schedule_recurring_action( int $timestamp, int $interval, string $hook, array $args = array(), string $group = '' ): int {
	return 0;
}
function as_has_scheduled_action( string $hook, ?array $args = null, string $group = '' ): bool {
	return false;
}
function as_unschedule_all_actions( string $hook = '', ?array $args = null, string $group = '' ): void {
}

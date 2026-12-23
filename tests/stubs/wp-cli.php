<?php
/**
 * A stand-in for WP-CLI, so the Cli class runs in PHPUnit and PHPStan. It records output and turns
 * error() and halt() into an exception that carries the exit code.
 *
 * @package Performant\InternalLinking
 */

// phpcs:disable Universal.Namespaces, Universal.Files.SeparateFunctionsFromOO, Squiz.Commenting, Generic.Files.OneObjectStructurePerFile, WordPress.Security.EscapeOutput, WordPress.PHP.DevelopmentFunctions

namespace {
	if ( ! class_exists( 'WP_CLI' ) ) {
		class WP_CLI_Exit extends \RuntimeException {} // phpcs:ignore PEAR.NamingConventions.ValidClassName, Squiz.Classes.ValidClassName

		class WP_CLI {
			/** @var string[] */
			public static array $lines = array();
			/** @var array<int,array<string,mixed>> */
			public static array $tables = array();
			/** @var array<int,int> */
			public static array $ticks = array();
			/** @var string[] */
			public static array $confirms = array();

			public static function reset(): void {
				self::$lines    = array();
				self::$tables   = array();
				self::$ticks    = array();
				self::$confirms = array();
			}
			public static function add_command( $name, $callable ) {}
			public static function line( $message = '' ) {
				self::$lines[] = (string) $message;
			}
			public static function warning( $message ) {
				self::$lines[] = 'Warning: ' . $message;
			}
			// Records the question and answers yes; the real one exits unless the person answers yes.
			public static function confirm( $question, $assoc_args = array() ) {
				if ( empty( $assoc_args['yes'] ) ) {
					self::$confirms[] = (string) $question;
				}
			}
			public static function success( $message ) {
				self::$lines[] = 'Success: ' . $message;
			}
			public static function error( $message, $exit = true ) {
				self::$lines[] = 'Error: ' . $message;
				if ( true === $exit ) {
					throw new WP_CLI_Exit( (string) $message, 1 );
				}
			}
			public static function halt( $code ) {
				throw new WP_CLI_Exit( (string) ( end( self::$lines ) ?: '' ), (int) $code );
			}
		}
	}
}

namespace WP_CLI\Utils {
	class StubProgressBar {
		public function tick( $increment = 1 ) {
			\WP_CLI::$ticks[] = (int) $increment;
		}
		public function finish() {}
	}

	function make_progress_bar( $message, $count ) {
		return new StubProgressBar();
	}

	function format_items( $format, $items, $fields ) {
		$rows = array();
		foreach ( (array) $items as $item ) {
			$row = array();
			foreach ( $fields as $field ) {
				$row[ $field ] = ( (array) $item )[ $field ] ?? '';
			}
			$rows[] = $row;
		}
		\WP_CLI::$tables[] = array(
			'format' => $format,
			'fields' => $fields,
			'rows'   => $rows,
		);
	}
}

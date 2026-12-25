<?php
/**
 * The plugin makes no outside request (SPEC §6.1, §12 row P3).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests;

use WP_UnitTestCase;

/**
 * Scans src/ and assets/ for anything that could reach another server.
 */
class NoHttpTest extends WP_UnitTestCase {

	const FORBIDDEN = '/wp_remote_|wp_safe_remote_|curl_|fsockopen|stream_socket_client|XMLHttpRequest|sendBeacon|(?<![A-Za-z])fetch\s*\(/';

	/**
	 * Files under a folder with an extension, ordered by path.
	 *
	 * @param string $folder Folder under the plugin root.
	 * @param string $ext    File extension.
	 * @return string[]
	 */
	private function files( string $folder, string $ext ): array {
		$found = array();
		$root  = dirname( PERFLINKING_FILE ) . '/' . $folder;
		$iter  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iter as $file ) {
			if ( $file->isFile() && $ext === $file->getExtension() ) {
				$found[] = $file->getPathname();
			}
		}
		sort( $found );
		return $found;
	}

	/**
	 * Source with comments blanked, keeping line numbers.
	 *
	 * @param string $path File path.
	 * @param string $ext  php or js.
	 */
	private function code( string $path, string $ext ): string {
		$text = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( 'php' === $ext ) {
			$out = '';
			foreach ( token_get_all( $text ) as $token ) {
				if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
					$out .= str_repeat( "\n", substr_count( $token[1], "\n" ) );
					continue;
				}
				$out .= is_array( $token ) ? $token[1] : $token;
			}
			return $out;
		}
		$blank = static function ( $m ) {
			return str_repeat( "\n", substr_count( $m[0], "\n" ) );
		};
		$text  = preg_replace_callback( '#/\*.*?\*/#s', $blank, $text );
		return preg_replace( '#(?<![:\'"])//[^\n]*#', '', $text );
	}

	/**
	 * Every forbidden call found, as "file:line: text".
	 *
	 * @param string $folder Folder.
	 * @param string $ext    Extension.
	 * @return string[]
	 */
	private function hits( string $folder, string $ext ): array {
		$hits = array();
		foreach ( $this->files( $folder, $ext ) as $path ) {
			foreach ( explode( "\n", $this->code( $path, $ext ) ) as $i => $line ) {
				if ( preg_match( self::FORBIDDEN, $line, $m ) ) {
					$hits[] = $folder . substr( $path, strlen( dirname( PERFLINKING_FILE ) . '/' . $folder ) ) . ':' . ( $i + 1 ) . ': ' . trim( $m[0] );
				}
			}
		}
		return $hits;
	}

	public function test_scan_finds_files_in_each_folder() {
		$this->assertNotEmpty( $this->files( 'src', 'php' ) );
		$this->assertNotEmpty( $this->files( 'assets', 'js' ) );
	}

	public function test_no_php_file_makes_an_outside_request() {
		$this->assertSame( array(), $this->hits( 'src', 'php' ) );
	}

	public function test_no_script_makes_an_outside_request() {
		$this->assertSame( array(), $this->hits( 'assets', 'js' ) );
	}
}

<?php
/**
 * The settings reader.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking;

/**
 * Reads the `perflinking_settings` option: one array, autoload off (SPEC §9, CORE C2).
 * Validation and the Settings tab come later (milestone 4).
 */
final class Settings {

	const OPTION = 'perflinking_settings';

	/**
	 * The settings as read this request.
	 *
	 * @var array{excluded_types: list<string>, link_limit: int, ignored: list<string>}|null
	 */
	private static ?array $cache = null;

	/**
	 * The settings, read from the database once per request.
	 *
	 * @return array{excluded_types: list<string>, link_limit: int, ignored: list<string>}
	 */
	public static function get(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		$limit = $stored['link_limit'] ?? 10;

		self::$cache = array(
			'excluded_types' => self::strings( $stored['excluded_types'] ?? array() ),
			'link_limit'     => is_numeric( $limit ) ? (int) $limit : 10,
			'ignored'        => self::strings( $stored['ignored'] ?? array() ),
		);
		return self::$cache;
	}

	/**
	 * Forget the in-memory copy (after a save, and in tests).
	 */
	public static function flush(): void {
		self::$cache = null;
	}

	/**
	 * Keep only the strings of a list.
	 *
	 * @param mixed $value Stored value.
	 * @return list<string>
	 */
	private static function strings( $value ): array {
		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : array();
	}
}

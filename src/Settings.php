<?php
/**
 * The settings reader.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking;

/**
 * Reads the `perflinking_settings` option: one array, autoload off (SPEC §9, CORE C2).
 * `save()` checks every field sent and stores nothing unless all are right (SPEC F6).
 */
final class Settings {

	const OPTION = 'perflinking_settings';

	const KEEP_OPTION = 'perflinking_keep_data';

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
	 * Whether "Keep data" is on.
	 */
	public static function keep_data(): bool {
		return '1' === (string) get_option( self::KEEP_OPTION );
	}

	/**
	 * Validate and store the fields given; the others stay as they are.
	 *
	 * @param array<string,mixed> $given Any of excluded_types, link_limit, ignored, keep_data.
	 * @return array{excluded_types: list<string>, link_limit: int, ignored: list<string>, keep_data: bool}|\WP_Error
	 */
	public static function save( array $given ) {
		$known = array_intersect_key( $given, array_flip( array( 'excluded_types', 'link_limit', 'ignored', 'keep_data' ) ) );
		if ( ! $known ) {
			return self::invalid( '', __( 'Nothing to save.', 'performant-internal-linking' ) );
		}
		$before = self::get();
		$new    = $before;
		$checks = array(
			'excluded_types' => 'clean_types',
			'link_limit'     => 'clean_limit',
			'ignored'        => 'clean_ignored',
		);
		foreach ( $checks as $field => $method ) {
			if ( ! array_key_exists( $field, $known ) ) {
				continue;
			}
			$value = self::$method( $known[ $field ] );
			if ( is_wp_error( $value ) ) {
				return $value;
			}
			$new[ $field ] = $value;
		}
		if ( array_diff_key( $known, array( 'keep_data' => 1 ) ) ) {
			update_option( self::OPTION, $new, false );
			self::flush();
			if ( $new['excluded_types'] !== $before['excluded_types'] && '1' === (string) get_option( 'perflinking_built' ) ) {
				State::update( array( 'types_changed' => true ) );
			}
		}
		if ( array_key_exists( 'keep_data', $known ) ) {
			if ( filter_var( $known['keep_data'], FILTER_VALIDATE_BOOLEAN ) ) {
				update_option( self::KEEP_OPTION, 1, false );
			} else {
				delete_option( self::KEEP_OPTION );
			}
		}
		return self::get() + array( 'keep_data' => self::keep_data() );
	}

	/**
	 * The excluded types: known, at least one tracked type left, sorted.
	 *
	 * @param mixed $value As sent.
	 * @return list<string>|\WP_Error
	 */
	private static function clean_types( $value ) {
		$all = is_array( $value ) ? array_filter( $value, 'is_string' ) : null;
		if ( null === $all || count( $all ) !== count( $value ) ) {
			return self::invalid( 'excluded_types', __( 'Send a list of content types.', 'performant-internal-linking' ) );
		}
		$list = array_values( array_unique( $all ) );
		sort( $list );
		foreach ( $list as $type ) {
			if ( ! post_type_exists( $type ) ) {
				/* translators: %s: post type name */
				return self::invalid( 'excluded_types', sprintf( __( 'Unknown content type: %s.', 'performant-internal-linking' ), $type ) );
			}
		}
		$viewable = array();
		foreach ( get_post_types() as $type ) {
			if ( 'attachment' !== $type && is_post_type_viewable( $type ) ) {
				$viewable[] = $type;
			}
		}
		if ( ! array_diff( $viewable, $list ) ) {
			return self::invalid( 'excluded_types', __( 'Tick at least one content type.', 'performant-internal-linking' ) );
		}
		return $list;
	}

	/**
	 * The link limit: a whole number from 1 to 100.
	 *
	 * @param mixed $value As sent.
	 * @return int|\WP_Error
	 */
	private static function clean_limit( $value ) {
		$ok = is_int( $value ) || ( is_string( $value ) && 1 === preg_match( '/^\d{1,4}$/', $value ) );
		if ( ! $ok || (int) $value < 1 || (int) $value > 100 ) {
			return self::invalid( 'link_limit', __( 'Use a number from 1 to 100.', 'performant-internal-linking' ) );
		}
		return (int) $value;
	}

	/**
	 * The ignored phrases: trimmed, no empty lines or repeats, at most 200 of 80 characters.
	 *
	 * @param mixed $value As sent.
	 * @return list<string>|\WP_Error
	 */
	private static function clean_ignored( $value ) {
		if ( ! is_array( $value ) ) {
			return self::invalid( 'ignored', __( 'Send a list of phrases.', 'performant-internal-linking' ) );
		}
		$seen = array();
		$list = array();
		foreach ( $value as $phrase ) {
			$phrase = is_scalar( $phrase ) ? trim( (string) $phrase ) : '';
			$folded = mb_strtolower( $phrase );
			if ( '' === $phrase || isset( $seen[ $folded ] ) ) {
				continue;
			}
			$seen[ $folded ] = true;
			$list[]          = $phrase;
		}
		if ( count( $list ) > 200 ) {
			return self::invalid( 'ignored', __( '200 phrases at most', 'performant-internal-linking' ) );
		}
		foreach ( $list as $phrase ) {
			if ( mb_strlen( $phrase ) > 80 ) {
				return self::invalid( 'ignored', __( '80 characters at most', 'performant-internal-linking' ), array( 'phrase' => $phrase ) );
			}
		}
		return $list;
	}

	/**
	 * A 400 that names the field (CORE C4).
	 *
	 * @param string              $field   The argument name.
	 * @param string              $message The rule broken.
	 * @param array<string,mixed> $extra   More data.
	 */
	private static function invalid( string $field, string $message, array $extra = array() ): \WP_Error {
		$data = array( 'status' => 400 ) + ( '' === $field ? array() : array( 'field' => $field ) ) + $extra;
		return new \WP_Error( 'perflinking_invalid', $message, $data );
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

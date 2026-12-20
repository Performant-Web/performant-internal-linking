<?php
/**
 * The run-state store.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking;

/**
 * Reads and writes the `perflinking_state` option: one JSON object, autoload off (SPEC §9, Run state).
 */
final class State {

	const OPTION = 'perflinking_state';

	/**
	 * The stored state; a missing or unreadable value is an empty array.
	 *
	 * @return array<string,mixed>
	 */
	public static function get(): array {
		$raw = get_option( self::OPTION, '' );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Merge keys into the state. A key set to null is removed.
	 *
	 * @param array<string,mixed> $changes Keys to set.
	 */
	public static function update( array $changes ): void {
		$state = array_merge( self::get(), $changes );
		foreach ( $changes as $key => $value ) {
			if ( null === $value ) {
				unset( $state[ $key ] );
			}
		}
		update_option( self::OPTION, wp_json_encode( $state ), false );
	}
}

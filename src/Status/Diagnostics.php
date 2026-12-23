<?php
/**
 * The Copy diagnostics block and Site Health → Info (SPEC §8 F6, CORE C8).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Status;

use Performant\InternalLinking\EventLog;
use Performant\InternalLinking\Index\Posts;
use Performant\InternalLinking\Jobs\Drain;
use Performant\InternalLinking\Jobs\Runner;
use Performant\InternalLinking\Jobs\Scheduler;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Settings;
use Performant\InternalLinking\State;
use Performant\InternalLinking\Status;

/**
 * Part of the Status component. Nothing personal goes in: no title, URL (but the home scheme and host),
 * phrase, keyword or anchor, and quoted spans of messages are blanked because database errors quote SQL.
 */
final class Diagnostics {

	const LOG_LINES = 20;

	/**
	 * The fields, in order.
	 *
	 * @return list<array{label:string,value:string}>
	 */
	public static function fields(): array {
		global $wpdb;
		// A missing table must not print a database error into the page; its fields read 0 instead.
		$shown = $wpdb->hide_errors();
		try {
			return self::build();
		} finally {
			$wpdb->show_errors( $shown );
		}
	}

	/**
	 * Build the fields.
	 *
	 * @return list<array{label:string,value:string}>
	 */
	private static function build(): array {
		$state  = State::get();
		$counts = Status::counts();
		$rows   = self::rows();
		return array_merge(
			self::environment(),
			array(
				self::field( 'Job runner', Scheduler::backend() ),
				self::field( 'WP-Cron disabled', defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'yes' : 'no' ),
				self::field( 'Next drain', self::next_drain() ),
				self::field( 'Last index run', self::when( $state['last_run'] ?? 0 ) ),
				self::field( 'Last drain run', self::when( $state['drain_ran'] ?? 0 ) ),
				self::field( 'Index run or search going', Runner::is_running( 'index' ) || Runner::is_running( 'scan' ) ? 'yes' : 'no' ),
				self::field( 'Tracked posts', (string) $counts['tracked'] ),
				self::field( 'Total posts', (string) (int) ( $state['total'] ?? 0 ) ),
				self::field( 'Orphans', (string) $counts['orphans'] ),
				self::field( 'Waiting', (string) $counts['waiting'] ),
				self::field( 'Failed', (string) $counts['failed'] ),
				self::field( 'Skipped', (string) $counts['skipped'] ),
				self::field( 'Table rows', self::table_rows( $rows ) ),
				self::field( 'seo phrases', (string) ( $rows['seo'] ?? 0 ) ),
			),
			self::settings(),
			array(
				self::field( 'Locale', get_locale() ),
				self::field( 'English word list', 0 === strpos( strtolower( get_locale() ), 'en' ) ? 'yes' : 'no' ),
				self::field( 'Status', self::header_text() ),
				self::field( 'Log', self::log() ),
			)
		);
	}

	/**
	 * The fields as text: one `Label: value` line each; a multi-line value is indented by two spaces.
	 */
	public static function text(): string {
		$lines = array();
		foreach ( self::fields() as $field ) {
			$value   = str_replace( "\n", "\n  ", $field['value'] );
			$lines[] = $field['label'] . ': ' . $value;
		}
		return implode( "\n", $lines );
	}

	/**
	 * The `debug_information` filter.
	 *
	 * @param mixed $info Sections so far.
	 * @return array<string,mixed>
	 */
	public static function site_health( $info ): array {
		$info   = is_array( $info ) ? $info : array();
		$fields = array();
		foreach ( self::fields() as $field ) {
			$fields[ sanitize_key( str_replace( ' ', '_', $field['label'] ) ) ] = $field;
		}
		$info['performant-internal-linking'] = array(
			'label'  => 'Performant Internal Linking',
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * Build a field.
	 *
	 * @param string $label Label.
	 * @param string $value Value.
	 * @return array{label:string,value:string}
	 */
	private static function field( string $label, string $value ): array {
		return array(
			'label' => $label,
			'value' => $value,
		);
	}

	/**
	 * Version, host and theme and plugin lines.
	 *
	 * @return list<array{label:string,value:string}>
	 */
	private static function environment(): array {
		global $wpdb;
		$server = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		$home   = wp_parse_url( home_url() );
		$site   = is_array( $home ) ? ( $home['scheme'] ?? '' ) . '://' . ( $home['host'] ?? '' ) : '';
		$theme  = wp_get_theme();
		return array(
			self::field( 'Plugin version', defined( 'PERFLINKING_VERSION' ) ? (string) PERFLINKING_VERSION : 'unknown' ),
			self::field( 'WordPress', get_bloginfo( 'version' ) ),
			self::field( 'PHP', PHP_VERSION ),
			self::field( 'Database', (string) $wpdb->db_server_info() ),
			self::field( 'Web server', '' !== $server ? $server : 'unknown' ),
			self::field( 'Site', '://' === $site ? 'unknown' : $site ),
			self::field( 'Multisite', is_multisite() ? 'yes' : 'no' ),
			self::field( 'Active theme', trim( (string) $theme->get( 'Name' ) . ' ' . (string) $theme->get( 'Version' ) ) ),
			self::field( 'Active plugins', self::active_plugins() ),
		);
	}

	/**
	 * Names and versions of the active plugins, sorted, network-active included.
	 */
	private static function active_plugins(): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$all   = get_plugins();
		$lines = array();
		foreach ( array_unique( $active ) as $file ) {
			if ( isset( $all[ $file ] ) ) {
				$lines[] = trim( $all[ $file ]['Name'] . ' ' . $all[ $file ]['Version'] );
			}
		}
		sort( $lines );
		return $lines ? implode( "\n", $lines ) : 'none';
	}

	/**
	 * When the drain next runs.
	 */
	private static function next_drain(): string {
		$hook = Runner::PREFIX . Drain::NAME;
		$next = 'action-scheduler' === Scheduler::backend() && function_exists( 'as_next_scheduled_action' )
			? as_next_scheduled_action( $hook, array(), Runner::GROUP )
			: wp_next_scheduled( $hook );
		return is_int( $next ) && $next > 0 ? gmdate( 'Y-m-d H:i:s', $next ) : 'not scheduled';
	}

	/**
	 * A stored time as UTC, or "never".
	 *
	 * @param mixed $time Unix time.
	 */
	private static function when( $time ): string {
		return is_numeric( $time ) && (int) $time > 0 ? gmdate( 'Y-m-d H:i:s', (int) $time ) : 'never';
	}

	/**
	 * The settings, as numbers and names only.
	 *
	 * @return list<array{label:string,value:string}>
	 */
	private static function settings(): array {
		$settings = Settings::get();
		return array(
			self::field( 'Content types excluded', $settings['excluded_types'] ? implode( ', ', $settings['excluded_types'] ) : 'none' ),
			self::field( 'Link limit', (string) $settings['link_limit'] ),
			self::field( 'Ignored phrases', (string) count( $settings['ignored'] ) ),
			self::field( 'Keep data', Settings::keep_data() ? 'yes' : 'no' ),
		);
	}

	/**
	 * Row counts of the five tables and the seo phrases, in one query; null when the tables are missing.
	 *
	 * @return array<string,int>|null
	 */
	private static function rows(): ?array {
		global $wpdb;
		if ( ! get_option( Lifecycle::VERSION_OPTION ) ) {
			return null;
		}
		$parts = array();
		foreach ( Lifecycle::TABLES as $name ) {
			$parts[] = '(SELECT COUNT(*) FROM ' . Lifecycle::table( $name ) . ') AS ' . $name;
		}
		$parts[] = '(SELECT COUNT(*) FROM ' . Lifecycle::table( 'phrases' ) . " WHERE source = 'seo') AS seo";
		$row     = $wpdb->get_row( 'SELECT ' . implode( ', ', $parts ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		if ( ! is_array( $row ) ) {
			return array();
		}
		return array_map( 'intval', $row );
	}

	/**
	 * The "Table rows" value.
	 *
	 * @param array<string,int>|null $rows Counts.
	 */
	private static function table_rows( ?array $rows ): string {
		if ( null === $rows ) {
			return 'not created';
		}
		$caps  = array(
			'posts'   => Posts::cap(),
			'phrases' => max( 1, (int) apply_filters( 'perflinking_max_phrases', Status::DEFAULT_PHRASES ) ),
			'links'   => max( 1, (int) apply_filters( 'perflinking_max_link_rows', Status::DEFAULT_LINKROWS ) ),
		);
		$lines = array();
		foreach ( array( 'posts', 'phrases', 'links', 'suggestions', 'changes' ) as $name ) {
			$n       = $rows[ $name ] ?? 0;
			$lines[] = isset( $caps[ $name ] ) ? "{$name} {$n} of {$caps[$name]}" : "{$name} {$n}";
		}
		return implode( "\n", $lines );
	}

	/**
	 * The status header's text and fix, with quoted spans blanked.
	 */
	private static function header_text(): string {
		$header = Status::header();
		return self::scrub( trim( $header['colour'] . ': ' . $header['text'] . ' ' . $header['fix'] ) );
	}

	/**
	 * The newest log entries, newest first.
	 */
	private static function log(): string {
		$lines = array();
		foreach ( EventLog::recent( self::LOG_LINES ) as $entry ) {
			$ids     = implode( ',', array_map( 'intval', (array) $entry['ids'] ) );
			$lines[] = self::scrub( $entry['t'] . ' ' . $entry['type'] . ' ids=' . $ids . ' ' . $entry['message'] );
		}
		return $lines ? implode( "\n", $lines ) : 'none';
	}

	/**
	 * Replace every quoted span with '…' and flatten newlines.
	 *
	 * @param string $text Text.
	 */
	private static function scrub( string $text ): string {
		$text = (string) preg_replace( "/'[^']*'|\"[^\"]*\"|`[^`]*`/u", "'…'", $text );
		return trim( (string) preg_replace( '/\s*[\r\n]+\s*/', ' ', $text ) );
	}
}

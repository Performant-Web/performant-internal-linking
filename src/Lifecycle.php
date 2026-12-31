<?php
/**
 * Activation, the tables, upgrades and per-site tables.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking;

/**
 * Creates and verifies the five tables (SPEC §9, §11, §14; CORE C12). Deactivation and uninstall are other issues.
 */
final class Lifecycle {

	const DB_VERSION     = 2;
	const VERSION_OPTION = 'perflinking_db_version';
	const CLEANED_OPTION = 'perflinking_cleaned';
	const TABLES         = array( 'posts', 'phrases', 'links', 'suggestions', 'changes' );

	/**
	 * Hook the lifecycle events.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'maybe_upgrade' ) );
		add_action( 'wp_initialize_site', array( self::class, 'initialize_site' ) );
		add_filter( 'wpmu_drop_tables', array( self::class, 'drop_tables' ), 10, 2 );
	}

	/**
	 * A table's full name on the current site.
	 *
	 * @param string $name One of TABLES.
	 */
	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'perflinking_' . $name;
	}

	/**
	 * Activation: clear the "cleaned" flag and install on this site. Nothing else (SPEC §14).
	 *
	 * @param bool $network_wide Whether activated for the network (unused: this site only).
	 */
	public static function activate( bool $network_wide = false ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		delete_site_option( self::CLEANED_OPTION );
		self::install();
		if ( '1' === (string) get_option( 'perflinking_built' ) ) {
			Jobs\Drain::schedule();
		}
	}

	/**
	 * Create and verify the tables. Idempotent; never throws.
	 *
	 * @return bool True when every table exists afterwards.
	 */
	public static function install(): bool {
		global $wpdb;
		if ( get_site_option( self::CLEANED_OPTION ) ) {
			return false;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$suppress = $wpdb->suppress_errors( true );
		$error    = '';
		foreach ( self::schema() as $name => $sql ) {
			$wpdb->last_error = '';
			dbDelta( $sql );
			$error = self::db_error() ? self::db_error() : $error;
			if ( ! self::exists( $name ) ) {
				$error = $error ? $error : self::db_error();
				$wpdb->suppress_errors( $suppress );
				return self::fail( $error );
			}
		}
		$wpdb->suppress_errors( $suppress );

		update_option( self::VERSION_OPTION, self::DB_VERSION, true );
		State::update( array( 'table_error' => null ) );
		return true;
	}

	/**
	 * Install when this site has no schema version or the last install failed. No query otherwise.
	 */
	public static function ensure(): bool {
		if ( get_option( self::VERSION_OPTION ) ) {
			return true;
		}
		return self::install();
	}

	/**
	 * On admin requests only: run migrations when the stored version is older than the code's.
	 */
	public static function maybe_upgrade(): void {
		$stored = (int) get_option( self::VERSION_OPTION, 0 );
		if ( 0 === $stored || $stored >= self::DB_VERSION ) {
			return;
		}
		// Version 2 adds the changes table's kind, open_tag and pos columns (a "Remove link" change, v0.3).
		// dbDelta adds them to an existing table and gives existing rows kind 'added'; install() is idempotent, so
		// no ordered steps are needed. Later versions add their steps here.
		if ( self::install() ) {
			update_option( self::VERSION_OPTION, self::DB_VERSION, true );
		}
	}

	/**
	 * Create the tables for a new site when the plugin is network-active.
	 *
	 * @param \WP_Site $site The new site.
	 */
	public static function initialize_site( $site ): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		if ( ! is_plugin_active_for_network( plugin_basename( PERFLINKING_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::install();
		restore_current_blog();
	}

	/**
	 * Have WordPress drop our tables with a deleted site's own.
	 *
	 * @param string[] $tables  Tables to drop.
	 * @param int      $site_id The site being deleted.
	 * @return string[]
	 */
	public static function drop_tables( $tables, $site_id ) {
		global $wpdb;
		$tables = (array) $tables;
		foreach ( self::TABLES as $name ) {
			$full            = $wpdb->get_blog_prefix( (int) $site_id ) . 'perflinking_' . $name;
			$tables[ $full ] = $full;
		}
		return $tables;
	}

	/**
	 * Record a failed install.
	 *
	 * @param string $error The database error.
	 */
	private static function fail( string $error ): bool {
		delete_option( self::VERSION_OPTION );
		State::update( array( 'table_error' => substr( $error, 0, 255 ) ) );
		return false;
	}

	/**
	 * The last database error.
	 */
	private static function db_error(): string {
		global $wpdb;
		return (string) $wpdb->__get( 'last_error' );
	}

	/**
	 * Whether a table can be described.
	 *
	 * @param string $name One of TABLES.
	 */
	private static function exists( string $name ): bool {
		global $wpdb;
		return false !== $wpdb->query( $wpdb->prepare( 'DESCRIBE %i', self::table( $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * The CREATE TABLE statements, SPEC §9, in dbDelta's format.
	 *
	 * @return array<string,string>
	 */
	private static function schema(): array {
		global $wpdb;
		$c = $wpdb->get_charset_collate();
		$t = array_combine( self::TABLES, array_map( array( self::class, 'table' ), self::TABLES ) );

		return array(
			'posts'       => "CREATE TABLE {$t['posts']} (
  post_id BIGINT UNSIGNED NOT NULL,
  post_type VARCHAR(20) NOT NULL DEFAULT '',
  modified DATETIME NOT NULL,
  state VARCHAR(8) NOT NULL DEFAULT 'new',
  detail VARCHAR(255) NULL,
  queued TINYINT(1) NOT NULL DEFAULT 0,
  gone TINYINT(1) NOT NULL DEFAULT 0,
  left_out TINYINT(1) NOT NULL DEFAULT 0,
  in_menu TINYINT(1) NOT NULL DEFAULT 0,
  words INT UNSIGNED NOT NULL DEFAULT 0,
  out_internal SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  out_external SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  in_links INT UNSIGNED NOT NULL DEFAULT 0,
  indexed DATETIME NULL,
  PRIMARY KEY  (post_id),
  KEY queued_modified (queued,modified),
  KEY gone (gone),
  KEY state (state),
  KEY post_type (post_type),
  KEY in_links_modified (in_links,modified),
  KEY out_internal (out_internal),
  KEY words (words),
  KEY left_out (left_out)
) $c;",
			'phrases'     => "CREATE TABLE {$t['phrases']} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  post_id BIGINT UNSIGNED NOT NULL,
  source VARCHAR(8) NOT NULL,
  phrase VARCHAR(255) NOT NULL,
  terms TINYINT UNSIGNED NOT NULL,
  pos TINYINT UNSIGNED NOT NULL DEFAULT 0,
  key_hash CHAR(32) NOT NULL,
  PRIMARY KEY  (id),
  KEY key_hash (key_hash),
  KEY post_id (post_id)
) $c;",
			'links'       => "CREATE TABLE {$t['links']} (
  source_id BIGINT UNSIGNED NOT NULL,
  target_id BIGINT UNSIGNED NOT NULL,
  n SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY  (source_id,target_id),
  KEY target_id (target_id)
) $c;",
			'suggestions' => "CREATE TABLE {$t['suggestions']} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  target_id BIGINT UNSIGNED NOT NULL,
  source_id BIGINT UNSIGNED NOT NULL,
  source VARCHAR(8) NOT NULL,
  score TINYINT UNSIGNED NOT NULL DEFAULT 0,
  anchor VARCHAR(255) NOT NULL,
  `before` VARCHAR(255) NOT NULL,
  `after` VARCHAR(255) NOT NULL,
  created DATETIME NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY target_source (target_id,source_id),
  KEY target_score (target_id,score),
  KEY created (created)
) $c;",
			'changes'     => "CREATE TABLE {$t['changes']} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  source_id BIGINT UNSIGNED NOT NULL,
  target_id BIGINT UNSIGNED NOT NULL,
  anchor VARCHAR(255) NOT NULL,
  url TEXT NOT NULL,
  created DATETIME NOT NULL,
  undone DATETIME NULL,
  kind VARCHAR(8) NOT NULL DEFAULT 'added',
  open_tag TEXT NULL,
  pos INT UNSIGNED NULL,
  PRIMARY KEY  (id),
  KEY created (created),
  KEY source_id (source_id)
) $c;",
		);
	}
}

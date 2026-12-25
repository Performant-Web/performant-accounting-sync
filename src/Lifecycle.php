<?php
/**
 * Activation, tables, deactivation and uninstall (SPEC §9, §14; CORE C12).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync;

use Performant\AccountingSync\Jobs\Runner;
use Performant\AccountingSync\Xero\OAuth;
use WP_Site;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Our own tables, whose names come from $wpdb->prefix.

/**
 * Creates and verifies the two tables, sets the site key, and cleans up. Every method works on the current site.
 */
final class Lifecycle {

	public const DB_VERSION = 1;

	/**
	 * The recurring hooks we schedule, cleared on deactivation and uninstall (the names are fixed here for the job issues).
	 */
	public const SCHEDULED_HOOKS = array( 'perfacct_sync', 'perfacct_backfill', 'perfacct_scan' );

	/**
	 * Options removed on every uninstall, even with Keep data (secrets and the rest of the run state).
	 */
	private const ALWAYS_REMOVED = array( 'perfacct_credentials', 'perfacct_tokens', 'perfacct_sync_on', 'perfacct_cache', 'perfacct_state', 'perfacct_keep_data' );

	/**
	 * Options removed unless Keep data is on.
	 */
	private const UNLESS_KEPT = array( 'perfacct_settings', 'perfacct_log', 'perfacct_db_version', 'perfacct_site_key', 'perfacct_installed_at' );

	/**
	 * Hook the multisite events.
	 */
	public static function register_hooks(): void {
		add_action( 'wp_initialize_site', array( self::class, 'on_site_created' ), 20 );
		add_action( 'wp_uninitialize_site', array( self::class, 'on_site_deleted' ) );
	}

	/**
	 * The records table name on the current site.
	 */
	public static function records_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'perfacct_records';
	}

	/**
	 * The contacts table name on the current site.
	 */
	public static function contacts_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'perfacct_contacts';
	}

	/**
	 * Plugin activation. A network activation creates nothing: each site gets its tables from ensure() (SPEC §11).
	 *
	 * @param bool $network_wide Whether activated for the whole network.
	 */
	public static function activate( $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			return;
		}
		self::activate_site();
	}

	/**
	 * The activation steps for the current site. A failure is not fatal: ensure() tries again.
	 */
	public static function activate_site(): void {
		$reactivated = false !== get_option( 'perfacct_db_version', false );
		self::install();
		// Reactivation (§14): records may be waiting from before.
		if ( $reactivated && function_exists( 'as_schedule_single_action' ) && did_action( 'action_scheduler_init' ) ) {
			Jobs\SyncJob::kick();
		}
		if ( false === get_option( 'perfacct_site_key', false ) ) {
			add_option( 'perfacct_site_key', substr( hash( 'sha256', (string) get_option( 'siteurl' ) ), 0, 8 ), '', false );
		}
		if ( false === get_option( 'perfacct_installed_at', false ) ) {
			add_option( 'perfacct_installed_at', gmdate( 'Y-m-d H:i:s' ), '', false );
		}
		add_option( 'perfacct_sync_on', 0, '', true );
	}

	/**
	 * A site was created: give it its tables and keys.
	 *
	 * @param WP_Site $site The new site.
	 */
	public static function on_site_created( $site ): void {
		switch_to_blog( (int) $site->blog_id );
		self::activate_site();
		restore_current_blog();
	}

	/**
	 * A site is being deleted: drop its tables.
	 *
	 * @param WP_Site $site The site.
	 */
	public static function on_site_deleted( $site ): void {
		switch_to_blog( (int) $site->blog_id );
		self::drop_tables();
		restore_current_blog();
	}

	/**
	 * Run install() only when the stored schema version is missing or older.
	 *
	 * @return string '' or the error.
	 */
	public static function ensure(): string {
		if ( (int) get_option( 'perfacct_db_version', 0 ) >= self::DB_VERSION ) {
			return '';
		}
		return self::install();
	}

	/**
	 * Create or migrate both tables, verify them, and only then write the schema version.
	 *
	 * @return string '' on success, otherwise the database error.
	 */
	public static function install(): string {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$previous = (int) get_option( 'perfacct_db_version', 0 );
		$suppress = $wpdb->suppress_errors( true );
		$charset  = $wpdb->get_charset_collate();
		dbDelta( self::records_schema( $charset ) );
		dbDelta( self::contacts_schema( $charset ) );
		$error = (string) $wpdb->last_error;
		$ok    = self::table_exists( self::records_table() ) && self::table_exists( self::contacts_table() );
		$wpdb->suppress_errors( $suppress );

		if ( ! $ok ) {
			return '' !== $error ? $error : 'The table was not created';
		}
		self::migrate( $previous );
		update_option( 'perfacct_db_version', self::DB_VERSION, true );
		return '';
	}

	/**
	 * Versioned steps after the tables exist. Version 1 is the first, so there is nothing to do yet.
	 *
	 * @param int $from The version stored before this run.
	 */
	public static function migrate( int $from ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( $from < 1 ) {
			return; // Fresh install: dbDelta built the current layout.
		}
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Table name.
	 */
	private static function table_exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Plugin deactivation: unschedule our hooks; keep the connection, settings and records (SPEC §14).
	 * A network deactivation does it on every site, as their Action Scheduler queues are separate.
	 *
	 * @param bool $network_wide Whether deactivated for the whole network.
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			self::each_site( array( self::class, 'unschedule' ) );
			return;
		}
		self::unschedule();
	}

	/**
	 * Remove our scheduled events and actions.
	 */
	private static function unschedule(): void {
		foreach ( self::SCHEDULED_HOOKS as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'perfacct' );
		}
	}

	/**
	 * Uninstall on every site, 100 at a time on a network.
	 */
	public static function uninstall_all(): void {
		if ( ! is_multisite() ) {
			self::uninstall();
			return;
		}
		self::each_site( array( self::class, 'uninstall' ) );
	}

	/**
	 * Run a callback on every site of the network, 100 sites at a time.
	 *
	 * @param callable $callback Called with the site switched to.
	 */
	private static function each_site( callable $callback ): void {
		$offset = 0;
		$more   = false;
		do {
			$ids = get_sites(
				array(
					'number' => 100,
					'offset' => $offset,
					'fields' => 'ids',
				)
			);
			foreach ( $ids as $id ) {
				switch_to_blog( (int) $id );
				$callback();
				restore_current_blog();
			}
			$offset += 100;
			$more    = 100 === count( $ids );
		} while ( $more );
	}

	/**
	 * Uninstall on the current site: one revoke call when connected, then secrets and run state always; the rest unless Keep data is on (SPEC §9, §14).
	 */
	public static function uninstall(): void {
		if ( OAuth::is_connected() ) {
			// One revoke call; any answer, a time-out or unreadable tokens (no request then) let uninstall go on (§13).
			OAuth::revoke( 5 );
		}
		$keep = (bool) get_option( 'perfacct_keep_data' );
		self::unschedule();
		Runner::delete_all();
		self::delete_options( self::ALWAYS_REMOVED );
		self::delete_options( self::matching_options( 'perfacct\_lock\_%' ) );
		self::delete_options( self::matching_options( '\_transient\_perfacct\_%' ) );
		self::delete_options( self::matching_options( '\_transient\_timeout\_perfacct\_%' ) );
		if ( ! $keep ) {
			self::drop_tables();
			self::delete_options( self::UNLESS_KEPT );
		}
	}

	/**
	 * Drop both tables on the current site.
	 */
	private static function drop_tables(): void {
		global $wpdb;
		foreach ( array( self::records_table(), self::contacts_table() ) as $table ) {
			$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $table ) . '`' );
		}
	}

	/**
	 * Option names matching a LIKE pattern.
	 *
	 * @param string $pattern LIKE pattern, already escaped.
	 * @return string[]
	 */
	private static function matching_options( string $pattern ): array {
		global $wpdb;
		return (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $pattern ) );
	}

	/**
	 * Delete options by name.
	 *
	 * @param string[] $names Option names.
	 */
	private static function delete_options( array $names ): void {
		foreach ( $names as $name ) {
			delete_option( $name );
		}
	}

	/**
	 * The records table definition (SPEC §9), in the layout dbDelta needs.
	 *
	 * @param string $charset Charset and collation clause.
	 */
	private static function records_schema( string $charset ): string {
		$table = self::records_table();
		return "CREATE TABLE {$table} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id CHAR(36) NOT NULL,
  doc_type VARCHAR(6) NOT NULL,
  doc_id BIGINT UNSIGNED NOT NULL,
  order_id BIGINT UNSIGNED NOT NULL,
  doc_number VARCHAR(40) NOT NULL,
  doc_date DATETIME NOT NULL,
  wc_total DECIMAL(19,4) NOT NULL,
  currency CHAR(3) NOT NULL,
  reference VARCHAR(80) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'waiting',
  reason VARCHAR(20) NULL,
  message VARCHAR(500) NULL,
  attempt SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  lookup_first TINYINT(1) NOT NULL DEFAULT 0,
  label_checked TINYINT(1) NOT NULL DEFAULT 0,
  lookup_fails TINYINT UNSIGNED NOT NULL DEFAULT 0,
  contact_fails TINYINT UNSIGNED NOT NULL DEFAULT 0,
  version INT UNSIGNED NOT NULL DEFAULT 0,
  xero_id CHAR(36) NULL,
  xero_number VARCHAR(255) NULL,
  xero_total DECIMAL(19,4) NULL,
  xero_status VARCHAR(12) NULL,
  xero_contact_id CHAR(36) NULL,
  wc_change VARCHAR(10) NOT NULL DEFAULT 'none',
  resolved_at DATETIME NULL,
  resolved_by BIGINT UNSIGNED NULL,
  handled_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  sent_at DATETIME NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY doc (tenant_id,doc_type,doc_id),
  KEY list_status (tenant_id,status,doc_date),
  KEY order_hook (tenant_id,order_id,doc_type),
  KEY order_id (order_id),
  KEY recovery (status,sent_at),
  KEY wc_change (wc_change),
  KEY doc_date (doc_date)
) {$charset};";
	}

	/**
	 * The contacts table definition (SPEC §9).
	 *
	 * @param string $charset Charset and collation clause.
	 */
	private static function contacts_schema( string $charset ): string {
		$table = self::contacts_table();
		return "CREATE TABLE {$table} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id CHAR(36) NOT NULL,
  email_hash CHAR(64) NOT NULL DEFAULT '',
  xero_contact_id CHAR(36) NOT NULL,
  created_by_us TINYINT(1) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY contact (tenant_id,email_hash)
) {$charset};";
	}
}

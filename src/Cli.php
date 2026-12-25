<?php
/**
 * WP-CLI: wp performant-accounting (SPEC F7).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync;

use Performant\AccountingSync\Admin\Preview;
use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Jobs\SyncJob;
use Performant\AccountingSync\Xero\Lists;
use Performant\AccountingSync\Xero\OAuth;

/**
 * Each subcommand's work is a static `<name>_result()` returning [ exit code, lines, rows ]; the WP-CLI
 * methods only print it and halt with the code.
 */
final class Cli {

	public const STATUSES = array( 'waiting', 'waiting_order', 'needs_mapping', 'sending', 'needs_check', 'created', 'created_mismatch', 'found_existing', 'failed', 'needs_manual', 'skipped', 'handled' );
	public const COLUMNS  = array( 'id', 'type', 'document', 'date', 'wc_total', 'xero_number', 'xero_total', 'status', 'reason', 'wc_change' );
	private const PAGE    = 500;
	private const SENT    = array( 'created', 'created_mismatch', 'found_existing' );

	/**
	 * Show the connection, switches and record counts.
	 *
	 * @param array<int, string>   $args  Positional arguments.
	 * @param array<string,string> $assoc Options.
	 */
	public function status( $args = array(), $assoc = array() ): void {
		unset( $args, $assoc );
		$this->finish( self::status_result() );
	}

	/**
	 * List records.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Only this status.
	 *
	 * [--format=<format>]
	 * : table, json or csv. Default table.
	 *
	 * @param array<int, string>   $args  Positional arguments.
	 * @param array<string,string> $assoc Options.
	 */
	public function list( $args = array(), $assoc = array() ): void {
		unset( $args );
		$this->finish( self::list_result( $assoc ), (string) ( $assoc['format'] ?? 'table' ) );
	}

	/**
	 * Show what an order would send, without sending it.
	 *
	 * ## OPTIONS
	 *
	 * <order-id>
	 * : The order.
	 *
	 * @param array<int, string>   $args  Positional arguments.
	 * @param array<string,string> $assoc Options.
	 */
	public function preview( $args = array(), $assoc = array() ): void {
		unset( $assoc );
		$this->finish( self::preview_result( (string) ( $args[0] ?? '' ) ) );
	}

	/**
	 * Run one batch now.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : Most calls, 1 to 20. Default 20.
	 *
	 * @param array<int, string>   $args  Positional arguments.
	 * @param array<string,string> $assoc Options.
	 */
	public function run( $args = array(), $assoc = array() ): void {
		unset( $args );
		$this->finish( self::run_result( $assoc ) );
	}

	/**
	 * Send a failed record again.
	 *
	 * ## OPTIONS
	 *
	 * <record-id>
	 * : The record.
	 *
	 * @param array<int, string>   $args  Positional arguments.
	 * @param array<string,string> $assoc Options.
	 */
	public function retry( $args = array(), $assoc = array() ): void {
		unset( $assoc );
		$this->finish( self::retry_result( (string) ( $args[0] ?? '' ) ) );
	}

	/**
	 * Print a result and halt with its code.
	 *
	 * @param array{0:int,1:string[],2:array<int, array<string, mixed>>} $result Result.
	 * @param string                                                     $format Row format.
	 */
	private function finish( array $result, string $format = 'table' ): void {
		list( $code, $lines, $rows ) = $result;
		foreach ( $lines as $line ) {
			if ( 0 === $code ) {
				\WP_CLI::line( $line );
			} else {
				\WP_CLI::error( $line, false );
			}
		}
		if ( $rows ) {
			\WP_CLI\Utils\format_items( $format, $rows, self::COLUMNS );
		}
		\WP_CLI::halt( $code );
	}

	/**
	 * Make sure this site has its tables (an older site on a network may not yet); the stop result when it can't.
	 *
	 * @return array{0:int,1:string[],2:array<int, array<string, mixed>>}|null
	 */
	private static function tables_stop(): ?array {
		$error = Lifecycle::ensure();
		return '' === $error ? null : array( 1, array( "The tables could not be created: {$error}" ), array() );
	}

	/**
	 * The status command.
	 *
	 * @return array{0:int,1:string[],2:array<int, array<string, mixed>>}
	 */
	public static function status_result(): array {
		$stop = self::tables_stop();
		if ( $stop ) {
			return $stop;
		}
		$tenant = OAuth::tenant();
		$lines  = array();
		if ( ! $tenant ) {
			$lines[] = 'Not connected';
		} elseif ( ! Lists::ready( $tenant['id'] ) ) {
			$lines[] = 'Choose an organisation on the Connection tab';
		} else {
			$lines[] = 'Connection: Connected to ' . $tenant['name'];
		}
		$lines[] = 'Syncing: ' . ( Settings::sync_on() ? 'on' : 'off' );
		$lines[] = 'Mapping confirmed: ' . ( Mapping::confirmed() ? 'yes' : 'no' );
		foreach ( self::STATUSES as $status ) {
			$lines[] = $status . ': ' . ( $tenant ? Ledger::count_status( $tenant['id'], $status ) : 0 );
		}
		return array( 0, $lines, array() );
	}

	/**
	 * The list command.
	 *
	 * @param array<string, string> $assoc Options.
	 * @return array{0:int,1:string[],2:array<int, array<string, mixed>>}
	 */
	public static function list_result( array $assoc ): array {
		$stop = self::tables_stop();
		if ( $stop ) {
			return $stop;
		}
		$status = isset( $assoc['status'] ) ? (string) $assoc['status'] : null;
		$format = (string) ( $assoc['format'] ?? 'table' );
		if ( null !== $status && ! in_array( $status, self::STATUSES, true ) ) {
			return array( 2, array( "Unknown --status: {$status}." ), array() );
		}
		if ( ! in_array( $format, array( 'table', 'json', 'csv' ), true ) ) {
			return array( 2, array( "Unknown --format: {$format}." ), array() );
		}
		$tenant = OAuth::tenant();
		$rows   = array();
		for ( $offset = 0; $tenant; $offset += self::PAGE ) {
			$page = Ledger::slice( $tenant['id'], $status, self::PAGE, $offset );
			foreach ( $page as $row ) {
				$rows[] = array(
					'id'          => (int) $row['id'],
					'type'        => $row['doc_type'],
					'document'    => $row['doc_number'],
					'date'        => $row['doc_date'],
					'wc_total'    => $row['wc_total'],
					'xero_number' => $row['xero_number'],
					'xero_total'  => $row['xero_total'],
					'status'      => $row['status'],
					'reason'      => $row['reason'],
					'wc_change'   => $row['wc_change'],
				);
			}
			if ( count( $page ) < self::PAGE ) {
				break;
			}
		}
		return array( 0, array(), $rows );
	}

	/**
	 * The preview command.
	 *
	 * @param string $order_id Order id as typed.
	 * @return array{0:int,1:string[],2:array<int, array<string, mixed>>}
	 */
	public static function preview_result( string $order_id ): array {
		$stop = self::tables_stop();
		if ( $stop ) {
			return $stop;
		}
		$order = ctype_digit( $order_id ) ? wc_get_order( (int) $order_id ) : false;
		if ( ! $order instanceof \WC_Order ) {
			return array( 2, array( "No order {$order_id}." ), array() );
		}
		$p     = Preview::for_order( $order );
		$e     = $p['entry'];
		$lines = array(
			"Type: {$e['type']}",
			"Status: {$e['status']}",
			"Contact: {$e['contact']}",
			"Date: {$e['date']}",
			"Reference: {$e['reference']}",
			"Currency: {$e['currency']}",
		);
		foreach ( $e['lines'] as $line ) {
			$lines[] = sprintf( '%s | qty %s | unit %s | account %s | tax rate %s | tax %s', $line['description'], $line['quantity'], $line['unit_amount'], $line['account'], $line['tax_rate_name'], $line['tax_amount'] );
		}
		$lines[] = "Entry total: {$e['total']}; order total: {$p['order_total']}";
		$lines[] = $p['eligibility']['text'];
		return array( 0, $lines, array() );
	}

	/**
	 * The run command.
	 *
	 * @param array<string, string> $assoc Options.
	 * @return array{0:int,1:string[],2:array<int, array<string, mixed>>}
	 */
	public static function run_result( array $assoc ): array {
		$stop = self::tables_stop();
		if ( $stop ) {
			return $stop;
		}
		$limit = (string) ( $assoc['limit'] ?? '20' );
		if ( ! ctype_digit( $limit ) || (int) $limit < 1 || (int) $limit > 20 ) {
			return array( 2, array( '--limit must be a number from 1 to 20.' ), array() );
		}
		$tenant = OAuth::tenant();
		$state  = Settings::state();
		$refuse = null;
		if ( ! $tenant ) {
			$refuse = 'Not connected';
		} elseif ( ! empty( $state['connection_error'] ) ) {
			$refuse = Status::header()['text'];
		} elseif ( get_option( 'siteurl' ) !== ( $state['siteurl'] ?? get_option( 'siteurl' ) ) ) {
			$refuse = "This site's address changed since it connected to Xero.";
		} elseif ( ! Settings::sync_on() ) {
			$refuse = 'Syncing is off.';
		} elseif ( ! Mapping::confirmed() ) {
			$refuse = "The mapping isn't confirmed. Preview and confirm on the Mapping and preview tab.";
		}
		if ( null !== $refuse ) {
			return array( 1, array( $refuse ), array() );
		}
		$tenant_id = $tenant['id'];
		$before    = self::sent_failed( $tenant_id );
		$result    = SyncJob::batch( (int) $limit );
		if ( 'locked' === $result['stopped'] ) {
			return array( 1, array( 'A run is already in progress.' ), array() );
		}
		$after = self::sent_failed( $tenant_id );
		$lines = array( sprintf( 'Sent %d, failed %d, waiting %d.', max( 0, $after[0] - $before[0] ), max( 0, $after[1] - $before[1] ), Ledger::count_status( $tenant_id, 'waiting' ) ) );
		$until = Settings::state()['pause_until'] ?? null;
		if ( $until && (int) strtotime( $until . ' UTC' ) > Clock::now() ) {
			$lines[] = "Paused until {$until} UTC.";
		} elseif ( 'no_answer' === $result['stopped'] ) {
			$lines[] = "Xero didn't answer three times; stopped.";
		} elseif ( Ledger::at_cap() ) {
			$lines[] = Status::header()['text'];
		}
		return array( 0, $lines, array() );
	}

	/**
	 * Records sent and failed.
	 *
	 * @param string $tenant_id Tenant.
	 * @return array{0:int,1:int}
	 */
	private static function sent_failed( string $tenant_id ): array {
		$sent = 0;
		foreach ( self::SENT as $status ) {
			$sent += Ledger::count_status( $tenant_id, $status );
		}
		return array( $sent, Ledger::count_status( $tenant_id, 'failed' ) );
	}

	/**
	 * The retry command.
	 *
	 * @param string $record_id Record id as typed.
	 * @return array{0:int,1:string[],2:array<int, array<string, mixed>>}
	 */
	public static function retry_result( string $record_id ): array {
		$stop = self::tables_stop();
		if ( $stop ) {
			return $stop;
		}
		$row = ctype_digit( $record_id ) ? Ledger::get( (int) $record_id ) : null;
		if ( ! $row ) {
			return array( 2, array( "No record {$record_id}." ), array() );
		}
		$tenant = OAuth::tenant();
		if ( ! $tenant || $tenant['id'] !== $row['tenant_id'] ) {
			return array( 2, array( "Record {$record_id} belongs to another organisation and is read-only." ), array() );
		}
		if ( 'failed' !== $row['status'] ) {
			return array( 2, array( "Record {$record_id} is {$row['status']}; only failed records can be retried." ), array() );
		}
		$done = OwnerActions::act( (int) $row['id'], (int) $row['version'], 'retry', 0 );
		if ( true !== $done ) {
			return array( 1, array( 'This record changed; run the command again.' ), array() );
		}
		return array( 0, array( sprintf( 'Record %s will be sent again (attempt %d).', $record_id, (int) $row['attempt'] + 1 ) ), array() );
	}
}

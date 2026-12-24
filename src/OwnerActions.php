<?php
/**
 * The owner's row actions on the Reconciliation tab (SPEC F5): Retry, Look again, Send anyway, Mark handled, Mark resolved.
 *
 * @package Performant\AccountingSync
 */

declare( strict_types=1 );

namespace Performant\AccountingSync;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Jobs\SyncAnswer;
use Performant\AccountingSync\Jobs\SyncJob;
use Performant\AccountingSync\Xero\Lookup;
use Performant\AccountingSync\Xero\OAuth;
use WP_Error;

/**
 * Checks the status, then changes the record through Ledger's compare-and-set write.
 */
final class OwnerActions {

	/**
	 * The statuses each owner action may start from (SPEC F5 row actions).
	 */
	private const STATUSES = array(
		'retry'        => array( 'failed' ),
		'look-again'   => array( 'needs_check' ),
		'send-anyway'  => array( 'needs_check' ),
		'handled'      => array( 'failed', 'needs_manual', 'needs_check', 'needs_mapping', 'waiting_order' ),
		'resolve'      => array( 'created_mismatch', 'created', 'found_existing' ),
		'create-again' => array( 'created_mismatch', 'created', 'found_existing' ),
	);

	/**
	 * An owner action on one record: the status checks, then a compare-and-set from the version the page showed.
	 *
	 * @param int    $id      Record id.
	 * @param int    $version The version the page showed.
	 * @param string $action  retry|look-again|send-anyway|handled|resolve|create-again.
	 * @param int    $user_id The user.
	 * @return true|WP_Error Codes: perfacct_not_found, perfacct_wrong_status, perfacct_read_only, perfacct_changed, perfacct_not_connected, perfacct_unanswered.
	 */
	public static function act( int $id, int $version, string $action, int $user_id ) {
		$row = Ledger::get( $id );
		if ( ! $row || ! isset( self::STATUSES[ $action ] ) ) {
			return self::refusal( 'perfacct_not_found', 'No record with that ID.', 404 );
		}
		$allowed = in_array( $row['status'], self::STATUSES[ $action ], true )
			&& ( 'create-again' !== $action || in_array( $row['xero_status'] ?? '', array( 'DELETED', 'VOIDED' ), true ) )
			&& ( 'resolve' !== $action || ( empty( $row['resolved_at'] ) && ( 'created_mismatch' === $row['status'] || 'none' !== $row['wc_change'] ) ) );
		if ( ! $allowed ) {
			return self::refusal( 'perfacct_wrong_status', "This action isn't available for this record.", 409 );
		}
		$tenant = OAuth::tenant();
		$own    = null !== $tenant && $tenant['id'] === $row['tenant_id'];
		if ( ! $own && ! ( 'handled' === $action && 'needs_check' === $row['status'] ) ) {
			return self::refusal( 'perfacct_read_only', 'This record belongs to another Xero organisation.', 409 );
		}
		if ( (int) $row['version'] !== $version ) {
			return self::refusal( 'perfacct_changed', 'This record changed; reload the page.', 409 );
		}
		if ( 'look-again' === $action ) {
			return self::look_again( $row );
		}
		$won = Ledger::write( $id, $version, self::action_changes( $action, $user_id, (int) $row['attempt'] ) );
		if ( ! $won ) {
			return self::refusal( 'perfacct_changed', 'This record changed; reload the page.', 409 );
		}
		if ( in_array( $action, array( 'retry', 'send-anyway', 'create-again' ), true ) ) {
			SyncJob::kick();
		}
		return true;
	}

	/**
	 * The columns an action writes (not Look again).
	 *
	 * @param string $action  Action.
	 * @param int    $user_id The user.
	 * @param int    $attempt The record's attempt now.
	 * @return array<string, mixed>
	 */
	private static function action_changes( string $action, int $user_id, int $attempt ): array {
		switch ( $action ) {
			case 'retry':
				return array(
					'status'        => 'waiting',
					'attempt'       => $attempt + 1,
					'message'       => null,
					'contact_fails' => 0,
				);
			case 'send-anyway':
				return array(
					'status'        => 'waiting',
					'attempt'       => $attempt + 1,
					'lookup_first'  => 0,
					'label_checked' => 1,
					'lookup_fails'  => 0,
					'message'       => null,
				);
			case 'create-again':
				return array(
					'status'        => 'waiting',
					'attempt'       => $attempt + 1,
					'lookup_first'  => 0,
					'label_checked' => 1,
					'lookup_fails'  => 0,
					'message'       => null,
					'xero_id'       => null,
					'xero_number'   => null,
					'xero_total'    => null,
					'xero_status'   => null,
				);
			case 'handled':
				return array(
					'status'     => 'handled',
					'handled_by' => $user_id,
				);
			default:
				return array(
					'resolved_at' => Clock::mysql(),
					'resolved_by' => $user_id,
				);
		}
	}

	/**
	 * Look again on a `needs_check` record: one lookup by the exact reference, then by label when F4 step 2 would.
	 *
	 * @param array<string, mixed> $row The record.
	 * @return true|WP_Error
	 */
	private static function look_again( array $row ) {
		$client = OAuth::client();
		if ( ! $client ) {
			return self::refusal( 'perfacct_not_connected', 'Connect to Xero first.', 409 );
		}
		$version = (int) $row['version'];
		$found   = Lookup::exact( $client, $row );
		$by      = 'exact';
		if ( 'none' === $found['kind'] && self::label_lookup_due( $row ) ) {
			$found = Lookup::by_label( $client, $row );
			$by    = 'label';
		}
		switch ( $found['kind'] ) {
			case 'match':
				SyncAnswer::store_entry( $row, $version, $found['entry'], 'exact' === $by ? 'created' : 'found_existing' );
				break;
			case 'several':
			case 'untrusted':
				SyncAnswer::needs_check( $row, $version, $found );
				break;
			case 'none':
				$changes = array(
					'status'       => 'waiting',
					'lookup_first' => 0,
					'lookup_fails' => 0,
					'message'      => null,
				);
				if ( 'label' === $by ) {
					$changes['label_checked'] = 1;
				}
				Ledger::write( (int) $row['id'], $version, $changes );
				SyncJob::kick();
				break;
			default:
				return self::refusal( 'perfacct_unanswered', "Couldn't read from Xero; try again.", 200 );
		}
		$after = Ledger::get( (int) $row['id'] );
		return $after && (int) $after['version'] > $version ? true : self::refusal( 'perfacct_changed', 'This record changed; reload the page.', 409 );
	}

	/**
	 * Would the batch look this record up by its label too (F4 step 2)?
	 *
	 * @param array<string, mixed> $row The record.
	 */
	private static function label_lookup_due( array $row ): bool {
		if ( 1 === (int) $row['lookup_first'] ) {
			return true;
		}
		$order     = wc_get_order( (int) $row['order_id'] );
		$installed = (string) get_option( 'perfacct_installed_at', '' );
		$created   = $order instanceof \WC_Order ? $order->get_date_created() : null;
		return 1 === (int) $row['attempt'] && '' !== $installed && null !== $created && $created->getTimestamp() < SyncJob::time_of( $installed );
	}

	/**
	 * A refusal in CORE C4's shape.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 */
	private static function refusal( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}

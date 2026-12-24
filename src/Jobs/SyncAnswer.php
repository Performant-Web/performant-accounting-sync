<?php
/**
 * What the answers to a batch's calls do to the records (SPEC F4 steps 3 to 5).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Jobs;

use Performant\AccountingSync\Builder\Money;
use Performant\AccountingSync\Contacts;
use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Eligibility;
use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Xero\Client;
use Performant\AccountingSync\Xero\Lookup;

/**
 * Part of the Jobs component (SPEC §9).
 *
 * @internal
 */
final class SyncAnswer {

	private const MAX_CONTACT = 3;
	private const MAX_SILENT  = 3;
	private const MAX_LOOKUP  = 3;

	/**
	 * Store the create's answer with one compare-and-set.
	 *
	 * @param array<string, mixed> $result     The client's result.
	 * @param array<string, mixed> $row        The record.
	 * @param int                  $version    Version after `sending`.
	 * @param string               $contact_id Xero contact id.
	 * @return string|null Why the batch must stop, or null.
	 */
	public static function answered( array $result, array $row, int $version, string $contact_id ): ?string {
		$id   = (int) $row['id'];
		$kind = (string) $result['kind'];
		if ( 'no_answer' === $kind ) {
			$silent = (int) ( Settings::state()['no_answers'] ?? 0 ) + 1;
			Settings::update_state( array( 'no_answers' => $silent ) );
			return $silent >= self::MAX_SILENT ? 'no_answer' : null;
		}
		Settings::update_state( array( 'no_answers' => 0 ) );
		if ( 'ok' === $kind ) {
			self::store_created( $result, $row, $version, $contact_id );
			return null;
		}
		if ( 'invalid' === $kind ) {
			self::store_invalid( $result, $row, $version, $contact_id );
			return null;
		}
		Ledger::write( $id, $version, array( 'status' => 'waiting' ) );
		return self::halt( $result );
	}

	/**
	 * An ok answer: the invoice or credit note becomes the record's entry.
	 *
	 * @param array<string, mixed> $result     The client's result.
	 * @param array<string, mixed> $row        The record.
	 * @param int                  $version    Version after `sending`.
	 * @param string               $contact_id Xero contact id.
	 */
	private static function store_created( array $result, array $row, int $version, string $contact_id ): void {
		$refund = 'refund' === $row['doc_type'];
		$sent   = (array) ( $result['data'][ $refund ? 'CreditNotes' : 'Invoices' ][0] ?? array() );
		$entry  = array(
			'id'         => (string) ( $sent[ $refund ? 'CreditNoteID' : 'InvoiceID' ] ?? '' ),
			'number'     => (string) ( $sent[ $refund ? 'CreditNoteNumber' : 'InvoiceNumber' ] ?? '' ),
			'total'      => (string) ( $sent['Total'] ?? '0' ),
			'status'     => (string) ( $sent['Status'] ?? '' ),
			'contact_id' => $contact_id,
		);
		self::store_entry( $row, $version, $entry, 'created' );
	}

	/**
	 * Store an entry Xero has: `created` (or `found_existing`), or `created_mismatch` when the totals differ.
	 * `wc_change` comes from the order now.
	 *
	 * @param array<string, mixed> $row     The record.
	 * @param int                  $version Version to write from.
	 * @param array<string, mixed> $entry   id, number, total, status, contact_id.
	 * @param string               $ok      Status when the totals agree.
	 */
	public static function store_entry( array $row, int $version, array $entry, string $ok ): void {
		$refund = 'refund' === $row['doc_type'];
		$order  = wc_get_order( (int) $row['doc_id'] );
		$total  = Money::format( Money::parse( $entry['total'] ), 4 );
		$amount = $refund ? ( $order instanceof \WC_Order_Refund ? $order->get_amount() : '0' ) : ( $order instanceof \WC_Order ? $order->get_total() : '0' );
		$expect = $order ? Money::divide( Money::parse( $amount ), 100, 1 ) * 100 : 0;
		$same   = Money::parse( $total ) === $expect;
		$won    = Ledger::write(
			(int) $row['id'],
			$version,
			array(
				'status'          => $same ? $ok : 'created_mismatch',
				'xero_id'         => (string) $entry['id'],
				'xero_number'     => (string) $entry['number'],
				'xero_total'      => $total,
				'xero_status'     => (string) $entry['status'],
				'xero_contact_id' => (string) $entry['contact_id'],
				'wc_change'       => $refund ? Ledger::refund_change_for( $order instanceof \WC_Order_Refund ? $order : false, $total ) : Ledger::change_for( $order instanceof \WC_Order ? $order : false, $total ),
			)
		);
		if ( $won && 'created' === $ok ) {
			/**
			 * Fires when Xero has created the entry.
			 *
			 * @param int    $record_id The record.
			 * @param string $xero_id   Xero's invoice id.
			 */
			do_action( 'perfacct_entry_created', (int) $row['id'], (string) $entry['id'] );
		}
	}

	/**
	 * A 400: failed, with Xero's text cleaned; forget the contact when the text names it.
	 *
	 * @param array<string, mixed> $result     The client's result.
	 * @param array<string, mixed> $row        The record.
	 * @param int                  $version    Version after `sending`.
	 * @param string               $contact_id Xero contact id.
	 */
	private static function store_invalid( array $result, array $row, int $version, string $contact_id ): void {
		$name    = (string) Settings::get()['shared_contact_name'];
		$raw     = implode( ' ', array_slice( (array) $result['messages'], 0, 3 ) );
		$message = Ledger::redact( $raw, $name );
		if ( ! Ledger::write(
			(int) $row['id'],
			$version,
			array(
				'status'  => 'failed',
				'message' => $message,
			)
		) ) {
			return;
		}
		if ( '' !== $name && str_contains( $raw, $name ) ) {
			Contacts::forget( (string) $row['tenant_id'], $contact_id );
		}
		/**
		 * Fires when Xero refused an entry.
		 *
		 * @param int    $record_id The record.
		 * @param string $message   Xero's text, cleaned.
		 */
		do_action( 'perfacct_send_failed', (int) $row['id'], $message );
	}

	/**
	 * What a contact answer other than ok does.
	 *
	 * @param array<string, mixed> $contact The contact result.
	 * @param array<string, mixed> $row     The record.
	 * @return string|null Why the batch must stop, or null.
	 */
	public static function contact_not_ok( array $contact, array $row ): ?string {
		$id      = (int) $row['id'];
		$version = (int) $row['version'];
		if ( 'failed' === $contact['kind'] ) {
			Ledger::write(
				$id,
				$version,
				array(
					'status'  => 'failed',
					'message' => (string) $contact['message'],
				)
			);
			return null;
		}
		if ( 'no_answer' === $contact['kind'] ) {
			$fails = (int) $row['contact_fails'] + 1;
			$gone  = $fails >= self::MAX_CONTACT;
			Ledger::write(
				$id,
				$version,
				array(
					'contact_fails' => $fails,
					'status'        => $gone ? 'failed' : 'waiting',
					'message'       => $gone ? "Couldn't confirm the contact in Xero" : 'Contact not confirmed in Xero',
				)
			);
			return null;
		}
		return self::halt( $contact );
	}

	/**
	 * A lookup-first call without a definite answer: wait, and give up to `needs_check` at the third.
	 *
	 * @param array<string, mixed> $row     The record.
	 * @param int                  $version Version read.
	 */
	public static function lookup_unanswered( array $row, int $version ): void {
		$fails = (int) $row['lookup_fails'] + 1;
		if ( $fails >= self::MAX_LOOKUP ) {
			self::needs_check( $row, $version, array( 'kind' => 'no_answer' ) );
			return;
		}
		Ledger::write(
			(int) $row['id'],
			$version,
			array(
				'lookup_fails' => $fails,
				'message'      => 'Check in Xero pending',
			)
		);
	}

	/**
	 * Park a record as `needs_check` with the text for the lookup's answer.
	 *
	 * @param array<string, mixed> $row     The record.
	 * @param int                  $version Version read.
	 * @param array<string, mixed> $found   The lookup.
	 */
	public static function needs_check( array $row, int $version, array $found ): void {
		$several = in_array( $found['kind'], array( 'several', 'untrusted' ), true );
		$message = $several
			? sprintf( 'Xero has %d entries starting with %s; check them', (int) $found['count'], Lookup::label( $row ) )
			: sprintf( "Couldn't check Xero for %s", (string) $row['reference'] );
		Ledger::write(
			(int) $row['id'],
			$version,
			array(
				'status'  => 'needs_check',
				'message' => $message,
			)
		);
	}

	/**
	 * A batch-level answer: unauthorized, forbidden or rate limited.
	 *
	 * @param array<string, mixed> $result The client's result.
	 * @return string Why the batch stops.
	 */
	public static function halt( array $result ): string {
		if ( 'rate_limited' !== $result['kind'] ) {
			return 'connection';
		}
		$day = 'day' === $result['limit'];
		SyncPause::pause_until( $day ? SyncPause::next_reset() : Clock::now() + (int) $result['retry_after'], $day ? 'day' : '' );
		return $day ? 'day_limit' : 'rate_limited';
	}

	/**
	 * The columns an eligibility answer changes.
	 *
	 * @param array<string, mixed> $answer Eligibility::order() or Eligibility::refund().
	 * @return array<string, mixed>
	 */
	public static function eligibility_changes( array $answer ): array {
		return array(
			'status'     => $answer['status'],
			'reason'     => $answer['reason'],
			'wc_total'   => $answer['wc_total'],
			'doc_number' => $answer['doc_number'],
			'currency'   => $answer['currency'],
		);
	}
}

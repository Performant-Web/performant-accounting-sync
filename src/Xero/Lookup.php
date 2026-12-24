<?php
/**
 * Looks an order's entry up in Xero by its exact reference or by its label (SPEC F4 steps 1 and 2, §15 items 8 and 9).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Xero;

use Performant\AccountingSync\Ledger;

/**
 * Recovery, lookup first and Look again use the same rules; every call goes through Client.
 * The `where` syntax is Xero's: `Reference=="<text>"` and `Reference.StartsWith("<text>")`.
 */
final class Lookup {

	/**
	 * The entry with the record's exact reference.
	 *
	 * @param Client               $client Client.
	 * @param array<string, mixed> $record The ledger row.
	 * @return array<string, mixed> kind, entry?, count?
	 */
	public static function exact( Client $client, array $record ): array {
		$where = 'Reference=="' . self::quote( (string) $record['reference'] ) . '"';
		return self::run( $client, $record, $where );
	}

	/**
	 * Entries whose reference starts with the record's label and a space.
	 *
	 * @param Client               $client Client.
	 * @param array<string, mixed> $record The ledger row.
	 * @return array<string, mixed> kind, entry?, count?
	 */
	public static function by_label( Client $client, array $record ): array {
		$where = 'Reference.StartsWith("' . self::quote( self::label( $record ) . ' ' ) . '")';
		return self::run( $client, $record, $where );
	}

	/**
	 * The label: the stored reference before its ` [`.
	 *
	 * @param array<string, mixed> $record The ledger row.
	 */
	public static function label( array $record ): string {
		$reference = (string) $record['reference'];
		$at        = strrpos( $reference, ' [' );
		return false === $at ? $reference : substr( $reference, 0, $at );
	}

	/**
	 * One lookup, classified.
	 *
	 * @param Client               $client Client.
	 * @param array<string, mixed> $record The ledger row.
	 * @param string               $where  Xero's where filter.
	 * @return array<string, mixed>
	 */
	private static function run( Client $client, array $record, string $where ): array {
		$refund = 'refund' === $record['doc_type'];
		$list   = $refund ? 'CreditNotes' : 'Invoices';
		$result = $client->get( '/api.xro/2.0/' . $list, array( 'where' => $where ), array( 'record' => (int) $record['id'] ) );
		if ( 'ok' !== $result['kind'] ) {
			return $result;
		}
		$live = array();
		foreach ( (array) ( $result['data'][ $list ] ?? array() ) as $invoice ) {
			if ( is_array( $invoice ) && ! in_array( $invoice['Status'] ?? '', array( 'DELETED', 'VOIDED' ), true ) && ! self::of_another( $invoice, $record ) ) {
				$live[] = $invoice;
			}
		}
		return self::classify( $live, $record );
	}

	/**
	 * Trusted-match rule.
	 *
	 * @param array<int, array<string, mixed>> $live   Entries not deleted, voided or another document's.
	 * @param array<string, mixed>             $record The ledger row.
	 * @return array<string, mixed>
	 */
	private static function classify( array $live, array $record ): array {
		$suffix  = ( 'refund' === $record['doc_type'] ? '-r' : '-o' ) . (int) $record['doc_id'] . ']';
		$trusted = array_values( array_filter( $live, static fn( $i ) => str_ends_with( (string) ( $i['Reference'] ?? '' ), $suffix ) ) );
		if ( ! $live ) {
			return array( 'kind' => 'none' );
		}
		if ( 1 === count( $live ) && 1 === count( $trusted ) ) {
			return array(
				'kind'  => 'match',
				'entry' => self::entry( $trusted[0] ),
				'count' => 1,
			);
		}
		return array(
			'kind'  => count( $trusted ) > 1 ? 'several' : 'untrusted',
			'count' => count( $live ),
		);
	}

	/**
	 * Does the entry's reference end with the suffix of another document we know?
	 *
	 * @param array<string, mixed> $invoice Xero's entry.
	 * @param array<string, mixed> $record  The ledger row.
	 */
	private static function of_another( array $invoice, array $record ): bool {
		if ( ! preg_match( '/-(o|r)(\d+)\]$/', (string) ( $invoice['Reference'] ?? '' ), $m ) ) {
			return false;
		}
		$type = 'o' === $m[1] ? 'order' : 'refund';
		$id   = (int) $m[2];
		if ( $type === $record['doc_type'] && $id === (int) $record['doc_id'] ) {
			return false;
		}
		return 'refund' === $type || null !== Ledger::find( (string) $record['tenant_id'], 'order', $id );
	}

	/**
	 * The fields we keep of an entry.
	 *
	 * @param array<string, mixed> $invoice Xero's entry.
	 * @return array<string, string>
	 */
	private static function entry( array $invoice ): array {
		return array(
			'id'         => (string) ( $invoice['InvoiceID'] ?? $invoice['CreditNoteID'] ?? '' ),
			'number'     => (string) ( $invoice['InvoiceNumber'] ?? $invoice['CreditNoteNumber'] ?? '' ),
			'total'      => (string) ( $invoice['Total'] ?? '0' ),
			'status'     => (string) ( $invoice['Status'] ?? '' ),
			'contact_id' => (string) ( $invoice['Contact']['ContactID'] ?? '' ),
		);
	}

	/**
	 * Escape a string for a Xero where filter.
	 *
	 * @param string $text Text.
	 */
	private static function quote( string $text ): string {
		return str_replace( array( '\\', '"' ), array( '\\\\', '\\"' ), $text );
	}
}

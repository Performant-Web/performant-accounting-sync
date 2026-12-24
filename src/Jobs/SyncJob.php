<?php
/**
 * Sends waiting orders and refunds to Xero as draft invoices and credit notes (SPEC F4 steps 3 to 5).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Jobs;

use Performant\AccountingSync\Builder\CreditNoteBuilder;
use Performant\AccountingSync\Builder\InvoiceBuilder;
use Performant\AccountingSync\Builder\Money;
use Performant\AccountingSync\Contacts;
use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Core\Events;
use Performant\AccountingSync\Core\Lock;
use Performant\AccountingSync\Eligibility;
use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Mapping;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Xero\Client;
use Performant\AccountingSync\Xero\Lists;
use Performant\AccountingSync\Xero\Lookup;
use Performant\AccountingSync\Xero\OAuth;

/**
 * One batch of at most 20 calls, one at a time, under the lock. Every status change is a compare-and-set
 * through Ledger. Steps 1 and 2 (recovery, lookup first) run before step 3.
 */
final class SyncJob {

	public const SECS      = 20;
	private const LOCK_TTL = 600;
	private const SAFETY   = 660;

	/**
	 * The perfacct_sync action.
	 */
	public static function run(): void {
		self::batch();
	}

	/**
	 * Start a run 60 seconds from now unless one is pending (F4 Scheduling). Harmless when sending is
	 * not allowed: the run makes no call.
	 */
	public static function kick(): void {
		Runner::schedule( Runner::SYNC_HOOK, 60 );
	}

	/**
	 * Is sending allowed now (SPEC §8 Words)?
	 */
	public static function allowed(): bool {
		$tenant = OAuth::tenant();
		if ( ! $tenant || ! OAuth::is_connected() ) {
			return false;
		}
		$state = Settings::state();
		return Lists::ready( $tenant['id'] )
			&& Settings::sync_on()
			&& Mapping::confirmed()
			&& ! self::paused( $state )
			&& empty( $state['connection_error'] )
			&& get_option( 'siteurl' ) === ( $state['siteurl'] ?? null )
			&& empty( $state['secrets_unreadable'] )
			&& ! Ledger::at_cap();
	}

	/**
	 * One batch.
	 *
	 * @param int $limit Most calls to make.
	 * @return array{calls:int,stopped:?string}
	 */
	public static function batch( int $limit = 20 ): array {
		$tenant = OAuth::tenant();
		$client = OAuth::client();
		if ( ! $tenant || ! $client ) {
			return self::outcome( 0, 'not_allowed' );
		}
		$state = Settings::state();
		if ( isset( $state['siteurl'] ) && get_option( 'siteurl' ) !== $state['siteurl'] ) {
			SyncPause::address_changed( $state );
			return self::outcome( 0, 'site_address' );
		}
		if ( self::paused( $state ) ) {
			return self::outcome( 0, 'not_allowed' );
		}
		SyncPause::clear_pause( $state );
		if ( ! self::allowed() ) {
			return self::outcome( 0, 'not_allowed' );
		}
		if ( ! Lock::acquire( 'sync', self::LOCK_TTL ) ) {
			Runner::schedule( Runner::SYNC_HOOK, 60 );
			return self::outcome( 0, 'locked' );
		}
		try {
			as_schedule_single_action( Clock::now() + self::SAFETY, Runner::SYNC_HOOK, array(), Runner::GROUP );
			$result = self::send_all( $client, $tenant['id'], $limit );
			self::schedule_next( $tenant['id'] );
			Settings::update_state(
				array(
					'last_run'    => Clock::mysql(),
					'last_result' => null === $result['stopped'] ? 'done' : 'stopped',
				)
			);
			return $result;
		} finally {
			Lock::release( 'sync' );
		}
	}

	/**
	 * The records of the batch, one at a time.
	 *
	 * @param Client $client Client.
	 * @param string $tenant Organisation id.
	 * @param int    $limit  Most calls.
	 * @return array{calls:int,stopped:?string}
	 */
	private static function send_all( Client $client, string $tenant, int $limit ): array {
		$started = Clock::now();
		$calls   = 0;
		$last    = 0;
		$stopped = SyncRecovery::recover( $client, $tenant, $limit, $started, $calls, $last );
		if ( null !== $stopped ) {
			return self::outcome( $calls, $stopped );
		}
		foreach ( Ledger::waiting( $tenant, $limit ) as $row ) {
			if ( $calls >= $limit || Runner::out_of_time( $started, self::SECS ) ) {
				break;
			}
			if ( SyncPause::day_spent() ) {
				return self::outcome( $calls, 'day_limit' );
			}
			$stopped = self::send_one( $client, $tenant, $row, $calls, $last );
			if ( null !== $stopped ) {
				return self::outcome( $calls, $stopped );
			}
		}
		return self::outcome( $calls, null );
	}

	/**
	 * One record: eligibility, contact, `sending`, the create, the answer.
	 *
	 * @param Client               $client Client.
	 * @param string               $tenant Organisation id.
	 * @param array<string, mixed> $row    The waiting record.
	 * @param int                  $calls  Calls made so far (updated).
	 * @param int                  $last   Time of the last call (updated).
	 * @return string|null Why the batch must stop, or null.
	 */
	private static function send_one( Client $client, string $tenant, array $row, int &$calls, int &$last ): ?string {
		$id      = (int) $row['id'];
		$version = (int) $row['version'];
		$order   = self::document( $row );
		$answer  = self::eligibility( $row, $tenant );
		if ( 'waiting' !== $answer['status'] || ! $order ) {
			Ledger::write( $id, $version, SyncAnswer::eligibility_changes( $answer ) );
			return null;
		}
		$first = SyncRecovery::lookup_first( $client, $row, $order, $calls, $last );
		if ( ! $first['go'] ) {
			return $first['stop'];
		}
		$row     = $first['row'];
		$version = (int) $row['version'];
		$contact = 'refund' === $row['doc_type'] ? self::order_contact( $row ) : self::contact( $client, $tenant, $order, $calls, $last );
		if ( 'ok' !== $contact['kind'] ) {
			return SyncAnswer::contact_not_ok( $contact, $row );
		}
		$contact_id = (string) $contact['contact_id'];
		$sending    = array(
			'status'          => 'sending',
			'sent_at'         => Clock::mysql(),
			'xero_contact_id' => $contact_id,
			'lookup_fails'    => 0,
			'contact_fails'   => 0,
		);
		if ( ! Ledger::write( $id, $version, $sending ) ) {
			return null;
		}
		return self::post( $client, $tenant, $order, $row, $version + 1, $contact_id, $calls, $last );
	}

	/**
	 * The record's WooCommerce document: its order or its refund.
	 *
	 * @param array<string, mixed> $row The record.
	 * @return \WC_Abstract_Order|null
	 */
	public static function document( array $row ): ?\WC_Abstract_Order {
		$doc = wc_get_order( (int) $row['doc_id'] );
		return ( 'refund' === $row['doc_type'] ? $doc instanceof \WC_Order_Refund : $doc instanceof \WC_Order ) ? $doc : null;
	}

	/**
	 * The record's eligibility answer just before a send.
	 *
	 * @param array<string, mixed> $row    The record.
	 * @param string               $tenant Organisation id.
	 * @return array<string, mixed>
	 */
	public static function eligibility( array $row, string $tenant ): array {
		return 'refund' === $row['doc_type'] ? Eligibility::refund( (int) $row['doc_id'], $tenant ) : Eligibility::order( (int) $row['doc_id'] );
	}

	/**
	 * A refund's contact: the one stored on its order's record, no call (F6).
	 *
	 * @param array<string, mixed> $row The refund's record.
	 * @return array<string, mixed>
	 */
	private static function order_contact( array $row ): array {
		$order = Ledger::find( (string) $row['tenant_id'], 'order', (int) $row['order_id'] );
		if ( ! $order || '' === (string) $order['xero_contact_id'] ) {
			return array(
				'kind'    => 'failed',
				'message' => "Its order's Xero contact is not recorded. Press Look again on the order, then Retry.",
			);
		}
		return array(
			'kind'       => 'ok',
			'contact_id' => (string) $order['xero_contact_id'],
		);
	}

	/**
	 * The order's contact: from the map with no call, else one paced, counted call.
	 *
	 * @param Client             $client Client.
	 * @param string             $tenant Organisation id.
	 * @param \WC_Abstract_Order $order  The order.
	 * @param int                $calls  Calls made so far (updated).
	 * @param int                $last   Time of the last call (updated).
	 * @return array<string, mixed>
	 */
	private static function contact( Client $client, string $tenant, \WC_Abstract_Order $order, int &$calls, int &$last ): array {
		$per_customer = $order instanceof \WC_Order && Contacts::per_customer();
		$mapped       = $per_customer ? Contacts::customer_mapped( $tenant, $order ) : Contacts::shared_mapped( $tenant );
		if ( '' !== $mapped ) {
			return array(
				'kind'       => 'ok',
				'contact_id' => $mapped,
			);
		}
		self::pace( $last );
		++$calls;
		return $per_customer ? Contacts::resolve_customer( $client, $tenant, $order ) : Contacts::resolve_shared( $client, $tenant );
	}

	/**
	 * Step 5: the create, with the record's key, and its answer.
	 *
	 * @param Client               $client     Client.
	 * @param string               $tenant     Organisation id.
	 * @param \WC_Abstract_Order   $order      The order or refund.
	 * @param array<string, mixed> $row        The record.
	 * @param int                  $version    Version after `sending`.
	 * @param string               $contact_id Xero contact id.
	 * @param int                  $calls      Calls made so far (updated).
	 * @param int                  $last       Time of the last call (updated).
	 * @return string|null Why the batch must stop, or null.
	 */
	public static function post( Client $client, string $tenant, \WC_Abstract_Order $order, array $row, int $version, string $contact_id, int &$calls, int &$last ): ?string {
		$id = (int) $row['id'];
		self::pace( $last );
		++$calls;
		$refund          = $order instanceof \WC_Order_Refund;
		$body            = self::body_for( $order );
		$body['Contact'] = array( 'ContactID' => $contact_id );
		$key             = sprintf( 'perfacct-%s-%s-%s-%d-%d', (string) get_option( 'perfacct_site_key', '' ), substr( $tenant, 0, 8 ), $refund ? 'r' : 'o', (int) $row['doc_id'], (int) $row['attempt'] );
		$result          = $client->post(
			$refund ? '/api.xro/2.0/CreditNotes' : '/api.xro/2.0/Invoices',
			$body,
			InvoiceBuilder::QUERY,
			array(
				'idempotency_key' => $key,
				'record'          => $id,
			)
		);
		return SyncAnswer::answered( $result, $row, $version, $contact_id );
	}

	/**
	 * The create body for the document: a credit note for a refund, an invoice for an order.
	 *
	 * @param \WC_Abstract_Order $doc The order or refund.
	 * @return array<string, mixed>
	 */
	private static function body_for( \WC_Abstract_Order $doc ): array {
		if ( $doc instanceof \WC_Order_Refund ) {
			return CreditNoteBuilder::build( $doc )['body'];
		}
		return $doc instanceof \WC_Order ? InvoiceBuilder::build( $doc )['body'] : array();
	}

	/**
	 * Keep calls at least one second apart.
	 *
	 * @param int $last Time of the last call (updated).
	 */
	public static function pace( int &$last ): void {
		if ( 0 !== $last && Clock::now() - $last < 1 ) {
			Clock::sleep( 1000000 );
		}
		$last = Clock::now();
	}

	/**
	 * Replace the safety run with the next one (F4 Scheduling).
	 *
	 * @param string $tenant Organisation id.
	 */
	private static function schedule_next( string $tenant ): void {
		as_unschedule_all_actions( Runner::SYNC_HOOK, array(), Runner::GROUP );
		$state = Settings::state();
		$at    = null;
		if ( self::paused( $state ) ) {
			$at = self::time_of( (string) $state['pause_until'] );
		} elseif ( Ledger::count_status( $tenant, 'waiting' ) > 0 ) {
			$at = Clock::now() + 60;
		} elseif ( null !== Ledger::oldest_sending( $tenant ) ) {
			$at = self::time_of( (string) Ledger::oldest_sending( $tenant ) ) + self::LOCK_TTL + 1;
		}
		if ( null !== $at ) {
			as_schedule_single_action( $at, Runner::SYNC_HOOK, array(), Runner::GROUP );
		}
	}

	/**
	 * Is a pause still running?
	 *
	 * @param array<string, mixed> $state Run state.
	 */
	private static function paused( array $state ): bool {
		return ! empty( $state['pause_until'] ) && self::time_of( (string) $state['pause_until'] ) > Clock::now();
	}

	/**
	 * A stored UTC date-time as a Unix time.
	 *
	 * @param string $mysql Date-time.
	 */
	public static function time_of( string $mysql ): int {
		return (int) strtotime( $mysql . ' UTC' );
	}

	/**
	 * The batch's result.
	 *
	 * @param int         $calls   Calls made.
	 * @param string|null $stopped Why it stopped.
	 * @return array{calls:int,stopped:?string}
	 */
	private static function outcome( int $calls, ?string $stopped ): array {
		return array(
			'calls'   => $calls,
			'stopped' => $stopped,
		);
	}
}

<?php
/**
 * Sends waiting orders to Xero as draft invoices (SPEC F4 steps 3 to 5).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Jobs;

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

	private const LOCK_TTL    = 600;
	private const SECS        = 20;
	private const SAFETY      = 660;
	private const DAY_MARGIN  = 50;
	private const MAX_CONTACT = 3;
	private const MAX_SILENT  = 3;
	private const MAX_LOOKUP  = 3;
	private const RECOVER_AT  = 600;

	/**
	 * The perfacct_sync action.
	 */
	public static function run(): void {
		self::batch();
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
			self::address_changed( $state );
			return self::outcome( 0, 'site_address' );
		}
		if ( self::paused( $state ) ) {
			return self::outcome( 0, 'not_allowed' );
		}
		self::clear_pause( $state );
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
		$stopped = self::recover( $client, $tenant, $limit, $started, $calls, $last );
		if ( null !== $stopped ) {
			return self::outcome( $calls, $stopped );
		}
		foreach ( Ledger::waiting( $tenant, $limit ) as $row ) {
			if ( $calls >= $limit || Runner::out_of_time( $started, self::SECS ) ) {
				break;
			}
			if ( self::day_spent() ) {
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
	 * Is the day's allowance down to its margin? Then pause until the reset.
	 */
	private static function day_spent(): bool {
		$remaining = Settings::state()['day_remaining'] ?? null;
		if ( is_numeric( $remaining ) && (int) $remaining <= self::DAY_MARGIN ) {
			self::pause_until( self::next_reset() );
			return true;
		}
		return false;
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
		$order   = wc_get_order( (int) $row['order_id'] );
		$answer  = Eligibility::order( (int) $row['order_id'] );
		if ( 'waiting' !== $answer['status'] || ! $order instanceof \WC_Order ) {
			Ledger::write( $id, $version, self::eligibility_changes( $answer ) );
			return null;
		}
		$first = self::lookup_first( $client, $row, $order, $calls, $last );
		if ( ! $first['go'] ) {
			return $first['stop'];
		}
		$row     = $first['row'];
		$version = (int) $row['version'];
		self::pace( $last );
		$contact = Contacts::resolve_shared( $client, $tenant );
		// The map answers without a call; counting the first one anyway keeps the batch under its limit.
		if ( 'ok' !== $contact['kind'] || 0 === $calls ) {
			++$calls;
		}
		if ( 'ok' !== $contact['kind'] ) {
			return self::contact_not_ok( $contact, $row );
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
	 * Step 5: the create, with the record's key, and its answer.
	 *
	 * @param Client               $client     Client.
	 * @param string               $tenant     Organisation id.
	 * @param \WC_Order            $order      The order.
	 * @param array<string, mixed> $row        The record.
	 * @param int                  $version    Version after `sending`.
	 * @param string               $contact_id Xero contact id.
	 * @param int                  $calls      Calls made so far (updated).
	 * @param int                  $last       Time of the last call (updated).
	 * @return string|null Why the batch must stop, or null.
	 */
	private static function post( Client $client, string $tenant, \WC_Order $order, array $row, int $version, string $contact_id, int &$calls, int &$last ): ?string {
		$id = (int) $row['id'];
		self::pace( $last );
		++$calls;
		$body            = InvoiceBuilder::build( $order )['body'];
		$body['Contact'] = array( 'ContactID' => $contact_id );
		$key             = sprintf( 'perfacct-%s-%s-o-%d-%d', (string) get_option( 'perfacct_site_key', '' ), substr( $tenant, 0, 8 ), (int) $row['order_id'], (int) $row['attempt'] );
		$result          = $client->post(
			'/api.xro/2.0/Invoices',
			$body,
			InvoiceBuilder::QUERY,
			array(
				'idempotency_key' => $key,
				'record'          => $id,
			)
		);
		return self::answered( $result, $row, $version, $contact_id );
	}

	/**
	 * Store the create's answer with one compare-and-set.
	 *
	 * @param array<string, mixed> $result     The client's result.
	 * @param array<string, mixed> $row        The record.
	 * @param int                  $version    Version after `sending`.
	 * @param string               $contact_id Xero contact id.
	 * @return string|null Why the batch must stop, or null.
	 */
	private static function answered( array $result, array $row, int $version, string $contact_id ): ?string {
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
	 * An ok answer: the invoice becomes the record's entry.
	 *
	 * @param array<string, mixed> $result     The client's result.
	 * @param array<string, mixed> $row        The record.
	 * @param int                  $version    Version after `sending`.
	 * @param string               $contact_id Xero contact id.
	 */
	private static function store_created( array $result, array $row, int $version, string $contact_id ): void {
		$invoice = (array) ( $result['data']['Invoices'][0] ?? array() );
		$entry   = array(
			'id'         => (string) ( $invoice['InvoiceID'] ?? '' ),
			'number'     => (string) ( $invoice['InvoiceNumber'] ?? '' ),
			'total'      => (string) ( $invoice['Total'] ?? '0' ),
			'status'     => (string) ( $invoice['Status'] ?? '' ),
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
	private static function store_entry( array $row, int $version, array $entry, string $ok ): void {
		$order  = wc_get_order( (int) $row['order_id'] );
		$total  = Money::format( Money::parse( $entry['total'] ), 4 );
		$expect = $order instanceof \WC_Order ? Money::divide( Money::parse( $order->get_total() ), 100, 1 ) * 100 : 0;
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
				'wc_change'       => Ledger::change_for( $order instanceof \WC_Order ? $order : false, $total ),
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
	private static function contact_not_ok( array $contact, array $row ): ?string {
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
	 * Step 1: each `sending` record older than 10 minutes is looked up by its exact reference.
	 *
	 * @param Client $client  Client.
	 * @param string $tenant  Organisation id.
	 * @param int    $limit   Most calls.
	 * @param int    $started Batch start.
	 * @param int    $calls   Calls made so far (updated).
	 * @param int    $last    Time of the last call (updated).
	 * @return string|null Why the batch must stop, or null.
	 */
	private static function recover( Client $client, string $tenant, int $limit, int $started, int &$calls, int &$last ): ?string {
		foreach ( Ledger::stale_sending( $tenant, Clock::now() - self::RECOVER_AT, $limit ) as $row ) {
			if ( $calls >= $limit || Runner::out_of_time( $started, self::SECS ) ) {
				break;
			}
			if ( self::day_spent() ) {
				return 'day_limit';
			}
			$found   = self::look( $client, 'exact', $row, $calls, $last );
			$stopped = self::recovered( $client, $tenant, $found, $row, $calls, $last );
			if ( null !== $stopped ) {
				return $stopped;
			}
		}
		return null;
	}

	/**
	 * What a recovery lookup's answer does to a `sending` record.
	 *
	 * @param Client               $client Client.
	 * @param string               $tenant Organisation id.
	 * @param array<string, mixed> $found  The lookup.
	 * @param array<string, mixed> $row    The record.
	 * @param int                  $calls  Calls made so far (updated).
	 * @param int                  $last   Time of the last call (updated).
	 * @return string|null Why the batch must stop, or null.
	 */
	private static function recovered( Client $client, string $tenant, array $found, array $row, int &$calls, int &$last ): ?string {
		$version = (int) $row['version'];
		switch ( $found['kind'] ) {
			case 'match':
				self::store_entry( $row, $version, $found['entry'], 'created' );
				return null;
			case 'none':
				return self::send_again( $client, $tenant, $row, $calls, $last );
			case 'unauthorized':
			case 'forbidden':
			case 'rate_limited':
				return self::halt( $found );
			default:
				self::needs_check( $row, $version, $found );
				return null;
		}
	}

	/**
	 * Recovery found nothing: if the record is still waiting, send it again with the same attempt and key.
	 *
	 * @param Client               $client Client.
	 * @param string               $tenant Organisation id.
	 * @param array<string, mixed> $row    The `sending` record.
	 * @param int                  $calls  Calls made so far (updated).
	 * @param int                  $last   Time of the last call (updated).
	 * @return string|null Why the batch must stop, or null.
	 */
	private static function send_again( Client $client, string $tenant, array $row, int &$calls, int &$last ): ?string {
		$id      = (int) $row['id'];
		$version = (int) $row['version'];
		$order   = wc_get_order( (int) $row['order_id'] );
		$answer  = Eligibility::order( (int) $row['order_id'] );
		if ( 'waiting' !== $answer['status'] || ! $order instanceof \WC_Order ) {
			Ledger::write( $id, $version, self::eligibility_changes( $answer ) );
			return null;
		}
		if ( ! Ledger::write( $id, $version, array( 'sent_at' => Clock::mysql() ) ) ) {
			return null;
		}
		return self::post( $client, $tenant, $order, $row, $version + 1, (string) $row['xero_contact_id'], $calls, $last );
	}

	/**
	 * Step 2: a record to look up first is looked up by reference, then by label, before its contact step.
	 *
	 * @param Client               $client Client.
	 * @param array<string, mixed> $row    The waiting record.
	 * @param \WC_Order            $order  The order.
	 * @param int                  $calls  Calls made so far (updated).
	 * @param int                  $last   Time of the last call (updated).
	 * @return array{go:bool,stop:?string,row:array<string,mixed>}
	 */
	private static function lookup_first( Client $client, array $row, \WC_Order $order, int &$calls, int &$last ): array {
		$go = array(
			'go'   => true,
			'stop' => null,
			'row'  => $row,
		);
		if ( ! self::needs_lookup( $row, $order ) ) {
			return $go;
		}
		$found = self::look( $client, 'exact', $row, $calls, $last );
		if ( 'none' === $found['kind'] ) {
			$found = self::look( $client, 'by_label', $row, $calls, $last );
		}
		$version = (int) $row['version'];
		$stop    = null;
		switch ( $found['kind'] ) {
			case 'none':
				$changes = array(
					'lookup_first'  => 0,
					'label_checked' => 1,
					'lookup_fails'  => 0,
				);
				if ( Ledger::write( (int) $row['id'], $version, $changes ) ) {
					$go['row'] = array_merge( $row, $changes, array( 'version' => $version + 1 ) );
					return $go;
				}
				break;
			case 'match':
				self::store_entry( $row, $version, $found['entry'], 'found_existing' );
				break;
			case 'unauthorized':
			case 'forbidden':
			case 'rate_limited':
				$stop = self::halt( $found );
				break;
			case 'no_answer':
				self::lookup_unanswered( $row, $version );
				break;
			default:
				self::needs_check( $row, $version, $found );
		}
		$go['go']   = false;
		$go['stop'] = $stop;
		return $go;
	}

	/**
	 * Does the record have to be looked up before its first send?
	 *
	 * @param array<string, mixed> $row   The record.
	 * @param \WC_Order            $order The order.
	 */
	private static function needs_lookup( array $row, \WC_Order $order ): bool {
		if ( 1 === (int) $row['lookup_first'] ) {
			return true;
		}
		$installed = (string) get_option( 'perfacct_installed_at', '' );
		$created   = $order->get_date_created();
		return 1 === (int) $row['attempt'] && 0 === (int) $row['label_checked'] && '' !== $installed && null !== $created
			&& $created->getTimestamp() < self::time_of( $installed );
	}

	/**
	 * One counted, paced lookup.
	 *
	 * @param Client               $client Client.
	 * @param string               $how    exact or by_label.
	 * @param array<string, mixed> $row    The record.
	 * @param int                  $calls  Calls made so far (updated).
	 * @param int                  $last   Time of the last call (updated).
	 * @return array<string, mixed>
	 */
	private static function look( Client $client, string $how, array $row, int &$calls, int &$last ): array {
		self::pace( $last );
		++$calls;
		return 'exact' === $how ? Lookup::exact( $client, $row ) : Lookup::by_label( $client, $row );
	}

	/**
	 * A lookup-first call without a definite answer: wait, and give up to `needs_check` at the third.
	 *
	 * @param array<string, mixed> $row     The record.
	 * @param int                  $version Version read.
	 */
	private static function lookup_unanswered( array $row, int $version ): void {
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
	private static function needs_check( array $row, int $version, array $found ): void {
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
	private static function halt( array $result ): string {
		if ( 'rate_limited' !== $result['kind'] ) {
			return 'connection';
		}
		$day = 'day' === $result['limit'];
		self::pause_until( $day ? self::next_reset() : Clock::now() + (int) $result['retry_after'] );
		return $day ? 'day_limit' : 'rate_limited';
	}

	/**
	 * The columns an eligibility answer changes.
	 *
	 * @param array<string, mixed> $answer Eligibility::order().
	 * @return array<string, mixed>
	 */
	private static function eligibility_changes( array $answer ): array {
		return array(
			'status'     => $answer['status'],
			'reason'     => $answer['reason'],
			'wc_total'   => $answer['wc_total'],
			'doc_number' => $answer['doc_number'],
			'currency'   => $answer['currency'],
		);
	}

	/**
	 * Keep calls at least one second apart.
	 *
	 * @param int $last Time of the last call (updated).
	 */
	private static function pace( int &$last ): void {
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
	 * Stop sending until the time.
	 *
	 * @param int $time Unix time.
	 */
	private static function pause_until( int $time ): void {
		Settings::update_state( array( 'pause_until' => Clock::mysql( $time ) ) );
	}

	/**
	 * The next 00:05 UTC.
	 */
	private static function next_reset(): int {
		$today = (int) strtotime( gmdate( 'Y-m-d', Clock::now() ) . ' 00:05:00 UTC' );
		return $today > Clock::now() ? $today : $today + DAY_IN_SECONDS;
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
	 * When the pause has ended, forget it and the day count (F4 Scheduling).
	 *
	 * @param array<string, mixed> $state Run state.
	 */
	private static function clear_pause( array $state ): void {
		if ( ! empty( $state['pause_until'] ) ) {
			Settings::update_state(
				array(
					'pause_until'   => null,
					'day_remaining' => null,
				)
			);
		}
	}

	/**
	 * A stored UTC date-time as a Unix time.
	 *
	 * @param string $mysql Date-time.
	 */
	private static function time_of( string $mysql ): int {
		return (int) strtotime( $mysql . ' UTC' );
	}

	/**
	 * The site address changed: syncing off, once noted.
	 *
	 * @param array<string, mixed> $state Run state.
	 */
	private static function address_changed( array $state ): void {
		Settings::set_sync_on( false );
		if ( empty( $state['address_changed_at'] ) ) {
			Settings::update_state( array( 'address_changed_at' => Clock::mysql() ) );
			Events::failure( 'site_address', 'The site address changed; syncing is off until the owner confirms it.' );
		}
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

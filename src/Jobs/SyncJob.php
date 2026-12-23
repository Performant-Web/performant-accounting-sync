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
use Performant\AccountingSync\Xero\OAuth;

/**
 * One batch of at most 20 calls, one at a time, under the lock. Every status change is a compare-and-set
 * through Ledger. Recovery of `sending` records and the lookup-first step are not here yet.
 */
final class SyncJob {

	private const LOCK_TTL    = 600;
	private const SECS        = 20;
	private const SAFETY      = 660;
	private const DAY_MARGIN  = 50;
	private const MAX_CONTACT = 3;
	private const MAX_SILENT  = 3;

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
		foreach ( Ledger::waiting( $tenant, $limit ) as $row ) {
			if ( $calls >= $limit || Runner::out_of_time( $started, self::SECS ) ) {
				break;
			}
			$remaining = Settings::state()['day_remaining'] ?? null;
			if ( is_numeric( $remaining ) && (int) $remaining <= self::DAY_MARGIN ) {
				self::pause_until( self::next_reset() );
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
		$order   = wc_get_order( (int) $row['order_id'] );
		$answer  = Eligibility::order( (int) $row['order_id'] );
		if ( 'waiting' !== $answer['status'] || ! $order instanceof \WC_Order ) {
			Ledger::write( $id, $version, self::eligibility_changes( $answer ) );
			return null;
		}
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
		return self::answered( $result, $row, $version + 1, $contact_id );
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
	 * An ok answer: created, or created_mismatch when the totals differ; wc_change from the order now.
	 *
	 * @param array<string, mixed> $result     The client's result.
	 * @param array<string, mixed> $row        The record.
	 * @param int                  $version    Version after `sending`.
	 * @param string               $contact_id Xero contact id.
	 */
	private static function store_created( array $result, array $row, int $version, string $contact_id ): void {
		$invoice = (array) ( $result['data']['Invoices'][0] ?? array() );
		$order   = wc_get_order( (int) $row['order_id'] );
		$total   = Money::format( Money::parse( $invoice['Total'] ?? 0 ), 4 );
		$expect  = $order instanceof \WC_Order ? Money::divide( Money::parse( $order->get_total() ), 100, 1 ) * 100 : 0;
		$same    = Money::parse( $total ) === $expect;
		$won     = Ledger::write(
			(int) $row['id'],
			$version,
			array(
				'status'          => $same ? 'created' : 'created_mismatch',
				'xero_id'         => (string) ( $invoice['InvoiceID'] ?? '' ),
				'xero_number'     => (string) ( $invoice['InvoiceNumber'] ?? '' ),
				'xero_total'      => $total,
				'xero_status'     => (string) ( $invoice['Status'] ?? '' ),
				'xero_contact_id' => $contact_id,
				'wc_change'       => Ledger::change_for( $order instanceof \WC_Order ? $order : false, $total ),
			)
		);
		if ( $won ) {
			/**
			 * Fires when Xero has created the entry.
			 *
			 * @param int    $record_id The record.
			 * @param string $xero_id   Xero's invoice id.
			 */
			do_action( 'perfacct_entry_created', (int) $row['id'], (string) ( $invoice['InvoiceID'] ?? '' ) );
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

<?php
/**
 * The Xero contact an invoice goes to (SPEC F4 step 3). Shared mode: one contact for every order.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync;

use Performant\AccountingSync\Builder\CustomerContact;
use Performant\AccountingSync\Core\Events;
use Performant\AccountingSync\Xero\Client;
use WC_Order;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own table, the map of contacts (SPEC §9).

/**
 * Resolves the shared or a customer's contact through the map, a lookup or one create. The only code that writes
 * or deletes map rows. What a result does to a record belongs to the sync job.
 */
final class Contacts {

	private const SHARED = '';

	/**
	 * The map's key for a customer: SHA-256 of the trimmed, lower-cased email (SPEC §9). Shared by
	 * per-customer mode and Privacy.
	 *
	 * @param string $email Email address.
	 */
	public static function email_hash( string $email ): string {
		return hash( 'sha256', strtolower( trim( $email ) ) );
	}

	/**
	 * The contact name the preview shows: the shared name, or the customer's (F3 rule 6).
	 *
	 * @param WC_Order $order The order.
	 */
	public static function preview_name( WC_Order $order ): string {
		if ( 'per_customer' !== Settings::get()['contact_mode'] || '' === CustomerContact::email( $order ) ) {
			return self::shared_name();
		}
		return CustomerContact::name( $order );
	}

	/**
	 * The map's answer for this order's own contact, or '' (no map row, shared mode, or no billing email).
	 *
	 * @param string   $tenant_id Organisation id.
	 * @param WC_Order $order     The order.
	 */
	public static function customer_mapped( string $tenant_id, WC_Order $order ): string {
		$email = CustomerContact::email( $order );
		return '' === $email ? '' : self::mapped( $tenant_id, self::email_hash( $email ) );
	}

	/**
	 * Whether the Settings choice is a contact per customer.
	 */
	public static function per_customer(): bool {
		return 'per_customer' === Settings::get()['contact_mode'];
	}

	/**
	 * A customer's contact id (F4 step 3): the map, else a lookup by email, else a keyed create.
	 * At the cap, or without a billing email, the shared contact is used and counted.
	 *
	 * @param Client   $client    Client for the tenant.
	 * @param string   $tenant_id Organisation id.
	 * @param WC_Order $order     The order.
	 * @return array<string, mixed> ok (contact_id), failed (message), or the client's own kind.
	 */
	public static function resolve_customer( Client $client, string $tenant_id, WC_Order $order ): array {
		$email = CustomerContact::email( $order );
		if ( '' === $email ) {
			return self::use_shared( $client, $tenant_id );
		}
		if ( ! self::table_exists() ) {
			Events::failure( 'contacts_table', 'The contacts table is missing' );
			return array( 'kind' => 'no_answer' );
		}
		$hash   = self::email_hash( $email );
		$mapped = self::mapped( $tenant_id, $hash );
		if ( '' !== $mapped ) {
			return array(
				'kind'       => 'ok',
				'contact_id' => $mapped,
			);
		}
		if ( self::customer_count( $tenant_id ) >= (int) apply_filters( 'perfacct_max_contacts', 100000 ) ) {
			return self::use_shared( $client, $tenant_id );
		}
		$lookup = $client->get(
			'/api.xro/2.0/Contacts',
			array(
				'where' => 'EmailAddress==' . self::quote( $email ),
				'order' => 'Name',
			)
		);
		if ( 'ok' !== $lookup['kind'] ) {
			return self::passed_on( $lookup );
		}
		$first = self::first_id( $lookup['data'] );
		if ( '' !== $first ) {
			return self::store( $tenant_id, $first, 0, $hash );
		}
		return self::create_customer( $client, $tenant_id, $order, $hash );
	}

	/**
	 * The shared contact's Xero id: from the map, else a lookup, else one create.
	 *
	 * @param Client $client    Client for the tenant.
	 * @param string $tenant_id Organisation id.
	 * @return array<string, mixed> ok (contact_id), failed (message), or the client's own kind.
	 */
	public static function resolve_shared( Client $client, string $tenant_id ): array {
		if ( ! self::table_exists() ) {
			Events::failure( 'contacts_table', 'The contacts table is missing' );
			return array( 'kind' => 'no_answer' );
		}
		$mapped = self::shared_mapped( $tenant_id );
		if ( '' !== $mapped ) {
			return array(
				'kind'       => 'ok',
				'contact_id' => $mapped,
			);
		}
		$name   = self::shared_name();
		$lookup = $client->get(
			'/api.xro/2.0/Contacts',
			array(
				'where' => 'Name==' . self::quote( $name ),
				'order' => 'Name',
			)
		);
		if ( 'ok' !== $lookup['kind'] ) {
			return self::passed_on( $lookup );
		}
		$first = self::first_id( $lookup['data'] );
		if ( '' !== $first ) {
			return self::store( $tenant_id, $first, 0 );
		}
		return self::create( $client, $tenant_id, $name );
	}

	/**
	 * A string literal for a Xero `where` filter: backslashes doubled first, then quotes escaped.
	 *
	 * @param string $value The value.
	 */
	private static function quote( string $value ): string {
		return '"' . str_replace( array( '\\', '"' ), array( '\\\\', '\\"' ), $value ) . '"';
	}

	/**
	 * Delete the shared contact's row (the name changed, F7).
	 *
	 * @param string $tenant_id Organisation id.
	 */
	public static function forget_shared( string $tenant_id ): void {
		global $wpdb;
		$wpdb->delete(
			Lifecycle::contacts_table(),
			array(
				'tenant_id'  => $tenant_id,
				'email_hash' => self::SHARED,
			)
		);
	}

	/**
	 * Delete one contact's row (Xero's 400 named it).
	 *
	 * @param string $tenant_id       Organisation id.
	 * @param string $xero_contact_id The contact's Xero id.
	 */
	public static function forget( string $tenant_id, string $xero_contact_id ): void {
		global $wpdb;
		$wpdb->delete(
			Lifecycle::contacts_table(),
			array(
				'tenant_id'       => $tenant_id,
				'xero_contact_id' => $xero_contact_id,
			)
		);
	}

	/**
	 * One contact create, keyed so a repeat cannot make a second.
	 *
	 * @param Client $client    Client.
	 * @param string $tenant_id Organisation id.
	 * @param string $name      Contact name.
	 * @return array<string, mixed>
	 */
	private static function create( Client $client, string $tenant_id, string $name ): array {
		$key    = sprintf( 'perfacct-%s-%s-c-shared-1', (string) get_option( 'perfacct_site_key', '' ), substr( $tenant_id, 0, 8 ) );
		$result = $client->post( '/api.xro/2.0/Contacts', array( 'Name' => $name ), array(), array( 'idempotency_key' => $key ) );
		if ( 'ok' === $result['kind'] ) {
			$id = self::first_id( $result['data'] );
			return '' === $id ? array( 'kind' => 'no_answer' ) : self::store( $tenant_id, $id, 1 );
		}
		if ( 'invalid' === $result['kind'] ) {
			return array(
				'kind'    => 'failed',
				'message' => Ledger::redact( (string) ( $result['messages'][0] ?? 'Xero refused the contact' ), $name ),
			);
		}
		return self::passed_on( $result );
	}

	/**
	 * Keep the id in the map and answer ok.
	 *
	 * @param string $tenant_id  Organisation id.
	 * @param string $contact_id Xero contact id.
	 * @param int    $by_us      1 when we created it.
	 * @param string $hash       The email hash, or '' for the shared contact.
	 * @return array<string, mixed>
	 */
	private static function store( string $tenant_id, string $contact_id, int $by_us, string $hash = self::SHARED ): array {
		global $wpdb;
		$wpdb->replace(
			Lifecycle::contacts_table(),
			array(
				'tenant_id'       => $tenant_id,
				'email_hash'      => $hash,
				'xero_contact_id' => $contact_id,
				'created_by_us'   => $by_us,
				'created_at'      => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		return array(
			'kind'       => 'ok',
			'contact_id' => $contact_id,
		);
	}

	/**
	 * The mapped id for the shared contact, or ''.
	 *
	 * @param string $tenant_id Organisation id.
	 */
	public static function shared_mapped( string $tenant_id ): string {
		return self::mapped( $tenant_id, self::SHARED );
	}

	/**
	 * The mapped id for an email hash, or ''.
	 *
	 * @param string $tenant_id Organisation id.
	 * @param string $hash      Email hash.
	 */
	public static function mapped( string $tenant_id, string $hash ): string {
		global $wpdb;
		return (string) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT xero_contact_id FROM %i WHERE tenant_id = %s AND email_hash = %s',
				Lifecycle::contacts_table(),
				$tenant_id,
				$hash
			)
		);
	}

	/**
	 * How many customers' rows the map holds (the shared row is not counted).
	 *
	 * @param string $tenant_id Organisation id.
	 */
	private static function customer_count( string $tenant_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE tenant_id = %s AND email_hash <> ''", Lifecycle::contacts_table(), $tenant_id )
		);
	}

	/**
	 * The shared contact stands in for this order's customer; the count shows on header line 8.
	 *
	 * @param Client $client    Client.
	 * @param string $tenant_id Organisation id.
	 * @return array<string, mixed>
	 */
	private static function use_shared( Client $client, string $tenant_id ): array {
		$state = Settings::state();
		Settings::update_state( array( 'contacts_capped' => (int) ( $state['contacts_capped'] ?? 0 ) + 1 ) );
		return self::resolve_shared( $client, $tenant_id );
	}

	/**
	 * One create, keyed by the email hash and a number; a refused name gets the email and number + 1.
	 *
	 * @param Client   $client    Client.
	 * @param string   $tenant_id Organisation id.
	 * @param WC_Order $order     The order.
	 * @param string   $hash      Email hash.
	 * @param int      $n         Attempt number, 1 or 2.
	 * @return array<string, mixed>
	 */
	private static function create_customer( Client $client, string $tenant_id, WC_Order $order, string $hash, int $n = 1 ): array {
		$name   = CustomerContact::name( $order );
		$sent   = 1 === $n ? $name : mb_substr( $name, 0, 230 ) . ' (' . CustomerContact::email( $order ) . ')';
		$key    = sprintf( 'perfacct-%s-%s-c-%s-%d', (string) get_option( 'perfacct_site_key', '' ), substr( $tenant_id, 0, 8 ), substr( $hash, 0, 16 ), $n );
		$result = $client->post( '/api.xro/2.0/Contacts', CustomerContact::body( $order, $sent ), array(), array( 'idempotency_key' => $key ) );
		if ( 'ok' === $result['kind'] ) {
			$id = self::first_id( $result['data'] );
			return '' === $id ? array( 'kind' => 'no_answer' ) : self::store( $tenant_id, $id, 1, $hash );
		}
		if ( 'invalid' !== $result['kind'] ) {
			return self::passed_on( $result );
		}
		$message = (string) ( $result['messages'][0] ?? 'Xero refused the contact' );
		if ( 1 === $n && preg_match( '/already|must be unique/i', $message ) ) {
			return self::create_customer( $client, $tenant_id, $order, $hash, 2 );
		}
		return array(
			'kind'    => 'failed',
			'message' => Ledger::redact( $message, $sent ),
		);
	}

	/**
	 * The first ContactID in an answer, or ''.
	 *
	 * @param mixed $data Decoded body.
	 */
	private static function first_id( $data ): string {
		$id = is_array( $data ) ? ( $data['Contacts'][0]['ContactID'] ?? '' ) : '';
		return is_string( $id ) ? $id : '';
	}

	/**
	 * A result without a definite answer, as the client gave it (kind, retry_after, limit).
	 *
	 * @param array<string, mixed> $result The client's result.
	 * @return array<string, mixed>
	 */
	private static function passed_on( array $result ): array {
		return array_intersect_key( $result, array_flip( array( 'kind', 'code', 'retry_after', 'limit' ) ) );
	}

	/**
	 * The shared contact's name from settings.
	 */
	private static function shared_name(): string {
		return (string) Settings::get()['shared_contact_name'];
	}

	/**
	 * Whether the contacts table exists.
	 */
	public static function table_exists(): bool {
		global $wpdb;
		$table = Lifecycle::contacts_table();
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
}

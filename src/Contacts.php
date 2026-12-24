<?php
/**
 * The Xero contact an invoice goes to (SPEC F4 step 3). Shared mode: one contact for every order.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync;

use Performant\AccountingSync\Core\Events;
use Performant\AccountingSync\Xero\Client;
use WC_Order;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own table, the map of contacts (SPEC §9).

/**
 * Resolves the shared contact through the map, a lookup or one create. The only code that writes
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
	 * The contact name the preview shows. Per-customer mode arrives in milestone 4.
	 *
	 * @param WC_Order $order The order.
	 */
	public static function preview_name( WC_Order $order ): string {
		unset( $order );
		return self::shared_name();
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
				'where' => 'Name=="' . str_replace( '"', '\\"', $name ) . '"',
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
	 * @return array<string, mixed>
	 */
	private static function store( string $tenant_id, string $contact_id, int $by_us ): array {
		global $wpdb;
		$wpdb->replace(
			Lifecycle::contacts_table(),
			array(
				'tenant_id'       => $tenant_id,
				'email_hash'      => self::SHARED,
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
		global $wpdb;
		return (string) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT xero_contact_id FROM %i WHERE tenant_id = %s AND email_hash = %s',
				Lifecycle::contacts_table(),
				$tenant_id,
				self::SHARED
			)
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

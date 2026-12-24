<?php
/**
 * Personal data: the contacts-map exporter and eraser, and the privacy-policy text (SPEC §13, CORE C13).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own table, the map of contacts (SPEC §9).

/**
 * Plugs the contacts map into WordPress's Export and Erase Personal Data tools. Nothing here talks to
 * Xero: the plugin never deletes anything there, so the eraser says so.
 */
final class Privacy {

	public const ID = 'performant-accounting-sync';

	private const PAGE = 100;

	/**
	 * Hook the exporter, the eraser and the policy text.
	 */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'add_eraser' ) );
		add_action( 'admin_init', array( self::class, 'policy_content' ) );
	}

	/**
	 * Add the exporter.
	 *
	 * @param array<string, mixed> $exporters Registered exporters.
	 * @return array<string, mixed>
	 */
	public static function add_exporter( $exporters ): array {
		$exporters             = (array) $exporters;
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'Accounting Sync: Xero contacts', 'performant-accounting-sync-for-woocommerce' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Add the eraser.
	 *
	 * @param array<string, mixed> $erasers Registered erasers.
	 * @return array<string, mixed>
	 */
	public static function add_eraser( $erasers ): array {
		$erasers             = (array) $erasers;
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => __( 'Accounting Sync: Xero contacts', 'performant-accounting-sync-for-woocommerce' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * One page of the email's contact rows, for every organisation.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( $email, $page = 1 ): array {
		$rows  = self::rows( (string) $email, max( 1, (int) $page ) );
		$names = (array) ( Settings::state()['orgs_seen'] ?? array() );
		$data  = array();
		foreach ( $rows as $row ) {
			$data[] = self::item( $row, $names );
		}
		return array(
			'data' => $data,
			'done' => count( $rows ) < self::PAGE,
		);
	}

	/**
	 * Delete the next page of the email's contact rows. Always page 1: deleted rows leave it.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page (unused, see above).
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
	 */
	public static function erase( $email, $page = 1 ): array {
		unset( $page );
		global $wpdb;
		$rows    = self::rows( (string) $email, 1 );
		$removed = 0;
		foreach ( $rows as $row ) {
			$removed += (int) $wpdb->delete( Lifecycle::contacts_table(), array( 'id' => (int) $row['id'] ), array( '%d' ) );
		}
		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => $removed > 0
				? array( __( "Accounting Sync never deletes anything in Xero. Erase this person's contact in Xero itself.", 'performant-accounting-sync-for-woocommerce' ) )
				: array(),
			'done'           => count( $rows ) < self::PAGE,
		);
	}

	/**
	 * Suggest the privacy-policy text (CORE C13).
	 */
	public static function policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content( 'Performant Accounting Sync for WooCommerce', wp_kses_post( self::policy_text() ) );
	}

	/**
	 * The suggested text, from SPEC §13.
	 */
	private static function policy_text(): string {
		$paragraphs = array(
			__( 'This store sends its sales to its own Xero organisation as draft invoices and credit notes: the reference (order number), date, currency, line descriptions, quantities, amounts, account codes, tax rates and tax amounts.', 'performant-accounting-sync-for-woocommerce' ),
			__( 'With the default shared contact, no customer details are sent to Xero. With a contact per customer, on a customer\'s first sale: the billing company or first and last name, billing email, billing address lines, city, state, postcode and country.', 'performant-accounting-sync-for-woocommerce' ),
			__( 'Never sent: the shipping address, phone number, customer note, order notes, IP address, user agent, payment details, coupon codes or account data. Nothing is sent to Performant Web.', 'performant-accounting-sync-for-woocommerce' ),
			__( 'Stored on this site: order numbers, dates, amounts and references (no names); Xero\'s messages with email addresses and names removed; and, for each customer sent, a one-way hash of the email address and the Xero contact id.', 'performant-accounting-sync-for-woocommerce' ),
			__( 'Erasing a person\'s data here removes that hash and contact id. Data already in Xero is erased in Xero, because this plugin never deletes anything there.', 'performant-accounting-sync-for-woocommerce' ),
		);
		return '<p>' . implode( '</p><p>', array_map( 'esc_html', $paragraphs ) ) . '</p>';
	}

	/**
	 * One page of rows for the email's hash, oldest id first. None for an invalid email or a missing table.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1.
	 * @return array<int, array<string, mixed>>
	 */
	private static function rows( string $email, int $page ): array {
		if ( ! is_email( trim( $email ) ) || ! Contacts::table_exists() ) {
			return array();
		}
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, tenant_id, xero_contact_id, created_by_us, created_at FROM %i WHERE email_hash = %s ORDER BY id LIMIT %d OFFSET %d',
				Lifecycle::contacts_table(),
				Contacts::email_hash( $email ),
				self::PAGE,
				( $page - 1 ) * self::PAGE
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * One exported item.
	 *
	 * @param array<string, mixed>  $row   Contacts row.
	 * @param array<string, string> $names Organisation names by tenant id.
	 * @return array<string, mixed>
	 */
	private static function item( array $row, array $names ): array {
		$tenant = (string) $row['tenant_id'];
		return array(
			'group_id'    => 'perfacct-contacts',
			'group_label' => __( 'Xero contacts linked to this email', 'performant-accounting-sync-for-woocommerce' ),
			'item_id'     => 'perfacct-contact-' . (int) $row['id'],
			'data'        => array(
				self::pair( __( 'Xero organisation', 'performant-accounting-sync-for-woocommerce' ), (string) ( $names[ $tenant ] ?? $tenant ) ),
				self::pair( __( 'Xero contact id', 'performant-accounting-sync-for-woocommerce' ), (string) $row['xero_contact_id'] ),
				self::pair( __( 'Created in Xero by this plugin', 'performant-accounting-sync-for-woocommerce' ), (int) $row['created_by_us'] ? __( 'Yes', 'performant-accounting-sync-for-woocommerce' ) : __( 'No', 'performant-accounting-sync-for-woocommerce' ) ),
				self::pair( __( 'Linked on', 'performant-accounting-sync-for-woocommerce' ), (string) mysql2date( (string) get_option( 'date_format' ), (string) $row['created_at'] ) ),
			),
		);
	}

	/**
	 * A name and value pair.
	 *
	 * @param string $name  Label.
	 * @param string $value Value.
	 * @return array{name: string, value: string}
	 */
	private static function pair( string $name, string $value ): array {
		return array(
			'name'  => $name,
			'value' => $value,
		);
	}
}

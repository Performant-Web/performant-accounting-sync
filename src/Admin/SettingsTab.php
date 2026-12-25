<?php
/**
 * The Settings tab (SPEC F7).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Admin;

use Performant\AccountingSync\Contacts;
use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Jobs\Runner;
use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Mapping;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Status;
use Performant\AccountingSync\Xero\OAuth;

/**
 * Draws the trigger status, start date, shared contact name and Keep data, and validates and stores them.
 */
final class SettingsTab {

	/**
	 * The tab's HTML.
	 */
	public static function render(): void {
		$settings = Settings::get();
		self::saved_notice();
		echo '<form id="perfacct-settings" data-perfacct-action="POST /settings">';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::row( 'perfacct-trigger', __( 'Send orders when they reach', 'performant-accounting-sync-for-woocommerce' ), self::trigger( (string) $settings['trigger_status'] ) );
		self::row( 'perfacct-start', __( 'Start date', 'performant-accounting-sync-for-woocommerce' ), self::start_date( (string) $settings['start_date'] ) );
		self::row( 'perfacct-shared-name', __( 'Contact in Xero', 'performant-accounting-sync-for-woocommerce' ), self::contact( (string) $settings['shared_contact_name'], (string) $settings['contact_mode'] ) );
		self::row( 'perfacct-keep-data', __( 'Keep data', 'performant-accounting-sync-for-woocommerce' ), self::keep_data() );
		echo '</tbody></table>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save', 'performant-accounting-sync-for-woocommerce' ) . '</button></p></form>';
		self::check_before_sending();
		self::backfill();
		self::remove_old();
		self::diagnostics();
	}

	/**
	 * The Check before sending button (F7); its answer, or the route's error, shows beside it or in the error notice.
	 */
	private static function check_before_sending(): void {
		echo '<h2>' . esc_html__( 'After restoring a backup', 'performant-accounting-sync-for-woocommerce' ) . '</h2>';
		echo '<p><button type="button" class="button" data-perfacct-action="POST /check-before-sending" data-perfacct-result="perfacct-check-result">' . esc_html__( 'Check before sending', 'performant-accounting-sync-for-woocommerce' ) . '</button> ';
		echo '<span id="perfacct-check-result" role="status"></span></p>';
		echo '<p class="description">' . esc_html__( 'After restoring a database backup, press this: every document not yet in Xero is looked up there before it is sent.', 'performant-accounting-sync-for-woocommerce' ) . '</p>';
	}

	/**
	 * The Find past orders and refunds button, or its progress while a run is going (F4, F7).
	 */
	private static function backfill(): void {
		$p = Runner::progress( 'backfill' );
		echo '<h2>' . esc_html__( 'Past orders and refunds', 'performant-accounting-sync-for-woocommerce' ) . '</h2>';
		if ( 'running' === ( $p['status'] ?? '' ) ) {
			/* translators: 1: documents checked, 2: documents in all. */
			$text = sprintf( __( 'Checked %1$d of %2$d documents', 'performant-accounting-sync-for-woocommerce' ), (int) ( $p['done'] ?? 0 ), (int) ( $p['total'] ?? 0 ) );
			echo '<p data-perfacct-backfill-running role="status">' . esc_html( $text ) . '</p>';
			return;
		}
		if ( 'done' === ( $p['status'] ?? '' ) ) {
			/* translators: %d: number of documents. */
			$found = sprintf( _n( 'Found %d document without a record.', 'Found %d documents without a record.', (int) ( $p['found'] ?? 0 ), 'performant-accounting-sync-for-woocommerce' ), (int) ( $p['found'] ?? 0 ) );
			echo '<p data-perfacct-backfill-done role="status">' . esc_html( $found ) . '</p>';
		}
		$from = (string) wp_date( (string) get_option( 'date_format' ), (int) strtotime( Settings::backfill_window()['from'] . ' UTC' ) );
		echo '<p><button type="button" class="button" data-perfacct-action="POST /backfill">' . esc_html__( 'Find past orders and refunds', 'performant-accounting-sync-for-woocommerce' ) . '</button></p>';
		/* translators: %s: a date. */
		echo '<p class="description">' . esc_html( sprintf( __( 'Looks for orders and refunds since %s that have no record yet, for example from while the plugin was off.', 'performant-accounting-sync-for-woocommerce' ), $from ) ) . '</p>';
	}

	/**
	 * The Copy diagnostics box (F7, CORE C8): a read-only text that selects without JavaScript, and a Copy button.
	 */
	private static function diagnostics(): void {
		echo '<h2>' . esc_html__( 'Copy diagnostics', 'performant-accounting-sync-for-woocommerce' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Paste this into your support request. It holds no secret, token or contact details.', 'performant-accounting-sync-for-woocommerce' ) . '</p>';
		echo '<p><label for="perfacct-diagnostics" class="screen-reader-text">' . esc_html__( 'Diagnostics', 'performant-accounting-sync-for-woocommerce' ) . '</label>';
		echo '<textarea id="perfacct-diagnostics" class="large-text code" rows="10" readonly>' . esc_textarea( Status::diagnostics() ) . '</textarea></p>';
		echo '<p><button type="button" class="button" data-perfacct-copy="perfacct-diagnostics" data-perfacct-copied="perfacct-diagnostics-copied" data-perfacct-copied-text="' . esc_attr__( 'Copied.', 'performant-accounting-sync-for-woocommerce' ) . '">' . esc_html__( 'Copy', 'performant-accounting-sync-for-woocommerce' ) . '</button> ';
		echo '<span id="perfacct-diagnostics-copied" role="status" aria-live="polite"></span></p>';
	}

	/**
	 * The Remove old records row, with the count in the confirmation (F7).
	 */
	private static function remove_old(): void {
		$tenant = OAuth::tenant();
		$answer = null === $tenant ? null : Ledger::remove_old( $tenant['id'], true );
		$count  = is_array( $answer ) ? $answer['count'] : 0;
		$cutoff = Ledger::cutoff();
		$date   = (string) wp_date( (string) get_option( 'date_format' ), (int) strtotime( $cutoff . ' UTC' ) );
		echo '<h2>' . esc_html__( 'Remove old records', 'performant-accounting-sync-for-woocommerce' ) . '</h2>';
		/* translators: %s: a date. */
		echo '<p class="description">' . esc_html( sprintf( __( "Removes the records of documents dated before %s that are in Xero, skipped or handled. Those documents can't be recorded again.", 'performant-accounting-sync-for-woocommerce' ), $date ) ) . '</p>';
		if ( $count < 1 ) {
			echo '<p data-perfacct-no-old-records>' . esc_html__( 'No records are old enough to remove.', 'performant-accounting-sync-for-woocommerce' ) . '</p>';
			return;
		}
		/* translators: 1: number of records, 2: a date. */
		$confirm = sprintf( _n( "Remove %1\$d record dated before %2\$s? This can't be undone.", "Remove %1\$d records dated before %2\$s? This can't be undone.", $count, 'performant-accounting-sync-for-woocommerce' ), $count, $date );
		echo '<p><button type="button" class="button" data-perfacct-action="POST /records/cleanup" data-perfacct-confirm="' . esc_attr( $confirm ) . '">' . esc_html__( 'Remove old records', 'performant-accounting-sync-for-woocommerce' ) . '</button></p>';
	}

	/**
	 * Validate and store the tab's fields. The 30-day rule is checked only when the date changes.
	 *
	 * @param array<string, mixed> $input trigger_status, start_date, shared_contact_name, keep_data.
	 * @return array{confirmation_cleared:bool}|\WP_Error A 400 names the field.
	 */
	public static function save( array $input ) {
		$old     = Settings::get();
		$changes = array();
		foreach ( array( 'trigger_status', 'start_date', 'shared_contact_name', 'contact_mode' ) as $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$error = self::error_for( $key, $input[ $key ], $old );
			if ( null !== $error ) {
				return new \WP_Error(
					'perfacct_invalid',
					$error,
					array(
						'status' => 400,
						'field'  => $key,
					)
				);
			}
			$changes[ $key ] = 'shared_contact_name' === $key ? trim( sanitize_text_field( (string) $input[ $key ] ) ) : $input[ $key ];
		}
		$settings = Settings::update( $changes );
		if ( array_key_exists( 'keep_data', $input ) ) {
			update_option( Settings::KEEP_DATA, in_array( $input['keep_data'], array( true, 1, '1', 'true' ), true ) ? '1' : '0', false );
		}
		$mode_moved = $settings['contact_mode'] !== $old['contact_mode'];
		$name_moved = $settings['shared_contact_name'] !== $old['shared_contact_name'];
		return array( 'confirmation_cleared' => ( $name_moved || $mode_moved ) && self::name_changed( $settings, $name_moved ) );
	}

	/**
	 * The shared contact's name changed: forget its row, and pause sending if the mapping hash moved.
	 *
	 * @param array<string, mixed> $settings   Stored settings.
	 * @param bool                 $name_moved Whether the shared name changed (not only the mode).
	 * @return bool Whether the confirmation was cleared.
	 */
	private static function name_changed( array $settings, bool $name_moved ): bool {
		$tenant = OAuth::tenant();
		if ( $name_moved && null !== $tenant ) {
			Contacts::forget_shared( $tenant['id'] );
		}
		$stored = (string) $settings['confirmed_hash'];
		if ( '' === $stored || hash_equals( $stored, Mapping::hash( $settings ) ) ) {
			return false;
		}
		Settings::update(
			array(
				'confirmed_at'   => '',
				'confirmed_hash' => '',
			)
		);
		return true;
	}

	/**
	 * The message for a bad value, or null.
	 *
	 * @param string               $key   Field.
	 * @param mixed                $value Raw value.
	 * @param array<string, mixed> $old   Stored settings.
	 */
	private static function error_for( string $key, $value, array $old ): ?string {
		if ( 'trigger_status' === $key ) {
			return in_array( $value, array( 'processing', 'completed' ), true ) ? null : __( 'Choose Completed or Processing.', 'performant-accounting-sync-for-woocommerce' );
		}
		if ( 'contact_mode' === $key ) {
			return in_array( $value, array( 'shared', 'per_customer' ), true ) ? null : __( 'Choose one contact or a contact per customer.', 'performant-accounting-sync-for-woocommerce' );
		}
		if ( 'shared_contact_name' === $key ) {
			$len = is_string( $value ) ? mb_strlen( trim( sanitize_text_field( $value ) ) ) : 0;
			return ( $len < 1 || $len > 100 ) ? __( 'Enter a name of 1 to 100 characters.', 'performant-accounting-sync-for-woocommerce' ) : null;
		}
		if ( $value === $old['start_date'] ) {
			return null;
		}
		$date = is_string( $value ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, wp_timezone() ) : false;
		if ( ! $date || $date->format( 'Y-m-d' ) !== $value ) {
			return __( 'Enter a date.', 'performant-accounting-sync-for-woocommerce' );
		}
		$now   = ( new \DateTimeImmutable( '@' . Clock::now() ) )->setTimezone( wp_timezone() );
		$today = $now->format( 'Y-m-d' );
		if ( $value < $now->modify( '-30 days' )->format( 'Y-m-d' ) ) {
			return __( 'The start date can go back at most 30 days.', 'performant-accounting-sync-for-woocommerce' );
		}
		if ( $value > $today ) {
			return __( 'Choose today or an earlier date.', 'performant-accounting-sync-for-woocommerce' );
		}
		if ( '' !== $old['removed_before'] && $value < $old['removed_before'] ) {
			/* translators: %s: a date. */
			return sprintf( __( "Records before %s were removed, so the start date can't be earlier.", 'performant-accounting-sync-for-woocommerce' ), $old['removed_before'] );
		}
		return null;
	}

	/**
	 * One table row; the cell is already escaped.
	 *
	 * @param string $id    The control's id.
	 * @param string $label Row label.
	 * @param string $cell  Escaped HTML.
	 */
	private static function row( string $id, string $label, string $cell ): void {
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>' . $cell . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built by this class, escaped there.
	}

	/**
	 * The trigger select.
	 *
	 * @param string $current Stored status.
	 */
	private static function trigger( string $current ): string {
		$html = '<select id="perfacct-trigger" name="trigger_status">';
		foreach ( array(
			'completed'  => __( 'Completed', 'performant-accounting-sync-for-woocommerce' ),
			'processing' => __( 'Processing', 'performant-accounting-sync-for-woocommerce' ),
		) as $value => $label ) {
			$html .= '<option value="' . esc_attr( $value ) . '"' . selected( $current, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $html . '</select><p class="description">' . esc_html__( 'Orders already past this status are not sent until you press Find past orders and refunds.', 'performant-accounting-sync-for-woocommerce' ) . '</p>';
	}

	/**
	 * The start date input.
	 *
	 * @param string $current Stored date or ''.
	 */
	private static function start_date( string $current ): string {
		$help = __( 'Orders and refunds created before this date are never sent. It can go back at most 30 days.', 'performant-accounting-sync-for-woocommerce' );
		if ( '' === $current ) {
			$help = __( 'Set when you first switch syncing on.', 'performant-accounting-sync-for-woocommerce' ) . ' ' . $help;
		}
		return '<input type="date" id="perfacct-start" name="start_date" value="' . esc_attr( $current ) . '"><p class="description">' . esc_html( $help ) . '</p>';
	}

	/**
	 * The contact choice: one shared contact (default) or one per customer, each with what it sends (§13).
	 *
	 * @param string $name Stored shared name.
	 * @param string $mode Stored contact mode.
	 */
	private static function contact( string $name, string $mode ): string {
		$shared   = __( "Sent: the shared contact's name, once; each invoice and credit note's reference, date, currency, line descriptions, quantities, amounts, account codes, tax rates and tax amounts.", 'performant-accounting-sync-for-woocommerce' );
		$customer = __( "Sent: on a customer's first order, the billing name or company, email and billing address as a contact; then, as above, each invoice and credit note's reference, date, currency, line descriptions, quantities, amounts, account codes, tax rates and tax amounts. The site keeps only a hash of the email and the Xero contact id.", 'performant-accounting-sync-for-woocommerce' );
		return '<p><label><input type="radio" name="contact_mode" value="shared"' . checked( 'per_customer' !== $mode, true, false ) . '> '
			. esc_html__( 'One contact for all orders, named:', 'performant-accounting-sync-for-woocommerce' )
			. ' <input type="text" id="perfacct-shared-name" name="shared_contact_name" class="regular-text" maxlength="100" required value="' . esc_attr( $name ) . '"></label></p>'
			. '<p class="description" data-perfacct-sent>' . esc_html( $shared ) . '</p>'
			. '<p><label><input type="radio" name="contact_mode" value="per_customer"' . checked( 'per_customer', $mode, false ) . '> '
			. esc_html__( 'A contact per customer', 'performant-accounting-sync-for-woocommerce' ) . '</label></p>'
			. '<p class="description" data-perfacct-sent-customer>' . esc_html( $customer ) . '</p>';
	}

	/**
	 * The Keep data checkbox.
	 */
	private static function keep_data(): string {
		return '<input type="hidden" name="keep_data" value="0"><label><input type="checkbox" id="perfacct-keep-data" name="keep_data" value="1"' . checked( Settings::keep_data(), true, false ) . '> '
			. esc_html__( 'Keep data when the plugin is deleted', 'performant-accounting-sync-for-woocommerce' ) . '</label>'
			. '<p class="description">' . esc_html__( 'Keeps the settings, records and event log. The Xero client secret and tokens are always deleted.', 'performant-accounting-sync-for-woocommerce' ) . '</p>';
	}

	/**
	 * "Settings saved." after Save, from the address the script sends the browser to.
	 */
	private static function saved_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks a message to show.
		$saved = isset( $_GET['perfacct_saved'] ) && is_string( $_GET['perfacct_saved'] ) ? sanitize_key( wp_unslash( $_GET['perfacct_saved'] ) ) : '';
		if ( '' === $saved ) {
			return;
		}
		$text = __( 'Settings saved.', 'performant-accounting-sync-for-woocommerce' );
		if ( 'cleared' === $saved ) {
			$text .= ' ' . __( 'The contact name changed, so sending is paused until you preview and confirm again.', 'performant-accounting-sync-for-woocommerce' );
		}
		echo '<div class="notice notice-success inline" data-perfacct-notice><p>' . esc_html( $text ) . '</p></div>';
	}
}

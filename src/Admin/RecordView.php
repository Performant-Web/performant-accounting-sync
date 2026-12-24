<?php
/**
 * One record as the owner reads it: its status label, reason, fix, Xero link and row buttons (SPEC F5).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Admin;

use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Xero\Lists;

/**
 * A helper of the Reconciliation tab and the order box; no state, no queries beyond one Ledger::find().
 */
final class RecordView {

	/**
	 * The stored statuses with their labels (F4 Record statuses).
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'waiting'          => __( 'Waiting', 'performant-accounting-sync-for-woocommerce' ),
			'waiting_order'    => __( 'Waiting for the order', 'performant-accounting-sync-for-woocommerce' ),
			'needs_mapping'    => __( 'Needs mapping', 'performant-accounting-sync-for-woocommerce' ),
			'sending'          => __( 'Sending', 'performant-accounting-sync-for-woocommerce' ),
			'needs_check'      => __( 'Needs checking', 'performant-accounting-sync-for-woocommerce' ),
			'created'          => __( 'In Xero (draft)', 'performant-accounting-sync-for-woocommerce' ),
			'created_mismatch' => __( 'In Xero, total differs', 'performant-accounting-sync-for-woocommerce' ),
			'found_existing'   => __( 'Already in Xero', 'performant-accounting-sync-for-woocommerce' ),
			'failed'           => __( 'Failed', 'performant-accounting-sync-for-woocommerce' ),
			'needs_manual'     => __( 'Needs a hand entry', 'performant-accounting-sync-for-woocommerce' ),
			'skipped'          => __( 'Not sent', 'performant-accounting-sync-for-woocommerce' ),
			'handled'          => __( 'Handled outside', 'performant-accounting-sync-for-woocommerce' ),
		);
	}

	/**
	 * One status label.
	 *
	 * @param string $status Stored status.
	 */
	public static function label( string $status ): string {
		return self::labels()[ $status ] ?? $status;
	}

	/**
	 * The trigger status's WooCommerce label.
	 */
	public static function trigger_label(): string {
		$trigger  = (string) Settings::get()['trigger_status'];
		$statuses = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();
		return (string) ( $statuses[ 'wc-' . $trigger ] ?? $trigger );
	}

	/**
	 * A reason in words (F4 Eligibility).
	 *
	 * @param string $reason Stored reason.
	 */
	public static function reason_text( string $reason ): string {
		$trigger = self::trigger_label();
		$words   = array(
			'before_start'   => __( 'created before the start date', 'performant-accounting-sync-for-woocommerce' ),
			'currency'       => __( "currency differs from the organisation's base currency", 'performant-accounting-sync-for-woocommerce' ),
			'zero_total'     => __( 'the total is 0', 'performant-accounting-sync-for-woocommerce' ),
			/* translators: %s: the trigger status. */
			'status_changed' => sprintf( __( 'its status is no longer %s or Completed', 'performant-accounting-sync-for-woocommerce' ), $trigger ),
			'deleted'        => __( 'deleted or in the trash', 'performant-accounting-sync-for-woocommerce' ),
			'total_differs'  => __( "the entry's total would differ from the order's", 'performant-accounting-sync-for-woocommerce' ),
			'no_lines'       => __( 'the refund has no lines', 'performant-accounting-sync-for-woocommerce' ),
			'order_handled'  => __( 'its order was handled outside', 'performant-accounting-sync-for-woocommerce' ),
			'order_removed'  => __( 'its order was removed', 'performant-accounting-sync-for-woocommerce' ),
		);
		return $words[ $reason ] ?? $reason;
	}

	/**
	 * The label and fix text of a record.
	 *
	 * @param array<string, mixed> $record A ledger row.
	 * @return array{label:string,fix:string,link?:array{text:string,url:string}}
	 */
	public static function record_view( array $record ): array {
		$status = (string) $record['status'];
		$out    = array(
			'label' => self::label( $status ),
			'fix'   => '',
		);
		$reason = (string) ( $record['reason'] ?? '' );
		switch ( $status ) {
			case 'waiting':
				$out['fix'] = ! empty( $record['lookup_first'] ) ? __( 'Check in Xero pending', 'performant-accounting-sync-for-woocommerce' ) : '';
				break;
			case 'waiting_order':
				/* translators: %s: the order's id. */
				$out['fix'] = sprintf( __( 'Sent after order %s is recorded and in Xero.', 'performant-accounting-sync-for-woocommerce' ), (string) $record['order_id'] );
				break;
			case 'needs_mapping':
				$out['fix']  = __( 'Map the missing tax set or account.', 'performant-accounting-sync-for-woocommerce' );
				$out['link'] = array(
					'text' => __( 'Mapping and preview', 'performant-accounting-sync-for-woocommerce' ),
					'url'  => admin_url( 'admin.php?page=performant-accounting&tab=mapping' ),
				);
				break;
			case 'needs_check':
				/* translators: %s: the entry's reference. */
				$out['fix'] = sprintf( __( 'Look in Xero for %s.', 'performant-accounting-sync-for-woocommerce' ), (string) $record['reference'] );
				break;
			case 'created':
			case 'found_existing':
				$url = self::xero_url( $record );
				if ( '' !== $url ) {
					$out['link'] = array(
						'text' => __( 'Open in Xero', 'performant-accounting-sync-for-woocommerce' ),
						'url'  => $url,
					);
				}
				break;
			case 'created_mismatch':
				/* translators: 1: Xero's total, 2: the document's total. */
				$out['fix'] = sprintf( __( 'Xero shows %1$s, the document is %2$s. Correct the draft in Xero, then Mark resolved.', 'performant-accounting-sync-for-woocommerce' ), (string) $record['xero_total'], (string) $record['wc_total'] );
				break;
			case 'failed':
				$out['fix'] = (string) ( $record['message'] ?? '' );
				break;
			case 'needs_manual':
				$out['fix'] = __( 'Create this entry in Xero by hand, then Mark handled.', 'performant-accounting-sync-for-woocommerce' ) . ( '' !== $reason ? ' (' . self::reason_text( $reason ) . ')' : '' );
				break;
			case 'skipped':
				$out['fix'] = self::skipped_text( $record, $reason );
				break;
			case 'handled':
				$user       = ! empty( $record['handled_by'] ) ? get_userdata( (int) $record['handled_by'] ) : false;
				$out['fix'] = trim( ( $user ? (string) $user->display_name . ', ' : '' ) . (string) $record['updated_at'] . ' UTC' );
				break;
		}
		return $out;
	}

	/**
	 * Why a record was not sent, in words.
	 *
	 * @param array<string, mixed> $record A ledger row.
	 * @param string               $reason Stored reason.
	 */
	private static function skipped_text( array $record, string $reason ): string {
		if ( 'order_skipped' !== $reason ) {
			return self::reason_text( $reason );
		}
		$order = Ledger::find( (string) $record['tenant_id'], 'order', (int) $record['order_id'] );
		$why   = null !== $order ? self::reason_text( (string) ( $order['reason'] ?? '' ) ) : '';
		/* translators: %s: the order's reason. */
		return sprintf( __( 'its order was not sent (%s)', 'performant-accounting-sync-for-woocommerce' ), $why );
	}

	/**
	 * The link to the entry in Xero. Xero's deep-link form for an invoice or credit note; the organisation's short code
	 * (kept by Lists) is used when known, otherwise Xero opens the entry in the organisation last used.
	 *
	 * @see https://developer.xero.com/documentation/guides/how-to-guides/deep-link-to-xero/
	 * @param array<string, mixed> $record A ledger row.
	 */
	public static function xero_url( array $record ): string {
		$id = (string) ( $record['xero_id'] ?? '' );
		if ( '' === $id || 1 !== preg_match( '/^[0-9a-f-]{36}$/i', $id ) ) {
			return '';
		}
		$path = 'refund' === $record['doc_type'] ? '/AccountsReceivable/ViewCreditNote.aspx?creditNoteID=' : '/AccountsReceivable/View.aspx?InvoiceID=';
		$code = (string) ( Lists::organisation()['short_code'] ?? '' );
		if ( '' === $code ) {
			return 'https://go.xero.com' . $path . $id;
		}
		return 'https://go.xero.com/organisationlogin/default.aspx?shortcode=' . rawurlencode( $code ) . '&redirecturl=' . rawurlencode( $path . $id );
	}

	/**
	 * The tags the action buttons use.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function button_tags(): array {
		return array(
			'a'      => array(
				'href'  => true,
				'class' => true,
			),
			'button' => array(
				'type'                  => true,
				'class'                 => true,
				'data-perfacct-action'  => true,
				'data-perfacct-version' => true,
				'data-perfacct-confirm' => true,
			),
		);
	}

	/**
	 * The row's buttons: only for statuses the action allows; another organisation's rows get Mark handled on `needs_check` only.
	 *
	 * @param array<string, mixed> $row     Ledger row.
	 * @param array<string, mixed> $r       The row as shown.
	 * @param bool                 $current Whether it is the current organisation's.
	 */
	public static function actions_html( array $row, array $r, bool $current ): string {
		$status = (string) $row['status'];
		$out    = array();
		if ( $current && 'order' === $r['doc_type'] ) {
			$url   = admin_url( 'admin.php?page=' . Screen::SLUG . '&tab=mapping&perfacct_order=' . (int) $row['doc_id'] );
			$out[] = '<a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Preview', 'performant-accounting-sync-for-woocommerce' ) . '</a>';
		}
		$buttons = array();
		if ( $current ) {
			$buttons = array(
				'retry'       => array( 'failed' ),
				'look-again'  => array( 'needs_check' ),
				'send-anyway' => array( 'needs_check' ),
			);
		}
		$buttons['handled'] = 'needs_check' === $status || $current ? array( 'failed', 'needs_manual', 'needs_check', 'needs_mapping', 'waiting_order' ) : array();
		if ( $current && ( 'created_mismatch' === $status || 'none' !== $r['wc_change'] ) && ! $r['resolved'] && in_array( $status, array( 'created_mismatch', 'created', 'found_existing' ), true ) ) {
			$buttons['resolve'] = array( $status );
		}
		if ( $current && in_array( $status, array( 'created', 'created_mismatch', 'found_existing' ), true ) && in_array( $row['xero_status'] ?? '', array( 'DELETED', 'VOIDED' ), true ) ) {
			$buttons['create-again'] = array( $status );
		}
		$labels = array(
			'create-again' => __( 'Create again', 'performant-accounting-sync-for-woocommerce' ),
			'retry'        => __( 'Retry', 'performant-accounting-sync-for-woocommerce' ),
			'look-again'   => __( 'Look again', 'performant-accounting-sync-for-woocommerce' ),
			'send-anyway'  => __( 'Send anyway', 'performant-accounting-sync-for-woocommerce' ),
			'handled'      => __( 'Mark handled', 'performant-accounting-sync-for-woocommerce' ),
			'resolve'      => __( 'Mark resolved', 'performant-accounting-sync-for-woocommerce' ),
		);
		foreach ( $buttons as $action => $statuses ) {
			if ( ! in_array( $status, $statuses, true ) ) {
				continue;
			}
			$confirm = '';
			if ( 'send-anyway' === $action ) {
				/* translators: %s: the document. */
				$confirm = ' data-perfacct-confirm="' . esc_attr( sprintf( __( 'Create a new draft for %s? Only do this if it is not in Xero.', 'performant-accounting-sync-for-woocommerce' ), (string) $r['document'] ) ) . '"';
			}
			if ( 'create-again' === $action ) {
				$was = 'VOIDED' === $row['xero_status'] ? __( 'voided', 'performant-accounting-sync-for-woocommerce' ) : __( 'deleted', 'performant-accounting-sync-for-woocommerce' );
				/* translators: 1: Xero number, 2: deleted or voided, 3: the document. */
				$confirm = ' data-perfacct-confirm="' . esc_attr( sprintf( __( 'Xero shows %1$s as %2$s. Create a new draft for %3$s?', 'performant-accounting-sync-for-woocommerce' ), (string) $row['xero_number'], $was, (string) $r['document'] ) ) . '"';
			}
			$out[] = '<button type="button" class="button" data-perfacct-action="POST /records/' . (int) $r['id'] . '/' . $action . '" data-perfacct-version="' . (int) $r['version'] . '"' . $confirm . '>' . esc_html( $labels[ $action ] ) . '</button>';
		}
		return implode( ' ', $out );
	}

	/**
	 * The fix text with its link.
	 *
	 * @param string               $fix  Text.
	 * @param array<string, mixed> $view record_view().
	 */
	public static function fix_html( string $fix, array $view ): string {
		$html = esc_html( $fix );
		if ( isset( $view['link'] ) ) {
			$blank = 'Open in Xero' === $view['link']['text'] ? ' target="_blank" rel="noopener noreferrer"' : '';
			$html .= ( '' !== $html ? ' ' : '' ) . '<a href="' . esc_url( $view['link']['url'] ) . '"' . $blank . '>' . esc_html( $view['link']['text'] ) . '</a>';
		}
		return $html;
	}
}

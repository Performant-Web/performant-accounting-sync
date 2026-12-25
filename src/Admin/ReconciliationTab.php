<?php
/**
 * The Reconciliation tab: counts for a period and the list of records, read-only (SPEC F5).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Admin;

use DateTimeImmutable;
use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Status;
use Performant\AccountingSync\Xero\OAuth;
use WP_Error;

/**
 * Renders the tab and parses its filters, which GET /records shares.
 */
final class ReconciliationTab {

	/**
	 * The filters from a query, with defaults, or the first bad field.
	 *
	 * @param array<string, mixed> $input status, change, from, to, tenant, page.
	 * @return array{filters:array{tenant:string,from:string,to:string,status:string,change:bool},page:int,range:array{from:string,to:string}}|WP_Error
	 */
	public static function parse( array $input ) {
		$status = isset( $input['status'] ) ? (string) $input['status'] : '';
		if ( '' !== $status && ! isset( RecordView::labels()[ $status ] ) ) {
			return self::invalid( 'status' );
		}
		$page = isset( $input['page'] ) ? (string) $input['page'] : '1';
		if ( 1 !== preg_match( '/^[0-9]+$/', $page ) || (int) $page < 1 ) {
			return self::invalid( 'page' );
		}
		$zone = wp_timezone();
		$to   = (string) ( $input['to'] ?? '' );
		$from = (string) ( $input['from'] ?? '' );
		foreach ( array(
			'from' => $from,
			'to'   => $to,
		) as $field => $value ) {
			$date = '' === $value ? false : DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $zone );
			if ( '' !== $value && ( false === $date || $date->format( 'Y-m-d' ) !== $value ) ) {
				return self::invalid( $field );
			}
		}
		$today = ( new DateTimeImmutable( '@' . Clock::now() ) )->setTimezone( $zone );
		$to    = '' === $to ? $today->format( 'Y-m-d' ) : $to;
		$from  = '' === $from ? $today->modify( '-30 days' )->format( 'Y-m-d' ) : $from;
		$start = DateTimeImmutable::createFromFormat( '!Y-m-d', $from, $zone );
		$end   = DateTimeImmutable::createFromFormat( '!Y-m-d', $to, $zone );
		if ( false === $start || false === $end ) {
			return self::invalid( 'from' );
		}
		$utc     = new \DateTimeZone( 'UTC' );
		$tenant  = isset( $input['tenant'] ) ? (string) $input['tenant'] : '';
		$current = OAuth::tenant();
		if ( '' === $tenant ) {
			$tenant = null !== $current ? $current['id'] : Ledger::newest_tenant();
		}
		return array(
			'filters' => array(
				'tenant' => $tenant,
				'from'   => $start->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
				'to'     => $end->modify( '+1 day -1 second' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
				'status' => $status,
				'change' => '1' === ( (string) ( $input['change'] ?? '' ) ),
			),
			'page'    => (int) $page,
			'range'   => array(
				'from' => $from,
				'to'   => $to,
			),
		);
	}

	/**
	 * A bad field.
	 *
	 * @param string $field The field.
	 */
	private static function invalid( string $field ): WP_Error {
		return new WP_Error(
			'perfacct_invalid',
			'That filter is not valid.',
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}

	/**
	 * One record as the list and GET /records show it.
	 *
	 * @param array<string, mixed> $row A ledger row.
	 * @return array<string, mixed>
	 */
	public static function row( array $row ): array {
		$view = RecordView::record_view( $row );
		// A refund links to its order. The URL is built from the id: loading 50 orders would cost queries.
		$id  = (int) ( 'refund' === $row['doc_type'] ? $row['order_id'] : $row['doc_id'] );
		$url = 'yes' === get_option( 'woocommerce_custom_orders_table_enabled' )
			? admin_url( 'admin.php?page=wc-orders&action=edit&id=' . $id )
			: admin_url( 'post.php?post=' . $id . '&action=edit' );
		return array(
			'id'           => (int) $row['id'],
			'version'      => (int) $row['version'],
			'doc_type'     => (string) $row['doc_type'],
			'document'     => (string) $row['doc_number'],
			'document_url' => $url,
			'date'         => (string) $row['doc_date'],
			'wc_total'     => (string) $row['wc_total'],
			'xero_number'  => (string) ( $row['xero_number'] ?? '' ),
			'xero_url'     => RecordView::xero_url( $row ),
			'xero_status'  => (string) ( $row['xero_status'] ?? '' ),
			'xero_total'   => null === $row['xero_total'] ? '' : (string) $row['xero_total'],
			'status'       => (string) $row['status'],
			'label'        => $view['label'],
			'fix'          => $view['fix'],
			'reason'       => (string) ( $row['reason'] ?? '' ),
			'wc_change'    => (string) $row['wc_change'],
			'resolved'     => ! empty( $row['resolved_at'] ),
		);
	}

	/**
	 * One row's HTML, for the page to put in place of the row an action changed.
	 *
	 * @param array<string, mixed> $row Ledger row.
	 */
	public static function row_html( array $row ): string {
		$tenant = OAuth::tenant();
		ob_start();
		self::table_row( $row, null !== $tenant && $tenant['id'] === $row['tenant_id'] );
		return (string) ob_get_clean();
	}

	/**
	 * The tab.
	 */
	public static function render(): void {
		$tenant = OAuth::tenant();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters.
		$query         = wp_unslash( array_map( static fn( $v ) => is_string( $v ) ? $v : '', $_GET ) );
		$query['page'] = $query['paged'] ?? '1';
		$parsed        = self::parse( $query );
		if ( $parsed instanceof WP_Error ) {
			$parsed = self::parse( array() );
		}
		if ( ! is_array( $parsed ) ) {
			return;
		}
		$f      = $parsed['filters'];
		$custom = isset( $query['from'] ) || isset( $query['to'] ) || isset( $query['status'] ) || isset( $query['change'] );
		self::form( $parsed );
		$counts = Ledger::counts( $f['tenant'], $f['from'], $f['to'] );
		if ( ! $counts && ! $custom ) {
			if ( 0 === array_sum( array_column( Ledger::summary( $f['tenant'] ), 'n' ) ) ) {
				self::empty_state();
				return;
			}
		}
		self::counts( $counts, $parsed );
		$page = Ledger::page( $f, $parsed['page'] );
		self::check_button( $page['rows'], null === $tenant || $tenant['id'] === $f['tenant'] );
		self::table( $page['rows'], null === $tenant || $tenant['id'] === $f['tenant'] );
		self::pagination( $page['total'], $parsed );
	}

	/**
	 * The Check in Xero button, when connected and the page has a row with an entry.
	 *
	 * @param array<int, array<string, mixed>> $rows    Ledger rows of the page.
	 * @param bool                             $current Whether they are the current organisation's.
	 */
	private static function check_button( array $rows, bool $current ): void {
		$ids = array();
		foreach ( $rows as $row ) {
			if ( ! empty( $row['xero_id'] ) && in_array( $row['status'], array( 'created', 'created_mismatch', 'found_existing' ), true ) ) {
				$ids[] = (int) $row['id'];
			}
		}
		if ( ! $current || ! $ids || ! OAuth::client() ) {
			return;
		}
		echo '<p><button type="button" class="button" data-perfacct-check-ids="' . esc_attr( (string) wp_json_encode( array_slice( $ids, 0, 50 ) ) ) . '">' . esc_html__( 'Check in Xero', 'performant-accounting-sync-for-woocommerce' ) . '</button></p>';
	}

	/**
	 * Nothing recorded yet.
	 */
	private static function empty_state(): void {
		$status = RecordView::trigger_label();
		/* translators: %s: the trigger status. */
		echo '<p data-perfacct-empty>' . esc_html( sprintf( __( 'Nothing recorded yet. Orders appear here when they reach %s.', 'performant-accounting-sync-for-woocommerce' ), $status ) ) . '</p>';
	}

	/**
	 * The filter form (a GET, so a link is a filter).
	 *
	 * @param array{filters:array<string, mixed>,range:array{from:string,to:string}} $parsed Parsed filters.
	 */
	private static function form( array $parsed ): void {
		$seen = (array) ( Settings::state()['orgs_seen'] ?? array() );
		echo '<form method="get" class="perfacct-filters"><input type="hidden" name="page" value="' . esc_attr( Screen::SLUG ) . '"><input type="hidden" name="tab" value="reconciliation">';
		echo '<select name="status" aria-label="' . esc_attr__( 'Status', 'performant-accounting-sync-for-woocommerce' ) . '"><option value="">' . esc_html__( 'All statuses', 'performant-accounting-sync-for-woocommerce' ) . '</option>';
		foreach ( RecordView::labels() as $key => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $key ), selected( $parsed['filters']['status'], $key, false ), esc_html( $label ) );
		}
		echo '</select> ';
		echo '<label><input type="checkbox" name="change" value="1"' . checked( $parsed['filters']['change'], true, false ) . '> ' . esc_html__( 'Unresolved changes', 'performant-accounting-sync-for-woocommerce' ) . '</label> ';
		printf( '<input type="date" name="from" value="%s" aria-label="%s"> ', esc_attr( $parsed['range']['from'] ), esc_attr__( 'From', 'performant-accounting-sync-for-woocommerce' ) );
		printf( '<input type="date" name="to" value="%s" aria-label="%s"> ', esc_attr( $parsed['range']['to'] ), esc_attr__( 'To', 'performant-accounting-sync-for-woocommerce' ) );
		if ( count( $seen ) > 1 || ( $seen && ! isset( $seen[ $parsed['filters']['tenant'] ] ) ) ) {
			echo '<select name="tenant" aria-label="' . esc_attr__( 'Organisation', 'performant-accounting-sync-for-woocommerce' ) . '">';
			foreach ( $seen as $id => $name ) {
				printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( (string) $id ), selected( $parsed['filters']['tenant'], (string) $id, false ), esc_html( (string) $name ) );
			}
			echo '</select> ';
		}
		echo '<button type="submit" class="button">' . esc_html__( 'Filter', 'performant-accounting-sync-for-woocommerce' ) . '</button></form>';
	}

	/**
	 * The counts per status, each linking to its filter.
	 *
	 * @param array<string, int>                                                     $counts Per status.
	 * @param array{filters:array<string, mixed>,range:array{from:string,to:string}} $parsed Parsed filters.
	 */
	private static function counts( array $counts, array $parsed ): void {
		$items = array();
		foreach ( RecordView::labels() as $key => $label ) {
			if ( ! empty( $counts[ $key ] ) ) {
				$url     = Status::tab_url(
					array(
						'status' => $key,
						'from'   => $parsed['range']['from'],
						'to'     => $parsed['range']['to'],
						'tenant' => (string) $parsed['filters']['tenant'],
					)
				);
				$items[] = sprintf( '<a href="%1$s" data-perfacct-count="%2$s">%3$s: %4$d</a>', esc_url( $url ), esc_attr( $key ), esc_html( $label ), (int) $counts[ $key ] );
			}
		}
		$allowed = array(
			'a' => array(
				'href'                => true,
				'data-perfacct-count' => true,
			),
		);
		echo '<p class="perfacct-counts">' . ( $items ? wp_kses( implode( ' &middot; ', $items ), $allowed ) : esc_html__( 'No records in this period.', 'performant-accounting-sync-for-woocommerce' ) ) . '</p>';
	}

	/**
	 * The table.
	 *
	 * @param array<int, array<string, mixed>> $rows    Ledger rows.
	 * @param bool                             $current Whether the rows belong to the current organisation (others are read-only).
	 */
	private static function table( array $rows, bool $current ): void {
		echo '<div class="perfacct-table-scroll"><table class="widefat striped perfacct-records"><thead><tr>';
		foreach ( array( 'Document', 'Date', 'WooCommerce total', 'Xero number', 'Xero total', 'Status', 'Reason or Xero\'s message', 'Actions' ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			self::table_row( $row, $current );
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="8">' . esc_html__( 'No records match.', 'performant-accounting-sync-for-woocommerce' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * One row. Actions come with the Reconciliation actions issue; a row of another organisation never has any.
	 *
	 * @param array<string, mixed> $row     Ledger row.
	 * @param bool                 $current Whether it is the current organisation's.
	 */
	public static function table_row( array $row, bool $current ): void {
		$r    = self::row( $row );
		$view = RecordView::record_view( $row );
		$name = ( 'refund' === $r['doc_type'] ? __( 'Refund', 'performant-accounting-sync-for-woocommerce' ) . ' ' : '#' ) . $r['document'];
		$doc  = '' !== $r['document_url'] ? '<a href="' . esc_url( $r['document_url'] ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name );
		$time = (int) strtotime( $r['date'] . ' UTC' );
		$xero = '' !== $r['xero_url'] ? '<a href="' . esc_url( $r['xero_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $r['xero_number'] ) . '</a>' : esc_html( $r['xero_number'] );
		if ( '' !== $r['xero_status'] && '' !== $r['xero_number'] ) {
			$xero .= '<br><small data-perfacct-xero-status>' . esc_html( $r['xero_status'] ) . '</small>';
		}
		echo '<tr data-perfacct-record="' . (int) $r['id'] . '" data-perfacct-status="' . esc_attr( $r['status'] ) . '">';
		echo '<td>' . wp_kses_post( $doc ) . '</td>';
		echo '<td>' . esc_html( (string) wp_date( get_option( 'date_format' ), $time ) ) . '</td>';
		echo '<td>' . esc_html( $r['wc_total'] ) . '</td><td>' . wp_kses_post( $xero ) . '</td><td>' . esc_html( $r['xero_total'] ) . '</td>';
		echo '<td>' . esc_html( $r['label'] ) . '</td>';
		$allowed = array(
			'a' => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
		);
		echo '<td>' . wp_kses( RecordView::fix_html( $r['fix'], $view ), $allowed ) . ( 'none' !== $r['wc_change'] ? ' ' . esc_html( sprintf( '(%s)', $r['wc_change'] ) ) : '' ) . '</td>';
		echo '<td data-perfacct-actions' . ( $current ? '' : ' data-perfacct-readonly' ) . '>' . wp_kses( RecordView::actions_html( $row, $r, $current ), RecordView::button_tags() ) . '<span class="perfacct-row-error" role="alert" data-perfacct-row-error hidden></span></td></tr>';
	}

	/**
	 * WordPress's tablenav pagination.
	 *
	 * @param int                                                                             $total  Rows over all pages.
	 * @param array{filters:array<string, mixed>,page:int,range:array{from:string,to:string}} $parsed Parsed filters.
	 */
	private static function pagination( int $total, array $parsed ): void {
		$pages = (int) ceil( $total / Ledger::PAGE_SIZE );
		if ( $pages < 2 ) {
			return;
		}
		$args  = array(
			'status' => (string) $parsed['filters']['status'],
			'change' => $parsed['filters']['change'] ? '1' : '',
			'from'   => $parsed['range']['from'],
			'to'     => $parsed['range']['to'],
			'tenant' => (string) $parsed['filters']['tenant'],
		);
		$links = paginate_links(
			array(
				'base'    => add_query_arg( array_filter( $args, static fn( $v ) => '' !== $v ) + array( 'page' => Screen::SLUG ), admin_url( 'admin.php?tab=reconciliation' ) ) . '%_%',
				'format'  => '&paged=%#%',
				'current' => $parsed['page'],
				'total'   => $pages,
			)
		);
		echo '<div class="tablenav bottom"><div class="tablenav-pages">' . wp_kses_post( (string) $links ) . '</div></div>';
	}
}

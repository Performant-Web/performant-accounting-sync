<?php
/**
 * The REST routes under performant-accounting/v1 (SPEC §9 REST, CORE C4).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync;

use Performant\AccountingSync\Admin\ReconciliationTab;
use Performant\AccountingSync\Admin\SettingsTab;
use Performant\AccountingSync\Admin\Preview;
use Performant\AccountingSync\Jobs\Runner;
use Performant\AccountingSync\Jobs\ReevaluateJob;
use Performant\AccountingSync\Jobs\BackfillJob;
use Performant\AccountingSync\Jobs\ScanJob;
use Performant\AccountingSync\Jobs\SyncJob;
use Performant\AccountingSync\Xero\Lists;
use Performant\AccountingSync\Xero\Lookup;
use Performant\AccountingSync\Xero\OAuth;
use WP_Error;
use WP_REST_Request;

/**
 * The REST base (capability, nonce, error shape) and the F1 routes. No route answers with a secret,
 * a token or the OAuth state (Must never 8).
 */
final class Rest {

	public const NAMESPACE = 'performant-accounting/v1';

	private const MAX_CREDENTIAL = 200;

	/**
	 * The capability every route needs.
	 */
	public static function capability(): string {
		/**
		 * The capability for the screen, every route and every action.
		 *
		 * @param string $capability Default `manage_woocommerce`.
		 */
		return (string) apply_filters( 'perfacct_capability', 'manage_woocommerce' );
	}

	/**
	 * Register one route. Cookie requests without the REST nonce are anonymous, so WordPress answers 401;
	 * a user without the capability gets 403.
	 *
	 * @param string               $method   HTTP method.
	 * @param non-falsy-string     $path     Path under the namespace, with a leading slash.
	 * @param callable             $callback Handler.
	 * @param array<string, mixed> $args     JSON-schema args.
	 */
	public static function route( string $method, string $path, callable $callback, array $args = array() ): void {
		register_rest_route(
			self::NAMESPACE,
			$path,
			array(
				'methods'             => $method,
				'callback'            => $callback,
				'permission_callback' => static fn() => current_user_can( self::capability() ),
				'args'                => $args,
			)
		);
	}

	/**
	 * The F1 routes, on rest_api_init.
	 */
	public static function register_routes(): void {
		// Type only: WordPress checks args before the permission callback, and a refused caller gets 401 or 403, never 400.
		$text = array( 'type' => 'string' );
		self::route(
			'POST',
			'/credentials',
			array( self::class, 'save_credentials' ),
			array(
				'client_id'     => $text,
				'client_secret' => $text,
			)
		);
		self::route( 'POST', '/connect', array( self::class, 'connect' ) );
		self::route( 'POST', '/organisation', array( self::class, 'organisation' ), array( 'tenant_id' => $text ) );
		self::route( 'POST', '/disconnect', array( self::class, 'disconnect' ) );
		self::route( 'POST', '/lists/refresh', array( self::class, 'refresh_lists' ) );
		self::route(
			'POST',
			'/mapping',
			array( self::class, 'save_mapping' ),
			array(
				'account_sales'    => $text,
				'account_shipping' => $text,
				'account_fees'     => $text,
				'tax_none'         => $text,
				'tax_map'          => array( 'type' => 'object' ),
			)
		);
		self::route( 'POST', '/scan', array( self::class, 'scan' ) );
		self::route(
			'POST',
			'/settings',
			array( self::class, 'save_settings' ),
			array(
				'trigger_status'      => $text,
				'start_date'          => $text,
				'shared_contact_name' => $text,
				'contact_mode'        => $text,
				'keep_data'           => array( 'type' => array( 'string', 'boolean' ) ),
			)
		);
		self::route( 'GET', '/preview', array( self::class, 'preview' ), array( 'order' => array( 'type' => 'integer' ) ) );
		self::route( 'POST', '/sync-on', array( self::class, 'sync_on' ) );
		self::route( 'POST', '/sync-off', array( self::class, 'sync_off' ) );
		self::route( 'POST', '/confirm', array( self::class, 'confirm' ), array( 'order' => array( 'type' => 'integer' ) ) );
		self::route( 'GET', '/status', array( self::class, 'status' ) );
		self::route( 'GET', '/records', array( self::class, 'records' ), array_fill_keys( array( 'status', 'change', 'from', 'to', 'tenant', 'page' ), array( 'type' => array( 'string', 'integer' ) ) ) );
		foreach ( array( 'retry', 'look-again', 'send-anyway', 'handled', 'resolve', 'create-again' ) as $action ) {
			self::route(
				'POST',
				'/records/(?P<id>\\d+)/' . $action,
				static fn( WP_REST_Request $request ) => self::record_action( $request, $action ),
				array( 'version' => array( 'type' => array( 'string', 'integer' ) ) )
			);
		}
		self::route( 'POST', '/records/check', array( self::class, 'check_records' ), array( 'ids' => array( 'type' => 'array' ) ) );
		self::route( 'POST', '/check-before-sending', array( self::class, 'check_before_sending' ) );
		self::route( 'POST', '/backfill', array( self::class, 'backfill' ) );
		self::route( 'POST', '/records/cleanup', array( self::class, 'cleanup' ), array( 'dry_run' => array( 'type' => array( 'boolean', 'string', 'integer' ) ) ) );
	}

	/**
	 * POST /records/cleanup: Remove old records, or with dry_run only the count (F7).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array{count:int,cutoff:string,removed:bool}|WP_Error
	 */
	public static function cleanup( WP_REST_Request $request ) {
		$tenant = OAuth::tenant();
		$dry    = in_array( $request->get_param( 'dry_run' ), array( true, 1, '1', 'true' ), true );
		if ( null === $tenant ) {
			return array(
				'count'   => 0,
				'cutoff'  => Ledger::cutoff(),
				'removed' => false,
			);
		}
		return Ledger::remove_old( $tenant['id'], $dry );
	}

	/**
	 * GET /status: the header and the connection, without a secret, token, client id or tenant id.
	 *
	 * @return array<string, mixed>
	 */
	public static function status(): array {
		$tenant = OAuth::tenant();
		return array(
			'header'       => Status::header( Lifecycle::ensure() ),
			'connected'    => null !== $tenant,
			'organisation' => self::organisation_summary(),
			'lists_ready'  => null !== $tenant && Lists::ready( $tenant['id'] ),
			'sync_on'      => Settings::sync_on(),
			'jobs'         => array( 'scan' => self::scan_progress() ),
			'counts'       => self::period_counts(),
		);
	}

	/**
	 * Counts per status for the default period of the current organisation.
	 *
	 * @return array<string, int>
	 */
	private static function period_counts(): array {
		$parsed = ReconciliationTab::parse( array() );
		return is_array( $parsed ) ? Ledger::counts( $parsed['filters']['tenant'], $parsed['filters']['from'], $parsed['filters']['to'] ) : array();
	}

	/**
	 * GET /records: a page of records with the same filters as the tab.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function records( WP_REST_Request $request ) {
		$parsed = ReconciliationTab::parse( $request->get_query_params() );
		if ( $parsed instanceof WP_Error ) {
			return $parsed;
		}
		$page = Ledger::page( $parsed['filters'], $parsed['page'] );
		return array(
			'rows'  => array_map( array( ReconciliationTab::class, 'row' ), $page['rows'] ),
			'total' => $page['total'],
			'page'  => $parsed['page'],
		);
	}

	/**
	 * POST /records/check: read Xero's status for the page's entries (F5 Check in Xero).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function check_records( WP_REST_Request $request ) {
		$ids = $request->get_param( 'ids' );
		if ( ! is_array( $ids ) || ! $ids || array_filter( $ids, static fn( $i ) => ! is_int( $i ) && ! ( is_string( $i ) && ctype_digit( $i ) ) ) ) {
			return self::error( 'perfacct_bad_ids', 'Send a list of record IDs.', 400 );
		}
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( count( $ids ) > 50 ) {
			return self::error( 'perfacct_too_many', 'Check at most 50 records at once.', 400 );
		}
		$client = OAuth::client();
		$tenant = OAuth::tenant();
		if ( ! $client || ! $tenant ) {
			return self::error( 'perfacct_not_connected', 'Connect to Xero first.', 409 );
		}
		$rows    = array_values(
			array_filter(
				array_map( array( Ledger::class, 'get' ), $ids ),
				static fn( $r ) => $r && $r['tenant_id'] === $tenant['id'] && ! empty( $r['xero_id'] ) && in_array( $r['status'], array( 'created', 'created_mismatch', 'found_existing' ), true )
			)
		);
		$result  = $rows ? Lookup::statuses( $client, $rows ) : array(
			'ok'      => true,
			'missing' => array(),
		);
		$records = array();
		foreach ( $ids as $id ) {
			$row = Ledger::get( $id );
			if ( $row ) {
				$records[] = ReconciliationTab::row( $row ) + array(
					'html'    => ReconciliationTab::row_html( $row ),
					'missing' => in_array( $id, $result['missing'], true ),
				);
			}
		}
		$answer = array( 'records' => $records );
		return $result['ok'] ? $answer : $answer + array( 'notice' => "Couldn't read from Xero; try again." );
	}

	/**
	 * POST /records/<id>/<action>: an owner action on one record (F5), answering the row again.
	 *
	 * @param WP_REST_Request $request The request.
	 * @param string          $action  retry|look-again|send-anyway|handled|resolve.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function record_action( WP_REST_Request $request, string $action ) {
		$id     = (int) $request['id'];
		$result = OwnerActions::act( $id, (int) $request->get_param( 'version' ), $action, get_current_user_id() );
		$notice = null;
		if ( $result instanceof WP_Error ) {
			if ( 'perfacct_unanswered' !== $result->get_error_code() ) {
				return $result;
			}
			$notice = $result->get_error_message();
		}
		$row    = Ledger::get( $id );
		$answer = array(
			'record' => $row ? ReconciliationTab::row( $row ) : null,
			'html'   => $row ? ReconciliationTab::row_html( $row ) : '',
			'header' => Status::header( Lifecycle::ensure() ),
		);
		return null === $notice ? $answer : $answer + array( 'notice' => $notice );
	}

	/**
	 * The scan's status and counts.
	 *
	 * @return array{status:string,done:int,total:int}
	 */
	private static function scan_progress(): array {
		$p = Runner::progress( 'scan' );
		return array(
			'status' => (string) ( $p['status'] ?? '' ),
			'done'   => (int) ( $p['done'] ?? 0 ),
			'total'  => (int) ( $p['total'] ?? 0 ),
		);
	}

	/**
	 * POST /mapping: validate and store the choices (F2).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array{saved:bool,confirmation_cleared:bool}|WP_Error
	 */
	public static function save_mapping( WP_REST_Request $request ) {
		$tenant = OAuth::tenant();
		if ( null === $tenant ) {
			return self::error( 'perfacct_not_connected', __( 'Connect to Xero first.', 'performant-accounting-sync-for-woocommerce' ), 409 );
		}
		$input = array();
		foreach ( array( 'account_sales', 'account_shipping', 'account_fees', 'tax_none', 'tax_map' ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$input[ $key ] = $request->get_param( $key );
			}
		}
		$had   = '' !== (string) Settings::get()['confirmed_hash'];
		$saved = Mapping::save( $input, $tenant['id'] );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		ReevaluateJob::start( $tenant['id'], array( 'needs_mapping', 'needs_manual' ) );
		return array(
			'saved'                => true,
			'confirmation_cleared' => $had && '' === (string) $saved['confirmed_hash'],
		);
	}

	/**
	 * POST /settings: the Settings tab's fields (F7).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array{saved:bool,confirmation_cleared:bool}|WP_Error
	 */
	public static function save_settings( WP_REST_Request $request ) {
		$input = array();
		foreach ( array( 'trigger_status', 'start_date', 'shared_contact_name', 'contact_mode', 'keep_data' ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$input[ $key ] = $request->get_param( $key );
			}
		}
		$result = SettingsTab::save( $input );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return array(
			'saved'                => true,
			'confirmation_cleared' => $result['confirmation_cleared'],
		);
	}

	/**
	 * GET /preview?order=<id>: the entry the plugin would send. No outside call, no write.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function preview( WP_REST_Request $request ) {
		$ready = self::ready_tenant();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$typed = (int) $request->get_param( 'order' );
		$data  = Preview::resolve( $typed );
		if ( null !== $data ) {
			return $data;
		}
		if ( $typed > 0 ) {
			return self::no_order();
		}
		return array(
			'empty' => true,
			'text'  => Preview::empty_text(),
		);
	}

	/**
	 * POST /sync-on: switch syncing on (F3). Nothing is sent until a preview is confirmed.
	 *
	 * @return array{sync_on:bool,start_date:string}|WP_Error
	 */
	public static function sync_on() {
		$ready = self::ready_tenant();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$settings = Settings::get();
		if ( '' === (string) $settings['account_sales'] || '' === (string) $settings['tax_none'] ) {
			return self::error( 'perfacct_mapping_incomplete', __( 'Choose the sales account and the rate for lines with no tax first.', 'performant-accounting-sync-for-woocommerce' ), 409 );
		}
		Settings::set_sync_on( true );
		if ( self::after_address_change( $ready['id'] ) ) {
			BackfillJob::start();
		}
		SyncJob::kick();
		if ( '' === (string) $settings['start_date'] ) {
			$settings = Settings::update( array( 'start_date' => wp_date( 'Y-m-d' ) ) );
		}
		return array(
			'sync_on'    => true,
			'start_date' => (string) $settings['start_date'],
		);
	}

	/**
	 * POST /sync-off: stop recording and sending; the start date and the confirmation stay.
	 *
	 * @return array{sync_on:bool}
	 */
	public static function sync_off(): array {
		Settings::set_sync_on( false );
		return array( 'sync_on' => false );
	}

	/**
	 * POST /confirm: store the confirmation for the mapping as it is, when this order's entry is complete and equal.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array{confirmed:bool}|WP_Error
	 */
	public static function confirm( WP_REST_Request $request ) {
		$ready = self::ready_tenant();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$order = wc_get_order( (int) $request->get_param( 'order' ) );
		if ( ! $order instanceof \WC_Order ) {
			return self::no_order();
		}
		$built = \Performant\AccountingSync\Builder\InvoiceBuilder::build( $order );
		if ( $built['missing'] ) {
			return self::error( 'perfacct_mapping_incomplete', __( 'Map the tax rates and accounts used by this order first.', 'performant-accounting-sync-for-woocommerce' ), 409 );
		}
		if ( ! $built['equal'] ) {
			return self::error( 'perfacct_totals_differ', __( "The entry's total differs from the order's, so this order can't be confirmed.", 'performant-accounting-sync-for-woocommerce' ), 409 );
		}
		Settings::update(
			array(
				'confirmed_at'   => Core\Clock::mysql(),
				'confirmed_hash' => Mapping::hash(),
			)
		);
		SyncJob::kick();
		return array( 'confirmed' => true );
	}

	/**
	 * Switching on again after header line 3: take the new address and look up whatever is not yet in Xero
	 * before it is sent (F4 A copied or restored site). Line 3 clears.
	 *
	 * @param string $tenant_id Organisation id.
	 * @return bool Whether line 3 was showing, so the caller finds past orders too.
	 */
	private static function after_address_change( string $tenant_id ): bool {
		$state = Settings::state();
		if ( empty( $state['address_changed_at'] ) && get_option( 'siteurl' ) === ( $state['siteurl'] ?? null ) ) {
			return false;
		}
		Settings::update_state(
			array(
				'siteurl'            => get_option( 'siteurl' ),
				'address_changed_at' => null,
			)
		);
		Ledger::flag_lookup_first( $tenant_id );
		return true;
	}

	/**
	 * POST /check-before-sending: after a restore, every record not yet in Xero is looked up there before
	 * it is sent (F7, F4 A copied or restored site).
	 *
	 * @return array{flagged:int,message:string}|WP_Error
	 */
	public static function check_before_sending() {
		$tenant = OAuth::tenant();
		if ( null === $tenant ) {
			return self::error( 'perfacct_not_connected', __( 'Connect to Xero first.', 'performant-accounting-sync-for-woocommerce' ), 409 );
		}
		$flagged = Ledger::flag_lookup_first( $tenant['id'] );
		SyncJob::kick();
		return array(
			'flagged' => $flagged,
			/* translators: %d: number of documents. */
			'message' => sprintf( _n( '%d document will be checked in Xero before it is sent.', '%d documents will be checked in Xero before they are sent.', $flagged, 'performant-accounting-sync-for-woocommerce' ), $flagged ),
		);
	}

	/**
	 * The connected tenant when its lists are read, else the 409.
	 *
	 * @return array{id:string,name:string}|WP_Error
	 */
	private static function ready_tenant() {
		$tenant = OAuth::tenant();
		if ( null === $tenant || ! Lists::ready( $tenant['id'] ) ) {
			return self::error( 'perfacct_not_connected', __( 'Connect to Xero first.', 'performant-accounting-sync-for-woocommerce' ), 409 );
		}
		return $tenant;
	}

	/**
	 * The 404 for an order id that is not an order.
	 */
	private static function no_order(): WP_Error {
		return self::error( 'perfacct_not_found', __( 'No order with that ID.', 'performant-accounting-sync-for-woocommerce' ), 404 );
	}

	/**
	 * POST /scan: start the tax-set scan.
	 *
	 * @return array{started:bool}|WP_Error
	 */
	public static function scan() {
		if ( null === OAuth::tenant() ) {
			return self::error( 'perfacct_not_connected', __( 'Connect to Xero first.', 'performant-accounting-sync-for-woocommerce' ), 409 );
		}
		if ( ! ScanJob::start() ) {
			return self::error( 'perfacct_busy', __( 'A scan is already running.', 'performant-accounting-sync-for-woocommerce' ), 409 );
		}
		return array( 'started' => true );
	}

	/**
	 * POST /backfill: find past orders and refunds that have no record (F4).
	 *
	 * @return array{started:bool}|WP_Error
	 */
	public static function backfill() {
		if ( null === Watcher::recording_tenant() ) {
			return self::error( 'perfacct_not_connected', __( 'Connect to Xero and switch syncing on first.', 'performant-accounting-sync-for-woocommerce' ), 409 );
		}
		if ( ! BackfillJob::start() ) {
			return self::error( 'perfacct_busy', __( 'Finding past orders is already running.', 'performant-accounting-sync-for-woocommerce' ), 409 );
		}
		return array( 'started' => true );
	}

	/**
	 * POST /credentials: save the client id and secret; never echo them.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array{saved:bool}|WP_Error
	 */
	public static function save_credentials( WP_REST_Request $request ) {
		$id     = trim( (string) $request->get_param( 'client_id' ) );
		$secret = trim( (string) $request->get_param( 'client_secret' ) );
		foreach ( array( $id, $secret ) as $value ) {
			if ( '' === $value || mb_strlen( $value ) > self::MAX_CREDENTIAL ) {
				return self::error( 'perfacct_invalid', __( 'Enter the client id and secret from your Xero app.', 'performant-accounting-sync-for-woocommerce' ), 400 );
			}
		}
		OAuth::save_credentials( $id, $secret );
		return array( 'saved' => true );
	}

	/**
	 * POST /connect: Xero's authorisation URL. Offered only while not connected (F1).
	 *
	 * @return array{url:string}|WP_Error
	 */
	public static function connect() {
		if ( ! Vault::has_credentials() ) {
			return self::error( 'perfacct_no_credentials', __( 'Save the client id and secret first.', 'performant-accounting-sync-for-woocommerce' ), 409 );
		}
		if ( OAuth::is_connected() ) {
			return self::error( 'perfacct_connected', __( 'Already connected. Disconnect first to change organisation.', 'performant-accounting-sync-for-woocommerce' ), 409 );
		}
		$url = OAuth::authorize_url( get_current_user_id() );
		if ( is_wp_error( $url ) ) {
			return self::error( (string) $url->get_error_code(), $url->get_error_message(), 409 );
		}
		return array( 'url' => $url );
	}

	/**
	 * POST /organisation: choose one of the organisations Xero offered.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function organisation( WP_REST_Request $request ) {
		$chosen = OAuth::choose_organisation( (string) $request->get_param( 'tenant_id' ), get_current_user_id() );
		if ( is_wp_error( $chosen ) ) {
			return self::error( 'perfacct_invalid', $chosen->get_error_message(), 400 );
		}
		$tenant = OAuth::tenant();
		return array(
			'connected'    => null !== $tenant,
			'organisation' => self::organisation_summary(),
			'lists_ready'  => null !== $tenant && Lists::ready( $tenant['id'] ),
		);
	}

	/**
	 * POST /disconnect: revoke and forget, whatever Xero answered (F1).
	 *
	 * @return array{disconnected:bool}
	 */
	public static function disconnect(): array {
		OAuth::disconnect();
		Settings::update_state( array( 'address_changed_at' => null ) );
		return array( 'disconnected' => true );
	}

	/**
	 * POST /lists/refresh: the 3 list calls. 502 when Xero, not the request, failed.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function refresh_lists() {
		$tenant = OAuth::tenant();
		$client = OAuth::client();
		if ( null === $tenant || null === $client ) {
			return self::error( 'perfacct_not_connected', __( 'Connect to Xero first.', 'performant-accounting-sync-for-woocommerce' ), 409 );
		}
		if ( ! Lists::refresh( $client, $tenant['id'] ) ) {
			return self::error( 'perfacct_xero_unreadable', Lists::ERROR_TEXT, 502 );
		}
		ReevaluateJob::start( $tenant['id'], array( 'needs_mapping' ) );
		SyncJob::kick();
		$lists = (array) ( Settings::cache()['lists'] ?? array() );
		return array(
			'organisation' => self::organisation_summary(),
			'accounts'     => count( Lists::accounts() ),
			'tax_rates'    => count( Lists::tax_rates() ),
			'read_at'      => (string) ( $lists['read_at'] ?? '' ),
		);
	}

	/**
	 * The connected organisation: its name as Xero listed it when connecting, and the base currency from the lists.
	 *
	 * @return array{name:string,base_currency:string}|null
	 */
	private static function organisation_summary(): ?array {
		$tenant = OAuth::tenant();
		if ( null === $tenant ) {
			return null;
		}
		$org = Lists::ready( $tenant['id'] ) ? Lists::organisation() : null;
		return array(
			'name'          => $tenant['name'],
			'base_currency' => null !== $org ? $org['base_currency'] : '',
		);
	}

	/**
	 * An error in CORE C4's shape: code, message, data.status.
	 *
	 * @param string $code    Error code.
	 * @param string $message For the owner.
	 * @param int    $status  HTTP status.
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}

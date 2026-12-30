<?php
/**
 * The Xero lab (SPEC §12), milestone 1: identity, connections, organisation, accounts, tax rates.
 * Dev only: tests/ never ships. Answers every request through `pre_http_request` from the JSON
 * files beside this one and refuses every host but Xero's (SPEC §6.9).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Core\Clock;
use WP_Error;

require_once __DIR__ . '/LabCrash.php';

/**
 * Static, so PHPUnit and the e2e mu-plugin share one implementation. In PHPUnit the state lives in
 * a static; with start( true ) (the mu-plugin) it lives in the option `perfacct_lab` and every request
 * is appended to wp-content/perfacct-lab-requests.jsonl.
 */
final class XeroLab {

	public const CLIENT_ID     = 'lab-client-id';
	public const CLIENT_SECRET = 'lab-client-secret';
	public const TENANT_ONE    = '11111111-1111-4111-8111-111111111111';
	public const TENANT_TWO    = '22222222-2222-4222-8222-222222222222';

	private const TOKEN_LIFETIME = 1800;

	private const ROUTES = array(
		'POST /connect/token'           => 'token',
		'POST /connect/revocation'      => 'revoke',
		'GET /connections'              => 'connections',
		'GET /api.xro/2.0/Organisation' => 'organisation',
		'GET /api.xro/2.0/Accounts'     => 'accounts',
		'GET /api.xro/2.0/TaxRates'     => 'tax_rates',
		'GET /api.xro/2.0/Contacts'     => 'contacts',
		'POST /api.xro/2.0/Contacts'    => 'contact_create',
		'POST /api.xro/2.0/Invoices'    => 'invoice_create',
		'GET /api.xro/2.0/Invoices'     => 'invoice_list',
		'POST /api.xro/2.0/CreditNotes' => 'credit_create',
		'GET /api.xro/2.0/CreditNotes'  => 'credit_list',
	);

	private const FILES = array(
		'organisation' => 'organisation.json',
		'accounts'     => 'accounts.json',
		'tax_rates'    => 'tax-rates.json',
	);

	private const NAME_TAKEN = 'The contact name %s is already assigned to another contact. The contact name must be unique across all active contacts.';

	private const ERRORS = array(
		'401' => array( 401, 'Unauthorized' ),
		'403' => array( 403, 'Forbidden' ),
		'429' => array( 429, 'Too Many Requests' ),
		'500' => array( 500, 'An error occurred' ),
	);

	/**
	 * Whether state lives in the option and the log in a file (e2e).
	 *
	 * @var bool
	 */
	private static bool $persist = false;

	/**
	 * The lab's state (PHPUnit).
	 *
	 * @var array<string, mixed>
	 */
	private static array $state = array();

	/**
	 * Requests seen (PHPUnit).
	 *
	 * @var array<int, array<string, string>>
	 */
	private static array $log = array();

	/**
	 * The request being answered: its query and decoded JSON body.
	 *
	 * @var array<string, mixed>
	 */
	private static array $request = array();

	/**
	 * Calls SPEC §6 items 2 and 7 forbid, kept across tests so the PHPUnit run can fail on them.
	 *
	 * @var array<int, array<string, string>>
	 */
	private static array $forbidden = array();

	/**
	 * The running test's name, set by the ForbiddenXeroCalls extension.
	 */
	private static string $test = '';

	/**
	 * Start answering. Call in set_up.
	 *
	 * @param bool $persist Keep state in the option and the log in a file (the mu-plugin).
	 */
	public static function start( bool $persist = false ): void {
		self::$persist = $persist;
		self::$log     = array();
		if ( ! $persist ) {
			self::$state = self::fresh_state();
		} elseif ( false === get_option( 'perfacct_lab' ) ) {
			update_option( 'perfacct_lab', self::fresh_state(), false );
		}
		add_filter( 'pre_http_request', array( self::class, 'handle' ), 1, 3 );
	}

	/**
	 * Stop answering and forget everything. Call in tear_down.
	 */
	public static function stop(): void {
		remove_filter( 'pre_http_request', array( self::class, 'handle' ), 1 );
		delete_option( 'perfacct_lab' );
		self::$state   = array();
		self::$log     = array();
		self::$persist = false;
		Clock::reset();
	}

	/**
	 * Which connections the lab lists.
	 *
	 * @param string $set `one`, `two` or `none`.
	 */
	public static function set_connections( string $set ): void {
		$state                = self::load();
		$state['connections'] = $set;
		self::save( $state );
	}

	/**
	 * Queue answers for a route, used first in, first out before the route's normal answer.
	 *
	 * @param string             $route   token, refresh, revoke, connections, organisation, accounts or tax_rates.
	 * @param array<int, string> $answers 400, 401, 403, 429, 429-day, 500, timeout, unreadable or ok.
	 */
	public static function queue( string $route, array $answers ): void {
		$state = self::load();
		foreach ( $answers as $answer ) {
			$state['queue'][ $route ][] = (string) $answer;
		}
		self::save( $state );
	}

	/**
	 * Add X-DayLimit-Remaining to every api.xero.com answer.
	 *
	 * @param int|null $remaining The value, or null for none.
	 */
	public static function day_remaining( ?int $remaining ): void {
		$state                  = self::load();
		$state['day_remaining'] = $remaining;
		self::save( $state );
	}

	/**
	 * Every request seen, in order: method, host, path, grant_type, tenant, idempotency_key, where.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function requests(): array {
		if ( ! self::$persist ) {
			return self::$log;
		}
		$lines = is_readable( self::log_file() ) ? file( self::log_file(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) : array();
		return array_map( static fn( $line ) => (array) json_decode( (string) $line, true ), $lines ? $lines : array() );
	}

	/**
	 * Every forbidden call made so far (SPEC §6 items 2 and 7): method, path, test.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function forbidden(): array {
		return self::$forbidden;
	}

	/**
	 * The forbidden calls, emptied: for a test that makes one on purpose.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function take_forbidden(): array {
		$taken           = self::$forbidden;
		self::$forbidden = array();
		return $taken;
	}

	/**
	 * Name the running test, for the forbidden-call list.
	 *
	 * @param string $test The test's name.
	 */
	public static function running_test( string $test ): void {
		self::$test = $test;
	}

	/**
	 * Whether a request to a Xero host is one the plugin must never make: an update, a delete, a
	 * payment, a bank transaction, an allocation, or any call not in the route table.
	 *
	 * @param string $method The method.
	 * @param string $path   The URL path.
	 * @param mixed  $body   The request body.
	 */
	private static function is_forbidden( string $method, string $path, $body ): bool {
		if ( 'PUT' === $method || 'DELETE' === $method ) {
			return true;
		}
		$api = '/api.xro/2.0/';
		if ( str_starts_with( $path, $api ) ) {
			$rest = substr( $path, strlen( $api ) );
			if ( 1 === preg_match( '#^(Payments|BatchPayments|BankTransactions|BankTransfers|Prepayments|Overpayments)#', $rest ) || str_contains( $path, '/Allocations' ) ) {
				return true;
			}
			if ( 'POST' === $method && 1 === preg_match( '#^(Invoices|CreditNotes|Contacts)/#', $rest ) ) {
				return true;
			}
			if ( 'POST' === $method && self::updates_an_entry( $rest, $body ) ) {
				return true;
			}
		}
		if ( isset( self::ROUTES[ $method . ' ' . $path ] ) ) {
			return false;
		}
		return ! ( 'GET' === $method && 1 === preg_match( '#^/api\.xro/2\.0/CreditNotes/[0-9a-f-]+$#i', $path ) );
	}

	/**
	 * Whether a POST body names an existing entry, which Xero treats as an update.
	 *
	 * @param string $collection The collection path after /api.xro/2.0/.
	 * @param mixed  $body       The request body.
	 */
	private static function updates_an_entry( string $collection, $body ): bool {
		$id_keys = array(
			'Invoices'    => 'InvoiceID',
			'CreditNotes' => 'CreditNoteID',
			'Contacts'    => 'ContactID',
		);
		$json    = is_string( $body ) ? json_decode( $body, true ) : null;
		if ( ! isset( $id_keys[ $collection ] ) || ! is_array( $json ) ) {
			return false;
		}
		$entries = isset( $json[ $collection ] ) && is_array( $json[ $collection ] ) ? $json[ $collection ] : array( $json );
		foreach ( $entries as $entry ) {
			if ( is_array( $entry ) && isset( $entry[ $id_keys[ $collection ] ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The `pre_http_request` filter.
	 *
	 * @param mixed                $preempt Earlier answer.
	 * @param array<string, mixed> $args    Request arguments.
	 * @param string               $url     Request URL.
	 * @return mixed
	 */
	public static function handle( $preempt, $args, $url ) {
		unset( $preempt );
		$method  = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
		$host    = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path    = (string) wp_parse_url( $url, PHP_URL_PATH );
		$headers = array_change_key_case( (array) ( $args['headers'] ?? array() ), CASE_LOWER );
		$body    = self::form( $args['body'] ?? '' );

		// Never a header value, so no token or secret reaches the log.
		self::record(
			array(
				'method'          => $method,
				'host'            => $host,
				'path'            => $path,
				'grant_type'      => $body['grant_type'] ?? '',
				'tenant'          => (string) ( $headers['xero-tenant-id'] ?? '' ),
				'idempotency_key' => (string) ( $headers['idempotency-key'] ?? '' ),
				'where'           => (string) ( self::query_of( $url )['where'] ?? '' ),
				'json'            => 'api.xero.com' === $host && is_string( $args['body'] ?? null ) ? $args['body'] : '',
			)
		);

		if ( 'xero.com' !== $host && ! str_ends_with( $host, '.xero.com' ) ) {
			return new WP_Error( 'perfacct_lab', 'The Xero lab allows no other host' );
		}
		$state = self::load();
		$route = self::ROUTES[ $method . ' ' . $path ] ?? '';
		if ( self::is_forbidden( $method, $path, $args['body'] ?? '' ) ) {
			self::$forbidden[] = array(
				'method' => $method,
				'path'   => $path,
				'test'   => self::$test,
			);
			return self::answer( 405, array( 'Message' => "Xero lab: forbidden call {$method} {$path}" ), $host, $state );
		}
		if ( '' === $route && 'GET' === $method && 1 === preg_match( '#^/api\.xro/2\.0/CreditNotes/[0-9a-f-]+$#i', $path ) ) {
			$route = 'credit_one';
		}
		if ( '' === $route ) {
			return self::answer( 404, array( 'Message' => "Xero lab: no answer for {$method} {$path}" ), $host, $state );
		}
		if ( 'token' === $route && 'refresh_token' === ( $body['grant_type'] ?? '' ) ) {
			$route = 'refresh';
		}

		$query = self::query_of( $url );
		if ( in_array( $route, array( 'invoice_list', 'credit_list' ), true ) && str_contains( (string) ( $query['where'] ?? '' ), '.StartsWith(' ) ) {
			$route = 'invoice_list' === $route ? 'invoice_label' : 'credit_label';
		}
		$json          = json_decode( is_string( $args['body'] ?? null ) ? $args['body'] : '', true );
		self::$request = array(
			'query' => $query,
			'url'   => $url,
			'json'  => is_array( $json ) ? $json : array(),
			'key'   => (string) ( $headers['idempotency-key'] ?? '' ),
		);

		$next = isset( $state['queue'][ $route ] ) ? array_shift( $state['queue'][ $route ] ) : null;
		self::save( $state );
		if ( in_array( $next, array( 'none', 'two', 'name-taken' ), true ) ) {
			return self::contacts( $route, $next, $host, $state );
		}
		if ( null !== $next && 'ok' !== $next ) {
			return self::queued( $next, $host, $state );
		}
		return self::normal( $route, $headers, $body, $host, $state );
	}

	/**
	 * The route's normal answer.
	 *
	 * @param string               $route   The route.
	 * @param array<string,string> $headers Lower-cased request headers.
	 * @param array<string,string> $body    Form fields.
	 * @param string               $host    Request host.
	 * @param array<string, mixed> $state   The lab's state.
	 * @return array<string, mixed>
	 */
	private static function normal( string $route, array $headers, array $body, string $host, array $state ): array {
		if ( 'revoke' === $route ) {
			return self::answer( 200, '', $host, $state );
		}
		if ( 'token' === $route || 'refresh' === $route ) {
			return self::issue_token( $route, $headers, $body, $host, $state );
		}
		if ( ! self::bearer_ok( $headers, $state ) ) {
			return self::error( '401', $host, $state );
		}
		if ( 'connections' === $route ) {
			return self::from_file( 'connections-' . $state['connections'] . '.json', $host, $state );
		}
		$tenant = (string) ( $headers['xero-tenant-id'] ?? '' );
		if ( ! in_array( $tenant, self::tenants( (string) $state['connections'] ), true ) ) {
			return self::error( '403', $host, $state );
		}
		if ( 'contacts' === $route || 'contact_create' === $route ) {
			return self::contacts( $route, 'ok', $host, $state );
		}
		if ( 'invoice_create' === $route || 'credit_create' === $route ) {
			return self::invoice( $host, $state, 'credit_create' === $route );
		}
		if ( 'credit_one' === $route ) {
			return self::invoices( $host, $state, true, array( basename( (string) wp_parse_url( self::$request['url'], PHP_URL_PATH ) ) ) );
		}
		if ( in_array( $route, array( 'invoice_list', 'invoice_label', 'credit_list', 'credit_label' ), true ) ) {
			return self::invoices( $host, $state, str_starts_with( $route, 'credit' ) );
		}
		return self::from_file( self::FILES[ $route ], $host, $state );
	}

	/**
	 * An invoice create: Xero computes the total from the lines (Exclusive: net plus tax), and a repeated
	 * Idempotency-Key gets the same invoice back.
	 *
	 * @param string               $host   Request host.
	 * @param array<string, mixed> $state  The lab's state.
	 * @param bool                 $credit A credit note (POST CreditNotes), kept apart from the invoices.
	 * @return array<string, mixed>
	 */
	private static function invoice( string $host, array $state, bool $credit = false ): array {
		$set = $credit ? 'credit_notes' : 'invoices';
		$key = self::$request['key'];
		self::maybe_crash( 'after_sending' );
		if ( '' !== $key && isset( $state['idem'][ $key ] ) && empty( $state['ignore_idempotency'] ) ) {
			return self::invoice_answer( $state['idem'][ $key ], $host, $state, $credit );
		}
		$json   = self::$request['json'];
		$cents  = 0;
		foreach ( (array) ( $json['LineItems'] ?? array() ) as $line ) {
			$cents += (int) round( (float) $line['Quantity'] * (float) $line['UnitAmount'] * 100 ) + (int) round( (float) $line['TaxAmount'] * 100 );
		}
		$number  = count( $state[ $set ] ?? array() ) + 1;
		$invoice = array(
			'{id}'        => sprintf( $credit ? 'b0000000-0000-4000-8000-%012d' : 'a0000000-0000-4000-8000-%012d', $number ),
			'{number}'    => ( $credit ? 'CN-' : 'INV-' ) . $number,
			'{reference}' => (string) ( $json['Reference'] ?? '' ),
			'{total}'     => number_format( ( $state['total_override'] ?? null ) ?? $cents / 100, 2, '.', '' ),
			'{contact}'   => (string) ( $json['Contact']['ContactID'] ?? '' ),
			'{status}'    => 'DRAFT',
		);
		$state[ $set ][] = $invoice;
		if ( '' !== $key ) {
			$state['idem'][ $key ] = $invoice;
		}
		self::save( $state );
		self::maybe_crash( 'after_answer' );
		return self::invoice_answer( $invoice, $host, $state, $credit );
	}

	/**
	 * GET Invoices: every stored invoice (whatever its status) whose Reference passes the where filter.
	 * Filters: `Reference=="<text>"` and `Reference.StartsWith("<text>")`, with `\"` and `\\` escapes.
	 *
	 * @param string               $host   Request host.
	 * @param array<string, mixed> $state  The lab's state.
	 * @param bool                 $credit GET CreditNotes: the credit notes, not the invoices.
	 * @return array<string, mixed>
	 */
	private static function invoices( string $host, array $state, bool $credit = false, array $only = array() ): array {
		$ids = $only ? $only : array_filter( explode( ',', (string) ( self::$request['query']['IDs'] ?? '' ) ) );
		if ( $ids ) {
			return self::by_ids( $host, $state, $credit, $ids, (bool) $only );
		}
		$where = (string) ( self::$request['query']['where'] ?? '' );
		$text  = '((?:[^"\\\\]|\\\\.)*)';
		$exact = 1 === preg_match( '/^Reference=="' . $text . '"$/', $where, $m );
		$start = ! $exact && 1 === preg_match( '/^Reference\.StartsWith\("' . $text . '"\)$/', $where, $m );
		if ( ! $exact && ! $start ) {
			return self::from_file( 'error-400.json', $host, $state );
		}
		$needle = preg_replace( '/\\\\(.)/', '$1', $m[1] );
		$found  = array();
		foreach ( (array) ( $state[ $credit ? 'credit_notes' : 'invoices' ] ?? array() ) as $invoice ) {
			$ref = $invoice['{reference}'];
			if ( $exact ? $ref === $needle : str_starts_with( $ref, $needle ) ) {
				$found[] = array(
					( $credit ? 'CreditNoteID' : 'InvoiceID' )         => $invoice['{id}'],
					( $credit ? 'CreditNoteNumber' : 'InvoiceNumber' ) => $invoice['{number}'],
					'Reference'     => $ref,
					'Type'          => $credit ? 'ACCRECCREDIT' : 'ACCREC',
					'Status'        => $invoice['{status}'] ?? 'DRAFT',
					'Total'         => $invoice['{total}'],
					'Contact'       => array( 'ContactID' => $invoice['{contact}'] ),
				);
			}
		}
		return self::answer( 200, array( $credit ? 'CreditNotes' : 'Invoices' => $found ), $host, $state );
	}

	/**
	 * A read by ids: the entries held with those ids, whatever their status (Invoices?IDs=a,b; CreditNotes/<id>).
	 *
	 * @param string               $host   Request host.
	 * @param array<string, mixed> $state  The lab's state.
	 * @param bool                 $credit Credit notes.
	 * @param array<int, string>   $ids    Ids asked for.
	 * @param bool                 $one    A read of one id: Xero answers 404 for an unknown one.
	 * @return array<string, mixed>
	 */
	private static function by_ids( string $host, array $state, bool $credit, array $ids, bool $one ): array {
		$found = array();
		foreach ( (array) ( $state[ $credit ? 'credit_notes' : 'invoices' ] ?? array() ) as $invoice ) {
			if ( in_array( $invoice['{id}'], $ids, true ) ) {
				$found[] = array(
					( $credit ? 'CreditNoteID' : 'InvoiceID' )         => $invoice['{id}'],
					( $credit ? 'CreditNoteNumber' : 'InvoiceNumber' ) => $invoice['{number}'],
					'Reference'     => $invoice['{reference}'],
					'Status'        => $invoice['{status}'] ?? 'DRAFT',
					'Total'         => $invoice['{total}'],
					'Contact'       => array( 'ContactID' => $invoice['{contact}'] ),
				);
			}
		}
		if ( $one && ! $found ) {
			return self::answer( 404, array( 'Message' => 'Not found' ), $host, $state );
		}
		return self::answer( 200, array( $credit ? 'CreditNotes' : 'Invoices' => $found ), $host, $state );
	}

	/**
	 * Plant an invoice in the lab (another installation's, deleted, hand-typed).
	 *
	 * @param string $reference Its Reference.
	 * @param string $total     Its total, e.g. 51.98.
	 * @param string $status    Its Status, e.g. AUTHORISED or DELETED.
	 * @param bool   $credit    Plant a credit note instead.
	 */
	public static function seed_invoice( string $reference, string $total, string $status = 'DRAFT', bool $credit = false ): void {
		$state          = self::load();
		$set            = $credit ? 'credit_notes' : 'invoices';
		$number         = count( $state[ $set ] ?? array() ) + 1;
		$state[ $set ][] = array(
			'{id}'        => sprintf( ( $credit ? 'c' : 'a' ) . '0000000-0000-4000-8000-%012d', $number ),
			'{number}'    => ( $credit ? 'CN-' : 'INV-' ) . $number,
			'{reference}' => $reference,
			'{total}'     => number_format( (float) $total, 2, '.', '' ),
			'{contact}'   => '',
			'{status}'    => $status,
		);
		self::save( $state );
	}

	/**
	 * Every invoice the lab holds: reference, status, total.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function invoices_held(): array {
		$out = array();
		foreach ( (array) ( self::load()['invoices'] ?? array() ) as $invoice ) {
			$out[] = array(
				'reference' => $invoice['{reference}'],
				'status'    => $invoice['{status}'] ?? 'DRAFT',
				'total'     => $invoice['{total}'],
			);
		}
		return $out;
	}

	/**
	 * Every credit note the lab holds: reference, status, total.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function credit_notes_held(): array {
		$out = array();
		foreach ( (array) ( self::load()['credit_notes'] ?? array() ) as $note ) {
			$out[] = array(
				'reference' => $note['{reference}'],
				'status'    => $note['{status}'] ?? 'DRAFT',
				'total'     => $note['{total}'],
			);
		}
		return $out;
	}

	/**
	 * Switch off Xero's Idempotency-Key handling: a repeated key then creates a second invoice.
	 *
	 * @param bool $ignore Ignore the key.
	 */
	public static function ignore_idempotency( bool $ignore ): void {
		$state                       = self::load();
		$state['ignore_idempotency'] = $ignore;
		self::save( $state );
	}

	/**
	 * Throw a LabCrash once at a named point, as a dead PHP process would.
	 *
	 * @param string $point after_sending (the POST arrives, nothing stored), after_answer (stored, no answer returned) or after_record (the record is written).
	 */
	public static function crash_at( string $point ): void {
		if ( 'after_record' === $point ) {
			add_action(
				'perfacct_entry_created',
				static function () {
					remove_all_actions( 'perfacct_entry_created' );
					throw new LabCrash( 'after_record' );
				}
			);
			return;
		}
		$state          = self::load();
		$state['crash'] = $point;
		self::save( $state );
	}

	/**
	 * Throw the pending crash if it is for this point.
	 *
	 * @param string $point The point reached.
	 * @throws LabCrash When the crash is set for it.
	 */
	private static function maybe_crash( string $point ): void {
		$state = self::load();
		if ( ( $state['crash'] ?? '' ) === $point ) {
			$state['crash'] = '';
			self::save( $state );
			throw new LabCrash( esc_html( $point ) );
		}
	}

	/**
	 * The invoice fixture filled in.
	 *
	 * @param array<string,string> $invoice Placeholders.
	 * @param string               $host    Request host.
	 * @param array<string, mixed> $state   The lab's state.
	 * @param bool                 $credit  The credit note fixture.
	 * @return array<string, mixed>
	 */
	private static function invoice_answer( array $invoice, string $host, array $state, bool $credit = false ): array {
		return self::from_file( $credit ? 'creditnote-created.json' : 'invoice-created.json', $host, $state, $invoice );
	}

	/**
	 * Make the lab compute this total for every new invoice, whatever the lines say (null: compute it).
	 *
	 * @param string|null $total Total, e.g. 52.00.
	 */
	public static function invoice_total( ?string $total ): void {
		$state                   = self::load();
		$state['total_override'] = null === $total ? null : (float) $total;
		self::save( $state );
	}

	/**
	 * The contact routes: a lookup by exact name, or a create (same idempotency key, same answer).
	 *
	 * @param string               $route contacts or contact_create.
	 * @param string               $mode  ok, none, two or name-taken.
	 * @param string               $host  Request host.
	 * @param array<string, mixed> $state The lab's state.
	 * @return array<string, mixed>
	 */
	private static function contacts( string $route, string $mode, string $host, array $state ): array {
		$all = $state['contacts'];
		if ( 'contacts' === $route ) {
			$where = (string) ( self::$request['query']['where'] ?? '' );
			$name  = preg_match( '/^Name=="((?:[^"\\\\]|\\\\.)*)"$/', $where, $m ) ? str_replace( '\\"', '"', $m[1] ) : null;
			$found = 'none' === $mode ? array() : array_values( array_filter( $all, static fn( $c ) => $c['Name'] === $name ) );
			if ( 'two' === $mode && null !== $name ) {
				$found[] = array(
					'ContactID' => 'c0000000-0000-4000-8000-000000000002',
					'Name'      => $name,
				);
			}
			usort( $found, static fn( $a, $b ) => strcmp( $a['Name'] . $a['ContactID'], $b['Name'] . $b['ContactID'] ) );
			return self::answer( 200, array( 'Contacts' => $found ), $host, $state );
		}
		$key  = self::$request['key'];
		$name = (string) ( self::$request['json']['Name'] ?? '' );
		if ( '' !== $key && isset( $state['idem'][ $key ] ) ) {
			return self::answer( 200, array( 'Contacts' => array( $state['idem'][ $key ] ) ), $host, $state );
		}
		if ( 'name-taken' === $mode ) {
			$body = array( 'Elements' => array( array( 'ValidationErrors' => array( array( 'Message' => sprintf( self::NAME_TAKEN, $name ) ) ) ) ) );
			return self::answer( 400, $body, $host, $state );
		}
		$contact              = array(
			'ContactID' => sprintf( 'c0000000-0000-4000-8000-%012d', count( $all ) + 1 ),
			'Name'      => $name,
		);
		$state['contacts'][]  = $contact;
		if ( '' !== $key ) {
			$state['idem'][ $key ] = $contact;
		}
		self::save( $state );
		return self::answer( 200, array( 'Contacts' => array( $contact ) ), $host, $state );
	}

	/**
	 * Token exchange or refresh.
	 *
	 * @param string               $route   token or refresh.
	 * @param array<string,string> $headers Lower-cased request headers.
	 * @param array<string,string> $body    Form fields.
	 * @param string               $host    Request host.
	 * @param array<string, mixed> $state   The lab's state.
	 * @return array<string, mixed>
	 */
	private static function issue_token( string $route, array $headers, array $body, string $host, array $state ): array {
		$basic = 'Basic ' . base64_encode( self::CLIENT_ID . ':' . self::CLIENT_SECRET ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth.
		if ( ( $headers['authorization'] ?? '' ) !== $basic ) {
			return self::answer( 400, array( 'error' => 'invalid_client' ), $host, $state );
		}
		if ( 'refresh' === $route && ( $body['refresh_token'] ?? '' ) !== 'lab-refresh-' . $state['counter'] ) {
			return self::answer( 400, array( 'error' => 'invalid_grant' ), $host, $state );
		}
		++$state['counter'];
		$state['issued_at'] = Clock::now();
		self::save( $state );
		$file = 'refresh' === $route ? 'token-refresh.json' : 'token.json';
		return self::from_file( $file, $host, $state, array( '{n}' => (string) $state['counter'] ) );
	}

	/**
	 * Whether the Authorization header is the latest, unexpired access token.
	 *
	 * @param array<string,string> $headers Lower-cased request headers.
	 * @param array<string, mixed> $state   The lab's state.
	 */
	private static function bearer_ok( array $headers, array $state ): bool {
		return $state['counter'] > 0
			&& ( $headers['authorization'] ?? '' ) === 'Bearer lab-access-' . $state['counter']
			&& Clock::now() - $state['issued_at'] <= self::TOKEN_LIFETIME;
	}

	/**
	 * A queued error answer.
	 *
	 * @param string               $kind  The queued answer.
	 * @param string               $host  Request host.
	 * @param array<string, mixed> $state The lab's state.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function queued( string $kind, string $host, array $state ) {
		switch ( $kind ) {
			case 'timeout':
				return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
			case 'unreadable':
				return self::answer( 200, '<html>', $host, $state );
			case '400':
				return self::from_file( 'error-400.json', $host, $state );
			case 'accounts-archived':
				return self::from_file( 'accounts-archived.json', $host, $state );
			case '400-account':
				return self::from_file( 'error-400-account.json', $host, $state );
			case '429':
				return self::error( '429', $host, $state, array( 'Retry-After' => '30' ) );
			case '429-day':
				return self::error( '429', $host, $state, array( 'Retry-After' => '3600', 'X-Rate-Limit-Problem' => 'day' ) ); // phpcs:ignore Universal.Arrays.MultipleStatementAlignment
			default:
				return self::error( isset( self::ERRORS[ $kind ] ) ? $kind : '500', $host, $state );
		}
	}

	/**
	 * One of the plain error answers.
	 *
	 * @param string               $kind    Key in ERRORS.
	 * @param string               $host    Request host.
	 * @param array<string, mixed> $state   The lab's state.
	 * @param array<string,string> $headers Extra headers.
	 * @return array<string, mixed>
	 */
	private static function error( string $kind, string $host, array $state, array $headers = array() ): array {
		list( $code, $title ) = self::ERRORS[ $kind ];
		return self::answer( $code, array( 'Title' => $title, 'Status' => $code ), $host, $state, $headers ); // phpcs:ignore Universal.Arrays.MultipleStatementAlignment
	}

	/**
	 * Answer from a fixture file.
	 *
	 * @param string               $file    File name in this directory.
	 * @param string               $host    Request host.
	 * @param array<string, mixed> $state   The lab's state.
	 * @param array<string,string> $replace Placeholders to fill in the encoded body.
	 * @return array<string, mixed>
	 */
	private static function from_file( string $file, string $host, array $state, array $replace = array() ): array {
		$json = json_decode( (string) file_get_contents( __DIR__ . '/' . $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local fixture.
		$text = strtr( (string) wp_json_encode( $json['body'] ), $replace );
		return self::answer( (int) $json['code'], $text, $host, $state, (array) $json['headers'] );
	}

	/**
	 * Build a wp_remote_* style response.
	 *
	 * @param int                  $code    Status.
	 * @param string|array         $body    Body, or data to JSON-encode.
	 * @param string               $host    Request host.
	 * @param array<string, mixed> $state   The lab's state.
	 * @param array<string,string> $headers Extra headers.
	 * @return array<string, mixed>
	 */
	private static function answer( int $code, $body, string $host, array $state, array $headers = array() ): array {
		if ( is_array( $body ) ) {
			$body    = (string) wp_json_encode( $body );
			$headers = array( 'Content-Type' => 'application/json' ) + $headers;
		}
		if ( 'api.xero.com' === $host && null !== ( $state['day_remaining'] ?? null ) ) {
			$headers['X-DayLimit-Remaining'] = (string) $state['day_remaining'];
		}
		return array(
			'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( $headers ),
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => get_status_header_desc( $code ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Tenant ids in a connections set.
	 *
	 * @param string $set one, two or none.
	 * @return array<int, string>
	 */
	private static function tenants( string $set ): array {
		$sets = array(
			'one'  => array( self::TENANT_ONE ),
			'two'  => array( self::TENANT_ONE, self::TENANT_TWO ),
			'none' => array(),
		);
		return $sets[ $set ] ?? array();
	}

	/**
	 * A request body as form fields.
	 *
	 * @param mixed $body Array or query string.
	 * @return array<string, string>
	 */
	private static function form( $body ): array {
		if ( is_string( $body ) ) {
			parse_str( $body, $body );
		}
		return is_array( $body ) ? array_map( 'strval', array_filter( $body, 'is_scalar' ) ) : array();
	}

	/**
	 * Note a request.
	 *
	 * @param array<string, string> $line The log entry.
	 */
	private static function record( array $line ): void {
		if ( self::$persist ) {
			file_put_contents( self::log_file(), wp_json_encode( $line ) . "\n", FILE_APPEND | LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test-only log.
			return;
		}
		self::$log[] = $line;
	}

	/**
	 * The e2e request log.
	 */
	private static function log_file(): string {
		return WP_CONTENT_DIR . '/perfacct-lab-requests.jsonl';
	}

	/**
	 * A brand-new lab.
	 *
	 * @return array<string, mixed>
	 */
	private static function fresh_state(): array {
		return array(
			'counter'       => 0,
			'issued_at'     => 0,
			'connections'   => 'one',
			'queue'         => array(),
			'day_remaining' => null,
			'contacts'      => self::seed_contacts(),
			'idem'          => array(),
		);
	}

	/**
	 * The query arguments of a URL.
	 *
	 * @param string $url Request URL.
	 * @return array<string, mixed>
	 */
	private static function query_of( string $url ): array {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return $query;
	}

	/**
	 * The contacts the lab starts with.
	 *
	 * @return array<int, array<string, string>>
	 */
	private static function seed_contacts(): array {
		$json = json_decode( (string) file_get_contents( __DIR__ . '/contacts-shared.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local fixture.
		return (array) $json['body']['Contacts'];
	}

	/**
	 * Current state.
	 *
	 * @return array<string, mixed>
	 */
	private static function load(): array {
		$state = self::$persist ? get_option( 'perfacct_lab' ) : self::$state;
		return is_array( $state ) ? $state : self::fresh_state();
	}

	/**
	 * Store state.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function save( array $state ): void {
		if ( self::$persist ) {
			update_option( 'perfacct_lab', $state, false );
			return;
		}
		self::$state = $state;
	}
}

<?php
/**
 * Xero API client: one call, answered as one of the F4 kinds.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Xero;

use Performant\AccountingSync\Core\Http;
use Performant\AccountingSync\Settings;
use WP_Error;

/**
 * Builds and sends api.xero.com calls. It only reads and creates (SPEC §6.2): no other verb exists.
 * What an answer does to a record belongs to the sync job, not here.
 */
final class Client {

	public const API = 'https://api.xero.com';

	private const RETRY_AFTER_FALLBACK = 60;

	/**
	 * Organisation (tenant) id.
	 *
	 * @var string
	 */
	private string $tenant_id;

	/**
	 * Returns an access token, or a WP_Error with a perfacct_token_* code.
	 *
	 * @var callable
	 */
	private $token;

	/**
	 * Constructor.
	 *
	 * @param string   $tenant_id Organisation id.
	 * @param callable $token     function ( bool $renew ): string|WP_Error.
	 */
	public function __construct( string $tenant_id, callable $token ) {
		$this->tenant_id = $tenant_id;
		$this->token     = $token;
	}

	/**
	 * GET a path under api.xero.com.
	 *
	 * @param string               $path  Path starting with /.
	 * @param array<string, mixed> $query Query arguments.
	 * @param array<string, mixed> $opts  record.
	 * @return array<string, mixed> The result (kind, code, data, messages, retry_after, limit).
	 */
	public function get( string $path, array $query = array(), array $opts = array() ): array {
		return $this->call( 'GET', $path, $query, null, $opts, true );
	}

	/**
	 * POST a JSON body.
	 *
	 * @param string               $path  Path starting with /.
	 * @param array<string, mixed> $body  Body.
	 * @param array<string, mixed> $query Query arguments.
	 * @param array<string, mixed> $opts  idempotency_key, record.
	 * @return array<string, mixed> The result.
	 */
	public function post( string $path, array $body, array $query = array(), array $opts = array() ): array {
		return $this->call( 'POST', $path, $query, $body, $opts, true );
	}

	/**
	 * The organisations this token may use (no tenant header).
	 *
	 * @return array<string, mixed> The result.
	 */
	public function connections(): array {
		return $this->call( 'GET', '/connections', array(), null, array(), false );
	}

	/**
	 * Send, renewing the token once on a 401.
	 *
	 * @param string                    $method Verb.
	 * @param string                    $path   Path.
	 * @param array<string, mixed>      $query  Query.
	 * @param array<string, mixed>|null $body   Body.
	 * @param array<string, mixed>      $opts   Options.
	 * @param bool                      $tenant Send the tenant header.
	 * @return array<string, mixed>
	 */
	private function call( string $method, string $path, array $query, ?array $body, array $opts, bool $tenant ): array {
		if ( '' === $path || '/' !== $path[0] || str_starts_with( $path, '//' ) ) {
			return self::result( 'invalid', 0, null, array( 'The path must start with /' ) );
		}
		$token = ( $this->token )( false );
		if ( is_wp_error( $token ) ) {
			return $this->token_failed( $token );
		}
		$result = $this->send( $method, $path, $query, $body, $opts, $tenant, $token );
		if ( 401 !== $result['code'] ) {
			return $result;
		}
		$token = ( $this->token )( true );
		if ( is_wp_error( $token ) ) {
			return $this->token_failed( $token );
		}
		$result = $this->send( $method, $path, $query, $body, $opts, $tenant, $token );
		if ( 401 === $result['code'] ) {
			Settings::update_state( array( 'connection_error' => 'Xero refused the access token' ) );
		}
		return $result;
	}

	/**
	 * One request and its classified answer.
	 *
	 * @param string                    $method Verb.
	 * @param string                    $path   Path.
	 * @param array<string, mixed>      $query  Query.
	 * @param array<string, mixed>|null $body   Body.
	 * @param array<string, mixed>      $opts   Options.
	 * @param bool                      $tenant Send the tenant header.
	 * @param string                    $token  Access token.
	 * @return array<string, mixed>
	 */
	private function send( string $method, string $path, array $query, ?array $body, array $opts, bool $tenant, string $token ): array {
		$headers = array(
			'Authorization' => 'Bearer ' . $token,
			'Accept'        => 'application/json',
		);
		if ( $tenant ) {
			$headers['xero-tenant-id'] = $this->tenant_id;
		}
		$args = array(
			'headers' => $headers,
			'record'  => (int) ( $opts['record'] ?? 0 ),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			if ( ! empty( $opts['idempotency_key'] ) ) {
				$args['headers']['Idempotency-Key'] = (string) $opts['idempotency_key'];
			}
			$args['body'] = wp_json_encode( $body );
		}
		$url      = self::API . $path . ( $query ? '?' . http_build_query( $query ) : '' );
		$response = Http::request( $method, $url, $args );
		if ( is_wp_error( $response ) ) {
			return self::result( 'no_answer', 0 );
		}
		if ( isset( $response['headers']['x-daylimit-remaining'] ) && is_numeric( $response['headers']['x-daylimit-remaining'] ) ) {
			Settings::update_state( array( 'day_remaining' => (int) $response['headers']['x-daylimit-remaining'] ) );
		}
		return $this->classify( $response );
	}

	/**
	 * Turn an answer into one of the F4 kinds.
	 *
	 * @param array{code:int,body:string,headers:array<string,string>} $response The answer.
	 * @return array<string, mixed>
	 */
	private function classify( array $response ): array {
		$code = $response['code'];
		$data = json_decode( $response['body'], true );
		$data = is_array( $data ) ? $data : null;

		switch ( true ) {
			case 200 === $code:
				return null === $data ? self::result( 'no_answer', $code ) : self::result( 'ok', $code, $data );
			case 400 === $code:
				return self::result( 'invalid', $code, null, self::messages( $data ) );
			case 401 === $code:
				return self::result( 'unauthorized', $code );
			case 403 === $code:
				Settings::update_state( array( 'connection_error' => 'Xero refused access to this organisation (403)' ) );
				return self::result( 'forbidden', $code );
			case 429 === $code:
				return $this->rate_limited( $response['headers'] );
			default:
				return self::result( 'no_answer', $code );
		}
	}

	/**
	 * A 429 with its wait and which limit it was.
	 *
	 * @param array<string,string> $headers Lower-cased response headers.
	 * @return array<string, mixed>
	 */
	private function rate_limited( array $headers ): array {
		$wait = isset( $headers['retry-after'] ) && is_numeric( $headers['retry-after'] ) ? (int) $headers['retry-after'] : self::RETRY_AFTER_FALLBACK;
		$day  = 'day' === strtolower( $headers['x-rate-limit-problem'] ?? '' ) || '0' === trim( $headers['x-daylimit-remaining'] ?? '' );
		$res  = self::result( 'rate_limited', 429 );

		$res['retry_after'] = $wait;
		$res['limit']       = $day ? 'day' : 'minute';
		return $res;
	}

	/**
	 * What a failed token fetch means.
	 *
	 * @param WP_Error $error The token callable's error.
	 * @return array<string, mixed>
	 */
	private function token_failed( WP_Error $error ): array {
		$kind = 'perfacct_token_no_answer' === $error->get_error_code() ? 'no_answer' : 'unauthorized';
		return self::result( $kind, 0 );
	}

	/**
	 * Xero's messages for a 400: the first three validation errors, else Message, else Detail.
	 *
	 * @param array<string, mixed>|null $data Decoded body.
	 * @return array<int, string>
	 */
	private static function messages( ?array $data ): array {
		$found = array();
		foreach ( (array) ( $data['Elements'] ?? array() ) as $element ) {
			foreach ( (array) ( $element['ValidationErrors'] ?? array() ) as $error ) {
				if ( is_array( $error ) && isset( $error['Message'] ) && is_string( $error['Message'] ) ) {
					$found[] = $error['Message'];
				}
			}
		}
		if ( ! $found ) {
			foreach ( array( 'Message', 'Detail' ) as $key ) {
				if ( isset( $data[ $key ] ) && is_string( $data[ $key ] ) && '' !== $data[ $key ] ) {
					$found[] = $data[ $key ];
					break;
				}
			}
		}
		return $found ? array_slice( $found, 0, 3 ) : array( 'Xero refused the request (400)' );
	}

	/**
	 * Build a result.
	 *
	 * @param string                    $kind     ok, invalid, unauthorized, forbidden, rate_limited or no_answer.
	 * @param int                       $code     HTTP status, 0 when none.
	 * @param array<string, mixed>|null $data     Decoded body.
	 * @param array<int, string>        $messages Messages.
	 * @return array<string, mixed>
	 */
	private static function result( string $kind, int $code, ?array $data = null, array $messages = array() ): array {
		return array(
			'kind'        => $kind,
			'code'        => $code,
			'data'        => $data,
			'messages'    => $messages,
			'retry_after' => null,
			'limit'       => null,
		);
	}
}

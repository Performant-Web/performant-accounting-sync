<?php
/**
 * Safe HTTP (CORE C7): Xero's hosts only, bounded, logged without secrets.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Core;

use WP_Error;

/**
 * Every Xero call goes through here.
 */
final class Http {

	public const HOSTS = array( 'identity.xero.com', 'api.xero.com' );

	/**
	 * Send a request.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $url    Full https URL.
	 * @param array<string, mixed> $args   wp_remote_request args, plus optional record (ledger record id); timeout may only shorten the 30 seconds.
	 * @return array{code:int,body:string,headers:array<string,string>}|WP_Error
	 */
	public static function request( string $method, string $url, array $args = array() ) {
		$parts = wp_parse_url( $url );
		$host  = is_array( $parts ) && isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		$path  = is_array( $parts ) && isset( $parts['path'] ) ? $parts['path'] : '/';

		if ( ! in_array( $host, self::HOSTS, true ) || 'https' !== ( $parts['scheme'] ?? '' ) ) {
			return new WP_Error( 'perfacct_host_refused', 'Only Xero hosts are allowed.' );
		}

		$record = isset( $args['record'] ) ? (int) $args['record'] : 0;
		unset( $args['record'], $args['retries'] );
		$args['method']              = strtoupper( $method );
		$args['timeout']             = min( 30, max( 1, (int) ( $args['timeout'] ?? 30 ) ) );
		$args['redirection']         = 0;
		$args['limit_response_size'] = 1048576;

		$start    = microtime( true );
		$response = wp_safe_remote_request( $url, $args );
		$ms       = (int) round( ( microtime( true ) - $start ) * 1000 );

		$context = array(
			'host'   => $host,
			'path'   => $path,
			'method' => $args['method'],
			'status' => is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response ),
			'ms'     => $ms,
		);
		if ( $record > 0 ) {
			$context['record'] = $record;
		}
		Events::record( 'http', $context );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$headers = array();
		foreach ( wp_remote_retrieve_headers( $response ) as $name => $value ) {
			$headers[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		}
		return array(
			'code'    => $context['status'],
			'body'    => (string) wp_remote_retrieve_body( $response ),
			'headers' => $headers,
		);
	}
}

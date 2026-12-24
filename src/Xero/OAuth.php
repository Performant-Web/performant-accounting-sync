<?php
/**
 * Connecting to Xero: authorise, callback, code exchange, choosing the organisation, disconnect (SPEC F1).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Xero;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Core\Events;
use Performant\AccountingSync\Core\Http;
use Performant\AccountingSync\Core\Lock;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Vault;
use Performant\AccountingSync\Jobs\SyncJob;
use Performant\AccountingSync\Ledger;
use WP_Error;

/**
 * Connect, keep the tokens fresh, revoke and disconnect. The screen and REST routes call these methods and check the capability.
 */
final class OAuth {

	public const AUTHORIZE_URL = 'https://login.xero.com/identity/connect/authorize';
	public const TOKEN_URL     = 'https://identity.xero.com/connect/token';
	public const REVOKE_URL    = 'https://identity.xero.com/connect/revocation';
	public const SCOPES        = 'offline_access accounting.settings accounting.transactions accounting.contacts';

	private const TTL = 600;

	private const TOKEN_LOCK     = 'token';
	private const TOKEN_LOCK_TTL = 60;
	private const DUE            = 60;
	private const WAITS          = 10;

	private const MSG_STATE   = "The connection attempt expired or didn't come from this site. Press Connect to Xero again.";
	private const MSG_DENIED  = 'Xero access was not granted. Nothing was changed.';
	private const MSG_REFUSED = 'Xero refused the client id or secret. Check them in your Xero app, then Replace.';
	private const MSG_NO_ANS  = "Xero didn't answer. Try again in a minute.";
	private const MSG_NO_ORG  = 'This Xero app has no organisation connected. Try again and choose an organisation in Xero.';
	private const MSG_RENEW   = 'Xero refused to renew the connection';

	/**
	 * Where Xero sends the browser back to.
	 */
	public static function redirect_uri(): string {
		return admin_url( 'admin.php?page=performant-accounting&perfacct_oauth=callback' );
	}

	/**
	 * Store the client id and secret.
	 *
	 * @param string $id     Client id.
	 * @param string $secret Client secret.
	 */
	public static function save_credentials( string $id, string $secret ): void {
		Vault::save_credentials( $id, $secret );
	}

	/**
	 * The saved client id's last 4 characters, for the screen to recognise the app by ('' when none or unreadable).
	 */
	public static function client_id_hint(): string {
		$credentials = Vault::credentials();
		return is_array( $credentials ) ? substr( (string) $credentials['client_id'], -4 ) : '';
	}

	/**
	 * Xero's authorisation URL, with a single-use state bound to the user. Makes no request.
	 *
	 * @param int $user_id The user pressing Connect.
	 * @return string|WP_Error
	 */
	public static function authorize_url( int $user_id ) {
		$credentials = Vault::credentials();
		if ( ! Vault::has_credentials() || ! is_array( $credentials ) ) {
			return new WP_Error( 'perfacct_no_credentials', 'Enter the Xero client id and secret first.' );
		}
		if ( self::is_connected() ) {
			return new WP_Error( 'perfacct_connected', 'Already connected to Xero.' );
		}
		$state = wp_generate_password( 32, false );
		set_transient( 'perfacct_oauth_' . $user_id, $state, self::TTL );
		return add_query_arg(
			array(
				'response_type' => 'code',
				'client_id'     => rawurlencode( (string) $credentials['client_id'] ),
				'redirect_uri'  => rawurlencode( self::redirect_uri() ),
				'scope'         => rawurlencode( self::SCOPES ),
				'state'         => rawurlencode( $state ),
			),
			self::AUTHORIZE_URL
		);
	}

	/**
	 * Xero sent the browser back.
	 *
	 * @param array<string, mixed> $query   The query string.
	 * @param int                  $user_id The current user.
	 * @return array{outcome:string,message:string}
	 */
	public static function callback( array $query, int $user_id ): array {
		$key    = 'perfacct_oauth_' . $user_id;
		$stored = get_transient( $key );
		delete_transient( $key );
		$given = isset( $query['state'] ) && is_string( $query['state'] ) ? $query['state'] : '';
		if ( ! is_string( $stored ) || '' === $stored || ! hash_equals( $stored, $given ) ) {
			return self::outcome( 'error', self::MSG_STATE );
		}
		if ( 'access_denied' === ( $query['error'] ?? '' ) ) {
			return self::outcome( 'error', self::MSG_DENIED );
		}
		$code = isset( $query['code'] ) && is_string( $query['code'] ) ? $query['code'] : '';
		$fail = self::exchange( $code );
		if ( null !== $fail ) {
			return self::outcome( 'error', $fail );
		}
		return self::after_exchange( $user_id );
	}

	/**
	 * Pick the organisation to use.
	 *
	 * @param string $tenant_id Organisation id.
	 * @param int    $user_id   The current user.
	 * @return true|WP_Error
	 */
	public static function choose_organisation( string $tenant_id, int $user_id ) {
		$orgs   = self::pending_choice( $user_id );
		$tokens = Vault::tokens();
		if ( ! is_array( $orgs ) || ! isset( $orgs[ $tenant_id ] ) || ! is_array( $tokens ) ) {
			return new WP_Error( 'perfacct_invalid', 'That organisation is not one Xero offered.', array( 'status' => 400 ) );
		}
		$tokens['connection_id'] = (string) $orgs[ $tenant_id ]['connection'];
		Vault::save_tokens( $tokens );

		$previous = (string) Settings::get()['mapping_tenant'];
		$seen     = (array) ( Settings::state()['orgs_seen'] ?? array() );
		Settings::update_state(
			array(
				'tenant_id'          => $tenant_id,
				'tenant_name'        => (string) $orgs[ $tenant_id ]['name'],
				'siteurl'            => get_option( 'siteurl' ),
				'orgs_seen'          => array( $tenant_id => (string) $orgs[ $tenant_id ]['name'] ) + $seen,
				'connection_error'   => '',
				'secrets_unreadable' => false,
			)
		);
		if ( '' !== $previous && $previous !== $tenant_id ) {
			Settings::clear_mapping( $tenant_id );
		}
		delete_transient( 'perfacct_orgs_' . $user_id );
		Lists::refresh( new Client( $tenant_id, array( self::class, 'access_token' ) ), $tenant_id );
		// Every Connect: whatever is not yet in Xero is looked up there first (F4 A copied or restored site).
		Ledger::flag_lookup_first( $tenant_id );
		SyncJob::kick();
		return true;
	}

	/**
	 * The organisations waiting for a choice, while the choice is still open.
	 *
	 * @param int $user_id The current user.
	 * @return array<string, array{name:string,connection:string}>|null
	 */
	public static function pending_choice( int $user_id ): ?array {
		$orgs = get_transient( 'perfacct_orgs_' . $user_id );
		return is_array( $orgs ) ? $orgs : null;
	}

	/**
	 * Tokens, no organisation and no open choice: start over (F1).
	 *
	 * @param int $user_id The current user.
	 */
	public static function expire_stale_choice( int $user_id ): void {
		if ( Vault::has_tokens() && empty( Settings::state()['tenant_id'] ) && null === self::pending_choice( $user_id ) ) {
			Vault::delete_tokens();
		}
	}

	/**
	 * Are tokens stored and an organisation chosen? Does not decrypt.
	 */
	public static function is_connected(): bool {
		return Vault::has_tokens() && ! empty( Settings::state()['tenant_id'] );
	}

	/**
	 * The connected organisation.
	 *
	 * @return array{id:string,name:string}|null
	 */
	public static function tenant(): ?array {
		$state = Settings::state();
		if ( ! self::is_connected() ) {
			return null;
		}
		return array(
			'id'   => (string) $state['tenant_id'],
			'name' => (string) ( $state['tenant_name'] ?? '' ),
		);
	}

	/**
	 * A client for the connected organisation.
	 */
	public static function client(): ?Client {
		$tenant = self::tenant();
		return $tenant ? new Client( $tenant['id'], array( self::class, 'access_token' ) ) : null;
	}

	/**
	 * The Client's token callable: the stored access token, refreshed under the lock when it expires within 60 seconds or when $renew is set (F1 Tokens).
	 *
	 * @param bool $renew The API answered 401: refresh even if not due.
	 * @return string|WP_Error
	 */
	public static function access_token( bool $renew = false ) {
		$tokens = self::read();
		if ( false === $tokens ) {
			return new WP_Error( 'perfacct_secrets_unreadable', 'The stored Xero tokens cannot be read.' );
		}
		if ( null === $tokens ) {
			return self::refused_error();
		}
		$seen = (string) ( $tokens['access_token'] ?? '' );
		if ( ! $renew && ! self::due( $tokens ) ) {
			return $seen;
		}
		if ( ! Lock::acquire( self::TOKEN_LOCK, self::TOKEN_LOCK_TTL ) ) {
			return self::wait_for_other( $seen );
		}
		try {
			$fresh = self::renewed_elsewhere( $seen );
			return null !== $fresh ? $fresh : self::refresh();
		} finally {
			Lock::release( self::TOKEN_LOCK );
		}
	}

	/**
	 * Revoke this connection at Xero: one call with the refresh token, never throws (F1, §13).
	 *
	 * @param int $timeout Seconds to wait (uninstall uses 5).
	 * @return int The status, 0 when there was no answer or no request.
	 */
	public static function revoke( int $timeout = 30 ): int {
		$tokens = Vault::tokens();
		$auth   = self::basic_auth();
		if ( ! is_array( $tokens ) || empty( $tokens['refresh_token'] ) || null === $auth ) {
			return 0;
		}
		$response = Http::request(
			'POST',
			self::REVOKE_URL,
			array(
				'timeout' => $timeout,
				'headers' => array( 'Authorization' => $auth ),
				'body'    => array(
					'token'           => (string) $tokens['refresh_token'],
					'token_type_hint' => 'refresh_token',
				),
			)
		);
		return is_wp_error( $response ) ? 0 : (int) $response['code'];
	}

	/**
	 * The HTTP Basic header for the stored client id and secret.
	 */
	private static function basic_auth(): ?string {
		$credentials = Vault::credentials();
		if ( ! is_array( $credentials ) ) {
			return null;
		}
		return 'Basic ' . base64_encode( $credentials['client_id'] . ':' . $credentials['client_secret'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth.
	}

	/**
	 * Disconnect: revoke, then forget the secrets and the organisation whatever the answer; keep the ledger and mapping.
	 */
	public static function disconnect(): void {
		$status = self::revoke();
		Vault::forget();
		Settings::set_sync_on( false );
		Settings::update_state(
			array(
				'tenant_id'        => null,
				'tenant_name'      => null,
				'connection_error' => '',
				'lists_error'      => null,
			)
		);
		Events::record( 'disconnect', array( 'revoke_status' => $status ) );
	}

	/**
	 * Swap the code for tokens and store them.
	 *
	 * @param string $code The authorisation code.
	 * @return string|null The message when it failed.
	 */
	private static function exchange( string $code ): ?string {
		$auth = self::basic_auth();
		if ( null === $auth ) {
			return self::MSG_REFUSED;
		}
		$response = Http::request(
			'POST',
			self::TOKEN_URL,
			array(
				'headers' => array(
					'Authorization' => $auth,
					'Accept'        => 'application/json',
				),
				'body'    => array(
					'grant_type'   => 'authorization_code',
					'code'         => $code,
					'redirect_uri' => self::redirect_uri(),
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::MSG_NO_ANS;
		}
		if ( 400 === $response['code'] || 401 === $response['code'] ) {
			return self::MSG_REFUSED;
		}
		$data = json_decode( $response['body'], true );
		if ( 200 !== $response['code'] || ! is_array( $data ) || empty( $data['access_token'] ) || empty( $data['refresh_token'] ) ) {
			return self::MSG_NO_ANS;
		}
		Vault::save_tokens(
			array(
				'access_token'  => (string) $data['access_token'],
				'refresh_token' => (string) $data['refresh_token'],
				'expires_at'    => Clock::now() + (int) ( $data['expires_in'] ?? 1800 ),
				'connection_id' => '',
			)
		);
		return null;
	}

	/**
	 * Read the connections and take the single organisation or ask for a choice.
	 *
	 * @param int $user_id The current user.
	 * @return array{outcome:string,message:string}
	 */
	private static function after_exchange( int $user_id ): array {
		$token  = self::access_token();
		$result = ( new Client( '', static fn() => $token ) )->connections();
		if ( 'ok' !== $result['kind'] ) {
			Vault::delete_tokens();
			return self::outcome( 'error', self::MSG_NO_ANS );
		}
		$orgs = array();
		foreach ( (array) $result['data'] as $row ) {
			if ( is_array( $row ) && 'ORGANISATION' === ( $row['tenantType'] ?? '' ) && ! empty( $row['tenantId'] ) ) {
				$orgs[ (string) $row['tenantId'] ] = array(
					'name'       => (string) ( $row['tenantName'] ?? '' ),
					'connection' => (string) ( $row['id'] ?? '' ),
				);
			}
		}
		if ( ! $orgs ) {
			Vault::delete_tokens();
			return self::outcome( 'error', self::MSG_NO_ORG );
		}
		set_transient( 'perfacct_orgs_' . $user_id, $orgs, self::TTL );
		if ( count( $orgs ) > 1 ) {
			return self::outcome( 'choose', 'Choose the Xero organisation to connect.' );
		}
		self::choose_organisation( (string) array_key_first( $orgs ), $user_id );
		return self::outcome( 'connected', 'Connected to Xero.' );
	}

	/**
	 * An outcome.
	 *
	 * @param string $outcome connected, choose or error.
	 * @param string $message For the owner.
	 * @return array{outcome:string,message:string}
	 */
	private static function outcome( string $outcome, string $message ): array {
		return array(
			'outcome' => $outcome,
			'message' => $message,
		);
	}

	/**
	 * Another process holds the lock: re-read every second for up to 10 seconds.
	 *
	 * @param string $seen The access token read before the lock.
	 * @return string|WP_Error
	 */
	private static function wait_for_other( string $seen ) {
		for ( $i = 0; $i < self::WAITS; $i++ ) {
			Clock::sleep( 1000000 );
			$fresh = self::renewed_elsewhere( $seen );
			if ( null !== $fresh ) {
				return $fresh;
			}
		}
		return self::no_answer();
	}

	/**
	 * The stored access token when another process has replaced $seen with one that is not due.
	 *
	 * @param string $seen The access token read earlier.
	 */
	private static function renewed_elsewhere( string $seen ): ?string {
		$tokens = self::read();
		if ( ! is_array( $tokens ) || self::due( $tokens ) ) {
			return null;
		}
		$token = (string) ( $tokens['access_token'] ?? '' );
		return ( '' !== $token && $token !== $seen ) ? $token : null;
	}

	/**
	 * Ask Xero for new tokens. The caller holds the lock.
	 *
	 * @return string|WP_Error
	 */
	private static function refresh() {
		$tokens = self::read();
		$auth   = self::basic_auth();
		if ( ! is_array( $tokens ) || null === $auth ) {
			return self::refused_error();
		}
		$response = Http::request(
			'POST',
			self::TOKEN_URL,
			array(
				'headers' => array(
					'Authorization' => $auth,
					'Accept'        => 'application/json',
				),
				'body'    => array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => (string) ( $tokens['refresh_token'] ?? '' ),
				),
			)
		);

		$code = is_wp_error( $response ) ? 0 : $response['code'];
		if ( 400 === $code || 401 === $code ) {
			Settings::update_state( array( 'connection_error' => self::MSG_RENEW ) );
			return self::refused_error();
		}
		$data = ! is_wp_error( $response ) && 200 === $code ? json_decode( $response['body'], true ) : null;
		if ( ! is_array( $data ) || empty( $data['access_token'] ) || empty( $data['refresh_token'] ) ) {
			return self::no_answer();
		}
		Vault::save_tokens(
			array(
				'access_token'  => (string) $data['access_token'],
				'refresh_token' => (string) $data['refresh_token'],
				'expires_at'    => Clock::now() + (int) ( $data['expires_in'] ?? 1800 ),
				'connection_id' => (string) ( $tokens['connection_id'] ?? '' ),
			)
		);
		return (string) $data['access_token'];
	}

	/**
	 * The stored tokens as the database has them now, not as this process cached them.
	 *
	 * @return array<string, mixed>|null|false
	 */
	private static function read() {
		wp_cache_delete( Vault::TOKENS, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return Vault::tokens();
	}

	/**
	 * Does the access token expire within 60 seconds?
	 *
	 * @param array<string, mixed> $tokens The stored tokens.
	 */
	private static function due( array $tokens ): bool {
		return (int) ( $tokens['expires_at'] ?? 0 ) - Clock::now() <= self::DUE;
	}

	/**
	 * Not connected, or Xero refused to renew.
	 */
	private static function refused_error(): WP_Error {
		return new WP_Error( 'perfacct_token_refused', 'Not connected to Xero.' );
	}

	/**
	 * Xero didn't answer; the stored tokens are unchanged, so the next run tries again.
	 */
	private static function no_answer(): WP_Error {
		return new WP_Error( 'perfacct_token_no_answer', "Xero didn't answer." );
	}
}

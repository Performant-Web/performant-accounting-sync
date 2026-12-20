<?php
/**
 * Connecting to Xero: authorise, callback, code exchange, choosing the organisation (SPEC F1).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Xero;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Core\Http;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Vault;
use WP_Error;

/**
 * The connect half of OAuth. The screen and REST routes call these methods and check the capability.
 */
final class OAuth {

	public const AUTHORIZE_URL = 'https://login.xero.com/identity/connect/authorize';
	public const TOKEN_URL     = 'https://identity.xero.com/connect/token';
	public const REVOKE_URL    = 'https://identity.xero.com/connect/revocation';
	public const SCOPES        = 'offline_access accounting.settings accounting.transactions accounting.contacts';

	private const TTL = 600;

	private const MSG_STATE   = "The connection attempt expired or didn't come from this site. Press Connect to Xero again.";
	private const MSG_DENIED  = 'Xero access was not granted. Nothing was changed.';
	private const MSG_REFUSED = 'Xero refused the client id or secret. Check them in your Xero app, then Replace.';
	private const MSG_NO_ANS  = "Xero didn't answer. Try again in a minute.";
	private const MSG_NO_ORG  = 'This Xero app has no organisation connected. Try again and choose an organisation in Xero.';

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
	 * The stored access token. Refreshing it is the next issue's job.
	 *
	 * @param bool $renew Whether a fresh token is wanted.
	 * @return string|WP_Error
	 */
	public static function access_token( bool $renew = false ) {
		unset( $renew );
		$tokens = Vault::tokens();
		if ( ! is_array( $tokens ) || empty( $tokens['access_token'] ) ) {
			return new WP_Error( 'perfacct_token_unauthorized', 'Not connected to Xero.' );
		}
		return (string) $tokens['access_token'];
	}

	/**
	 * Swap the code for tokens and store them.
	 *
	 * @param string $code The authorisation code.
	 * @return string|null The message when it failed.
	 */
	private static function exchange( string $code ): ?string {
		$credentials = Vault::credentials();
		if ( ! is_array( $credentials ) ) {
			return self::MSG_REFUSED;
		}
		$response = Http::request(
			'POST',
			self::TOKEN_URL,
			array(
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode( $credentials['client_id'] . ':' . $credentials['client_secret'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth.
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
}

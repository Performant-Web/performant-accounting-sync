<?php
/**
 * Encrypted storage of the Xero credentials and tokens (SPEC §9, Must never 8).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync;

use Performant\AccountingSync\Core\Events;

/**
 * Secretbox with a key derived from the site's auth salt. Only Xero\OAuth and Xero\Client
 * call credentials() and tokens().
 */
final class Vault {

	public const CREDENTIALS = 'perfacct_credentials';
	public const TOKENS      = 'perfacct_tokens';
	private const PREFIX     = 'v1:';

	/**
	 * Store the client id and secret.
	 *
	 * @param string $client_id     Client id.
	 * @param string $client_secret Client secret.
	 */
	public static function save_credentials( string $client_id, string $client_secret ): void {
		self::store(
			self::CREDENTIALS,
			array(
				'client_id'     => $client_id,
				'client_secret' => $client_secret,
			)
		);
	}

	/**
	 * The credentials: null when none, false when they cannot be decrypted.
	 *
	 * @return array<string, mixed>|null|false
	 */
	public static function credentials() {
		return self::load( self::CREDENTIALS );
	}

	/**
	 * Are credentials stored (without decrypting)?
	 */
	public static function has_credentials(): bool {
		return false !== get_option( self::CREDENTIALS, false );
	}

	/**
	 * Store the tokens.
	 *
	 * @param array<string, mixed> $tokens access_token, refresh_token, expires_at, connection_id.
	 */
	public static function save_tokens( array $tokens ): void {
		self::store( self::TOKENS, $tokens );
	}

	/**
	 * The tokens: null when none, false when they cannot be decrypted.
	 *
	 * @return array<string, mixed>|null|false
	 */
	public static function tokens() {
		return self::load( self::TOKENS );
	}

	/**
	 * Are tokens stored (without decrypting)?
	 */
	public static function has_tokens(): bool {
		return false !== get_option( self::TOKENS, false );
	}

	/**
	 * Delete the tokens only.
	 */
	public static function delete_tokens(): void {
		delete_option( self::TOKENS );
	}

	/**
	 * Delete both options.
	 */
	public static function forget(): void {
		delete_option( self::CREDENTIALS );
		delete_option( self::TOKENS );
	}

	/**
	 * Encrypt and save one option, autoload off.
	 *
	 * @param string               $option Option name.
	 * @param array<string, mixed> $data   Data.
	 */
	private static function store( string $option, array $data ): void {
		$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = sodium_crypto_secretbox( (string) wp_json_encode( $data ), $nonce, self::key() );
		update_option( $option, self::PREFIX . base64_encode( $nonce . $cipher ), false ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary ciphertext, not obfuscation.
	}

	/**
	 * Decrypt one option; on failure forget everything and switch syncing off.
	 *
	 * @param string $option Option name.
	 * @return array<string, mixed>|null|false
	 */
	private static function load( string $option ) {
		$stored = get_option( $option, false );
		if ( false === $stored ) {
			return null;
		}
		$data = is_string( $stored ) ? self::decrypt( $stored ) : null;
		if ( null === $data ) {
			self::unreadable();
			return false;
		}
		return $data;
	}

	/**
	 * Decrypt a stored value.
	 *
	 * @param string $stored Stored value.
	 * @return array<string, mixed>|null Null when it cannot be read.
	 */
	private static function decrypt( string $stored ): ?array {
		if ( 0 !== strpos( $stored, self::PREFIX ) ) {
			return null;
		}
		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary ciphertext.
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}
		$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $nonce, self::key() );
		if ( false === $plain ) {
			return null;
		}
		$data = json_decode( $plain, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * What happens when stored secrets cannot be read (F1).
	 */
	private static function unreadable(): void {
		self::forget();
		Settings::set_sync_on( false );
		Settings::update_state(
			array(
				'secrets_unreadable' => true,
				'tenant_id'          => null,
				'tenant_name'        => null,
			)
		);
		Events::failure( 'vault', 'Stored Xero details could not be decrypted' );
	}

	/**
	 * The key, derived from the auth salt.
	 */
	private static function key(): string {
		return sodium_crypto_generichash( wp_salt( 'auth' ), 'perfacct-vault-key-v1', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}
}

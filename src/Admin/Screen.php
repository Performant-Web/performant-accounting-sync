<?php
/**
 * WooCommerce → Accounting Sync: the status header and the Connection tab (SPEC §9 Admin UI, F1, F5).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Admin;

use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Rest;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Status;
use Performant\AccountingSync\Vault;
use Performant\AccountingSync\Xero\Lists;
use Performant\AccountingSync\Xero\OAuth;

/**
 * The plugin's one screen. Each tab is added by its own milestone; this one has the Connection tab.
 */
final class Screen {

	public const SLUG = 'performant-accounting';

	/**
	 * The page's hook suffix, once the menu is registered.
	 *
	 * @var string
	 */
	private static string $hook = '';

	/**
	 * What Lifecycle::ensure() returned on this visit.
	 *
	 * @var string
	 */
	private static string $table_error = '';

	/**
	 * Hook the menu and the assets.
	 */
	public static function register(): void {
		// After WooCommerce's own submenu entries (priority 50 and below).
		add_action( 'admin_menu', array( self::class, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * The submenu under WooCommerce (STANDARDS N2).
	 */
	public static function menu(): void {
		$title = __( 'Accounting Sync', 'performant-accounting-sync-for-woocommerce' );
		$hook  = add_submenu_page( 'woocommerce', $title, $title, Rest::capability(), self::SLUG, array( self::class, 'render' ) );
		if ( is_string( $hook ) ) {
			self::$hook = $hook;
			add_action( 'load-' . $hook, array( self::class, 'load' ) );
		}
	}

	/**
	 * Each visit: make sure the tables exist, drop a stale choice, and take Xero's callback.
	 */
	public static function load(): void {
		$url = self::prepare();
		if ( null !== $url ) {
			wp_safe_redirect( $url );
			exit;
		}
	}

	/**
	 * The work of load(), without the redirect.
	 *
	 * @return string|null Where to send the browser after Xero's callback.
	 */
	public static function prepare(): ?string {
		self::$table_error = Lifecycle::ensure();
		OAuth::expire_stale_choice( get_current_user_id() );
		// No nonce: Xero sends the browser here, and the single-use `state` bound to the user is the CSRF check (F1).
		if ( 'callback' !== self::query( 'perfacct_oauth' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return null;
		}
		if ( ! current_user_can( Rest::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-accounting-sync-for-woocommerce' ), 403 );
		}
		$user   = get_current_user_id();
		$result = OAuth::callback(
			array(
				'code'  => self::query( 'code' ),
				'state' => self::query( 'state' ),
				'error' => self::query( 'error' ),
			),
			$user
		);
		set_transient( 'perfacct_notice_' . $user, $result, 60 );
		return admin_url( 'admin.php?page=' . self::SLUG . '&tab=connection' );
	}

	/**
	 * The script and style, on this page only.
	 *
	 * @param string $hook_suffix The current admin page.
	 */
	public static function enqueue( string $hook_suffix ): void {
		if ( '' === self::$hook || $hook_suffix !== self::$hook ) {
			return;
		}
		wp_enqueue_style( 'perfacct-admin', plugins_url( 'assets/admin.css', PERFACCT_FILE ), array(), PERFACCT_VERSION );
		wp_enqueue_script( 'perfacct-admin', plugins_url( 'assets/admin.js', PERFACCT_FILE ), array( 'wp-api-fetch' ), PERFACCT_VERSION, true );
	}

	/**
	 * The page: title, header, tabs, the open tab.
	 */
	public static function render(): void {
		$header = Status::header( self::$table_error );
		echo '<div class="wrap perfacct">';
		echo '<h1>' . esc_html__( 'Accounting Sync', 'performant-accounting-sync-for-woocommerce' ) . '</h1>';
		printf(
			'<p class="perfacct-header perfacct-%1$s" data-perfacct-line="%2$d">%3$s</p>',
			esc_attr( $header['colour'] ),
			(int) $header['line'],
			esc_html( $header['text'] )
		);
		if ( ! empty( $header['links'] ) ) {
			$links = array();
			foreach ( $header['links'] as $link ) {
				$links[] = '' !== $link['url'] ? '<a href="' . esc_url( $link['url'] ) . '">' . esc_html( $link['text'] ) . '</a>' : esc_html( $link['text'] );
			}
			echo '<p class="perfacct-header-links" data-perfacct-attention>' . wp_kses_post( implode( ' &middot; ', $links ) ) . '</p>';
		}
		$tab = in_array( self::query( 'tab' ), array( 'reconciliation', 'mapping', 'connection', 'settings' ), true ) ? self::query( 'tab' ) : 'reconciliation';
		self::tabs( $tab );
		self::notice();
		echo '<div class="notice notice-error inline" data-perfacct-error hidden><p></p></div>';
		if ( 'reconciliation' === $tab ) {
			ReconciliationTab::render();
		} elseif ( 'mapping' === $tab ) {
			MappingTab::render();
		} elseif ( 'settings' === $tab ) {
			SettingsTab::render();
		} else {
			self::connection_tab();
		}
		echo '</div>';
	}

	/**
	 * The tab links.
	 *
	 * @param string $current The open tab.
	 */
	private static function tabs( string $current ): void {
		$tabs = array(
			'reconciliation' => __( 'Reconciliation', 'performant-accounting-sync-for-woocommerce' ),
			'mapping'        => __( 'Mapping and preview', 'performant-accounting-sync-for-woocommerce' ),
			'connection'     => __( 'Connection', 'performant-accounting-sync-for-woocommerce' ),
			'settings'       => __( 'Settings', 'performant-accounting-sync-for-woocommerce' ),
		);
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			$active = $key === $current;
			printf(
				'<a class="nav-tab%1$s"%2$s href="%3$s">%4$s</a>',
				$active ? ' nav-tab-active' : '',
				$active ? ' aria-current="page"' : '',
				esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&tab=' . $key ) ),
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/**
	 * The callback's message, once.
	 */
	private static function notice(): void {
		$key    = 'perfacct_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( $key );
		$class = 'error' === ( $notice['outcome'] ?? '' ) ? 'notice-error' : 'notice-success';
		printf( '<div class="notice %1$s inline" data-perfacct-notice><p>%2$s</p></div>', esc_attr( $class ), esc_html( (string) ( $notice['message'] ?? '' ) ) );
	}

	/**
	 * The Connection tab: steps and credentials, the organisation choice, or the connection.
	 */
	private static function connection_tab(): void {
		$tenant = OAuth::tenant();
		if ( null !== $tenant ) {
			self::connected( $tenant );
			return;
		}
		$orgs = OAuth::pending_choice( get_current_user_id() );
		if ( null !== $orgs ) {
			self::choose( $orgs );
			return;
		}
		self::steps();
		self::credentials_form();
	}

	/**
	 * The five steps, with the redirect URI.
	 */
	private static function steps(): void {
		$portal = sprintf( '<a href="https://developer.xero.com/app/manage" target="_blank" rel="noopener noreferrer">%s</a>', esc_html__( "Xero's developer portal", 'performant-accounting-sync-for-woocommerce' ) );
		echo '<ol class="perfacct-steps">';
		/* translators: %s: a link to Xero's developer portal. */
		echo '<li>' . wp_kses_post( sprintf( __( 'Open %s and sign in with the Xero login that manages your organisation.', 'performant-accounting-sync-for-woocommerce' ), $portal ) ) . '</li>';
		echo '<li>' . esc_html__( 'Choose New app, pick Web app, and give it a name, such as your store\'s name.', 'performant-accounting-sync-for-woocommerce' ) . '</li>';
		echo '<li>' . esc_html__( "Paste this redirect URI into the app's Redirect URI field:", 'performant-accounting-sync-for-woocommerce' );
		echo ' <code id="perfacct-redirect-uri" data-perfacct-redirect-uri>' . esc_html( OAuth::redirect_uri() ) . '</code> ';
		echo '<button type="button" class="button button-small" data-perfacct-copy="perfacct-redirect-uri">' . esc_html__( 'Copy', 'performant-accounting-sync-for-woocommerce' ) . '</button></li>';
		echo '<li>' . esc_html__( 'Create the app, then open its Configuration and generate a client secret.', 'performant-accounting-sync-for-woocommerce' ) . '</li>';
		echo '<li>' . esc_html__( 'Paste the client id and the client secret here and press Save. Then press Connect to Xero and choose your organisation.', 'performant-accounting-sync-for-woocommerce' ) . '</li>';
		echo '</ol>';
		echo '<p>' . esc_html__( 'Nothing is sent to Xero until you press Connect, and no order is sent until you switch syncing on and confirm a preview.', 'performant-accounting-sync-for-woocommerce' ) . '</p>';
	}

	/**
	 * The credentials form; once saved, "Saved" with Replace and Connect to Xero.
	 */
	private static function credentials_form(): void {
		$saved = Vault::has_credentials();
		if ( $saved ) {
			$hint   = OAuth::client_id_hint();
			$masked = '' !== $hint ? '••••' . $hint : '';
			echo '<p>' . esc_html__( 'Client id:', 'performant-accounting-sync-for-woocommerce' ) . ' <code>' . esc_html( $masked ) . '</code><br>';
			echo esc_html__( 'Client secret:', 'performant-accounting-sync-for-woocommerce' ) . ' <strong data-perfacct-saved>' . esc_html__( 'Saved', 'performant-accounting-sync-for-woocommerce' ) . '</strong> ';
			echo '<button type="button" class="button button-small" data-perfacct-replace="perfacct-credentials">' . esc_html__( 'Replace', 'performant-accounting-sync-for-woocommerce' ) . '</button></p>';
		}
		echo '<form id="perfacct-credentials" data-perfacct-action="POST /credentials"' . ( $saved ? ' hidden' : '' ) . '>';
		echo '<p><label for="perfacct-client-id">' . esc_html__( 'Client id', 'performant-accounting-sync-for-woocommerce' ) . '</label><br><input type="text" id="perfacct-client-id" name="client_id" class="regular-text" autocomplete="off" required></p>';
		echo '<p><label for="perfacct-client-secret">' . esc_html__( 'Client secret', 'performant-accounting-sync-for-woocommerce' ) . '</label><br><input type="password" id="perfacct-client-secret" name="client_secret" class="regular-text" autocomplete="off" value="" required></p>';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Save', 'performant-accounting-sync-for-woocommerce' ) . '</button></p>';
		echo '</form>';
		if ( $saved ) {
			echo '<p><button type="button" class="button button-primary" data-perfacct-action="POST /connect">' . esc_html__( 'Connect to Xero', 'performant-accounting-sync-for-woocommerce' ) . '</button></p>';
		}
	}

	/**
	 * The organisation choice.
	 *
	 * @param array<string, array{name:string,connection:string}> $orgs Organisations Xero offered.
	 */
	private static function choose( array $orgs ): void {
		echo '<form data-perfacct-action="POST /organisation"><fieldset><legend>' . esc_html__( 'Choose the Xero organisation for this store:', 'performant-accounting-sync-for-woocommerce' ) . '</legend>';
		foreach ( $orgs as $id => $org ) {
			printf( '<p><label><input type="radio" name="tenant_id" value="%1$s" required> %2$s</label></p>', esc_attr( (string) $id ), esc_html( $org['name'] ) );
		}
		echo '</fieldset><p><button type="submit" class="button button-primary">' . esc_html__( 'Use this organisation', 'performant-accounting-sync-for-woocommerce' ) . '</button></p></form>';
	}

	/**
	 * The connection: organisation, lists, Refresh and Disconnect.
	 *
	 * @param array{id:string,name:string} $tenant The connected organisation.
	 */
	private static function connected( array $tenant ): void {
		$org      = Lists::ready( $tenant['id'] ) ? Lists::organisation() : null;
		$currency = null !== $org ? $org['base_currency'] : '';
		/* translators: 1: organisation name, 2: currency code. */
		echo '<p data-perfacct-connected>' . esc_html( sprintf( __( 'Connected to %1$s. Base currency: %2$s.', 'performant-accounting-sync-for-woocommerce' ), $tenant['name'], $currency ) ) . '</p>';
		if ( null !== $org ) {
			$read = (string) ( Settings::cache()['lists']['read_at'] ?? '' );
			$time = '' !== $read ? (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $read . ' UTC' ) ) : '';
			/* translators: 1: when, 2: number of accounts, 3: number of tax rates. */
			echo '<p>' . esc_html( sprintf( __( 'Accounts and tax rates read %1$s: %2$d accounts, %3$d tax rates.', 'performant-accounting-sync-for-woocommerce' ), $time, count( Lists::accounts() ), count( Lists::tax_rates() ) ) ) . '</p>';
		} else {
			echo '<p>' . esc_html( Lists::ERROR_TEXT ) . '</p>';
		}
		$confirm = __( 'Disconnect from Xero? The client id, secret and connection are deleted here and syncing is switched off. Records stay, and nothing in Xero is changed.', 'performant-accounting-sync-for-woocommerce' );
		echo '<p><button type="button" class="button" data-perfacct-action="POST /lists/refresh">' . esc_html__( 'Refresh from Xero', 'performant-accounting-sync-for-woocommerce' ) . '</button> ';
		echo '<button type="button" class="button" data-perfacct-action="POST /disconnect" data-perfacct-confirm="' . esc_attr( $confirm ) . '">' . esc_html__( 'Disconnect', 'performant-accounting-sync-for-woocommerce' ) . '</button></p>';
	}

	/**
	 * One query value, sanitised.
	 *
	 * @param string $key Query key.
	 */
	private static function query( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see prepare().
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
	}
}

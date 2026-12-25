<?php
/**
 * Plugin entry point.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Lifecycle::register_hooks();
		Watcher::register_hooks();
		Privacy::register();
		add_filter( 'debug_information', array( Status::class, 'site_health' ) );

		// The action fires only when WooCommerce is active, at its init, which comes after plugins_loaded.
		add_action( 'before_woocommerce_init', array( self::class, 'declare_woocommerce_compatibility' ) );

		add_action( 'rest_api_init', array( Rest::class, 'register_routes' ) );
		if ( is_admin() ) {
			Admin\Screen::register();
			Admin\OrderBox::register();
		}

		add_action( Jobs\ScanJob::HOOK, array( Jobs\ScanJob::class, 'batch' ) );
		add_action( Jobs\BackfillJob::HOOK, array( Jobs\BackfillJob::class, 'batch' ) );
		add_action( Jobs\Runner::SYNC_HOOK, array( Jobs\SyncJob::class, 'run' ) );
		add_action( Jobs\ReevaluateJob::HOOK, array( Jobs\ReevaluateJob::class, 'run' ) );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'performant-accounting', Cli::class );
		}

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfacct_loaded' );
	}

	/**
	 * Tell WooCommerce the plugin works with its order tables (HPOS) and the cart and checkout blocks
	 * (STANDARDS §7.3).
	 */
	public static function declare_woocommerce_compatibility(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PERFACCT_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PERFACCT_FILE, true );
		}
	}
}

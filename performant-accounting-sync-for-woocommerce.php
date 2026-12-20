<?php
/**
 * Plugin Name:       Performant Accounting Sync for WooCommerce
 * Description:       Completed WooCommerce orders and refunds become draft invoices and credit notes in Xero, never twice, with every send on one screen.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Requires Plugins:  woocommerce
 * WC requires at least: 11.2
 * WC tested up to:     11.3
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-accounting-sync-for-woocommerce
 *
 * @package Performant\AccountingSync
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFACCT_VERSION', '0.1.0' );
define( 'PERFACCT_FILE', __FILE__ );
define( 'PERFACCT_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\AccountingSync\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\AccountingSync\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\AccountingSync\Autoloader::register( __DIR__ . '/src' );

add_action( 'plugins_loaded', array( Performant\AccountingSync\Plugin::class, 'boot' ) );

register_activation_hook( __FILE__, array( Performant\AccountingSync\Lifecycle::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Performant\AccountingSync\Lifecycle::class, 'deactivate' ) );

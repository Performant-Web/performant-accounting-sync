<?php
/**
 * Uninstall. Removes what SPEC §9 and §14 list, through Lifecycle.
 *
 * @package Performant\AccountingSync
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Requirements.php';

// If the requirements weren't met the plugin never ran, so it created nothing.
if ( ! Performant\AccountingSync\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\AccountingSync\Autoloader::register( __DIR__ . '/src' );

Performant\AccountingSync\Lifecycle::uninstall_all();

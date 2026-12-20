<?php
/**
 * Uninstall. Nothing is stored yet; each component that stores data adds its cleanup here (SPEC §14).
 *
 * @package Performant\AccountingSync
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

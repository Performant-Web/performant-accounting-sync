<?php
/**
 * WP-CLI signatures PHPStan can't see (never loaded at runtime).
 *
 * @package Performant\AccountingSync
 */

// phpcs:disable
namespace {
	class WP_CLI {
		public static function add_command( string $name, $callable, array $args = array() ) {}
		public static function line( string $message = '' ) {}
		public static function error( $message, $exit = true ) {}
		public static function halt( int $return_code ) {}
	}
}

namespace WP_CLI\Utils {
	function format_items( $format, $items, $fields ) {}
}

<?php
/**
 * PSR-4 autoloader for Performant\AccountingSync\ → src/.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync;

/**
 * Maps Performant\AccountingSync\Foo\Bar to src/Foo/Bar.php. No Composer autoloader at runtime:
 * the plugin ships without vendor/ until it needs a runtime dependency (bundled with Strauss, CORE.md).
 */
final class Autoloader {

	private const PREFIX = __NAMESPACE__ . '\\';

	/**
	 * Register the autoloader.
	 *
	 * @param string $base_dir Absolute path to src/.
	 */
	public static function register( string $base_dir ): void {
		spl_autoload_register(
			static function ( string $class_name ) use ( $base_dir ): void {
				if ( ! str_starts_with( $class_name, self::PREFIX ) ) {
					return;
				}
				$relative = substr( $class_name, strlen( self::PREFIX ) );
				$file     = $base_dir . '/' . str_replace( '\\', '/', $relative ) . '.php';
				if ( is_readable( $file ) ) {
					require $file;
				}
			}
		);
	}
}

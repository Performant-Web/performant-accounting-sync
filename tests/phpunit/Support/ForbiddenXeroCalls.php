<?php
/**
 * Fails the PHPUnit run when any test made a call SPEC §6 items 2 and 7 forbid (SPEC §12).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Support;

use Performant\AccountingSync\Tests\XeroLab;
use PHPUnit\Runner\AfterLastTestHook;
use PHPUnit\Runner\BeforeTestHook;
use RuntimeException;

require_once dirname( __DIR__, 2 ) . '/fixtures/xero/XeroLab.php';

/**
 * Names each test to the lab, then reports what the lab refused once the last test is done.
 *
 * Uses BeforeTestHook, not the AfterTestHook that #153 specified: the lab needs the test's name while
 * the test runs, so every call carries it. An after-hook would learn the name only once the test had ended.
 */
final class ForbiddenXeroCalls implements BeforeTestHook, AfterLastTestHook {

	/**
	 * Name the test about to run.
	 *
	 * @param string $test The test about to run.
	 */
	public function executeBeforeTest( string $test ): void {
		XeroLab::running_test( $test );
	}

	/**
	 * Print every forbidden call with its test, then fail the run.
	 *
	 * @throws RuntimeException When any test made a forbidden call.
	 */
	public function executeAfterLastTest(): void {
		$calls = XeroLab::forbidden();
		if ( array() === $calls ) {
			return;
		}
		$lines = array();
		foreach ( $calls as $call ) {
			$lines[] = "  {$call['method']} {$call['path']} in {$call['test']}";
		}
		$message = "The Xero lab refused calls SPEC §6 forbids:\n" . implode( "\n", $lines );
		fwrite( STDERR, "\n" . $message . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- a test runner report.
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output to a page.
	}
}

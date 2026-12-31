<?php
/**
 * Proves the ForbiddenXeroCalls extension fails a PHPUnit run that made a forbidden call (SPEC §6, §12).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Support;

use Performant\AccountingSync\Tests\XeroLab;
use RuntimeException;
use WP_UnitTestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/xero/XeroLab.php';

/**
 * A guard nobody has seen fail is not evidence, so these tests make it fail on purpose.
 */
final class ForbiddenXeroCallsTest extends WP_UnitTestCase {

	private const PUT_PATH = '/api.xro/2.0/Invoices/00000000-0000-4000-8000-000000000001';

	public function set_up(): void {
		parent::set_up();
		XeroLab::start();
	}

	public function tear_down(): void {
		XeroLab::stop();
		parent::tear_down();
	}

	/**
	 * A PUT is refused, reported with its test, and cleared once taken, so this test leaves nothing behind.
	 */
	public function test_put_is_refused_reported_and_cleared(): void {
		XeroLab::running_test( 'Fake::test_put' );
		$res = wp_remote_request(
			'https://api.xero.com' . self::PUT_PATH,
			array(
				'method' => 'PUT',
				'body'   => '{}',
			)
		);
		$this->assertSame( 405, wp_remote_retrieve_response_code( $res ) );

		$hook   = new ForbiddenXeroCalls();
		$thrown = null;
		try {
			$hook->executeAfterLastTest();
		} catch ( RuntimeException $e ) {
			$thrown = $e;
		}
		// Taken before any assertion, so a failing assertion cannot leave the real run's list dirty.
		$taken = XeroLab::take_forbidden();

		$this->assertSame(
			array(
				array(
					'method' => 'PUT',
					'path'   => self::PUT_PATH,
					'test'   => 'Fake::test_put',
				),
			),
			$taken
		);
		$this->assertInstanceOf( RuntimeException::class, $thrown, 'The hook must fail the run when a call was forbidden.' );
		$this->assertStringContainsString( 'PUT ' . self::PUT_PATH . ' in Fake::test_put', $thrown->getMessage() );

		$hook->executeAfterLastTest();
	}

	/**
	 * A whole PHPUnit run with one unreported PUT exits non-zero and names the test in its output.
	 */
	public function test_a_run_with_an_unreported_put_fails_and_names_the_test(): void {
		$root = dirname( __DIR__, 3 );
		$out  = tmpfile();
		// A child PHPUnit run is the only way to see the run exit non-zero; it reads no input and sends nothing off site.
		$proc = proc_open( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- proves the whole run fails.
			array(
				PHP_BINARY,
				$root . '/vendor/bin/phpunit',
				'--configuration',
				$root . '/tests/fixtures/forbidden-run/phpunit.xml',
			),
			array(
				1 => $out,
				2 => $out,
			),
			$pipes,
			$root
		);
		$this->assertIsResource( $proc );
		$exit = proc_close( $proc );
		rewind( $out );
		$output = (string) stream_get_contents( $out );

		$this->assertNotSame( 0, $exit, $output );
		$this->assertStringContainsString( 'ThrowawayPutTest::test_put', $output );
		$this->assertStringContainsString( 'PUT /api.xro/2.0/Invoices/', $output );
		$this->assertStringContainsString( 'forbids', $output );
	}

	/**
	 * The throwaway fixture must stay out of the main suite, or every CI run would fail on purpose.
	 */
	public function test_throwaway_fixture_is_not_in_the_main_suite(): void {
		$root   = dirname( __DIR__, 3 );
		$config = simplexml_load_file( $root . '/phpunit.xml.dist' );
		$this->assertNotFalse( $config );

		$directories = array();
		foreach ( $config->xpath( '//testsuite/directory' ) as $directory ) {
			$directories[] = trim( (string) $directory );
		}
		$this->assertNotEmpty( $directories, 'phpunit.xml.dist must name at least one test directory.' );
		foreach ( $directories as $directory ) {
			$this->assertTrue(
				'tests/phpunit' === $directory || str_starts_with( $directory, 'tests/phpunit/' ),
				"The main suite must stay under tests/phpunit, not {$directory}."
			);
			$this->assertStringNotContainsString( 'fixtures', $directory );
		}

		// The fixture's class is only loaded by the child run, so it is absent from this process.
		$this->assertFalse(
			class_exists( \Performant\AccountingSync\Tests\Fixtures\ThrowawayPutTest::class, false ),
			'ThrowawayPutTest must not load in the main run.'
		);
	}
}

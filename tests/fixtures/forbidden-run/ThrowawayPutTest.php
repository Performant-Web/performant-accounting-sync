<?php
/**
 * A throwaway test that makes one forbidden PUT and never takes it, so the run must fail on it.
 * Run only by ForbiddenXeroCallsTest, through its own phpunit.xml; the main suite does not reach this folder.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Fixtures;

use Performant\AccountingSync\Tests\XeroLab;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/xero/XeroLab.php';

/**
 * Makes an update through the lab on purpose and does not call take_forbidden().
 */
final class ThrowawayPutTest extends TestCase {

	/**
	 * The PUT is refused (405) and recorded for the run to report.
	 */
	public function test_put(): void {
		XeroLab::start();
		$res = wp_remote_request(
			'https://api.xero.com/api.xro/2.0/Invoices/00000000-0000-4000-8000-000000000001',
			array(
				'method' => 'PUT',
				'body'   => '{}',
			)
		);
		XeroLab::stop();
		$this->assertSame( 405, wp_remote_retrieve_response_code( $res ) );
	}
}

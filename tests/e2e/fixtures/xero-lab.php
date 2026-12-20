<?php
/**
 * Test-only Xero lab (SPEC §12). tests/ never ships (.distignore).
 *
 * A Playwright spec copies this into the tests site's wp-content/mu-plugins and removes it
 * afterwards, with wp-content/perfacct-lab.json (control), wp-content/perfacct-lab-requests.jsonl
 * (the request log) and the option `perfacct_lab`. Control keys: `connections` (one|two|none),
 * `queue` (route => answers), `day_remaining`, `clock_offset`.
 *
 * @package Performant\AccountingSync
 */

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Tests\XeroLab;

$perfacct_lab_class = WP_PLUGIN_DIR . '/performant-accounting-sync-for-woocommerce/tests/fixtures/xero/XeroLab.php';

if ( is_readable( $perfacct_lab_class ) ) {
	require_once $perfacct_lab_class;

	$perfacct_lab_control  = WP_CONTENT_DIR . '/perfacct-lab.json';
	$perfacct_lab_settings = is_readable( $perfacct_lab_control ) ? json_decode( (string) file_get_contents( $perfacct_lab_control ), true ) : array(); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local control file.
	$perfacct_lab_settings = is_array( $perfacct_lab_settings ) ? $perfacct_lab_settings : array();

	add_action(
		'plugins_loaded',
		static function () use ( $perfacct_lab_settings ) {
			Clock::set_offset( (int) ( $perfacct_lab_settings['clock_offset'] ?? 0 ) );
		},
		0
	);

	add_action(
		'plugins_loaded',
		static function () use ( $perfacct_lab_settings ) {
			$fresh = false === get_option( 'perfacct_lab' );
			XeroLab::start( true );
			if ( ! $fresh ) {
				return;
			}
			XeroLab::set_connections( (string) ( $perfacct_lab_settings['connections'] ?? 'one' ) );
			foreach ( (array) ( $perfacct_lab_settings['queue'] ?? array() ) as $route => $answers ) {
				XeroLab::queue( (string) $route, (array) $answers );
			}
			if ( isset( $perfacct_lab_settings['day_remaining'] ) ) {
				XeroLab::day_remaining( (int) $perfacct_lab_settings['day_remaining'] );
			}
		},
		1
	);
}

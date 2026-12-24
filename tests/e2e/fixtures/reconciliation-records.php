<?php
/**
 * Test-only: `wp eval-file` this with "make" to connect to a lab organisation with one created record, "fail" to add a failed
 * one, or "clean" to remove them. tests/ never ships (.distignore).
 *
 * @package Performant\AccountingSync
 */

// phpcs:disable WordPress.DB, WordPress.Security.EscapeOutput

use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Mapping;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Vault;

$perfacct_mode   = $args[0] ?? 'make';
$perfacct_tenant = '11111111-1111-4111-8111-111111111111';
global $wpdb;
Lifecycle::ensure();
$wpdb->query( $wpdb->prepare( 'DELETE FROM `' . Lifecycle::records_table() . '` WHERE tenant_id = %s', $perfacct_tenant ) );

$perfacct_insert = static function ( int $n, string $status, array $extra ) use ( $wpdb, $perfacct_tenant ): void {
	$wpdb->insert(
		Lifecycle::records_table(),
		$extra + array(
			'tenant_id'  => $perfacct_tenant,
			'doc_type'   => 'order',
			'doc_id'     => 900000 + $n,
			'order_id'   => 900000 + $n,
			'doc_number' => (string) ( 900000 + $n ),
			'doc_date'   => gmdate( 'Y-m-d H:i:s', time() - $n * 60 ),
			'wc_total'   => '10.0000',
			'currency'   => 'CAD',
			'reference'  => 'e2e-' . $n,
			'status'     => $status,
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
			'updated_at' => gmdate( 'Y-m-d H:i:s' ),
		)
	);
};

if ( 'clean' === $perfacct_mode ) {
	return;
}
Vault::save_tokens(
	array(
		'access_token'  => 'a',
		'refresh_token' => 'r',
		'expires_at'    => time() + 1800,
	)
);
Settings::update_state(
	array(
		'tenant_id'   => $perfacct_tenant,
		'tenant_name' => 'Lab Store Ltd',
		'siteurl'     => get_option( 'siteurl' ),
		'orgs_seen'   => array( $perfacct_tenant => 'Lab Store Ltd' ),
	)
);
Settings::update_cache(
	array(
		'lists' => array(
			'tenant_id'    => $perfacct_tenant,
			'organisation' => array(
				'name'          => 'Lab Store Ltd',
				'base_currency' => 'CAD',
				'short_code'    => '!lab',
			),
			'accounts'     => array(),
			'tax_rates'    => array(),
			'read_at'      => gmdate( 'Y-m-d H:i:s' ),
		),
	)
);
Settings::set_sync_on( true );
Settings::update( array( 'confirmed_hash' => Mapping::hash() ) );
$perfacct_insert(
	1,
	'created',
	array(
		'xero_id'     => '22222222-2222-4222-8222-222222222222',
		'xero_number' => 'INV-0001',
		'xero_total'  => '10.0000',
	)
);
if ( 'fail' === $perfacct_mode ) {
	$perfacct_insert( 2, 'failed', array( 'message' => "Account code '999' is not a valid code" ) );
}

=== Performant Accounting Sync for WooCommerce ===
Tags: xero, woocommerce, accounting, invoices, bookkeeping
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Completed WooCommerce orders and refunds become draft invoices and credit notes in Xero, never twice, with every send on one screen.

== Description ==

Performant Accounting Sync for WooCommerce is in development and not yet released.

== External services ==

This plugin connects to Xero, only after the site owner connects their Xero organisation, and only to send the orders and refunds the owner has chosen to sync.

* `login.xero.com` and `identity.xero.com`: when you press Connect to Xero, your browser goes to Xero's login page and the site then exchanges the returned code for access tokens, using your own Xero app's client id and secret. The site calls `identity.xero.com` again to refresh the tokens whenever it needs them and to revoke them when you disconnect or uninstall. No order data is sent.
* `api.xero.com`: to list the organisations you connected (Connect), to read the organisation, accounts and tax rates, and to create draft invoices and credit notes (Refresh from Xero, Check in Xero, and sending only while syncing is allowed). Order data (amounts, dates, line items, and the customer name and email for the contact) is sent.

Xero's [terms of use](https://www.xero.com/legal/terms/) and [privacy notice](https://www.xero.com/legal/privacy/) apply.

== Changelog ==

= 0.1.0 =
* In development.

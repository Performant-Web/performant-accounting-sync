=== Performant Accounting Sync for WooCommerce ===
Contributors: performantweb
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
* `api.xero.com`: to list the organisations you connected (when you press Connect), to read the organisation, accounts and tax rates (Connect and Refresh from Xero), to read the status of entries (Check in Xero), and, only while syncing is allowed (connected, switched on by you and a preview confirmed), to look up and create contacts and draft invoices and credit notes. For each invoice and credit note: the reference (with the order number), date, currency, line descriptions (product names, SKUs, variation attributes, shipping method, fee names), quantities, amounts, account codes, tax rates and tax amounts. For the contact, by default one shared contact name ("Web store customers" unless you change it). Only if you choose a contact per customer on the Settings tab are the customer's billing name or company, email address and billing address sent, on their first sale. Never sent: shipping address, phone, customer note, order notes, IP address, user agent, payment method or details, coupon codes, customer account data.
* `go.xero.com`: only links on the Status and Reconciliation tabs that open an invoice or credit note in Xero. Your browser opens it when you click one; the plugin itself never contacts it and sends nothing there.
* `developer.xero.com`: only a link on the Connection tab to Xero's developer portal, where you create your own Xero app. Your browser opens it when you click it; the plugin itself never contacts it and sends nothing there.

Xero's [terms of use](https://www.xero.com/legal/terms/) and [privacy notice](https://www.xero.com/legal/privacy/) apply.

== Frequently Asked Questions ==

= I restored a backup. What do I do? =

Press Check before sending on the Settings tab.

= What happens to orders while the plugin is off? =

Orders and refunds made while the plugin was deactivated or syncing was off are found by Find past orders and refunds on the Settings tab, after you switch syncing on again. It looks back at most 30 days.

= Can I use WP-CLI? =

Yes: `wp performant-accounting status`, `list [--status=<status>] [--format=table|json|csv]`, `preview <order-id>`, `run [--limit=<n>]` and `retry <record-id>`. Exit 0 is success, 1 means nothing was sent (not connected, syncing off, a run in progress), 2 means a mistake in the command.

= Something went wrong. What do I send you? =

Open the Settings tab, press Copy under Copy diagnostics and paste your diagnostics into your support request. The same facts are in Tools → Site Health → Info. They hold no secret, token, tenant id or contact details.

== Changelog ==

= 0.1.0 =
* In development. Network deactivation unschedules our jobs on every site, and every WP-CLI command first gives an older site its tables (or stops with the error and exit code 1).
* In development. Copy diagnostics on the Settings tab and in Site Health → Info.
* In development. WP-CLI: `wp performant-accounting status`, `list`, `preview <order-id>`, `run` and `retry <record-id>`, with exit codes 0, 1 and 2.
* In development. A contact per customer (Settings tab, off by default): on a customer's first order the billing name or company, email and billing address become a Xero contact, found by email first; the site keeps only a hash of the email and the contact id. At 100,000 customers, or with no billing email, an order uses the shared contact.
* In development. Contact lookups escape a backslash in the name or email, and the status header says an order used the shared contact because the contacts list was full or it had no billing email.
* In development. Remove old records (Settings tab, REST `POST /records/cleanup`): deletes, after a confirmation that gives the count, records of documents more than 13 months old that are in Xero, skipped or handled, and moves the start date forward so they can't be recorded again.
* In development. Privacy: Tools → Export and Erase Personal Data include the Xero contacts linked to a customer's email (erasing removes the link on this site, never anything in Xero), and the privacy-policy guide has suggested text on what goes to Xero.
* In development. Find past orders and refunds (Settings tab, REST `POST /backfill`): orders and refunds in the last 30 days (or since the start date) that have no record get one, in batches of 200; it also runs when syncing is switched on again after the site address changed. A run that fails partway keeps the count of records it had already made.
* In development. The Accounting box on the order screen (HPOS and posts storage): the order's and its refunds' status, Xero numbers as links and the fix for each.
* In development. After a row action, the status header's links (such as "1 Failed") are refreshed from the same answer as the row, so they no longer show a failure that Retry has cleared.
* In development. Reconciliation row actions: Retry, Look again, Send anyway, Mark handled, Mark resolved and a Preview link (the row changes in place from the route's answer, no reload); REST `POST /records/<id>/retry`, `look-again`, `send-anyway`, `handled` and `resolve`.
* In development. The Reconciliation tab (the first tab): counts per status for a period, a filtered list of records with Xero's own message, and the status header's lines for the daily limit, a full ledger, records that need attention, and sending; REST `GET /records`.
* In development. Check in Xero (Reconciliation tab): one read of Xero's status for the page's entries, shown under each Xero number, and Create again for an entry Xero shows as deleted or voided; REST `POST /records/check` and `POST /records/<id>/create-again`.
* In development. Starting a send: switching syncing on, confirming a preview, connecting, Refresh from Xero and reactivating start a run a minute later; saving the mapping or refreshing re-evaluates orders that needed mapping or attention; Check before sending on the Settings tab (REST `POST /check-before-sending`) makes every document not yet in Xero be looked up there first, as connecting and switching on again after a site address change do.
* In development. Refunds: a refund is recorded when it is made, waits for its order's record, and follows it.
* In development. Refunds: the refund eligibility table decides waiting, waiting for its order, skipped or needs-attention.
* In development. Refunds: a refund is built into the exact draft credit note (CreditNoteBuilder), ready to send.
* In development. Recording: orders are recorded when they reach the trigger status, and changes to an order already in Xero are flagged.
* In development. The Mapping and preview tab's mapping: accounts, tax sets and Scan orders, which finds the tax sets in the backfill window; REST `POST /mapping` and `POST /scan`; a scan that cannot be scheduled shows as stopped.
* In development. The Settings tab: trigger status, start date, shared contact name and Keep data; REST `POST /settings`.
* In development. The Mapping and preview tab's preview: the exact draft invoice for one order (no call to Xero), the fields that would leave the site, Switch syncing on and off, and Looks right, confirm; REST `GET /preview`, `POST /sync-on`, `POST /sync-off` and `POST /confirm`; a status line while syncing is on and nothing is confirmed.
* In development. Sending: waiting orders go to Xero as draft invoices, one at a time, with the sending state, pacing and pauses.
* In development. Sending: a record whose shared contact is already known is sent without waiting, so a batch sends up to 20 invoices.
* In development. Refunds: a waiting refund is sent as a draft credit note with its order's contact once its order is in Xero, with the same recovery and lookup first.
* In development. Recovery: an order left in the sending state is looked up in Xero by its reference before it is ever sent again, and orders from before the installation are looked up by reference and label first.
* In development. WooCommerce → Accounting Sync: the Connection tab (the steps to create your Xero app, the redirect URI with Copy, the client id and secret, Connect to Xero, choosing the organisation, Refresh from Xero and Disconnect) and the status header's connection lines; REST `GET /status`.
* In development. REST routes for connecting: save the client id and secret, connect, choose the organisation, disconnect and refresh the lists from Xero, for users who can manage WooCommerce only (filter `perfacct_capability`).

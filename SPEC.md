# SPEC: Performant Accounting Sync for WooCommerce

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-accounting-sync-for-woocommerce` (not yet checked; `performant-accounting-sync` was free on WordPress.org when checked 2026-12-06; recheck before submission) |
| Status | draft |
| Category | store-operations |
| Last updated | 2026-12-19 |
| Minimum versions | WordPress 6.8, PHP 8.0, WooCommerce current and one version back (factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-accounting-sync.md` (figures of 2026-12-06), rechecked in §4 and §16 on 2026-12-19 |
| Taste and defaults | factory [`design-guidance.md`](https://github.com/Performant-Web/factory/blob/main/design-guidance.md) |
| Outside service | Xero (accounting API), through the store owner's own Xero app |
| Prefix | `perfacct_` (options, hooks, tables, meta); REST `performant-accounting/v1`; namespace `Performant\AccountingSync`; CLI `wp performant-accounting` |

## 1. One-liner

Completed WooCommerce orders and refunds become draft invoices and credit notes in Xero, never twice, with every send on one screen.

(132 characters.)

## 2. The problem and who has it

A small store sells online and keeps its books in Xero. Someone types each sale into Xero by hand, or pays for a sync service that needs an account with another company. Mistakes are costly: a sale entered twice, or a refund that edits the original sale, makes the books wrong in a way that is slow to find and to undo.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Store owner | Stop retyping sales into Xero | Each completed order shows up in Xero once, with the right lines and tax, without an account anywhere but Xero |
| Bookkeeper | Review sales before they reach the books | Nothing is approved in Xero without them; one screen says what was sent, what failed and why, and what is waiting |
| Agency or developer | Set it up for a client safely | Nothing leaves the site until the owner connects and switches it on; a preview shows exactly what would be created |

## 3. Evidence: the pains we fix

Low-star reviews of the category's leader were read by title on 2026-12-19 (the review list shows titles only); support threads and plugin pages are in §16. The category is small (about 7,000 active installs across three plugins, factory research of 2026-12-06), so the evidence is thin and each pain below has a source.

| # | Pain | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | The leading plugins need an account with their maker and connect through its service, even on the free plan | [MyWorks Sync for QuickBooks Online](https://th.wordpress.org/plugins/?p=90908) ("Requires a MyWorks forever free Launch or paid plan"), [MyWorks Sync for Xero](https://de.wordpress.org/plugins/?p=172236) | No account with us. The owner connects their own Xero app; the site talks to Xero only (F1, Must never 9) |
| P2 | No HPOS support | review "[Still no real HPOS support](https://wordpress.org/support/topic/still-no-real-hpos-support/)" (2025-05-19) | HPOS declared and tested on and off; orders read only through WooCommerce's order API (§11) |
| P3 | Bugs nobody can see, and no answers | reviews "[Buggy. Very buggy](https://wordpress.org/support/topic/buggy-very-buggy/)", "[Disappointed in customer service – buggy](https://wordpress.org/support/topic/disappointed-in-customer-service-buggy/)", "[Brutal Service](https://wordpress.org/support/topic/brutal-service/)" | Every send is recorded with its result and Xero's own message; the reconciliation screen shows each one (F5); Copy diagnostics for support (F7) |
| P4 | Sales counted twice in the books: once by the sync, once by the bank feed | [QuickBooks community thread](https://quickbooks.intuit.com/community/3rd-party-apps-34/woocommerce-help-99635) (2021-02-24, "seems to double count these") | v0.1 creates draft invoices only and records no payment, so nothing is put into a bank account; the bookkeeper approves and matches payments in Xero (Must never 7) |
| P5 | Duplicates | [WP Swings forum](https://forums.wpswings.com/topic/how-to-sync-between-woocommerce-and-quickbooks-without-causing-duplicates/) (2025-09-12); MyWorks for Xero's page notes orders entered by hand in Xero "may not be recognized" | One ledger row per document and organisation, an idempotency key on every create, and a reference check for orders older than the installation (F4, Must never 1) |
| P6 | Refunds cost extra | [Integration for WooCommerce and QuickBooks](https://wordpress.org/plugins/wp-woocommerce-quickbooks/): Credit Memo and Refund Receipt are in its premium list | Refunds become draft credit notes, free (F6) |

## 4. Competitors and our angle

Pages read 2026-12-19. "Last updated" is the page's own relative date on that day.

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [MyWorks Sync for WooCommerce & QuickBooks Online](https://th.wordpress.org/plugins/?p=90908) | 5,000+ | "3 days ago" (version 3.1.3) | 4.7/5 (75: 67, 2, 0, 0, 6) | Real-time order, customer and product sync; setup wizard; 24/7 ticket support on every plan | Needs a MyWorks account and connects through its service; free plan pushes 7 days of history; two-way inventory and transaction fees are paid (Rise $19/month and up, billed annually); requires PHP 7.3, WordPress 5.3 |
| [Integration for WooCommerce and QuickBooks](https://wordpress.org/plugins/wp-woocommerce-quickbooks/) | 1,000+ | "5 days ago" (version 1.3.5) | 4.9/5 (15: 14, 1, 0, 0, 0) | Free invoice and customer creation through the owner's own QuickBooks app (its page has "How to Create Quickbooks APP"); field mapping; logs with resend; HPOS | Sales receipts, credit memos, refund receipts, payments, complete tax detail and bulk send are premium |
| [MyWorks Sync for WooCommerce & Xero](https://de.wordpress.org/plugins/?p=172236) | 1,000+ | "1 week ago" (version 1.4.4) | 5.0/5 (2: 2, 0, 0, 0, 0) | Xero sync of orders, customers, products, payments, fees and deposits; "complete global tax and multi-currency support"; page states it never duplicates | Needs a MyWorks account; the page does not say which features the free Launch plan includes; requires PHP 7.4 and a Linux server; paid plans Rise $19, Grow $39, Scale $69 a month, billed annually |

**Our angle in one sentence:** the careful first step: each sale reaches Xero once, as a draft the bookkeeper approves, with no account anywhere but Xero and every send visible.

We do not try to match the leaders on breadth. v0.1 does one service, one direction, drafts only, and does it so that a mistake is a draft to delete rather than a posted entry to reverse.

**Parity with the closest competitor's free version** (MyWorks Sync for WooCommerce & Xero, its "Key Features" list on the page of 2026-12-19; the page does not say which of these its free plan includes, so every listed feature gets a row).

| Their listed features | Ours | Where |
| --- | --- | --- |
| Customisable settings | v0.1: the mapping and the few settings in F2 and F7 | F2, F7 |
| Integration inside WooCommerce orders | v0.1: a sync box on the order screen | F5 |
| Automatic sync, as often as every 5 minutes | v0.1: an order is queued when it reaches the chosen status and sent within about a minute | F4 |
| Two-way product and inventory sync | not doing: one direction only (Must never 2) | §7 |
| Payment, transaction-fee and bank-deposit sync | later: needs accounting rules that v0.1 cannot verify (§15) | §7 |
| Mapping rules for customers and products | v0.1: one contact for all orders, or a contact per customer; products are lines with an account, not Xero items | F2, F3 |
| Custom field mapping | not doing in v0.1: the fields sent are fixed and listed (Must never 4) | §7 |
| Global tax | v0.1: WooCommerce's own tax amounts sent per line with an owner-mapped Xero tax rate | F2, F3 |
| Multi-currency | later: orders not in the organisation's base currency are skipped with the reason | F4 |
| Historical data: sync past orders | v0.1: up to 30 days back | F4 |
| Support and a setup call | not doing: support is the forum, with Copy diagnostics | F7 |
| *Not listed by them:* a preview before anything is created | v0.1 | F3 |
| *Not listed by them:* refunds | v0.1, as draft credit notes | F6 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | Accounting Sync |
| Tags (up to 5) | xero, woocommerce, accounting, invoices, bookkeeping |
| Other phrases for the readme | woocommerce xero integration; sync woocommerce orders to xero; woocommerce xero invoices; woocommerce refunds credit notes xero; myworks alternative |

How these were chosen: the factory research's seed searches (`woocommerce xero integration`, `myworks alternative`); the competitors' names all contain "WooCommerce" and the service's name. `xero` and `woocommerce` name products we work with (NAMING rule 4). "Accounting Sync" names the job rather than one service. Volumes were not measured.

## 6. Must never

On top of STANDARDS §1. Checked against §4: drafts only (7) and no payments are below what the leaders list; they are the v0.1 safety line because a posted entry is hard to undo, and the owner still gets every sale into Xero.

1. **Create the same entry twice.** One ledger row per (organisation, document) with a unique index and a reference unique to the document; the record is set to `sending` and committed before each create; a record left in `sending` (no answer, or a crash) is sent again only after a lookup of its reference in Xero answers "not there", and goes to `needs_check` when the lookup can't be done; a document older than the installation is looked up before its first send; an `Idempotency-Key` on every create, as a second guard only (F4). This holds without relying on how long Xero keeps idempotency keys. Every status write is a compare-and-set, so no two processes or clicks can both send. Two cases rely on the owner: a database restored from a backup (Check before sending, F7, and every Connect make every record not yet in Xero be looked up first), and a copy of the site (a changed site address stops sending until the owner says the store moved, F4).
2. **Edit or delete anything in Xero.** The plugin only creates (invoices, credit notes and, in per-customer mode, contacts) and reads. It never updates or deletes an invoice, credit note, contact, account or tax rate, its own included. The only other call is revoking its own connection (F1).
3. **Send anything before the owner has connected, switched syncing on and confirmed a preview.** Activation, connecting and mapping send no order data. Changing the mapping after confirming stops sending until a preview is confirmed again; documents are still recorded meanwhile, so none is lost (F3, F4).
4. **Send a field that is not in the table in §13.** In particular never the shipping address, phone, customer note, IP address, payment details or order notes.
5. **Turn a refund into an edit.** A refund is its own credit note; the order's invoice is never touched.
6. **Send an order in a currency other than the organisation's base currency.** Skipped with the reason (F4).
7. **Create an approved entry, or record a payment.** Every invoice and credit note is created with status `DRAFT`.
8. **Show, log or export a secret.** The client secret and tokens are never shown after saving, never written to a log, diagnostics or export, and are deleted on disconnect and uninstall.
9. **Contact any host but Xero's.** The site calls only Xero's identity and API hosts (§13), and nothing ever goes to us.
10. **Do unbounded work** (STANDARDS N8): sends, scans, backfill and checks run in batches with a pace and a daily stop (F4); the ledger and contacts map have caps (§9).
11. **Lose a document silently** (STANDARDS N10). Every order that reaches the trigger status and every refund, while connected and switched on, gets a record with a status (up to the ledger's hard ceiling, §9); documents from while the plugin was off, the ledger was above its ceiling or the site address had changed are found by Find past orders and refunds, and the screen says when that is needed.

## 7. Scope

| Capability | In v0.1 |
| --- | --- |
| Connect one Xero organisation through the owner's own Xero app; disconnect | yes |
| Map accounts and tax rates, read from Xero | yes |
| Preview exactly what would be created, and confirm before syncing | yes |
| Completed orders to draft invoices; refunds to draft credit notes | yes |
| One shared contact, or a contact per customer (off by default) | yes |
| Past orders and refunds up to 30 days back | yes |
| Reconciliation screen, order-screen box, status header, WP-CLI, Copy diagnostics | yes |

The plugin does this whole job for one store, and all of it is free: no account with us, no card, no key of ours.

**Not doing (v1), and why:**
- **Payments, payment-processor fees, payouts and bank deposits.** Each needs an accounting rule that could not be checked against Xero's documentation or a real organisation (§15); a wrong payment lands in a bank account and is the double counting of P4. The bookkeeper records payments in Xero.
- **Approved (posted) invoices.** Drafts until the mapping has been reviewed on real books; see §15.
- **Multi-currency.** The exchange rate and gains and losses are accounting choices; orders in another currency are listed as skipped.
- **QuickBooks Online and other services.** One service, done right. All Xero calls live in one client class (`Xero\Client`).
- **Two stores in one Xero organisation.** References are unique per store, but the lookup for older documents (F4 step 2) trusts a reference ending in the same order id, and two stores often have the same order ids: one store's entry could be taken as the other's, and that order would not be sent. This is why one store per organisation is supported.
- **Two-way sync, products and inventory in Xero.** One direction keeps the plugin from changing anything it did not create.
- **Custom field mapping.** The fields sent are fixed so the screen can say exactly what leaves the site.
- **Editing or voiding entries when an order changes after sync.** The change is flagged on the screen (F5); the bookkeeper corrects it in Xero.

## 8. User flows and acceptance criteria

Each flow says where its code lives (namespace `Performant\AccountingSync`, under `src/`), what starts it, its empty and error states, and what it leaves out. Capability for every screen, route and action: `manage_woocommerce` (filter `perfacct_capability`). v0.1 is done when every box is ticked.

**Build order.** Milestone 1: `Lifecycle`, `Settings`, `Vault`, `Xero\OAuth`, `Xero\Client`, `Xero\Lists`, the screen's Connection tab and the connection lines of the status header (F1), the Xero lab (§12). Milestone 2: `Mapping`, `Jobs\ScanJob`, `Builder\InvoiceBuilder`, `Contacts` in shared mode, `Eligibility`, `Ledger`, the Mapping and preview tab and the Settings tab (F2, F3, F7 settings). Milestone 3: `Watcher`, `Jobs\SyncJob` with the `sending` state and recovery, sending orders, the Reconciliation tab and the order-screen box (F4, F5). Milestone 4: refunds (F6), per-customer contacts, `Jobs\BackfillJob`, Check in Xero, Remove old records. Milestone 5: WP-CLI, Copy diagnostics, `Privacy`, the multisite and uninstall suites (F7, §14). §15 items 1 and 2 touch milestone 1; items 3, 4 and 12 to 16 milestone 2; items 5 to 11 milestone 3.

**Words used below.**
- *The organisation*: the one Xero organisation the site is connected to, identified by its tenant id.
- *A document*: a WooCommerce order or a WooCommerce refund.
- *An entry*: what the plugin creates in Xero for a document: a draft invoice (type `ACCREC`) for an order, a draft credit note (type `ACCRECCREDIT`) for a refund.
- *A record*: the plugin's ledger row for one document and one organisation (§9). Its *status* is one of the stored values in the F4 status table.
- *A send*: one create call for one entry.
- *The site key*: the first 8 hexadecimal characters of the SHA-256 of the `siteurl` option, computed at first activation and stored in `perfacct_site_key`. A reinstall at the same address computes the same key.
- *The reference*: `<label> [<site key>-o<order id>]` for an order and `<label> R [<site key>-r<refund id>]` for a refund, where the label is `WC-<order number>` (cut to 30 characters; filter `perfacct_reference_label` may change the label only). It is unique per document and per site, is stored in the record before the first send, and never changes for that record. It is sent in the entry's `Reference` field.
- *Switched on*: the owner's switch `perfacct_sync_on` is `1`. While connected and switched on, `Watcher` records documents.
- *Confirmed*: the hash of the mapping (§9: accounts, tax map, `tax_none`, contact mode, shared contact name, the tenant id) equals the hash stored at the last Confirm.
- *Sending is allowed*: connected with the lists read, switched on, confirmed, not paused (F4), header lines 2 to 4 not shown, and the ledger under its cap. `SyncJob` sends only then.
- *The trigger status*: the order status that queues an order (setting; default `completed`; choices `processing`, `completed`).
- *The start date*: orders and refunds created before it are never sent. Empty until the owner first switches on, when it is set to that day (site time zone). When the owner changes it, the new date may be no earlier than 30 days before that day (checked only on change).
- *The backfill window*: from the later of the start date (or, while it is empty, 30 days before today) and 30 days before today, until now. F2's scan, the preview's default order and Find past orders use it.

**F1 Connect and disconnect.** Code: `Admin\Screen` (Connection tab), `Vault`, `Xero\OAuth`, `Xero\Lists`, `Rest`. The tab explains, in five numbered steps with a link to Xero's developer portal, how to create a Xero app of type web app for the owner's own organisation, and shows the redirect URI to paste into it: `<admin_url>admin.php?page=performant-accounting&perfacct_oauth=callback` with a Copy button. The owner pastes the client id and client secret and presses **Save**; the secret field is then shown as "Saved" with **Replace**, never as text (Must never 8). **Connect to Xero** is offered only while not connected (to change organisation, Disconnect first). It sends the browser to Xero's authorisation page with the scopes in §15 item 1 and a `state` value (32 random characters, stored in the transient `perfacct_oauth_<user id>` for 10 minutes, single use). On return, the callback checks `state`, exchanges the code for tokens, reads the connections list, and:
- one organisation: it is chosen;
- several: the tokens are kept, the list is stored in the transient `perfacct_orgs_<user id>` for 10 minutes, and the tab lists them for the owner to pick (`POST /organisation` accepts only an id from that list). Until then the header shows line 9 with "Choose an organisation". When the transient has expired, the next visit deletes the tokens and Connect starts over;
- none: "This Xero app has no organisation connected. Try again and choose an organisation in Xero."
The tenant id and name, and the site's `siteurl`, are stored in plain text in `perfacct_state` (the tenant id is not a secret; the tokens are). Then `Xero\Lists` reads the organisation (name, base currency), the active accounts and the active tax rates (3 calls) into `perfacct_cache`. If any of the 3 fails, the site stays connected, the tab and header line 9 say "Couldn't read from Xero. Press Refresh from Xero.", and Switch syncing on is not offered until all 3 have been read. If the chosen tenant differs from the one the mapping was made for (`mapping_tenant`), the mapping and the confirmation are cleared. **Refresh from Xero** repeats the 3 calls; a mapped account or tax rate that is no longer in the lists makes the mapping incomplete (F2). **Disconnect** revokes the connection at Xero (one call, §15 item 1), then deletes the tokens, the tenant, the client id and the client secret whatever the answer, switches syncing off, and keeps the ledger. Its current-tenant `sending` records move to `needs_check` ("Disconnected before Xero's answer was read") by compare-and-set (F4). On the Reconciliation tab, Mark handled stays offered for `needs_check` records of other organisations; Look again works after reconnecting the same organisation.

*Tokens.* An access token is refreshed when it expires within 60 seconds. A refresh runs under the lock `perfacct_token` (CORE C5's lock, 60 seconds): the process that takes the lock reads the stored tokens again and refreshes only if they are still due, then stores the access token and the refresh token the answer returns. A process that finds the lock taken re-reads the stored tokens every second for up to 10 seconds and uses the new token as soon as it appears; after 10 seconds it treats the call as "no answer". Only a 400 or 401 from the token endpoint marks the connection broken (header line 2); a time-out, 5xx or 429 is "no answer": the call that needed the token is not made, and the batch stops as the F4 call table says.

Errors, shown on the tab:

| Case | Text |
| --- | --- |
| `state` missing, wrong, already used or older than 10 minutes | "The connection attempt expired or didn't come from this site. Press Connect to Xero again." |
| Xero returned `error=access_denied` | "Xero access was not granted. Nothing was changed." |
| Token exchange answered 400 or 401 | "Xero refused the client id or secret. Check them in your Xero app, then Replace." |
| Token exchange timed out or 5xx | "Xero didn't answer. Try again in a minute." |
| Stored secrets cannot be decrypted (the site's salts changed) | "The saved Xero details can no longer be read on this site. Enter the client id and secret again, then Connect." The site counts as not connected: the unreadable credentials and tokens are deleted, syncing is switched off, and records are kept. |

- [ ] Given a fresh install, when the Connection tab is opened, then the redirect URI is shown and no outbound request has been made.
- [ ] Given a saved client secret, when the tab, diagnostics, the REST `GET /status` and the event log are read, then none contains the secret or any token.
- [ ] Given the lab's token answer and one organisation in the connections list, when the callback runs with the right `state`, then the organisation is stored, exactly 3 list calls are made, and the tab shows its name and base currency.
- [ ] Given two organisations in the connections list, then no list call is made until the owner picks one; `POST /organisation` with an id not in the list answers 400.
- [ ] Given a callback with a `state` from another user, then the first error is shown and no token request is made.
- [ ] Given Disconnect, then one revoke call is made, the four secrets and the tenant are gone from the database, syncing is off, and ledger rows are unchanged; with the revoke answering 500, the same holds.
- [ ] Given an access token expiring in 30 seconds, when a send starts, then one refresh is made first and the new refresh token replaces the old one.
- [ ] Given two processes needing a refresh at the same moment, then exactly one refresh call is made and both use its token.
- [ ] Given a refresh that times out, then header line 2 is not shown, no send is made, and the next run refreshes again.
- [ ] Given a mapping made for organisation A, when the owner disconnects and connects organisation B, then the mapping and the confirmation are empty.

**F2 Mapping.** Code: `Mapping`, `Jobs\ScanJob`, `Admin\Screen` (Mapping and preview tab), `Xero\Lists`. The owner chooses, from the cached lists:
- the account for product lines (`account_sales`), for shipping lines (`account_shipping`; the screen offers the sales account as a choice) and for fee lines (`account_fees`);
- for each *tax set*, a Xero tax rate, and one Xero tax rate for "Lines with no tax" (`tax_none`).

*A tax set* is the sorted list of WooCommerce tax rate ids that count on one order or refund line: a rate id whose stored amount on the line is an empty string (WooCommerce's mark for a tax-exempt customer) does not count; a numeric amount, `0` included, counts. A line with no counting rate id is a line with no tax. Sets are written like `4` or `5+6`.

`ScanJob` (CORE C5, batches of 200 orders or 20 seconds) reads the orders in the trigger status (and `completed`, when the trigger is `processing`) in the backfill window through `wc_get_orders()` and stores each tax set found, with its WooCommerce rate names, percentages and an order count, in `perfacct_cache` with the scan time. It starts when the tab is opened and the last scan is older than one hour, or when the owner presses **Scan orders**; the tab shows "Scanned <n> of <m> orders" while it runs and the stored list otherwise. A tax set met by `Watcher` or `SyncJob` that is not in the list is added to it at once. A Xero tax rate or account that is not active is not offered.

*The mapping is complete for a document* when the sales account, `tax_none`, the shipping account (if it has a shipping line), the fee account (if it has a fee line) and a rate for each of its tax sets are set, and every one of them is in the current cached lists. **Save** stores the mapping; if the mapping hash changed, the confirmation is cleared (sending stops, recording goes on: Must never 3).
- [ ] Given orders using WooCommerce tax rates 4 and 5+6, when the scan has finished, then the tab lists the sets `4`, `5+6` and "Lines with no tax", each with its rate names.
- [ ] Given a line whose rate 7 amount is an empty string and whose rate 4 amount is `0.00`, then its tax set is `4`.
- [ ] Given a confirmed preview, when the shipping account is changed and saved, then the confirmation is cleared, no send is made, an order reaching the trigger status still gets a `waiting` record, and the status header shows line 7.
- [ ] Given 1,000 orders in the window, when the tab is opened, then the page itself makes 6 queries of ours or fewer and `ScanJob` reads the orders in 5 batches.
- [ ] Empty state (connected, no orders in the trigger status in the window): "No orders to map yet. Tax sets appear here as orders reach <status>." The accounts and "Lines with no tax" can still be set.

**F3 Preview and confirm.** Code: `Builder\InvoiceBuilder`, `Builder\CreditNoteBuilder`, `Contacts`, `Eligibility`, `Admin\Screen`. The preview shows the order the owner types; otherwise the order of the oldest `waiting` or `needs_mapping` record; otherwise the newest order in the trigger status in the backfill window. It shows, as a table, exactly the entry the plugin would send: type, status `DRAFT`, contact, date, reference, currency, and each line's description, quantity, unit amount, account, Xero tax rate and tax amount, then the entry's totals beside the order's totals, and the `Eligibility` result (F4) for the order. Under it, the list of fields that would leave the site for this order (§13). The preview makes no outside call.

Two buttons:
- **Switch syncing on** (offered when connected, not switched on, and the sales account and `tax_none` are set): sets `perfacct_sync_on` to `1` and, if empty, the start date. From then on documents are recorded (F4); nothing is sent until a preview is confirmed.
- **Looks right, confirm** (offered when the previewed order's mapping is complete and its entry's total equals the order's): stores `confirmed_at` and the mapping hash. With syncing switched on, sending is then allowed.
Empty state (no order to preview): "No order in <status> since <date> yet. Switch syncing on: the first order will wait here for you to preview and confirm."

*Building an invoice from an order* (`InvoiceBuilder`). Amounts are computed in integer ten-thousandths of the currency unit; "round2" means rounded to 2 decimals, half away from zero.
1. One line per product line item: description `<product name>` plus ` (<SKU>)` when it has one, plus `, <attribute>: <value>` for each variation attribute; quantity; unit amount = the line total after discounts ÷ quantity at 4 decimals (sent with `unitdp=4`); account `account_sales`; the Xero tax rate of the line's tax set (or `tax_none`); tax amount = round2 of the line's total tax. If round2(quantity × unit amount) differs from round2(line total), the line is sent as quantity 1, unit amount = round2(line total), and the description gets ` × <quantity>`.
2. One line per shipping line: `Shipping: <method title>`, quantity 1, unit amount round2(total), account `account_shipping`, tax as above.
3. One line per fee line: `<fee name>`, quantity 1, unit amount round2(total), account `account_fees`, tax as above. A negative fee keeps its negative amount.
4. `LineAmountTypes` is `Exclusive`. If the sum of the line tax amounts differs from round2(the order's total tax) by no more than 0.01 for each taxed line, the difference is added to the line with the largest tax amount (the first such line on a tie).
5. *The entry's total* is the sum of round2(quantity × unit amount) over the lines plus the sum of their tax amounts. When it differs from round2(the order total), the preview shows both and does not offer Confirm for this order, and `Eligibility` gives `needs_manual`/`total_differs` (F4).
6. Contact (shared mode, the default): the contact named in `shared_contact_name` (default "Web store customers"). Contact (per-customer mode): the order's billing email, then the billing company, or else first and last name, or else the billing email as the name, and the billing address. How the contact's id is found or created is in F4 step 3.
7. Date: the order's created date in the site's time zone (§15 item 13); due date the same day (§15 item 4).
- [ ] Given order #1001 in CAD (the organisation's base currency) with 3 × "Blue Mug" SKU MUG-1 at 12.00 and tax rate 4 (13%) giving 4.68, and "Flat rate" shipping 10.00 with tax 1.30 (order total 51.98), when it is previewed, then two lines are shown: "Blue Mug (MUG-1)", 3, 12.0000, the sales account, set `4`'s rate, 4.68; "Shipping: Flat rate", 1, 10.00, the shipping account, set `4`'s rate, 1.30; entry total 51.98, equal to the order; the reference is `WC-1001 [<site key>-o<id>]`.
- [ ] Given a line of 300 units with a line total of 1.00, then it is previewed as quantity 1, unit amount 1.00, description ending " × 300".
- [ ] Given two lines whose stored taxes are 1.555 and 2.445 and an order tax of 4.00, then the line taxes are 1.56 and 2.44 (the second line absorbs the −0.01).
- [ ] Given two lines whose stored taxes are 1.00 and 1.00 and an order tax of 2.05, then no adjustment is made (0.05 is more than 0.01 per taxed line), the entry's total differs, and Confirm is not offered.
- [ ] Given a variable product "T-shirt" with Size: L, then the description is "T-shirt, Size: L".
- [ ] Given a tax set with no mapping, then the preview shows "Map the tax rates used by this order first" and Confirm is not offered.
- [ ] Given a new store with no orders, then the empty state is shown, Switch syncing on is offered, and Confirm is not.
- [ ] Given the preview is opened, then the request log shows no outbound request.

**F4 Recording and sending.** Code: `Watcher`, `Eligibility`, `Ledger`, `Contacts`, `Jobs\SyncJob`, `Jobs\BackfillJob`, `Xero\Client`. One store per Xero organisation is supported (§7).

*Recording.* While connected and switched on (confirmed or not), `Watcher` inserts a record for the current tenant when an order reaches the trigger status, or `completed` when the trigger status is `processing` (hook `woocommerce_order_status_changed`, from either checkout, the admin or the REST API), and when a refund is created (`woocommerce_refund_created`). The request runs `Eligibility`, inserts the record with its reference, and schedules `SyncJob`; it makes no outside call. When a refund is recorded and its order has no record but is in the trigger status or `completed` and was created on or after the start date, `Watcher` (and `BackfillJob`) inserts the order's record first, as Find past orders would; so a `waiting_order` refund always waits on an order that is recorded or not yet complete. When a record already exists for this tenant and document, `Watcher` does not insert another; it re-evaluates the existing record only where the lifecycle table below says so.

*Eligibility* (`Eligibility`). It runs at insert, at every re-evaluation the lifecycle table names, and again just before each send, so a change or a mapping fix in between applies. Each run also refreshes the record's `wc_total`, `doc_number` and `currency` from the document. For an order, the first matching line decides:

| # | Order condition | Status and reason |
| --- | --- | --- |
| 1 | the order no longer exists or is in the trash | `skipped`, `deleted` |
| 2 | created before the start date | `skipped`, `before_start` |
| 3 | its status is neither the trigger status nor `completed` | `skipped`, `status_changed` |
| 4 | currency differs from the organisation's base currency | `skipped`, `currency` |
| 5 | total is 0 | `skipped`, `zero_total` |
| 6 | the mapping is not complete for it (F2) | `needs_mapping` |
| 7 | the entry's total differs from the order's (F3 rule 5) | `needs_manual`, `total_differs` |
| 8 | otherwise | `waiting` |

For a refund, the first matching line decides. *The order's record* is the record for the refund's order and the current tenant.

| # | Refund condition | Status and reason |
| --- | --- | --- |
| 1 | the refund or its order no longer exists or is in the trash | `skipped`, `deleted` |
| 2 | the refund was created before the start date | `skipped`, `before_start` |
| 3a | there is no order's record, and the order was created before `removed_before` | `needs_manual`, `order_removed` |
| 3 | the order's record is `skipped`, or there is none and the order was created before the start date | `skipped`, `order_skipped` |
| 4 | the order's record is `handled` | `needs_manual`, `order_handled` |
| 5 | there is no order's record yet, or it is anything but `created`, `created_mismatch` or `found_existing` | `waiting_order` |
| 6 | the refund has no lines | `needs_manual`, `no_lines` |
| 7 | the mapping is not complete for it | `needs_mapping` |
| 8 | the credit note's total differs from the refund's (F6) | `needs_manual`, `total_differs` |
| 9 | otherwise | `waiting` |

So a refund is sent only after its order's entry exists in Xero (rows 3 to 5, checked again just before the send), is never lost when it comes first (it waits as `waiting_order`), and is skipped with its order, which the screen says in words: "Not sent: its order was not sent (<the order's reason>)".

**Record lifecycle.** Every status, what puts a record in it, and what takes it out. "Re-evaluate" means: run `Eligibility` and store its answer. Whenever an order's record is inserted or changes status, `Ledger` re-evaluates that order's refund records that are `waiting`, `waiting_order`, `skipped`/`order_skipped` or `needs_manual`/`order_handled` (the *order hook*).

| Status | Put there by | Taken out by (who) | To |
| --- | --- | --- | --- |
| `waiting` | `Eligibility`; a 401, 403 or 429 to a create; Retry, Send anyway, Create again; Look again with no match | `SyncJob` just before a send (job) | `Eligibility`'s answer if not `waiting`; `needs_check` (step 2); `failed` (step 3); `sending` (step 4) |
| `waiting_order` (refunds) | `Eligibility` row 5 (its order not complete, or recorded and not yet in Xero) | the order hook (job or order event); the refund deleted (order event); Mark handled (owner) | re-evaluate; `handled` |
| `needs_mapping` | `Eligibility` | saving the mapping, Refresh from Xero (owner); Mark handled (owner) | re-evaluate; `handled` |
| `sending` | step 4, only from `waiting` (compare-and-set) | the create's answer (job); recovery after 10 minutes (job); Disconnect, to `needs_check` (owner) | `created`, `created_mismatch`, `failed`, `waiting` (401, 403, 429); recovery: `created`, `created_mismatch`, `needs_check`, or, with no match, re-evaluate and send again with the same key |
| `needs_check` | recovery or step 2 without a definite answer (3 in a row, or one 400), or with a match it can't trust | Look again, Send anyway, Mark handled (owner) | `created`, `created_mismatch`, `found_existing`, `waiting`, `handled` |
| `created`, `created_mismatch`, `found_existing` | a create's answer; a lookup with one trusted match | Create again, offered only when Check in Xero read the entry as `DELETED` or `VOIDED` (owner); Mark resolved keeps the status (owner) | `waiting`, attempt + 1 |
| `failed` | a 400 to a create; a definite refusal of a contact create (step 3) | Retry, Mark handled (owner) | `waiting`, attempt + 1; `handled` |
| `needs_manual` | `Eligibility` (`no_lines`, `total_differs`, `order_handled`, `order_removed`) | its document edited (order event); saving the mapping (owner); Mark handled (owner) | re-evaluate; `handled` |
| `skipped` | `Eligibility` | its order reaching the trigger status or `completed` again, or restored from the trash (order event); Find past orders and refunds, for documents in the window (owner); the order hook, for `order_skipped` (job or order event) | re-evaluate |
| `handled` | Mark handled (owner) | — (the owner's final word; the record keeps who and when) | — |

`skipped` for `currency` or `zero_total` is re-evaluated by the same events but normally stays: those orders are not sent by design.

*Scheduling.* These schedule one `SyncJob` action 60 seconds later unless one is pending: any change that puts a record in `waiting`; switching on; Confirm; Connect; a pause ending; reactivation; a successful Refresh from Xero; Check before sending; the ledger going back under its cap; header lines 2 to 4 clearing. Before its first call, each batch schedules a safety run 11 minutes later, so a process that dies mid-batch is picked up after the 10-minute recovery wait. At its end, the batch replaces that with the next run: at the pause end if paused; else 60 seconds later while any current-tenant record is `waiting`; else 10 minutes after the oldest current-tenant `sending` record's `sent_at`, plus one second, while any exists; else none. A run that finds sending not allowed makes no call and schedules nothing (one of the events above starts it again). A run that finds the lock `perfacct_sync` taken makes no call and schedules one run 60 seconds later unless one is pending. `waiting_order`, `needs_*`, `failed` and `skipped` records, and other tenants' records, never keep the job running.

*Every status write is a compare-and-set.* Each record has a `version` counter. Every change to a record (`Watcher`, `Eligibility`'s stored answer, the order hook, every `SyncJob` step, Disconnect, every owner action) is one statement: `UPDATE … SET …, version = version + 1 WHERE id = ? AND version = <the version read>`. Whoever changes no row (the version moved since it read the record) has lost: it drops its result, sends nothing for that record, and moves on; an owner action that loses answers 409 "This record changed; reload the page." The version, not the affected-row count, decides, because MySQL reports 0 rows for an update that sets the same values. So a stalled batch, a second batch or a double click can never overwrite `sending` or `created` and send the same document again.

*Sending* (`SyncJob`, CORE C5, one at a time under the lock `perfacct_sync` with a 10-minute life). It runs only while sending is allowed and header line 2 is not shown, and only on the current tenant's records. A batch makes at most 20 calls and starts no call after 20 seconds; one call in flight may run on to its 30-second time-out. Calls are at least one second apart. Before each call it reads the last stored `X-DayLimit-Remaining`: at 50 or fewer, sending pauses until the next 00:05 UTC (§15 item 7), leaving that headroom for the owner's own actions; when the pause ends, the stored value is cleared. In each batch, in this order:
1. **Recovery.** Each record in `sending` whose `sent_at` is more than 10 minutes old is looked up in Xero by its exact reference. One trusted match: `created` or `created_mismatch`. No match: re-evaluate; if still `waiting`, it goes through steps 3 to 5 at once with the same attempt and key. Otherwise as the answers table says. It is never sent before that lookup says "no match".
2. **Lookup first.** A `waiting` record whose `lookup_first` flag is set (at any attempt), or with `attempt` 1 whose document was created before `perfacct_installed_at` and whose `label_checked` is 0, is looked up first by its exact reference and then by its label (`Reference` starting with `<label> ` for an order, `<label> R ` for a refund; §15 item 9), because an earlier installation, a restored database or a copy may have sent it, possibly under another site key. Matches whose reference ends with the suffix of *another* document (`-r<id>]` for another refund of the same order, or `-o<id>]` with a different order id) are ignored. A remaining match is *trusted* only if its reference ends with `-o<order id>]` (or `-r<refund id>]`) for this document. Exactly one trusted match and nothing else: `found_existing` (or `created_mismatch` if totals differ). Anything else that remains (an untrusted match, such as a reference typed by hand, or two trusted matches): `needs_check`, "Xero has <n> entries starting with <label>; check them". No match: `lookup_first` is cleared, `label_checked` is set to 1, `lookup_fails` to 0, and it goes on to step 3. No definite answer: it stays `waiting` with "Check in Xero pending" and `lookup_fails` + 1; at 3, or at once on a 400, it goes to `needs_check`.
3. **Contact** (orders only; a refund uses the contact stored on its order's record, F6). Shared mode: the contact id in the contacts map, or else a lookup by exact name; per-customer mode: the map, or else a lookup by email. One or more found: the first in Xero's answer (ordered by name) is stored in the map and used. None: one contact create with `Idempotency-Key: perfacct-<site key>-<tenant8>-c-<first 16 characters of the email hash, or "shared">-<n>`, where `tenant8` is the first 8 characters of the tenant id and `<n>` starts at 1; in per-customer mode, if Xero refuses the name as already used, the name gets ` (<email>)` and one more create is made with `<n>` + 1. Any other 400 to a contact create: `failed` with Xero's message (Retry starts again with the lookup). A contact call without a definite answer leaves the record `waiting` with "Contact not confirmed in Xero" and `contact_fails` + 1 (at 3: `failed`, "Couldn't confirm the contact in Xero"; a definite contact answer sets it back to 0); no entry is sent, and the next run starts again with the lookup. Map rows change in two cases only: changing `shared_contact_name` deletes the shared row (the next order looks the new name up), and a 400 to a create whose message names the contact deletes that contact's row (the record is `failed`; Retry looks it up again).
4. **Write `sending`.** One compare-and-set (below): `status` = `sending`, `sent_at` = now, the contact id, `lookup_fails` and `contact_fails` = 0, from the version read with `status` `waiting`. If it loses, another process has the record: it is skipped.
5. **Create.** One POST of the entry with `Idempotency-Key: perfacct-<site key>-<tenant8>-<o|r>-<document id>-<attempt>` and the reference. The answer is written to the record before the next call.

*Lookups ignore entries Xero holds as `DELETED` or `VOIDED`* (both recovery and step 2): such an entry is not in the books, and Create again exists for it. Because step 2 runs only at attempt 1, Create again (attempt 2 or more) never meets its own deleted draft.

*Classifying answers.* The same rules apply to every call (lookups, contacts, entries), except where a column says otherwise:

| Xero answer | A create of an entry | A lookup (steps 1 and 2, Look again) | The batch then |
| --- | --- | --- | --- |
| 200 with the entry, total equal | `created`; id, number, total, Xero status and contact id stored | — | next record |
| 200 with the entry, total different | `created_mismatch`, both totals stored | — | next record |
| 200, lookup with one trusted match | — | as steps 1 and 2 say; the entry's id, number, total, Xero status and contact id are stored | next record |
| 200, lookup with several matches, or untrusted ones | — | `needs_check` | next record |
| 200, lookup with no match | — | as steps 1 and 2 say | next record |
| 400 with validation errors | `failed`, Xero's first three messages stored (redacted, §9) | `needs_check` | next record |
| 401 | refresh once (F1) and repeat the call; if the repeat gets 401 or the refresh is refused: back to `waiting` | stays as it was | stop; header line 2 if the refresh was refused |
| 403 | back to `waiting` | stays as it was | stop; header line 2 |
| 429 | back to `waiting` | stays as it was | stop; resume after `Retry-After` seconds (minute limit) or the next 00:05 UTC (daily limit) |
| 5xx, time-out, connection error, a 200 we cannot read, any other status | stays `sending` (no answer; recovery resolves it) | step 1: `needs_check`; step 2: `lookup_fails` + 1 as above | after 3 in a row, stop; the safety run comes 10 minutes later |

A 401, 403 or 429 means Xero did not act on the request, so the record can go back to `waiting`. Anything else without a definite answer keeps the record out of `waiting`, so it is never sent a second time without a lookup first.

*Attempts.* `attempt` starts at 1 and goes up only when the owner presses Retry, Create again or Send anyway (F5); never by itself.

*A copied or restored site.* `Xero\OAuth` stores the `siteurl` at connect. When `siteurl` no longer matches, `Watcher` and `SyncJob` stop, syncing is switched off, and header line 3 shows. Three events set `lookup_first` on every current-tenant record whose status is not `created`, `created_mismatch`, `found_existing` or `handled` (and clear `label_checked`): switching syncing on again after line 3, every Connect (a restored database usually carries refresh tokens Xero no longer accepts, so it has to reconnect; §15 item 2), and **Check before sending** (F7), which the readme tells owners to press after restoring a database backup. A record restored in any status (`waiting_order`, `failed`, `needs_mapping`, attempt 2 or more) is therefore looked up before it can be sent again. Create again and Send anyway clear `lookup_first`, because they are the owner's word. Switching on again after line 3 also starts `BackfillJob`, because documents were not recorded while it showed.

**Record statuses** (column `status`; the reconciliation filter and the order box use these labels):

| Stored | Label | Fix shown |
| --- | --- | --- |
| `waiting` | Waiting | — (or "Check in Xero pending", "Contact not confirmed in Xero") |
| `waiting_order` | Waiting for the order | "Sent after order <n> is recorded and in Xero." Mark handled |
| `needs_mapping` | Needs mapping | "Map <tax set or account>" linking to F2 |
| `sending` | Sending | — |
| `needs_check` | Needs checking | "Look in Xero for <reference>." Buttons: Look again; Send anyway (confirmation: "Create a new draft for <document>? Only do this if it is not in Xero."); Mark handled |
| `created` | In Xero (draft) | link "Open in Xero" |
| `created_mismatch` | In Xero, total differs | "Xero shows <x>, the document is <y>. Correct the draft in Xero, then Mark resolved." |
| `found_existing` | Already in Xero | link "Open in Xero" |
| `failed` | Failed | Xero's message; Retry; Mark handled |
| `needs_manual` | Needs a hand entry | "Create this entry in Xero by hand, then Mark handled." with the reason in words |
| `skipped` | Not sent | the reason in words (`order_skipped`: "its order was not sent (<the order's reason>)"); no action |
| `handled` | Handled outside | who and when |

*Changes after the entry exists.* The column `wc_change` records the latest thing that happened to a document after its entry was created or found (`created`, `created_mismatch`, `found_existing`, orders and refunds alike): `none`; `total` (the total differs from the entry's); `cancelled`; `refunded` (the order was set to Refunded); `status` (moved to any other status but the trigger status or `completed`; label "Status changed to <status>"); `trashed` (trashed or deleted). A return to the trigger status or `completed`, or a restore from the trash, leaves the value as it is but clears `resolved_at` and `resolved_by`, so the owner looks again. It is set in three places: `Watcher`, for every existing record whatever the connection or the switch, from `woocommerce_update_order`, `woocommerce_order_status_changed`, `woocommerce_trash_order`, `woocommerce_untrash_order` (HPOS), `untrashed_post` for `shop_order` (posts storage), `woocommerce_before_delete_order` and `woocommerce_refund_deleted`; `Ledger`, whenever a record moves into `created`, `created_mismatch` or `found_existing` (a create's answer, recovery, step 2, Look again), which reads the document at that moment, sets `wc_change` as `Watcher` would and compares totals with the document as it is now; and Find past orders and refunds, which does the same for those records in the backfill window. Each change clears `resolved_at` and `resolved_by`. The plugin never changes the Xero entry because of it.

*Past orders and refunds* (`BackfillJob`, CORE C5, batches of 200 documents or 20 seconds): **Find past orders and refunds** first reads the orders in the trigger status (or `completed`) in the backfill window, then the refunds created in it, through `wc_get_orders()` (HPOS on or off). It inserts records for documents that have none and re-evaluates `skipped` records in the window. Because orders come first, their refunds then meet a record and follow the order hook. It recovers documents missed while the plugin was deactivated or syncing was off.

- [ ] Given syncing is switched on and order #1001 moves to `completed` at checkout, then that request inserts exactly one record (`waiting`, with its reference) and schedules one action, and makes no outbound request.
- [ ] Given switched on but not confirmed, when three orders complete, then three `waiting` records exist and no entry POST is made; after Confirm, three entry POSTs are made.
- [ ] Given the lab answers 200 for #1001 with total 51.98, when `SyncJob` runs, then exactly one entry POST is made with `Status` `DRAFT`, the reference and an `Idempotency-Key` ending `-o-<id>-1`, the record was `sending` when the POST left, and it is `created` with Xero's id and number.
- [ ] Given a `waiting` order moves to `processing`, a batch runs (the record becomes `skipped`/`status_changed`), and the order moves back to `completed`, then the record is `waiting` again and exactly one entry POST is made in total.
- [ ] Given a `waiting` order is trashed, a batch runs (`skipped`/`deleted`), and the order is restored, then the record is `waiting` again.
- [ ] **Crash points**, each with the lab's request log over the whole run:
  - [ ] the process dies after `sending` is written and before the POST: the safety run 11 minutes later makes one exact lookup (no match) and one POST with the same key; one entry in total.
  - [ ] the process dies after Xero's 200 and before the record is written: recovery's lookup finds the entry, the record becomes `created`, and no further POST is made.
  - [ ] the process dies after the record is written: nothing more is sent.
  - [ ] the POST times out: the record stays `sending`; no lookup or POST for it within 10 minutes; then one lookup.
  - [ ] recovery's lookup times out: the record becomes `needs_check` and is never sent again until the owner presses Look again (a lookup) or Send anyway (one POST with attempt 2).
  - [ ] two batches start together (an expired lock): exactly one of them writes `sending` for a given record and only that one POSTs.
  - [ ] a batch stalls past the lock's life after its recovery lookup (no match); another batch recovers, sends and writes `created`; the first resumes: its compare-and-set loses and no second POST is made.
  - [ ] Send anyway pressed twice (two tabs): `attempt` goes up once, the second press answers 409, and one POST is made.
  - [ ] the order hook re-evaluates a refund while a batch moves it to `sending`: one of the two writes loses, and the refund is never left out of `sending` with its POST in flight.
- [ ] Given recovery's lookup returns two entries with the reference, then the record is `needs_check` and no POST is made.
- [ ] Given recovery's lookup finds only an entry Xero holds as `DELETED`, then it counts as no match: the record is re-evaluated and sent with the same key.
- [ ] Given a refund (id 77) made while its order #1002 is `processing` and the trigger status is `completed`, then the refund is `waiting_order`; when #1002 completes and its invoice is created, the refund becomes `waiting` and its credit note is created after the invoice; the order box shows both.
- [ ] Given an order `skipped`/`before_start` with one refund, then the refund is `skipped`/`order_skipped` and the list says "its order was not sent (created before the start date)".
- [ ] Given the start date moved back and Find past orders and refunds run over an order and its refund, then the order's record is inserted before the refund's, and the refund ends `waiting_order` or `waiting`, never `skipped`.
- [ ] Given an order created before the installation and a label lookup that returns `WC-1001 [9f8e7d6c-o1001]`, then the record is `found_existing`; given one that returns `WC-1001 [9f8e7d6c-o555]` only, then it is `needs_check` and no POST is made.
- [ ] Given a label lookup answered with 500 three runs in a row, then the record is `needs_check` after the third, with 3 lookups in total.
- [ ] Given an order in USD while the organisation's base currency is CAD, then the record is `skipped`/`currency` and no call is made for it.
- [ ] Given 45 waiting records, then a batch makes at most 20 calls, never two in the same second, and the job reschedules itself 60 seconds later.
- [ ] Given only `waiting_order` and `failed` records remain, then no `SyncJob` action is scheduled.
- [ ] Given the lab returns `X-DayLimit-Remaining: 50`, then no further call is made until 00:05 UTC, the header shows line 5, and at 00:05 the stored value is cleared and sending resumes.
- [ ] Given a 400 with "Account code '999' is not a valid code", then the record is `failed` with that text, and Retry sends again with attempt 2.
- [ ] Given a contact create that times out in per-customer mode, then no invoice is sent for that order in the batch; the next run looks the email up first and creates the contact only if none is found.
- [ ] Given a created order whose total is then edited in WooCommerce, then `wc_change` is `total`, `resolved_at` is empty and no call is made.
- [ ] Given the start date 10 days back and 40 completed orders in that period, 12 of them created before the installation, when Find past orders and refunds runs, then 40 records are inserted and exactly 12 label lookups are made before those 12 are sent.
- [ ] Given syncing switched off for a day, during which one order completed and one refund was made on an order already in Xero, when Find past orders and refunds runs, then both get records.
- [ ] Given the `siteurl` changed since connecting, then no call is made, syncing is off and header line 3 shows; switching on again sets `lookup_first` on every record not yet in Xero and starts `BackfillJob`.
- [ ] Given a backup taken with a refund `waiting_order` and an order `failed`, both then sent; the database restored; Check before sending pressed: then neither is POSTed again (each lookup finds its entry), including after Retry at attempt 2.
- [ ] Given the order is cancelled while its record is `needs_check`, when Look again finds the invoice, then the record is `created` with `wc_change` `cancelled` and header line 8 counts it; the same when the cancel comes during the POST.
- [ ] Given a pre-installation order with two refunds r1 and r2 both in Xero, when r2's label lookup returns both credit notes, then r1's is ignored and r2 is `found_existing`.
- [ ] Given a refund recorded for an order that completed while syncing was off, then the order's record is inserted first and the refund is `waiting_order` until the invoice is created.
- [ ] Given a sent order is trashed and restored (HPOS on and off), then `wc_change` is `trashed` with `resolved_at` empty.
- [ ] Across 1,000 runs of random events with a fixed seed (status changes, edits, refunds before and after their orders, deletions and restores, crashes at each of the points above, stalled batches past the lock's life, double clicks, and every lab answer), with the lab ignoring `Idempotency-Key`, no document ever has two live entries in the lab's Xero, and no refund's credit note exists without its order's invoice.

Counts of POSTs in these criteria are entry POSTs (invoices and credit notes); in the lab the shared contact already exists.

**F5 Reconciliation screen and order box.** Code: `OwnerActions` (row actions), `Admin\Screen` (Reconciliation tab, the plugin's first tab), `Admin\OrderBox`, `Status`, `Rest`. The tab opens with the status header (below), then counts per status for the chosen period (default: the last 30 days by document date), then a list of records, 50 per page, newest first, with filters by status, by unresolved change (`created_mismatch` or `wc_change` other than `none`, with `resolved_at` empty), by date range, and by organisation (default the current one; records of other organisations are read-only). Columns: document (order or refund number, linked to WooCommerce), date, WooCommerce total, Xero number (linked to the entry in Xero), Xero total, status label, reason or Xero's message, actions:
- **Preview** (orders);
- **Retry** for `failed` (attempt + 1, back to `waiting`);
- **Look again** for `needs_check`: one lookup by the exact reference, then (for a record that needs a lookup first, F4 step 2) by its label; one trusted match: `created`, `created_mismatch` or `found_existing`; several or untrusted: stays; no match: back to `waiting` with the same attempt and key, `lookup_first` and `lookup_fails` cleared; no definite answer: stays `needs_check`;
- **Send anyway** for `needs_check`, after the confirmation in the status table (attempt + 1, back to `waiting`);
- **Mark handled** for `failed`, `needs_manual`, `needs_check`, `needs_mapping` and `waiting_order` (status `handled`, who and when);
- **Mark resolved** for an unresolved `created_mismatch` or `wc_change`: sets `resolved_at` and `resolved_by`; the status stays (so refunds on that order still go through); a later change to the document clears both again.

**Check in Xero** on a page reads the Xero status of the page's entries (one call for up to 50 invoices, §15 item 5) and shows it (`DRAFT`, `AUTHORISED`, `PAID`, `VOIDED`, `DELETED`); a failed read shows "Couldn't read from Xero; try again" and changes nothing. For an entry Xero shows as `DELETED` or `VOIDED`, the row offers **Create again**, with the confirmation "Xero shows <number> as deleted (or voided). Create a new draft for <document>?"; it sets the record back to `waiting` with attempt + 1. The order edit screen (HPOS and legacy) gets one box, "Accounting", with the order's and its refunds' status labels, the Xero numbers as links, and the fixes.

**Status header**, the first matching line:

| # | Colour | Condition | Text | Cleared when |
| --- | --- | --- | --- | --- |
| 1 | red | the ledger table is missing | "The plugin's table could not be created: <database error>" | creation succeeds (tried on each visit) |
| 2 | red | the token endpoint refused a refresh (400 or 401), or a call got 401 after a refresh, or 403 | "Xero no longer accepts this site's connection (<reason>). Disconnect, then connect again." Sending stops until then. | a new connection |
| 3 | red | the site's address differs from the one stored at connect | "This site's address changed since it connected to Xero. If this is a copy of the store, disconnect it here. If the store moved, switch syncing on again: documents not yet in Xero will be checked there before they are sent, and documents from <time>, when this was noticed, are looked for again." | Disconnect, or switching on again |
| 4 | red | the stored secrets cannot be decrypted | F1's text | new secrets are saved and Connect succeeds |
| 5 | amber | sending is paused for Xero's daily limit | "Xero's daily limit for this connection is used up. Sending resumes at <time>." | the pause ends |
| 6 | amber | the ledger is at its cap | "The ledger is full (<cap> records). Sending has stopped. Remove old records on the Settings tab." (and, above the ceiling, the §9 sentence about unrecorded documents) | under the cap |
| 7 | amber | switched on and not confirmed | "<n> documents are waiting. Preview and confirm to start sending." | confirmed |
| 8 | amber | any `failed`, `needs_mapping`, `needs_check`, `needs_manual`, unresolved `created_mismatch` or `wc_change`; or the contacts map is at its cap (with the count of orders that used the shared contact because of it) | "<n> need attention" with a count per kind, each linking to its filter | none remain, and the map is under its cap |
| 9 | grey | not connected, or connected with an organisation still to choose, or the lists could not be read | "Not connected. Connect your Xero app to start.", "Choose an organisation on the Connection tab." or "Couldn't read from Xero. Press Refresh from Xero." | connected with the lists read |
| 10 | grey | connected, not switched on | "Connected to <organisation>. Syncing is off: map, preview and switch it on." | switched on |
| 11 | green | otherwise | "Sending to <organisation> as drafts. <n> in Xero, <m> waiting. Last run <time>." | — |

- [ ] Given each line of the header table, then that colour and text are shown, and the higher line wins when two apply.
- [ ] Given 3 created, 1 failed and 2 waiting records in the period, then the counts read 3, 1 and 2, and the status filter "Failed" lists exactly one row with Xero's message.
- [ ] Given Check in Xero on a page with 50 created invoices, then exactly one read call is made and each row shows Xero's status.
- [ ] Given a created record shown as `DELETED`, when Create again is confirmed, then the next send uses attempt 2 with no label lookup; without the confirmation, nothing changes.
- [ ] Given a `created_mismatch` order, when Mark resolved is pressed and a refund is then made, then the order stays `created_mismatch` with `resolved_at` set, header line 8 no longer counts it, and the refund is sent.
- [ ] Given a subscriber or a shop customer, then the tab, the order box and every REST route answer 403, or 401 when logged out.
- [ ] Empty state (connected, no records): "Nothing recorded yet. Orders appear here when they reach <status>."

**F6 Refunds.** Code: `Watcher`, `Eligibility`, `Builder\CreditNoteBuilder`, `Jobs\SyncJob`. A refund's record follows the refund eligibility table and the record lifecycle (F4): its credit note is never sent before its order's invoice exists in Xero, a refund that comes first waits as `waiting_order`, and a refund of an order that is not sent is skipped with it. The credit note: type `ACCRECCREDIT`, status `DRAFT`, the contact stored on the order's record (`xero_contact_id`, from its create or lookup answer), the refund's date, the refund's reference, and one line per refunded product, shipping or fee line, built as in F3 rules 1 to 4 with quantities and amounts made positive; a refund line with an amount and quantity 0 is sent as quantity 1 with unit amount = the amount. The one-cent tax rule applies against the refund's total tax. The credit note's total (F3 rule 5) must equal round2(the refund amount), or the record is `needs_manual`/`total_differs`; a refund with no lines (an amount only) cannot be split into accounts and tax and is `needs_manual`/`no_lines`. The credit note is not allocated to the invoice (both are drafts).
- [ ] Given order #1001 created in Xero and a refund (id 1234) of 1 "Blue Mug" with tax 1.56, then one POST creates a draft credit note with reference `WC-1001 R [<site key>-r1234]`, the order's contact, and one line: quantity 1, 12.00, tax 1.56, total 13.56; the invoice gets no call.
- [ ] Given a refund of 5.00 with no lines, then the record is `needs_manual`/`no_lines` and no call is made.
- [ ] Given a refund of 20.00 whose only line is 12.00 plus 1.56 tax, then it is `needs_manual`/`total_differs`.
- [ ] Given a refund made while the order's record is `waiting`, then the refund is `waiting_order`, and becomes `waiting` once the order is `created`.
- [ ] Given a refund made before its order has any record, then it is `waiting_order` (or `skipped`/`order_skipped` if the order was created before the start date).
- [ ] Given two refunds on one order, then two credit notes are created, one each.

**F7 Settings, WP-CLI, diagnostics.** Code: `Admin\Screen` (Settings tab), `Cli`, `Status`. The Settings tab holds: the trigger status, the start date, the contact mode with the shared contact's name (each choice shows, beside it, the fields it sends, §13), **Check before sending** (sets `lookup_first` on every `waiting` record of the current tenant, so each is looked up in Xero by its label before it is sent; for use after restoring a database backup), **Remove old records**, and "Keep data when the plugin is deleted" (off). Changing the shared contact's name deletes the shared contact's row in the contacts map (F4 step 3). Contact mode and the shared name are part of the mapping hash (changing them clears the confirmation); the trigger status and start date are not. **Remove old records** deletes, after a confirmation that gives the count, the current tenant's records whose document date is more than 13 months ago and whose status is `created`, `created_mismatch`, `found_existing`, `skipped` or `handled`, except an order's record while any of its refund records is in another status. It moves the start date forward to that cut-off if it is earlier, so those documents can never be recorded again, and stores the cut-off as `removed_before`. A refund made later on an order whose record was removed is `needs_manual`/`order_removed` (refund row 3a): "Its order was sent before <date> and its record was removed. Create this credit note in Xero by hand, then Mark handled."

Copy diagnostics (CORE C8, also in Site Health → Info): plugin and WooCommerce versions, HPOS on or off, connected or not, the organisation's base currency (not its name), mapping completeness, switched on and confirmed or not, record counts per status, the last 20 event-log lines (host, path without query, status, time). No secret, token, tenant id, client id, reference, contact data or Xero message text.

WP-CLI (a person at the shell counts as the owner):
- `wp performant-accounting status`: connection, switched on, confirmed, counts per status.
- `wp performant-accounting list [--status=<status>] [--format=table|json|csv]`: columns `id`, `type`, `document`, `date`, `wc_total`, `xero_number`, `xero_total`, `status`, `reason`, `wc_change`.
- `wp performant-accounting preview <order-id>`: F3's table as text; no outside call.
- `wp performant-accounting run [--limit=<n>]` (calls, 1 to 20, default 20): one `SyncJob` batch in the CLI process.
- `wp performant-accounting retry <record-id>`.
- Exit codes: 0 when the command finished, including a batch with failed records (printed) and a batch that stopped for a 429, the daily-limit pause, three no-answers or the ledger cap (the reason is printed); 1 when it could not run (not connected, not switched on, not confirmed, the connection refused, the lock held); 2 for a value we check and refuse (an unknown status or format, `--limit` out of range, a record or order that doesn't exist, retry on a record that isn't `failed`). WP-CLI's own argument errors exit 1 before our code runs.
- [ ] Given `wp performant-accounting run` while not connected, then it prints "Not connected" and exits 1 with no outbound request.
- [ ] Given `wp performant-accounting run` when the lab answers 429, then it prints the pause and exits 0.
- [ ] Given `wp performant-accounting list --status=bogus`, then it exits 2.
- [ ] Given Remove old records with 3 records from 14 months ago (2 `created`, 1 `failed`) and a start date 2 years back, then 2 records are deleted, the `failed` one stays, and the start date is 13 months ago.
- [ ] Given a refund made after Remove old records on an order whose `created` record was removed, then the refund is `needs_manual`/`order_removed` and header line 8 counts it.
- [ ] Given an old `created` order with a refund still `waiting`, then Remove old records keeps the order's record.

## 9. Design

- **Components** (20, one job each; CORE excluded): `Lifecycle` (activation, tables, migrations, uninstall), `Settings` (schema and defaults on CORE C2), `Vault` (encrypts and decrypts secrets and tokens), `Xero\OAuth` (authorise URL, callback, token refresh, revoke), `Xero\Client` (every API call, headers, answer classification), `Xero\Lists` (organisation, accounts, tax rates, and their cache), `Mapping` (tax sets, mapping validation, the mapping hash), `Builder\InvoiceBuilder`, `Builder\CreditNoteBuilder` (with their helpers `Builder\Money`, exact amounts in ten-thousandths, and `Builder\Description`, a product line's description, and `Builder\CustomerContact`, the billing fields a customer's contact is made from; part of the same component), `Contacts` (shared and per-customer resolution, the contacts map), `Eligibility` (the two eligibility tables of F4, used at insert and before each send), `Ledger` (records: insert, every status write as a compare-and-set on `version`, the order hook, setting `wc_change` on entry, the unique rule, Remove old records), `OwnerActions` (the F5 row actions: Retry, Look again, Send anyway, Mark handled, Mark resolved; the status checks, then `Ledger`'s compare-and-set write), `Watcher` (WooCommerce hooks to records and `wc_change`), `Jobs` (`SyncJob`, `BackfillJob`, `ScanJob` on CORE C5, with `Jobs\ReevaluateJob`, the `perfacct_reevaluate` batches that re-evaluate `needs_mapping` and `needs_manual` order records after Save and Refresh from Xero), `Admin\Screen` (four tabs; with its helpers `Admin\MappingTab`, the mapping half of the Mapping and preview tab, `Admin\SettingsTab`, the Settings tab and its validation, and `Admin\PreviewTab` with `Admin\Preview`, its preview half and the data behind it, and `Admin\RecordView`, one record's status label, reason, fix, Xero link and row buttons for the Reconciliation tab and the order box, part of the same component), `Admin\OrderBox`, `Rest`, `Status` (header, Site Health, diagnostics content), `Cli`, `Privacy` (exporter, eraser, policy text). (`Jobs` counts as one.)
- **CORE:** C1 (with the HPOS and block-checkout declarations), C2, C3, C4, C5, C6, C7, C8, C12, C13. Every Xero call goes through C7 with C7's own retries off (the F4 table decides), a 30-second timeout, and a 1 MB response cap; C6 logs host, path without query, status, duration and the record id, never a header, body, token or contact detail. No shared `plugin-core` package exists, so CORE is built in this repo under `src/Core/` (namespace `Performant\AccountingSync\Core`): `Events` (C6), `Http` (C7), `Lock` (C5's lock) and `Clock` (the test clock).
- **No third-party library.** OAuth and the few JSON calls are plain `wp_safe_remote_*` through C7; encryption uses PHP's sodium functions (`sodium_crypto_secretbox`) with a key derived from `wp_salt( 'auth' )`.
- **Data.**

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Syncing on (one byte, read on order status changes) | option `perfacct_sync_on` (autoload on) | `0` | yes |
| Schema version | option `perfacct_db_version` (autoload on) | set on activation | yes, unless "Keep data" (the kept tables need it) |
| Settings: `trigger_status`, `start_date`, `contact_mode` (`shared`, `per_customer`), `shared_contact_name` (100 characters), `account_sales`, `account_shipping`, `account_fees`, `tax_map` (tax set → Xero tax type), `tax_none`, `mapping_tenant`, `removed_before`, `confirmed_at`, `confirmed_hash` (SHA-256 of the mapping: the accounts, `tax_map`, `tax_none`, `contact_mode`, `shared_contact_name` and `mapping_tenant`) | option `perfacct_settings` (autoload off) | `completed`; start date empty until first switched on; `shared`; "Web store customers"; rest empty | yes unless "Keep data" |
| Client id and secret (encrypted) | option `perfacct_credentials` (autoload off) | empty | yes, always; also on disconnect |
| Tokens, their expiry, connection id (encrypted) | option `perfacct_tokens` (autoload off) | empty | yes, always; also on disconnect |
| Organisation, accounts, tax rates, read time; the scanned tax sets with names, counts and scan time | option `perfacct_cache` (autoload off) | empty | yes |
| Run state: the current tenant id and name and the `siteurl` stored at connect (plain text; Watcher and the screens read them), last run and result, pause until, last `X-DayLimit-Remaining`, connection error, consecutive no-answers, the count of orders that used the shared contact because the contacts map was full, and the names of organisations seen (tenant id → name, for the organisation filter) | option `perfacct_state` (autoload off) | empty | yes |
| Site key (F4 Words) and first activation time | options `perfacct_site_key`, `perfacct_installed_at` (autoload off) | set on first activation | yes, unless "Keep data" |
| OAuth state; organisations to choose from | transients `perfacct_oauth_<user id>` and `perfacct_orgs_<user id>`, 10 minutes each | — | yes |
| Ledger | table `{prefix}perfacct_records` | empty | yes unless "Keep data" |
| Contacts map | table `{prefix}perfacct_contacts` | empty | yes unless "Keep data" |
| Job state and progress | CORE C5 | — | yes |
| Event log | CORE C6, 30 days, cap 2,000 rows | empty | yes unless "Keep data" |
| Keep data | option `perfacct_keep_data` (autoload off) | off | yes |

Table `{prefix}perfacct_records`: `id` BIGINT UNSIGNED primary key; `tenant_id` CHAR(36); `doc_type` VARCHAR(6) (`order`, `refund`); `doc_id` BIGINT UNSIGNED (the order or refund id); `order_id` BIGINT UNSIGNED; `doc_number` VARCHAR(40); `doc_date` DATETIME (UTC); `wc_total` DECIMAL(19,4); `currency` CHAR(3); `reference` VARCHAR(80) (set at insert, never changed); `status` VARCHAR(20) (the F4 status table); `reason` VARCHAR(20) null (`before_start`, `currency`, `zero_total`, `status_changed`, `deleted`, `order_skipped` for `skipped`; `no_lines`, `total_differs`, `order_handled`, `order_removed` for `needs_manual`); `wc_change` values in F4; `message` VARCHAR(500) null (Xero's text with every email address replaced by `[email]` and the contact name we sent replaced by `[name]`); `attempt` SMALLINT UNSIGNED default 1; `lookup_first` TINYINT(1) default 0; `label_checked` TINYINT(1) default 0; `lookup_fails` TINYINT UNSIGNED default 0; `contact_fails` TINYINT UNSIGNED default 0; `version` INT UNSIGNED default 0 (F4 compare-and-set); `xero_id` CHAR(36) null; `xero_number` VARCHAR(255) null; `xero_total` DECIMAL(19,4) null; `xero_status` VARCHAR(12) null; `xero_contact_id` CHAR(36) null; `wc_change` VARCHAR(10) default `none`; `resolved_at` DATETIME null; `resolved_by` BIGINT UNSIGNED null; `handled_by` BIGINT UNSIGNED null; `created_at`, `updated_at`, `sent_at` DATETIME. Indexes: unique (`tenant_id`, `doc_type`, `doc_id`); (`tenant_id`, `status`, `doc_date`) for the list and the job; (`tenant_id`, `order_id`, `doc_type`) for the order hook; (`order_id`) for the order box and refunds; (`status`, `sent_at`) for recovery; (`wc_change`); (`doc_date`). Cap 100,000 rows (filter `perfacct_max_records`): at the cap sending stops and header line 6 shows, but records are still inserted, up to a hard ceiling of 110,000 rows (10% over the cap), so no document is lost while the owner fixes it; above the ceiling nothing is inserted, line 6 adds "Documents from <time> on are not being recorded; after Remove old records, press Find past orders and refunds", and the time is kept in `perfacct_state`. The owner's fix without code is Remove old records (F7). Records are never deleted automatically, because they are the guard against duplicates; they hold no personal data.

Table `{prefix}perfacct_contacts`: `id` BIGINT UNSIGNED primary key; `tenant_id` CHAR(36); `email_hash` CHAR(64) (SHA-256 of the lower-cased email; empty string for the shared contact); `xero_contact_id` CHAR(36); `created_by_us` TINYINT(1); `created_at` DATETIME. Unique (`tenant_id`, `email_hash`). Cap 100,000 rows (filter `perfacct_max_contacts`); at the cap a new customer's order uses the shared contact, and the count in `perfacct_state` shows as a kind of header line 8. The shared contact's row is kept whatever the cap.

- **REST**, under `performant-accounting/v1`. Every route needs `manage_woocommerce` and the REST nonce; errors use CORE C4's shape. The tabs are rendered by the server; routes are for actions and progress. The OAuth callback is the admin page in F1, not a REST route.

| Method and path | Does | Refuses with |
| --- | --- | --- |
| `POST /credentials` | saves the client id and secret | 400 `perfacct_invalid` (empty or longer than 200 characters) |
| `POST /connect` | returns the Xero authorisation URL | 409 `perfacct_no_credentials` |
| `POST /organisation` | picks one of several organisations after the callback | 400 when the id is not in the list |
| `POST /disconnect` | F1 Disconnect | — |
| `POST /lists/refresh` | the 3 list calls | 409 `perfacct_not_connected` |
| `POST /mapping` | saves F2 (accounts and tax rates) | 400 with the field |
| `POST /scan` | starts `ScanJob` | 409 `perfacct_busy` |
| `GET /preview?order=<id>` | F3's entry as JSON | 404 when the order doesn't exist; 409 `perfacct_not_connected` |
| `POST /sync-on` | Switch syncing on | 409 `perfacct_not_connected` or `perfacct_mapping_incomplete` (sales account or `tax_none` unset) |
| `POST /confirm` (order id) | stores the confirmation for the mapping as it is | 409 `perfacct_mapping_incomplete` or `perfacct_totals_differ` for that order |
| `POST /sync-off` | switches syncing off | — |
| `GET /records` | the list, with the F5 filters | 400 on an unknown filter |
| `POST /records/<id>/retry` | `failed` → `waiting`, attempt + 1 | 409 unless `failed` |
| `POST /records/<id>/look-again` | F5 Look again | 409 unless `needs_check` |
| `POST /records/<id>/send-anyway` | F5 Send anyway | 409 unless `needs_check` |
| `POST /records/<id>/handled` | → `handled` with the user and time | 409 unless `failed`, `needs_manual`, `needs_check`, `needs_mapping` or `waiting_order` |
| `POST /records/<id>/resolve` | F5 Mark resolved | 409 unless an unresolved `created_mismatch` or `wc_change` |
| `POST /records/<id>/create-again` | F5 Create again | 409 unless Xero's status was read as `DELETED` or `VOIDED` |
| `POST /check-before-sending` | F7 Check before sending: sets `lookup_first` on the current tenant's records not yet in Xero (not `sending`), kicks `SyncJob`; 200 `{ flagged, message }` | 409 `perfacct_not_connected` |
| `POST /records/check` (ids) | F5 Check in Xero | 400 over 50 ids |
| `POST /backfill` | starts `BackfillJob` | 409 `perfacct_busy` |
| `GET /status` | the header, counts, job progress | — |
| `POST /settings` | F7 settings and Keep data | 400 with the field (a start date more than 30 days back) |
| `POST /records/cleanup` | F7 Remove old records; with `dry_run` returns the count only | — |

- **Hooks for developers** (public API, STANDARDS N7). Filters: `perfacct_capability`; `perfacct_max_records`; `perfacct_reference_label( string $label, WC_Abstract_Order $document )` (the label only; the bracketed part that makes the reference unique cannot be changed); `perfacct_max_contacts`; `perfacct_line_description( string $description, WC_Order_Item $item )`. Actions: `perfacct_entry_created( int $record_id, string $xero_id )`, `perfacct_send_failed( int $record_id, string $message )`. No filter can add a field to what is sent.
- **Admin UI.** One submenu, WooCommerce → Accounting Sync (STANDARDS N2), with four tabs: Reconciliation, Mapping and preview, Connection, Settings (§8 says which settings live where). The order box on the order edit screen. No dashboard widget, no admin-bar item, no notice outside our screens.
- **Component → flows map.**

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Lifecycle.php`, `src/Settings.php` | §14, F7 | administrator, network administrator |
| `src/Vault.php`, `src/Xero/OAuth.php` | F1 | administrator, shop_manager |
| `src/Xero/Client.php` | F1, F4, F5, F6 | administrator, shop_manager |
| `src/Xero/Lists.php`, `src/Mapping.php` | F1, F2 | shop_manager |
| `src/Eligibility.php` | F3, F4, F6 | shop_manager, customer (checkout) |
| `src/Builder/*` | F3, F4, F6 | shop_manager |
| `src/Contacts.php` | F3, F4 | shop_manager |
| `src/Ledger.php`, `src/Watcher.php` | F4, F5, F6 | shop_manager, customer (checkout) |
| `src/OwnerActions.php` | F5 | shop_manager |
| `src/Jobs/*` | F2 (scan), F4, F6 | shop_manager |
| `src/Admin/Screen.php`, `src/Admin/OrderBox.php`, `src/Status.php` | F1, F2, F3, F5, F7 | administrator, shop_manager, subscriber (refused) |
| `src/Rest.php` | F1 to F7 | shop_manager, subscriber and logged-out (refused) |
| `src/Cli.php` | F7 | shell user |
| `src/Privacy.php` | §13 | administrator |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page, checkout included, with syncing off (active vs inactive) | +0 queries, 0 bytes of our code (PR gate); time judged nightly | QUALITY.md §5 |
| The request where an order reaches the trigger status, or a refund is created, syncing switched on | 8 queries of ours or fewer (settings, the eligibility reads, the record check and insert, scheduling one action); 0 outbound requests | a test on that request, counted by the perf mu-plugin per caller |
| Saving an order in the admin that has a record | 2 queries of ours or fewer | the same per-caller count |
| Our Reconciliation tab, 50 rows, on the large fixture (99,000 records) | 10 queries of ours or fewer (PR gate on the small fixture); under 300 ms (nightly) | large product fixture |
| The order box | 1 query of ours | per-caller count |
| `SyncJob` batch | 20 calls at most, no call started after 20 seconds (one call in flight may run to its 30-second time-out); 1 call per second at most | job test with the lab and a test clock |
| `ScanJob` batch | 200 orders or 20 seconds | job test |
| The Mapping and preview tab | 12 queries of ours or fewer (2 for the status header's lines 6 and 8, 6 for the mapping, 4 for the preview); WooCommerce's own load of the previewed order is not ours; whatever the number of orders (the scan runs in `ScanJob`) | per-caller count on the large fixture |
| `BackfillJob` batch | 200 documents or 20 seconds | job test |
| Preview | 0 outbound requests; 4 queries of ours or fewer | request log; per-caller count |
| Autoloaded options | under 50 bytes added | autoload test (STANDARDS §4.3) |

## 11. Compatibility

- Versions: the `PRODUCTION_PROFILE.md` floors and matrix; WooCommerce current and one version back.
- **HPOS:** declared compatible; tested with HPOS on (sync off) and HPOS off. Orders and refunds are read only through `wc_get_order()` and `wc_get_orders()`, never the posts table; the order box is registered for both order screens.
- **Block checkout:** declared compatible. The plugin adds nothing to the cart or checkout; F4's first criterion runs once through the checkout block and once through the classic `[woocommerce_checkout]` shortcode, and both must give one record.
- **Products:** simple and variable products (variation attributes in the description, F3); a deleted product still sends its line from the order item's stored name.
- **Taxes and rounding:** tested with "Round tax at subtotal level" on and off, prices entered with and without tax (WooCommerce stores line totals without tax either way, so the entry is always `Exclusive`), one rate and two rates on a line, and an untaxed order.
- **Runs alongside** the factory's WooCommerce conflict set, plus WooCommerce Stripe Gateway and WooCommerce PayPal Payments (status changes from their webhooks queue records like any other).
- **Multisite:** supported; each site has its own connection, tables and records. Tables for a new site are created on `wp_initialize_site` and dropped on `wp_uninitialize_site`; for a site that existed before network activation, `Lifecycle` creates them the first time our screen or a WP-CLI command of ours runs there with no `perfacct_db_version`.
- Editors and themes: not applicable (no front-end output).

## 12. Tests that prove it

**The Xero lab.** CI has no network and never calls Xero (QUALITY.md §4). A dev-only mu-plugin answers every Xero request through `pre_http_request` from recorded fixtures in `tests/fixtures/xero/`: the token exchange and refresh, the connections list (one and two organisations), organisation (base currency CAD), accounts, tax rates, a created invoice and credit note (equal and different totals), contact lookup (none, one, two) and creation (created, name taken, time-out), 400 validation errors, 401, 403, 429 with `Retry-After`, `X-DayLimit-Remaining` at 50, 500, a time-out, and the reference lookups, exact and by label (no match, one, two, time-out). It keeps the entries it has "created" so later lookups find them (with a switch to ignore `Idempotency-Key`, which the never-twice tests use, so they prove the ledger and lookups alone), already holds the shared contact, records every request (method, host, path, `Idempotency-Key`) for assertions, and can stop the PHP process at a named point (after the `sending` write, after Xero's answer, after the record write) to test crashes. A test clock drives the 10-minute recovery wait, the one-second pace and the pauses. The product fixture `tests/fixtures/orders` creates the orders named in §8 (#1001 and friends, a variable product, a USD order, a zero-total order, two-rate lines, an amount-only refund), and 99,000 records for the large runs (under the cap, so sending runs); a separate test fills the ledger to the cap. Recordings are made by a developer against Xero's demo company and checked by the nightly contract job where possible.

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| P1, Must never 9 | Playwright `fresh-install.spec`; request log | nothing asks for an account or key of ours; the only hosts ever contacted are Xero's two |
| P2 | PHPUnit `WatcherTest` under HPOS on and off | every F4 criterion passes in both modes |
| P3, F5 | Playwright `reconciliation.spec`; PHPUnit `StatusTest` | every F5 criterion; each failure shows Xero's message |
| P4, Must never 7 | PHPUnit `BuilderTest`, lab request log | every create has `Status` `DRAFT`; no call to a payments, bank-transaction or allocation endpoint exists in any suite |
| P5, Must never 1 | PHPUnit `LedgerTest`, `SyncJobTest`, `RecoveryTest`, `LifecycleTableTest` | the unique index rejects a second row; every crash-point, time-out, status-flip, refund-order and backfill criterion of F4 holds; every row of the record lifecycle table is reached and left by the event it names; the 1,000-run random test never gives a document two live entries nor a credit note without its invoice |
| P6, F6 | PHPUnit `CreditNoteBuilderTest`, `SyncJobTest` | every F6 criterion |
| Must never 2 | lab request log over every suite | no PUT, no DELETE except the connection revoke, no POST to an existing entry's id |
| Must never 3 | PHPUnit `SyncJobTest`; `fresh-install.spec` | activation, connecting and mapping make no create call; after a mapping change, no create until a new confirmation |
| Must never 4 | PHPUnit `BuilderTest` (whitelist) | each request body contains only the §13 fields for its mode |
| Must never 5, 6 | PHPUnit `CreditNoteBuilderTest`, `WatcherTest` | refunds never call the invoice; other currencies are `skipped` |
| Must never 8 | PHPUnit `VaultTest`; Playwright `secrets.spec` | the secret and tokens never appear in HTML, REST, diagnostics or the event log; both are gone after disconnect and uninstall |
| Must never 10 | large fixture, nightly; `CapTest` | batches inside §10; at the cap no record is inserted, header line 6 shows, and Remove old records brings it under |
| Must never 11 | PHPUnit `WatcherTest`, `BackfillTest` | an order and a refund made while unconfirmed, switched off or deactivated each end with a record (at once, or after Find past orders and refunds) |
| F1 | PHPUnit `OAuthTest`; Playwright `connect.spec` | every F1 criterion and error text |
| F2, F3 | PHPUnit `MappingTest`, `InvoiceBuilderTest`; Playwright `preview.spec` | every F2 and F3 criterion, amounts exact |
| F4 | PHPUnit `EligibilityTest`, `SyncJobTest`, `ClientTest` | every line of both eligibility tables and every cell of the F4 answer table |
| F7 | PHPUnit `CliTest`, `DiagnosticsTest` | exit codes; nothing secret or personal in diagnostics |
| §14 | upgrade and uninstall suites (CORE C12, C14) | the leftover scan is empty, except the two tables, settings and log with "Keep data" |

Edge cases, each with its expected result: an order with only a fee line (one line, the fee account); a negative fee (a negative line, total still equal); a product renamed after the order (the order item's name is sent); a refund on a `found_existing` order (a credit note is created); a refund before the order's entry exists (`waiting_order`, then sent after it); the trigger status changed from `completed` to `processing` (orders already in `completed` are not queued until Find past orders and refunds runs); two organisations, reconnecting to the second (the mapping is cleared; new records are per organisation; the first's stay, read-only, under the organisation filter, and its `waiting` records are never sent); a refund line with quantity 0 and an amount (quantity 1, unit = the amount); a mapped account archived in Xero, then Refresh from Xero (affected records become `needs_mapping` at send time); a site's salts changed (header line 4, no call made); the job on Action Scheduler with WP-Cron disabled; a 6-character order number prefix from a sequential-numbers plugin (the reference uses `get_order_number()`).

## 13. Privacy, security and outside connections

- **Requests made by the site**, each started by the owner (STANDARDS N4), listed in the readme's "External services" section with links to Xero's terms and privacy policy. All go to Xero: `identity.xero.com` (authorise, tokens, revoke) and `api.xero.com` (connections and the accounting API).
  - Connect, Refresh from Xero, Disconnect: when the owner presses them.
  - Sending entries, contacts and the reference lookups: only while sending is allowed (connected, switched on by the owner, and a preview confirmed).
  - Check in Xero: when the owner presses it.
  - Uninstall: one revoke call when still connected (5-second timeout); uninstall continues whatever the answer.
- **Exactly what leaves the site**, shown on the Settings tab and in the preview:

| Sent to Xero | Shared contact (default) | Per-customer contact |
| --- | --- | --- |
| Contact | the shared contact's name, once | billing company or first and last name, billing email, billing address lines, city, state, postcode, country (on first sale only) |
| Each invoice and credit note | reference (order number), date, currency, line descriptions (product names, SKUs, variation attributes, shipping method, fee names), quantities, amounts, account codes, tax rates and tax amounts | the same |
| Never | shipping address, phone, customer note, order notes, IP address, user agent, payment method or details, coupon codes, customer account data | the same |

- **The request keys, exactly** (the whitelist test in §12 checks each body against this list; nothing else is sent):
  - Invoice: `Type` (`ACCREC`), `Status` (`DRAFT`), `Contact.ContactID`, `Date`, `DueDate`, `Reference`, `CurrencyCode`, `LineAmountTypes` (`Exclusive`), `LineItems[]` with `Description`, `Quantity`, `UnitAmount`, `AccountCode`, `TaxType`, `TaxAmount`; query `unitdp=4`; header `Idempotency-Key`.
  - Credit note: the same keys with `Type` `ACCRECCREDIT`.
  - Contact create: `Name`; per-customer mode adds `FirstName`, `LastName`, `EmailAddress`, `Addresses[]` with `AddressType` (`POBOX`), `AddressLine1`, `AddressLine2`, `City`, `Region`, `PostalCode`, `Country`; header `Idempotency-Key`.
  - Lookups (GET, no body): invoices or credit notes by `Reference` (exact, or starting with the label) and by a list of ids (Check in Xero); contacts by exact `Name` or by `EmailAddress`. The exact filter syntax is §15 items 5, 8, 9 and 11.
- Nothing is ever sent to us. No account with us, no card, no email address asked for.
- **Personal data stored on the site:** the ledger holds order numbers, dates, amounts and references, no names; Xero's messages are stored with email addresses and the contact name removed (§9). The contacts map holds a SHA-256 hash of each customer email sent and the Xero contact id. `Privacy` registers an exporter (the rows for an email's hash) and an eraser (deletes them); the privacy-policy text (CORE C13) says what goes to Xero in each mode, and that data already in Xero is erased in Xero, because this plugin never deletes anything there.
- **Security beyond STANDARDS §3:** the client secret and tokens are encrypted at rest (§9) and decrypted only inside `Xero\OAuth` and `Xero\Client`; OAuth `state` is single-use and bound to the user; the callback requires `manage_woocommerce`; every route is admin-only; outbound calls go only to the two Xero hosts, which are constants, not settings.

## 14. Install, upgrade, deactivate, uninstall

- **Activate:** creates and verifies the two tables, sets `perfacct_db_version`, and, the first time only, `perfacct_site_key` and `perfacct_installed_at`. Makes no request and shows no notice. Syncing is off.
- **Upgrade:** versioned, idempotent migrations keyed on `perfacct_db_version` (CORE C12); v0.1 is the first version.
- **Deactivate:** unschedules `SyncJob`, `BackfillJob` and `ScanJob`; keeps the connection, settings and records. A record left in `sending` stays so and is resolved by recovery after reactivation. While deactivated nothing is recorded, so orders and refunds from that time are found by Find past orders and refunds after reactivation (the readme says so).
- **Uninstall:** one revoke call if connected; deletes every option (secrets always), both tables, the transients, the scheduled actions and the event log. With "Keep data" ticked, the settings, both tables, the event log, `perfacct_db_version`, `perfacct_site_key` and `perfacct_installed_at` stay; the secrets and tokens never do. A reinstall after a plain uninstall (without "Keep data") gets a new first-activation time, so any document older than that is looked up by its label before its first send (F4 step 2); at the same site address it also gets the same site key.
- **Multisite:** as §11; uninstall walks the sites 100 at a time.

## 15. Open questions

API behaviour to confirm from Xero's documentation and recordings made against Xero's demo company (*the developer*, in the milestone named). Where the answer is not what F4 assumes, the developer keeps the behaviour that can never create a second entry: a record without a definite "not in Xero" goes to `needs_check`, never back to sending.
1. **OAuth details (M1):** the authorise, token and revoke endpoint URLs; whether Disconnect should call the connections `DELETE` or the token revocation endpoint (or both); the scope names a new app needs to read the organisation, accounts and tax rates and to create contacts, invoices and credit notes (the official PHP SDK's sample requests `offline_access accounting.settings accounting.transactions accounting.contacts`); whether the redirect URI must be `https`.
2. **Token lifetimes (M1):** the SDK's README gives 30 minutes for access tokens and 60 days for refresh tokens; confirm, and whether an unused connection expires.
3. **Line tax override (M2):** whether Xero accepts `TaxAmount` on a line with `LineAmountTypes` `Exclusive` and keeps it, and how it rounds when it recalculates. If it does not keep it, more entries will land as `created_mismatch`; the F3 totals rule stays.
4. **Due date (M2):** whether `DueDate` is required for a `DRAFT` `ACCREC` invoice.
5. **Reading many entries at once (M3):** the filter for invoices by a list of ids, and whether credit notes accept one; if not, Check in Xero makes one call per credit note. *Implemented (unverified against Xero's live docs; no network in the build session): invoices in one `GET /Invoices?IDs=<id>,<id>`; credit notes one `GET /CreditNotes/<id>` each. To confirm: that a read by ids returns `DELETED` and `VOIDED` entries.*
6. **Idempotency (M3):** how long Xero keeps an `Idempotency-Key`, and what it answers when a key comes back. Never-twice does not depend on it (Must never 1); it is a second guard.
7. **Rate-limit signals (M3):** the header that says which limit a 429 hit, and when the daily count resets (F4 assumes 00:00 UTC and resumes at 00:05).
8. **Exact reference lookup (M3):** the maximum length of `Reference` on invoices and credit notes (ours is at most 80 characters), and whether a lookup by exact `Reference` works on both. Recovery depends on it: without it, every unanswered send goes to `needs_check`.
9. **Lookup by label (M3):** whether a "starts with" filter on `Reference` works. If not, documents created before the installation go to `needs_check` instead of being sent, and the owner checks each one.
10. **Read after write (M3):** how soon an entry or contact just created shows in a lookup. Recovery waits 10 minutes after a send; if recordings show a longer delay, the wait is raised to cover it.
11. **Contact lookups (M3):** the filters for a contact by exact name and by email address, Xero's error for a contact name already in use, and which `AddressType` holds a billing address (`POBOX` assumed).

Accounting rules a developer cannot verify without a real organisation and a bookkeeper's review of the lab's fixtures (*a bookkeeper*, before the first release):

12. **Whether draft invoices and credit notes stay out of Xero's reports and tax returns until approved.** The safety of v0.1 rests on it.
13. **The invoice date:** the order's created date (chosen) or its paid or completed date.
14. **Tax sets:** that mapping each set of WooCommerce rates (for example two rates on one line) to one Xero tax rate gives the right tax report lines, and the one-cent rounding rule in F3.
15. **Shipping and fee accounts, and negative fees:** whether shipping belongs in its own account and whether a negative fee line (a discount added as a fee) is booked correctly as a negative line.
16. **Skipping zero-total orders, cancelled orders before sending, and refunds of hand-entered orders;** dating a credit note on the refund date.

## 16. Sources

- MyWorks Sync for WooCommerce & QuickBooks Online: https://th.wordpress.org/plugins/?p=90908 (the plugin's page on a wordpress.org locale; version 3.1.3, installs, ratings by star, plans and prices, the account requirement; read 2026-12-19). Its 1-star review list: https://wordpress.org/support/plugin/myworks-woo-sync-for-quickbooks-online/reviews/?filter=1 (titles and dates; read 2026-12-19) and https://wordpress.org/support/topic/still-no-real-hpos-support/ (read 2026-12-19).
- Integration for WooCommerce and QuickBooks: https://wordpress.org/plugins/wp-woocommerce-quickbooks/ (version 1.3.5, installs, ratings, free and premium features; read 2026-12-19).
- MyWorks Sync for WooCommerce & Xero: https://de.wordpress.org/plugins/?p=172236 (version 1.4.4, installs, ratings, key features, plans and prices, the account requirement; read 2026-12-19).
- Double counting with a bank feed: https://quickbooks.intuit.com/community/3rd-party-apps-34/woocommerce-help-99635 (2021-02-24; read 2026-12-19).
- Duplicates question: https://forums.wpswings.com/topic/how-to-sync-between-woocommerce-and-quickbooks-without-causing-duplicates/ (2025-09-12; read 2026-12-19).
- Xero API limits (5 concurrent, 60 a minute, 1,000 a day on free plans and 5,000 on others, 429 with `Retry-After`, `X-DayLimit-Remaining`, about 50 items per request): https://developer.xero.com/faq/limits (read 2026-12-19).
- Xero single-organisation app plans (Free: one connection, 1,000 calls a day, 5 GB a month, web and PKCE app types): https://developer.xero.com/single-org-app-pricing (read 2026-12-19).
- Xero multi-organisation app plans and the pricing FAQ: https://developer.xero.com/pricing and https://developer.xero.com/faq/pricing-and-policy-updates (read 2026-12-19).
- Xero Developer Platform Terms and Conditions (last updated 4 December 2025): https://developer.xero.com/xero-developer-platform-terms-conditions (read 2026-12-19).
- Xero accounting API through its official Node SDK reference (the `Idempotency-Key` header, "128 character max"; `unitdp`; invoice types and statuses): https://xeroapi.github.io/xero-node/accounting and https://cdn.jsdelivr.net/npm/xero-node@13.0.0/dist/gen/model/accounting/invoice.d.ts (read 2026-12-19).
- Xero Accounting API, Credit Notes (the list's `where` filter on `Reference`, one of Xero's optimised filters, and `unitdp=4` for four unit decimals): https://developer.xero.com/documentation/api/accounting/creditnotes (the page itself refuses the agent; the lead checked three secondary references on 2026-12-27, #100; the live sandbox test before release, QUALITY §9, confirms it).
- Xero official PHP OAuth 2.0 SDK (token lifetimes, sample scopes, connections call; MIT licence): https://www.github.com/XeroAPI/xero-php-oauth2 (read 2026-12-19).

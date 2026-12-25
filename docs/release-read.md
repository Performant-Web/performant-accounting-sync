# Release read: v0.1 against SPEC

Commit read: `2e02333` (main, 2026-12-25). Issue #124.

This is a record of one pass before release. It is not a claim that the plugin is free of defects.

## How the read was done

- Read against SPEC §6 ("Must never"), §7 (scope and the parity table in §4) and §13.
- Read in full: `uninstall.php`, `Rest.php` (route table, permission callback, arguments), and the OAuth state handling in `Xero/OAuth.php`.
- Searched across all of `src/` for: every `$_GET`/`$_POST`/`$_REQUEST` use, every `$wpdb` call (is it prepared?), every `current_user_can`, every hook registration, every `wp_remote_*` call, every `error_log`/`print_r`/`var_export`, every place an invoice or credit note status is set.
- Cross-checked each "Must never" line and each v0.1 row against a named test (below). Tests were named from their titles and the code they sit beside; this pass did not re-derive their assertions one by one.
- Used by hand in a real browser (below).

## Security look

| Surface | What was seen |
| --- | --- |
| REST routes (`Rest::route`, 24 routes under `performant-accounting/v1`) | One registration helper; every route uses `current_user_can( perfacct_capability )` (default `manage_woocommerce`) as `permission_callback`. Cookie requests need the REST nonce (WordPress answers 401 without it). Args are type-declared only; each handler validates its own values. Proved by `tests/e2e/org/security.spec.ts`: every route without a nonce, with a wrong one, and as a subscriber is refused and changes nothing. |
| Admin screen | `Screen::render` and `OrderBox` check the same capability; `Screen` ends with `wp_die` 403. |
| Form handlers | There are none: no `admin-post`, no `admin-ajax`, no `$_POST`. All saves go through the REST routes above. |
| Query strings read | `perfacct_saved`, `perfacct_order`, the Reconciliation filters, `perfacct_oauth`. All are unslashed and sanitised (`sanitize_key`, `absint`, `sanitize_text_field`) or compared against fixed values. |
| OAuth callback | `state` is 32 random characters in a per-user transient, compared with `hash_equals`, single use. |
| SQL | Every `$wpdb` call with a value uses `prepare`; table names come from `Lifecycle` (not user input). `Ledger.php:680` builds an `IN (...)` from `intval`-ed ids. `Lifecycle.php:248` drops its own tables with `esc_sql`. The few `phpcs:ignore` lines were looked at. |
| Output | Server-rendered admin HTML uses `esc_html`/`esc_url`/`esc_attr`. `assets/admin.js` sets `innerHTML` from a server-rendered fragment (`response.html`); that fragment is built by the same escaped renderers. Not traced to every field. |
| WP-CLI | `status`, `list`, `preview`, `run`, `retry`. `run` refuses when the mapping is not confirmed (`Cli.php`). WP-CLI runs as a trusted shell user, so there is no capability check. |
| Multisite | Tables are per site; `Lifecycle` handles `wp_initialize_site` and `wp_uninitialize_site`. Proved by `LifecycleMultisiteTest`. Not used by hand. |

## "Must never" (SPEC §6) and what proves each

1. **Same entry twice.** `LedgerTest::test_duplicate_insert_returns_the_first_row`; `test_random_runs_never_make_two_live_entries`; `test_post_sends_idempotency_key_and_404_is_no_answer`; `test_recovery_lookup_timeout_is_needs_check_and_never_sends`; `test_a_restored_database_sends_nothing_twice_after_check_before_sending`; `test_refund_created_twice_has_one_record`; `test_create_again_then_one_batch_posts_once_with_attempt_two_and_no_label_lookup`.
2. **Edit or delete in Xero.** `test_a_refund_batch_makes_no_put_delete_or_post_to_an_existing_entry`. Code: the only `Xero\Client` verbs used are GET and POST-create, plus the connection revoke.
3. **Send before connect, switch-on and confirmed preview.** `test_nothing_is_sent_before_confirm`; `test_mapping_saves_and_a_change_after_confirm_clears_the_confirmation`; `test_confirm_stores_the_confirmation_and_sync_off_keeps_it`; the CLI refusal above.
4. **A field outside §13.** `test_invoice_body_is_only_the_whitelist_and_a_draft`; `test_customer_creates_once_with_only_the_13_keys_and_maps_the_hash`.
5. **Refund as an edit.** `test_a_waiting_refund_is_sent_as_a_draft_credit_note`; `test_a_refund_batch_makes_no_put_delete_or_post_to_an_existing_entry`.
6. **Other currency.** `test_foreign_currency_is_skipped_and_not_scheduled`; `test_another_currency_is_not_sent_in_words`.
7. **Approved entry or payment.** `Status` is `DRAFT` in `InvoiceBuilder.php:53` and `CreditNoteBuilder.php:51`, and nowhere else; `test_invoice_body_is_only_the_whitelist_and_a_draft`. No payment endpoint is called anywhere in `src/`.
8. **Secret shown, logged or exported.** `test_credentials_save_and_never_echo`; `test_get_is_logged_without_secrets`; `test_create_400_fails_with_redacted_message_and_no_row`; `test_redact`; `test_connected_block_has_every_line_in_order_and_nothing_secret`; `test_changed_salt_makes_secrets_unreadable`; `test_only_oauth_and_client_read_secrets`; `test_disconnect_forgets_the_connection_and_keeps_the_records`. Uninstall seen by hand (below).
9. **Other hosts.** `test_other_hosts_are_refused_without_a_request`; `test_other_hosts_refused_and_log_is_clean`; `tests/e2e/org/no-outbound.spec.ts`. Code: `wp_remote_*` appears only in `Core/Http.php`.
10. **Unbounded work.** `test_a_batch_is_20_calls_spaced_by_a_second`; `test_batches_of_200`; `test_re_evaluation_runs_in_batches_of_200`; `test_line_5_daily_limit`; `test_cap_keeps_the_newest_2000`; `test_cap_and_ceiling`.
11. **Lose a document silently.** `test_missed_order_and_refund_are_found`; `test_order_completed_while_off_is_recorded_before_its_refund`; `test_refund_waits_for_its_order_then_follows_it`; `test_line_3_address_changed_notes_the_time_once`; `test_refund_made_when_not_connected_is_not_recorded` (these say not recorded, with the screen saying Find past orders is needed).

## Parity table (SPEC §4), v0.1 rows

| Row | Proof |
| --- | --- |
| Customisable settings | `SettingsTest`, `SettingsTabTest`, `MappingTest`; Settings tab seen by hand |
| Sync box on the order screen | `Admin/OrderBoxTest` |
| Automatic sync within about a minute | `WatcherTest`, `Jobs/RunnerTest`, `Jobs/SyncJobTest` |
| One contact or a contact per customer | `ContactsTest`; Settings tab seen by hand |
| Global tax per line with mapped rate | `Builder/InvoiceBuilderTest`; `test_an_unmapped_tax_set_names_the_mapping_and_blocks_confirm` |
| Multi-currency: skipped with reason | `test_foreign_currency_is_skipped_and_not_scheduled` |
| Past orders, up to 30 days | `Jobs/BackfillTest`, `ScanJobTest`; `test_a_date_before_removed_before_or_an_emptied_date_is_refused` |
| Preview before anything is created | `Admin/PreviewTest`, `tests/e2e/preview.spec.ts` |
| Refunds as draft credit notes | `Jobs/RefundSendTest`, `Builder/CreditNoteBuilderTest`, `EligibilityRefundTest` |
| Reconciliation screen | `Admin/ReconciliationTabTest`, `tests/e2e/reconciliation.spec.ts` |
| Status header, WP-CLI, Copy diagnostics | `StatusTest`, `CliTest`, `DiagnosticsTest` |

## Used by hand

Dev site, Chrome, signed in as admin, WooCommerce 11.4.1, WordPress 7.2, PHP 8.3. Screenshots were taken and looked at. Not committed.

| Flow | 1280 px | 390 px |
| --- | --- | --- |
| Activate | Activated by WP-CLI; menu entry under WooCommerce; screen opens on Reconciliation. | Same page, no horizontal scroll. |
| Reconciliation, empty | "Not connected" notice, filters, "Nothing recorded yet." Clear. | Notice, tabs wrap to two rows, filters stack. Fine. |
| Reconciliation, with records (two seeded rows from the repo's fixture: one in Xero, one failed) | Header, counts, table all fit; Preview, Retry, Mark handled buttons readable. | **Found:** the table was 687 px in a 368 px box, so the whole page scrolled sideways (page width 699 px). Fixed in this PR; after the fix the page is 390 px wide and the table scrolls inside its own box. |
| Connection | Not opened at 1280 px. | Steps, redirect URI (wraps), Client id/secret fields and Save fit. No horizontal scroll. |
| Settings | Not opened at 1280 px. | Trigger status, start date, contact mode with the exact "Sent:" lists, keep data, Check before sending, Find past orders, Remove old records, Copy diagnostics all fit. The diagnostics box scrolls inside itself. |
| Mapping and preview | Not opened at 1280 px. | Before connecting: "Connection tab: Connect your Xero app first." No horizontal scroll. |
| Deactivate, uninstall | Deactivated, then `wp plugin uninstall --skip-delete`: no `perfacct*` options left (`wp option list --search=perfacct*` returned 0). Reactivated afterwards. | n/a |

Console: one `ERR_NAME_NOT_RESOLVED` per admin page (the admin-bar avatar, no network). No other errors. Nothing moved while loading.

Seen, not judged a defect: Copy diagnostics shows "Home URL: http://localhost" on a site served at `localhost:8888` (the dev stack's configured home option).

## What was not checked

- **Connected flows by hand:** connecting to Xero, choosing an organisation, the Mapping tab with lists, the Preview table (it has the same wrapper fix, but was not seen at 390 px), confirming, switching syncing on, sending, the order-screen box, refunds, Check before sending, Find past orders and Remove old records. There is no Xero organisation in the sandbox and no outbound network. These are covered only by the PHPUnit tests and the Xero-lab Playwright specs named above.
- Creating WooCommerce orders in the browser.
- A line-by-line read of all of `src/` (about 10,000 lines). Read in full: `uninstall.php`, `Rest.php`'s route table, OAuth state handling. The rest was searched by pattern as listed under "How the read was done".
- Table sizes at 390 px other than Reconciliation (the Preview table and the order-box list were not opened with data).
- Multisite by hand; keyboard-only and screen-reader use.
- Plugin behaviour with real Xero error responses.

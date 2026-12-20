# Roadmap

**Now: v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Lifecycle`, `Settings`, `Vault`, `Xero\OAuth`, `Xero\Client`, `Xero\Lists`, the screen's Connection tab and the connection lines of the status header (F1), the Xero lab (§12). Milestone 2: `Mapping`, `Jobs\ScanJob`, `Builder\InvoiceBuilder`, `Contacts` in shared mode, `Eligibility`, `Ledger`, the Mapping and preview tab and the Settings tab (F2, F3, F7 settings). Milestone 3: `Watcher`, `Jobs\SyncJob` with the `sending` state and recovery, sending orders, the Reconciliation tab and the order-screen box (F4, F5). Milestone 4: refunds (F6), per-customer contacts, `Jobs\BackfillJob`, Check in Xero, Remove old records. Milestone 5: WP-CLI, Copy diagnostics, `Privacy`, the multisite and uninstall suites (F7, §14). §15 items 1 and 2 touch milestone 1; items 3, 4 and 12 to 16 milestone 2; items 5 to 11 milestone 3.

**Next:** feedback from the first users, then the **later** rows of the parity table, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).

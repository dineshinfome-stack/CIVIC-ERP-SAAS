# ERP Phase 0 — Stabilize and Audit the Existing Structure

This directory documents the Phase 0 audit of the existing Worksuite-derived ERP surface (Products, Sales Orders, Invoices, Credit Notes, Payments, generic Tax, and the `Modules/Purchase` package) performed on branch `feature/erp-phase-0-foundation`, ahead of future warehouse/serial/batch inventory, Delivery Challan, Goods Receipt, sales/purchase returns, Indian GST, and Tally-style accounting work.

**Status: Ready, with a known test-infrastructure defect.** Phase 0's one CRITICAL finding (`purchase_vendor_items` had no tenant-isolation mechanism, including two exploitable cross-tenant IDORs) is fully resolved, including a pre-commit code-review pass — see `final-report.md` §1/§3 and `tenant-isolation-audit.md` finding C1. The test-infrastructure defect (`migrate:fresh` cannot complete due to a pre-existing, unrelated migration bug) doesn't block inventory architecture but should be repaired before CI/onboarding depends on fresh database creation — see `baseline.md`.

## Reading order

1. **[baseline.md](baseline.md)** — environment, dependencies, and a MySQL system-table corruption incident that had to be resolved before any DB-backed work could proceed.
2. **[code-map.md](code-map.md)** — every ERP model/controller/table and how they relate, with citations.
3. **[schema-audit.md](schema-audit.md)** (+ [schema-inventory.json](schema-inventory.json)) — table-by-table live-schema inventory.
4. **[tenant-isolation-audit.md](tenant-isolation-audit.md)** — multi-company isolation findings, severity-classified.
5. **[product-consolidation-plan.md](product-consolidation-plan.md)** — resolves the suspected Product/PurchaseProduct conflict (spoiler: it doesn't actually exist).
6. **[workflows.md](workflows.md)** — 15 traced business workflows, request to final DB state.
7. **[tax-audit.md](tax-audit.md)** — how tax is stored/calculated today, and the gap between that and real GST.
8. **[transaction-safety-audit.md](transaction-safety-audit.md)** — where multi-record writes are/aren't atomic.
9. **[phase-1-schema-proposal.md](phase-1-schema-proposal.md)** — the additive schema Phase 1's stock ledger would need (design only, not applied).
10. **[final-report.md](final-report.md)** — status, capability matrix, what changed, verification evidence, Phase 1 entry-criteria assessment.

## What actually changed in this branch (code, not just docs)

**Closing the critical exit blocker (`purchase_vendor_items` tenant isolation, finding C1):**
- Two new, additive, reversible migrations under `Modules/Purchase/Database/Migrations/` add and enforce `purchase_vendor_items.company_id` (nullable → backfilled from the parent vendor credit → validated → `NOT NULL` + foreign key). Round-trip (`up → down → up`) verified against the real database.
- `Modules/Purchase/Entities/PurchaseVendorItem.php` now uses `HasCompany`; a new `Modules/Purchase/Observers/PurchaseVendorItemObserver.php` stamps `company_id` on creation.
- `Modules/Purchase/Observers/PurchaseVendorCreditObserver.php` and `Modules/Purchase/Http/Controllers/VendorCreditController.php` — closed two confirmed, exploitable cross-tenant IDORs (an item-reassignment takeover and an unscoped file-delete) plus hardened three related queries.
- **Code-review follow-up**: `Modules/Purchase/Routes/web.php` — `vendor-credits/delete-image` changed from a CSRF-unprotected `GET` to `POST` (it deletes a file+row; no first-party caller was found referencing it, confirmed via repo-wide grep). `PurchaseVendorItemObserver` changed to only stamp `company_id` when not already explicitly set, so it can never silently overwrite an intentionally-assigned value.
- Eight new regression tests across two new files under `tests/Feature/` (six isolation tests including the route-verb and observer-overwrite checks, two migration-logic tests).
- A dedicated, isolated `civicdemo_test` MySQL database (git-ignored `.env.testing`) was set up for this — see `baseline.md` for why, including a genuinely destructive `RefreshDatabase` incident this isolation absorbed harmlessly.

**Earlier in Phase 0:**
- `app/Http/Controllers/CreditNoteController.php` — moved `DB::commit()` to after the `CreditNoteItem` creation loop, fixing a confirmed partial-write risk.
- `app/Http/Controllers/PublicUrlController.php` — `Invoice::lastInvoiceNumber()` now passes the estimate's own `company_id` explicitly, fixing a confirmed cross-tenant numbering bug reachable from an unauthenticated public route.
- Three regression tests under `tests/Feature/` covering both fixes plus the `CompanyScope` mechanism they depend on.

No existing files were deleted or renamed. No production data was modified beyond the two deliberate, additive migrations described above. See `final-report.md` for the full verification record.

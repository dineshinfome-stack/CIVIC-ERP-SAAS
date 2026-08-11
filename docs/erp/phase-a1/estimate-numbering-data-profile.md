# Phase A.1 Task 1 — Estimate Numbering: Schema and Data Profile

Read-only inspection of the real `civicdemo` development database (never `civicdemo_test` for this step — the point is to characterize actual historical data). No row was modified, deleted, or altered by any query in this document. Only safe aggregates, counts, and IDs are recorded below — no customer or document content.

## Column definitions (`civicdemo`, confirmed live via `SHOW FULL COLUMNS`)

| Column | Type | Nullable | Collation |
|---|---|---|---|
| `estimate_number` | `varchar(191)` | YES | `utf8mb4_unicode_ci` |
| `original_estimate_number` | `varchar(191)` | YES | `utf8mb4_unicode_ci` |
| `company_id` | `int(10) unsigned` | YES | n/a (integer) |

Table collation: `utf8mb4_unicode_ci`. Identical in `civicdemo_test` (re-confirmed, not assumed).

## Indexes (confirmed live via `SHOW INDEX`, identical in `civicdemo` and `civicdemo_test`)

| Key name | Columns | Unique |
|---|---|---|
| `PRIMARY` | `id` | yes |
| `estimates_estimate_number_company_id_unique` | `(estimate_number, company_id)` | **yes — composite, already company-scoped** |
| `estimates_company_id_foreign` | `company_id` | no (FK support index) |
| `estimates_client_id_foreign` | `client_id` | no |
| `estimates_currency_id_foreign` | `currency_id` | no |
| `estimates_added_by_foreign` | `added_by` | no |
| `estimates_last_updated_by_foreign` | `last_updated_by` | no |
| `estimates_unit_id_foreign` | `unit_id` | no |
| `estimates_estimate_request_id_foreign` | `estimate_request_id` | no |
| `estimates_project_id_foreign` | `project_id` | no |

**No global, single-column unique index exists on `estimate_number` today.** See `estimate-numbering-audit.md`'s headline correction for the migration history (`2022_09_01_000000_add_company_id_in_all_table.php`) that already replaced it with the composite constraint above, predating Phase A.

## Headline data finding: the table is empty

```sql
SELECT COUNT(*) FROM estimates;                                        -- 0
SELECT COUNT(DISTINCT company_id) FROM estimates WHERE company_id IS NOT NULL;  -- 0
SELECT COUNT(*) FROM estimates WHERE company_id IS NULL;               -- 0
SELECT COUNT(*) FROM companies;                                        -- 1
```

Matches Phase A's own `numbering-data-profile.md` finding for this same table (unchanged since — see the fingerprint note below). Consequence: **every duplicate/malformed/cross-company query below returns zero rows, trivially** — this is a genuine, verified finding for `civicdemo` specifically, not a general guarantee for any future deployment. All queries are written to be re-run as-is against a populated environment before that environment's migration is trusted, matching the convention Phase A established.

## Queries run (all return zero matches against the current, empty table)

```sql
-- Duplicates within a company
SELECT company_id, estimate_number, COUNT(*) FROM estimates
  WHERE estimate_number IS NOT NULL AND company_id IS NOT NULL
  GROUP BY company_id, estimate_number HAVING COUNT(*) > 1;
-- 0 rows

-- Cross-company reuse of the same number (informational only - not itself a violation
-- under a company-scoped constraint; recorded to characterize real-world patterns)
SELECT estimate_number, COUNT(DISTINCT company_id) FROM estimates
  WHERE estimate_number IS NOT NULL AND company_id IS NOT NULL
  GROUP BY estimate_number HAVING COUNT(DISTINCT company_id) > 1;
-- 0 rows

-- Null / blank estimate_number
SELECT COUNT(*) FROM estimates WHERE estimate_number IS NULL;          -- 0
SELECT COUNT(*) FROM estimates WHERE estimate_number = '';             -- 0

-- Null / blank original_estimate_number
SELECT COUNT(*) FROM estimates WHERE original_estimate_number IS NULL; -- 0
SELECT COUNT(*) FROM estimates WHERE original_estimate_number = '';    -- 0

-- Malformed / non-numeric original_estimate_number (would break a naive (int) cast)
SELECT id, company_id, original_estimate_number FROM estimates
  WHERE original_estimate_number NOT REGEXP '^[0-9]+$';
-- 0 rows

-- Maximum valid numeric sequence per company (what DocumentNumberService's
-- resolveInitialNextNumber() would compute as the lazy-initialization floor)
SELECT company_id, MAX(CAST(original_estimate_number AS UNSIGNED)) FROM estimates
  WHERE original_estimate_number REGEXP '^[0-9]+$' AND company_id IS NOT NULL
  GROUP BY company_id;
-- 0 rows (no company has any numeric estimate at all yet)

-- Prefix/separator pattern sampling (safe - column names and a COUNT, no document content)
SELECT LEFT(estimate_number, 10) AS prefix_sample, COUNT(*) FROM estimates
  WHERE estimate_number IS NOT NULL GROUP BY prefix_sample;
-- 0 rows
```

## Settings compatibility

```sql
SELECT estimate_prefix, estimate_number_separator, estimate_digit
  FROM invoice_settings WHERE company_id = 1;
-- estimate_prefix = 'EST', estimate_number_separator = '#', estimate_digit = 3
```

Matches `NumberFormat::estimate()`'s expected shape (`{prefix}{separator}{zero-padded number}`, e.g. `EST#001`) exactly — no compatibility concern found. Same table/columns already used by `DocumentNumberService::invoiceSettingFor()` for the other `invoice_settings`-backed document types (invoice, credit note, sales order) — no new settings table or lookup path is needed for estimate.

## Related tables, for completeness

| Table | Row count | Relevance |
|---|---|---|
| `estimate_requests` | 1 | Different table/column (`estimate_request_number`) — explicitly out of scope for Phase A.1, see inventory.json |
| `accept_estimates` | 0 | Already Phase A-scoped (`accept_estimates_company_id_estimate_id_unique`, Task 4) |

## `civicdemo` fingerprint (pre-Phase-A.1 baseline, for Task 7's later comparison)

```sql
SELECT MAX(update_time) FROM information_schema.tables WHERE table_schema = DATABASE();
-- 2026-08-11 05:00:41
```

**Identical to the value recorded at the end of Phase A** (`docs/erp/phase-a/final-report.md` §19) — confirms nothing has written to `civicdemo` between Phase A's completion/merge and the start of Phase A.1. This is the baseline Task 7 will re-compare against after all destructive testing (against `civicdemo_test` only) is complete.

## Consequence for Task 5

No historical remediation plan is needed — there is nothing to remediate. Combined with `estimate-numbering-audit.md`'s headline correction (the company-scoped constraint already exists), **Task 5's actual required work is narrower than originally framed**: confirm/preserve the existing composite constraint (no drop-and-recreate needed for correctness), and focus the migration work on what `DocumentNumberService` actually needs (the `document_sequences` row will be lazily created on first allocation, exactly like every other document type — no seed migration required given zero existing rows). See the review-gate summary for the precise, recommended Task 5 scope.

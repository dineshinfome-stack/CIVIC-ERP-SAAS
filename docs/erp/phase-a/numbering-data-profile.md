# Phase A — Numbering Data Profile

**Status: current, re-confirmed.** This snapshot was taken early in Phase A and remains accurate today: Task 6's `civicdemo` integrity fingerprint (`docs/erp/phase-a/task6-report.md` §9, taken at the very end of this phase's work) shows the same table count, row counts, and — critically — an unchanged `last_update_time` across every table, proving no write of any kind touched `civicdemo` between this profile and the end of the phase. The headline finding below ("every in-scope document table is empty") is still true as of the final state.

Read-only queries executed against the real `civicdemo` development database (never `civicdemo_test` for this step — the point is to characterize *actual* historical data, which only exists in `civicdemo`). No row was modified, deleted, or altered by any query in this step.

## Headline result: every in-scope document table is empty

```sql
SELECT 'invoices' AS tbl, COUNT(*) AS total, SUM(invoice_number IS NULL) AS null_number, SUM(company_id IS NULL) AS null_company FROM invoices
UNION ALL SELECT 'orders', COUNT(*), SUM(order_number IS NULL), SUM(company_id IS NULL) FROM orders
UNION ALL SELECT 'credit_notes', COUNT(*), SUM(cn_number IS NULL), SUM(company_id IS NULL) FROM credit_notes
UNION ALL SELECT 'estimates', COUNT(*), SUM(estimate_number IS NULL), SUM(company_id IS NULL) FROM estimates
UNION ALL SELECT 'purchase_orders', COUNT(*), SUM(purchase_order_number IS NULL), SUM(company_id IS NULL) FROM purchase_orders
UNION ALL SELECT 'purchase_bills', COUNT(*), SUM(purchase_bill_number IS NULL), SUM(company_id IS NULL) FROM purchase_bills
UNION ALL SELECT 'purchase_vendor_credits', COUNT(*), SUM(credit_note_no IS NULL), SUM(company_id IS NULL) FROM purchase_vendor_credits;
```

| Table | Total rows | NULL number | NULL company_id |
|---|---|---|---|
| `invoices` | 0 | — | — |
| `orders` | 0 | — | — |
| `credit_notes` | 0 | — | — |
| `estimates` | 0 | — | — |
| `purchase_orders` | 0 | — | — |
| `purchase_bills` | 0 | — | — |
| `purchase_vendor_credits` | 0 | — | — |

This raw `COUNT(*)` runs directly against the table via the MySQL client (not through Eloquent), so it inherently includes any soft-deleted rows too (a soft-deleted row's `deleted_at` is set but the row physically remains) — there is no hidden data behind `credit_notes`' `SoftDeletes` scope either. **Every one of these tables has zero rows, full stop**, confirmed by direct query, not inferred from application-level counts.

Related tables checked for completeness (not all in Step 6's migration scope, but relevant to "no historical data anywhere in the numbering surface" being a true statement): `proposals` (0), `invoice_recurring` (0), `payments` (0), `expenses` (0). **`estimate_requests` has exactly 1 row** — inspected (numbering columns only, no customer/vendor content queried or reported, per the instruction not to expose sensitive information):

| id | company_id | estimate_request_number | original_request_number |
|---|---|---|---|
| 1 | 1 | `ESTRQ#001` | `001` |

Well-formed, no anomaly, not in Step 6's migration scope regardless.

**Company count**: 1 (`Demo Company`, id 1). Since there is only one company in this database, "cross-company collision" cannot currently be *observed* here even for `estimates.estimate_number`'s known-global (non-company-scoped) unique index — but the schema-level risk documented in `numbering-audit.md` is real and would manifest the moment a second company is added, regardless of what today's single-company data shows.

## Consequence for Step 5

**No duplicate, null, malformed, or cross-company-colliding historical data exists anywhere in the numbering surface this phase targets.** This means:
- Adding company-scoped unique constraints to `orders.order_number`, `credit_notes.cn_number`, `purchase_orders.purchase_order_number`, `purchase_bills.purchase_bill_number`, `purchase_vendor_credits.credit_note_no` carries **zero historical-data risk** in this database — there is nothing to conflict with.
- No remediation plan, no "stop before applying an incompatible constraint," and no sequence-initialization-from-historical-max complexity is needed for *this* database — sequence rows can safely initialize at 0/1 for every company+document-type combination.
- This is a genuine, verified finding for `civicdemo` specifically — **it is not a general guarantee for every future deployment of this codebase.** The migrations in Step 5 are still written defensively (profile-then-constrain logic, never a blind `ALTER TABLE ... UNIQUE`) precisely because a real production installation of this app (unlike this fresh development database) could plausibly have years of accumulated orders/credit-notes/purchase documents with exactly the duplicate/null/collision patterns this step was designed to catch. The queries above are written to be re-run as-is against any other environment before that environment's migration is trusted.

## Queries reserved for a non-empty database (documented, not currently actionable)

For completeness and reuse against a real production dataset, the following profiling queries are the ones that *would* run once any of the tables above are non-empty (none are needed against `civicdemo` today, since every relevant table is empty):

```sql
-- Duplicate numbers within a company
SELECT company_id, invoice_number, COUNT(*) FROM invoices GROUP BY company_id, invoice_number HAVING COUNT(*) > 1;

-- Duplicate raw sequence values within a company
SELECT company_id, original_invoice_number, COUNT(*) FROM invoices GROUP BY company_id, original_invoice_number HAVING COUNT(*) > 1;

-- Non-numeric / malformed raw sequence values (would break a naive (int) cast)
SELECT id, company_id, original_invoice_number FROM invoices WHERE original_invoice_number NOT REGEXP '^[0-9]+$';

-- Numbers exceeding configured padding (example: invoice_digit = 3, i.e. max unpadded value 999 before the format naturally grows)
SELECT i.id, i.company_id, i.original_invoice_number, s.invoice_digit
FROM invoices i JOIN invoice_settings s ON s.company_id = i.company_id
WHERE LENGTH(i.original_invoice_number) > s.invoice_digit AND i.original_invoice_number REGEXP '^[0-9]+$';

-- Manual vs auto-assigned conflicts (a manually-entered number colliding with what the auto-generator would have produced for a different row)
-- (requires re-deriving the auto-sequence per company at each point in time - only meaningful with real historical data; not run here.)
```

No historical remediation plan is proposed in this pass, because there is nothing to remediate — see the headline result above. If this document is reused against a populated database and any of the above queries return rows, **stop before running Step 5's constraint-adding migrations** and produce a dedicated remediation plan, per the mandatory rule this step operates under.

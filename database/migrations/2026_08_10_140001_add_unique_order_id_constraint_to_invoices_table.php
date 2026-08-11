<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase A Task 4 item 2 (docs/erp/phase-a/posting-audit.md), revised per
 * Task 4 remediation review point 1: database-enforced protection against
 * more than one invoice being created for the same order - confirmed
 * possible today, since OrderController::makeOrderInvoice()'s
 * existing-invoice guard (`if ($order->invoice) { ...; return; }`) reads
 * before writing with no lock, so two concurrent order-completion requests
 * could both pass that check before either commits.
 *
 * Company-scoped: a plain UNIQUE(order_id) assumed a globally-unique
 * order_id was an adequate substitute for tenant scoping. It happens to
 * hold today (orders.id is one global auto-increment sequence shared by
 * every company, so a given order_id value can only ever belong to one
 * company's order in the first place) - but the approved requirement is to
 * scope by company_id explicitly regardless, both as defense-in-depth
 * against any future change to how order ids are allocated, and to keep
 * every posting-safety constraint in this phase following the same,
 * consistent tenant-scoped pattern. invoices.company_id is populated
 * unconditionally in InvoiceObserver::creating() and explicitly by
 * OrderController::completeOrderAtomically(), so it is never null for a
 * real invoice.
 *
 * Profiled against the real civicdemo database before writing this migration
 * (read-only, per docs/erp/phase-a/numbering-data-profile.md's convention):
 * civicdemo's invoices table has 0 rows with a non-null order_id (0 total
 * invoices at all) - no duplicates exist, so this constraint applies safely.
 * The guardNoDuplicates() check below still runs at migration time, so this
 * remains safe to run against a real, non-empty production install too - the
 * "where existing data permits it" condition on this task item is checked
 * empirically here, not assumed.
 *
 * MySQL unique indexes allow unlimited rows with NULL in any indexed
 * column, so this does not affect invoices that were never created from an
 * order (order_id IS NULL) - only "two invoices for the same company's same
 * order_id" is rejected, which is exactly the defect being fixed.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $this->guardNoDuplicates();

        Schema::table('invoices', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->unique(['company_id', 'order_id'], 'invoices_company_id_order_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->dropUnique('invoices_company_id_order_id_unique');
        });
    }

    private function guardNoDuplicates(): void
    {
        $duplicates = DB::table('invoices')
            ->select('company_id', 'order_id', DB::raw('COUNT(*) as occurrences'))
            ->whereNotNull('order_id')
            ->groupBy('company_id', 'order_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(sprintf(
                'invoices.(company_id, order_id): refusing to add a unique constraint - %d combination(s) already ' .
                'have more than one invoice. Resolve the duplicates manually before re-running this migration.',
                $duplicates->count()
            ));
        }
    }
};

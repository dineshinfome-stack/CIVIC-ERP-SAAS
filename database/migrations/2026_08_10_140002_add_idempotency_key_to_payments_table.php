<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase A Task 4 item 2 (docs/erp/phase-a/posting-audit.md), revised per
 * Task 4 remediation review point 1: the narrowest correct business key for
 * "at most one automatic payment per order completion" is deliberately NOT
 * an existing column. payments.order_id and payments.gateway are shared by
 * every kind of payment this app records (manual offline payments, gateway
 * callbacks, credit-note-driven payments, etc.), so a unique constraint
 * directly on those would incorrectly block legitimate, unrelated
 * multiple-payments-per-order cases elsewhere in the app. payments.
 * transaction_id is NULL for this specific auto-payment case (MySQL unique
 * indexes never collide on NULL, so it could not enforce anything here
 * anyway - the same nullable-column pitfall already documented in Phase
 * 0/Phase A's other uniqueness migrations).
 *
 * Instead: a new, purpose-specific, nullable idempotency_key column, set ONLY
 * by OrderController's automatic order-completion payment path (a
 * deterministic value derived from the order id), left NULL for every other
 * payment creation path in the app - zero behavior change for anything else,
 * per "preserve existing behavior."
 *
 * Company-scoped: payments.company_id is populated on every row by
 * PaymentObserver::creating() (derived from the payment's own currency_id,
 * unconditionally, not gated by console/seeding context - confirmed by
 * reading the observer before writing this constraint), so a plain
 * UNIQUE(idempotency_key) would have let two different companies collide on
 * the same order id (idempotency_key is derived from Order::id, which is a
 * single global auto-increment sequence shared by every company, not a
 * per-company one - so this collision is a real, reachable case, not a
 * theoretical one). UNIQUE(company_id, idempotency_key) is the correct,
 * tenant-scoped key.
 *
 * Profiled against civicdemo (read-only): 0 rows in payments at all, so this
 * is unconditionally safe there; the guard below still applies at migration
 * time for a real, non-empty install (defensive, not just profiled-once).
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (!Schema::hasColumn('payments', 'idempotency_key')) {
            Schema::table('payments', function (\Illuminate\Database\Schema\Blueprint $table) {
                $table->string('idempotency_key', 191)->nullable()->after('event_id');
            });
        }

        $this->guardNoDuplicates();

        Schema::table('payments', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->unique(['company_id', 'idempotency_key'], 'payments_company_id_idempotency_key_unique');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->dropUnique('payments_company_id_idempotency_key_unique');
            $table->dropColumn('idempotency_key');
        });
    }

    private function guardNoDuplicates(): void
    {
        $duplicates = DB::table('payments')
            ->select('company_id', 'idempotency_key', DB::raw('COUNT(*) as occurrences'))
            ->whereNotNull('idempotency_key')
            ->groupBy('company_id', 'idempotency_key')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(sprintf(
                'payments.(company_id, idempotency_key): refusing to add a unique constraint - %d combination(s) ' .
                'already duplicated. This should be unreachable (the column was just added, nullable, with no ' .
                'existing writer), but is checked defensively before constraining it.',
                $duplicates->count()
            ));
        }
    }
};

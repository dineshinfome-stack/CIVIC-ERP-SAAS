<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Product;
use App\Models\ProductInventorySetting;
use App\Models\UnitType;
use App\Models\Warehouse;
use App\Services\WarehouseService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Phase 1A (docs/erp/phase-1/proposed-architecture.md §14b). Guarded,
 * restartable, one-company-at-a-time preparation: creates the `MAIN`
 * warehouse, a `disabled` inventory_settings row, and
 * `product_inventory_settings` rows for currently stock-tracked
 * products - nothing more.
 *
 * Deliberately does NOT: touch purchase_stock_adjustments in any way;
 * create stock_movements or stock_opening_balances (neither table
 * exists in Phase 1A); set inventory_settings.default_warehouse_id
 * (that is WarehouseService::setDefault()'s job, a separate explicit
 * action - proposed-architecture.md §5a); transition lifecycle_state at
 * all, including disabled -> preparing (a separate, later, explicit
 * admin action).
 *
 * Not a destructive command in the DatabaseSafetyGuard sense (it only
 * ever creates rows, under explicit idempotency guards, never
 * drops/truncates/resets anything) - safe to run against a real
 * production database as an ordinary operational action, not gated to
 * civicdemo_test only.
 */
class PrepareCompanyForInventory extends Command
{
    protected $signature = 'inventory:prepare-company {company : The numeric company ID} {--dry-run : Report what would be created without writing anything}';

    protected $description = 'Guarded, idempotent, one-company Phase 1A preparation: creates the MAIN warehouse, a disabled inventory_settings row, and product_inventory_settings rows for currently-tracked products. Never activates the company, never touches legacy stock_adjustments, never posts anything.';

    public function handle(WarehouseService $warehouseService): int
    {
        $rawCompanyId = $this->argument('company');

        if (!ctype_digit((string) $rawCompanyId) || (int) $rawCompanyId < 1) {
            $this->error("Invalid company argument \"{$rawCompanyId}\" - must be a positive integer company ID.");

            return self::FAILURE;
        }

        $companyId = (int) $rawCompanyId;

        // Queried without any tenant inference - a console command has
        // no authenticated session for CompanyScope to key off anyway,
        // but this is explicit regardless, per this phase's "explicit
        // tenant identity everywhere" principle.
        $company = Company::withoutGlobalScopes()->find($companyId);

        if ($company === null) {
            $this->error("No company found with ID {$companyId}.");

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        $plan = $this->buildPlan($companyId);

        $this->reportPlan($companyId, $plan);

        if ($dryRun) {
            $this->info('Dry run - no rows were written.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($companyId, $plan, $warehouseService) {
            $warehouse = $plan['warehouse_exists']
                ? Warehouse::withoutGlobalScopes()->where('company_id', $companyId)->where('code', 'MAIN')->first()
                : $warehouseService->create($companyId, ['code' => 'MAIN', 'name' => 'Main Warehouse']);

            if (!$plan['inventory_settings_exists']) {
                InventorySetting::withoutGlobalScopes()->create([
                    'company_id' => $companyId,
                    'lifecycle_state' => InventorySetting::STATE_DISABLED,
                ]);
            }

            foreach ($plan['products_to_prepare'] as $productId) {
                $product = Product::withoutGlobalScopes()->find($productId);

                ProductInventorySetting::withoutGlobalScopes()->updateOrCreate(
                    ['company_id' => $companyId, 'product_id' => $productId],
                    [
                        'tracking_mode' => ProductInventorySetting::TRACKING_QUANTITY_ONLY,
                        'valuation_method' => 'none',
                        'inventory_unit_id' => $product->unit_id,
                        'default_warehouse_id' => $warehouse->id,
                    ]
                );
            }
        });

        $this->info('Preparation complete.');

        return self::SUCCESS;
    }

    /**
     * Computes exactly what this run would do, without writing
     * anything - shared by both dry-run reporting and the real
     * transactional write, so the two can never disagree.
     *
     * @return array{
     *     warehouse_exists: bool,
     *     inventory_settings_exists: bool,
     *     tracked_product_count: int,
     *     already_prepared_count: int,
     *     products_to_prepare: int[],
     *     halted: array<int, string>
     * }
     */
    private function buildPlan(int $companyId): array
    {
        $warehouseExists = Warehouse::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('code', 'MAIN')
            ->exists();

        $inventorySettingsExists = InventorySetting::forCompany($companyId) !== null;

        $trackedProducts = Product::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('track_inventory', '1')
            ->where('type', '!=', 'service')
            ->get(['id', 'unit_id', 'company_id']);

        $alreadyPrepared = ProductInventorySetting::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('product_id', $trackedProducts->pluck('id'))
            ->pluck('product_id')
            ->all();

        $toPrepare = [];
        $halted = [];

        foreach ($trackedProducts as $product) {
            if (in_array($product->id, $alreadyPrepared, true)) {
                // Idempotent: already has settings, nothing to do.
                continue;
            }

            if ($product->unit_id === null) {
                $halted[$product->id] = 'missing unit_id';

                continue;
            }

            // Defensive cross-company check - should be structurally
            // impossible given unit_types now carries UNIQUE(company_id, id)
            // and every existing FK, but checked anyway per this phase's
            // "do not assume" standard, never trusted from a past
            // snapshot alone.
            $unitCompanyId = UnitType::withoutGlobalScopes()->where('id', $product->unit_id)->value('company_id');

            if ($unitCompanyId !== $product->company_id) {
                $halted[$product->id] = 'unit belongs to a different company';

                continue;
            }

            if ($product->company_id !== $companyId) {
                $halted[$product->id] = 'product company_id does not match the company this command was invoked for';

                continue;
            }

            $toPrepare[] = $product->id;
        }

        return [
            'warehouse_exists' => $warehouseExists,
            'inventory_settings_exists' => $inventorySettingsExists,
            'tracked_product_count' => $trackedProducts->count(),
            'already_prepared_count' => count($alreadyPrepared),
            'products_to_prepare' => $toPrepare,
            'halted' => $halted,
        ];
    }

    /**
     * Safe aggregate report only - counts and IDs, never product names
     * or other business content, per this whole audit's documentation
     * standard.
     */
    private function reportPlan(int $companyId, array $plan): void
    {
        $this->line("Company: {$companyId}");
        $this->line('MAIN warehouse: ' . ($plan['warehouse_exists'] ? 'already exists' : 'would be created'));
        $this->line('inventory_settings row: ' . ($plan['inventory_settings_exists'] ? 'already exists' : 'would be created (disabled)'));
        $this->line("Tracked products found: {$plan['tracked_product_count']}");
        $this->line("Already prepared: {$plan['already_prepared_count']}");
        $this->line('To prepare now: ' . count($plan['products_to_prepare']) . ' (IDs: ' . implode(', ', $plan['products_to_prepare']) . ')');

        if (!empty($plan['halted'])) {
            $this->warn('Halted (skipped, not aborting the run):');

            foreach ($plan['halted'] as $productId => $reason) {
                $this->warn("  product {$productId}: {$reason}");
            }
        }
    }
}

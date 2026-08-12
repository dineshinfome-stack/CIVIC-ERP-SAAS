<?php

namespace Tests\Feature\Inventory;

use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Product;
use App\Models\ProductInventorySetting;
use App\Models\StockBinPosition;
use App\Models\StockMovement;
use App\Models\StockPosition;
use App\Models\StockPostingGroup;
use App\Models\UnitType;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Services\InventoryPostingService;
use App\Services\InventoryReconciliationService;
use App\Services\WarehouseBinService;
use App\Services\WarehouseService;
use App\Support\Inventory\PostingRequest;
use App\Support\Inventory\TransferRequest;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Phase 1B. Real OS-process concurrency proofs - every scenario here
 * uses genuine multi-process contention (Symfony\Component\Process
 * children, each with its own DB connection, each genuinely committing),
 * matching the exact, already-proven pattern from
 * DocumentNumberServiceConcurrencyTest/WarehouseBinDefaultConcurrencyTest.
 *
 * NOT wrapped in DatabaseTransactions: child processes commit for real.
 * Every fixture belongs to a brand-new Company created directly in this
 * test's own process, so tearDown() only ever cleans up rows scoped to
 * companies this test itself created - never any pre-existing company.
 */
class StockLedgerConcurrencyTest extends TestCase
{
    private array $companyIds = [];

    protected function tearDown(): void
    {
        if ($this->companyIds !== []) {
            // stock_positions/stock_bin_positions.last_movement_id is a
            // RESTRICT FK into stock_movements - both projection tables
            // must be cleared before any movement row, or the FK rejects
            // the movement delete.
            StockBinPosition::withoutGlobalScopes()->whereIn('company_id', $this->companyIds)->delete();
            StockPosition::withoutGlobalScopes()->whereIn('company_id', $this->companyIds)->delete();

            DB::statement('SET @stock_movements_maintenance_mode = 1');
            StockMovement::withoutGlobalScopes()->whereIn('company_id', $this->companyIds)->whereNotNull('reverses_movement_id')->delete();
            StockMovement::withoutGlobalScopes()->whereIn('company_id', $this->companyIds)->delete();
            StockPostingGroup::withoutGlobalScopes()->whereIn('company_id', $this->companyIds)->whereNotNull('reverses_posting_group_id')->delete();
            StockPostingGroup::withoutGlobalScopes()->whereIn('company_id', $this->companyIds)->delete();
            DB::statement('SET @stock_movements_maintenance_mode = 0');

            WarehouseBin::withoutGlobalScopes()->whereIn('company_id', $this->companyIds)->delete();
            Warehouse::withoutGlobalScopes()->whereIn('company_id', $this->companyIds)->delete();
            ProductInventorySetting::withoutGlobalScopes()->whereIn('company_id', $this->companyIds)->delete();
            InventorySetting::withoutGlobalScopes()->whereIn('company_id', $this->companyIds)->delete();
            Product::withoutGlobalScopes()->whereIn('company_id', $this->companyIds)->delete();
            UnitType::withoutGlobalScopes()->whereIn('company_id', $this->companyIds)->delete();
            Company::withoutGlobalScopes()->whereIn('id', $this->companyIds)->delete();
        }

        parent::tearDown();
    }

    /**
     * @return array{company: Company, unit: UnitType, product: Product, settings: InventorySetting, warehouse: Warehouse}
     */
    private function makePostableCompany(): array
    {
        $company = Company::create([
            'company_name' => 'Concurrency Test Co ' . uniqid(),
            'company_email' => 'concurrency-test-' . uniqid() . '@example.com',
            'address' => 'Test address', 'before_days' => 0, 'after_days' => 0,
            'allow_client_signup' => 0, 'admin_client_signup_approval' => 0,
        ]);
        $this->companyIds[] = $company->id;

        $unit = UnitType::create(['unit_type' => 'Nos', 'company_id' => $company->id]);

        $product = new Product();
        $product->forceFill([
            'company_id' => $company->id, 'name' => 'Concurrency Product ' . uniqid(),
            'price' => '10', 'track_inventory' => '1', 'type' => 'product', 'unit_id' => $unit->id,
        ])->save();

        ProductInventorySetting::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'product_id' => $product->id, 'tracking_mode' => 'quantity_only',
            'inventory_unit_id' => $unit->id, 'negative_stock_policy' => 'inherit_company',
        ]);

        $settings = InventorySetting::forCompany($company->id)
            ?? InventorySetting::withoutGlobalScopes()->create(['company_id' => $company->id, 'lifecycle_state' => 'disabled']);
        $settings->lifecycle_state = InventorySetting::STATE_ACTIVE;
        $settings->negative_stock_policy = 'block';
        $settings->save();

        $warehouse = app(WarehouseService::class)->create($company->id, ['code' => 'MAIN', 'name' => 'Main Warehouse']);

        return ['company' => $company, 'unit' => $unit, 'product' => $product, 'settings' => $settings, 'warehouse' => $warehouse];
    }

    /**
     * @return array{results: array<int, array>, errors: string[]}
     */
    private function runChildren(string $scriptName, array $argvSets): array
    {
        $scriptPath = base_path("tests/Support/{$scriptName}");
        $phpBinary = (new PhpExecutableFinder())->find() ?: 'php';

        $processes = [];
        foreach ($argvSets as $args) {
            $process = new Process(array_merge([$phpBinary, $scriptPath], array_map('strval', $args)));
            $process->setEnv(['APP_ENV' => 'testing']);
            $process->setTimeout(30);
            $process->start();
            $processes[] = $process;
        }

        $results = [];
        $errors = [];

        foreach ($processes as $process) {
            $process->wait();

            if (!$process->isSuccessful()) {
                $errors[] = $process->getErrorOutput();

                continue;
            }

            $results[] = json_decode(trim($process->getOutput()), true);
        }

        return ['results' => $results, 'errors' => $errors];
    }

    // -----------------------------------------------------------------
    // Concurrent exact-retry receipts
    // -----------------------------------------------------------------

    public function test_concurrent_identical_receipts_converge_to_one_movement_all_succeed(): void
    {
        $fixture = $this->makePostableCompany();
        $childCount = 5;

        $argvSets = array_fill(0, $childCount, [
            $fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $fixture['unit']->id,
            '10', 'po', 1, 'po_line', 1, '2026-08-01',
        ]);

        $outcome = $this->runChildren('post_receipt_process.php', $argvSets);

        $this->assertSame([], $outcome['errors'], 'Every process must succeed or cleanly report a business outcome: ' . implode(' | ', $outcome['errors']));
        $this->assertCount($childCount, $outcome['results']);

        foreach ($outcome['results'] as $result) {
            $this->assertSame('success', $result['outcome'], 'Every process racing an identical exact retry must return successfully, never an exception.');
        }

        $movementIds = array_unique(array_column($outcome['results'], 'movement_id'));
        $this->assertCount(1, $movementIds, 'All processes must agree on the same single movement id.');

        $this->assertSame(1, StockMovement::withoutGlobalScopes()->where('warehouse_id', $fixture['warehouse']->id)->count());
        $this->assertSame('10.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
    }

    public function test_concurrent_conflicting_receipts_exactly_one_succeeds_the_rest_conflict(): void
    {
        $fixture = $this->makePostableCompany();

        $argvSets = [
            [$fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $fixture['unit']->id, '10', 'po', 1, 'po_line', 1, '2026-08-01'],
            [$fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $fixture['unit']->id, '20', 'po', 1, 'po_line', 1, '2026-08-01'],
            [$fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $fixture['unit']->id, '30', 'po', 1, 'po_line', 1, '2026-08-01'],
        ];

        $outcome = $this->runChildren('post_receipt_process.php', $argvSets);

        $this->assertSame([], $outcome['errors'], implode(' | ', $outcome['errors']));
        $this->assertCount(3, $outcome['results']);

        $successes = array_filter($outcome['results'], fn ($r) => $r['outcome'] === 'success');
        $conflicts = array_filter($outcome['results'], fn ($r) => $r['outcome'] === 'conflict');

        $this->assertCount(1, $successes, 'Exactly one conflicting insert must win.');
        $this->assertCount(2, $conflicts, 'The other two must cleanly report a conflict, never a hang or an uncaught error.');
        $this->assertSame(1, StockMovement::withoutGlobalScopes()->where('warehouse_id', $fixture['warehouse']->id)->count());
    }

    // -----------------------------------------------------------------
    // Absent-position concurrency (first-position race)
    // -----------------------------------------------------------------

    public function test_concurrent_receipts_to_a_brand_new_position_sum_correctly(): void
    {
        $fixture = $this->makePostableCompany();
        $childCount = 6;

        $argvSets = [];
        for ($i = 0; $i < $childCount; $i++) {
            $argvSets[] = [$fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $fixture['unit']->id, '10', 'po', 100 + $i, 'po_line', 1, '2026-08-01'];
        }

        $outcome = $this->runChildren('post_receipt_process.php', $argvSets);

        $this->assertSame([], $outcome['errors'], implode(' | ', $outcome['errors']));
        $this->assertCount($childCount, $outcome['results']);
        foreach ($outcome['results'] as $result) {
            $this->assertSame('success', $result['outcome']);
        }

        $this->assertSame(
            (string) BigDecimal::of(10 * $childCount) . '.0000',
            StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand
        );
        $this->assertSame($childCount, StockMovement::withoutGlobalScopes()->where('warehouse_id', $fixture['warehouse']->id)->count());
    }

    // -----------------------------------------------------------------
    // Concurrent limited-stock issues
    // -----------------------------------------------------------------

    public function test_concurrent_limited_stock_issues_never_go_below_zero_under_block_policy(): void
    {
        $fixture = $this->makePostableCompany();
        app(InventoryPostingService::class)->postReceipt(new PostingRequest(
            $fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, null, $fixture['unit']->id,
            BigDecimal::of('50'), 'po', 1, 'po_line', 1, new \DateTimeImmutable('2026-08-01')
        ));

        // 6 processes each try to issue 10 against a pool of 50 - exactly
        // 5 can succeed (50/10), the 6th must be rejected.
        $argvSets = [];
        for ($i = 0; $i < 6; $i++) {
            $argvSets[] = [$fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $fixture['unit']->id, '10', 'so', 200 + $i, 'so_line', 1, '2026-08-02'];
        }

        $outcome = $this->runChildren('post_issue_process.php', $argvSets);

        $this->assertSame([], $outcome['errors'], implode(' | ', $outcome['errors']));
        $successes = array_filter($outcome['results'], fn ($r) => $r['outcome'] === 'success');
        $rejections = array_filter($outcome['results'], fn ($r) => $r['outcome'] === 'rejected');

        $this->assertCount(5, $successes, 'Exactly enough issues must succeed to exhaust the available quantity.');
        $this->assertCount(1, $rejections, 'The one issue that would take stock negative must be rejected.');
        $this->assertSame('0.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
    }

    public function test_concurrent_limited_stock_issues_all_succeed_under_allow_policy(): void
    {
        $fixture = $this->makePostableCompany();
        $fixture['settings']->negative_stock_policy = 'allow';
        $fixture['settings']->save();

        app(InventoryPostingService::class)->postReceipt(new PostingRequest(
            $fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, null, $fixture['unit']->id,
            BigDecimal::of('50'), 'po', 1, 'po_line', 1, new \DateTimeImmutable('2026-08-01')
        ));

        $argvSets = [];
        for ($i = 0; $i < 6; $i++) {
            $argvSets[] = [$fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $fixture['unit']->id, '10', 'so', 300 + $i, 'so_line', 1, '2026-08-02'];
        }

        $outcome = $this->runChildren('post_issue_process.php', $argvSets);

        $this->assertSame([], $outcome['errors'], implode(' | ', $outcome['errors']));
        $successes = array_filter($outcome['results'], fn ($r) => $r['outcome'] === 'success');
        $this->assertCount(6, $successes, 'Under an allow policy, every issue must succeed regardless of the resulting negative balance.');
        $this->assertSame('-10.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
    }

    public function test_concurrent_limited_stock_issues_against_the_same_bin_never_go_below_zero_under_block_policy(): void
    {
        $fixture = $this->makePostableCompany();
        $bin = app(WarehouseBinService::class)->create($fixture['company']->id, $fixture['warehouse']->id, ['code' => 'B1', 'name' => 'Bin 1']);
        app(WarehouseService::class)->enableBinTracking($fixture['company']->id, $fixture['warehouse']->id);

        app(InventoryPostingService::class)->postReceipt(new PostingRequest(
            $fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $bin->id, $fixture['unit']->id,
            BigDecimal::of('50'), 'po', 1, 'po_line', 1, new \DateTimeImmutable('2026-08-01')
        ));

        // Review-gate correction #1: before the bin-level check existed,
        // this scenario alone (single bin, single warehouse - the
        // warehouse total and the bin total are identical) wouldn't have
        // exposed the bug. It is included here as the concurrency
        // counterpart to the sequential bin-level tests, proving the new
        // lockOrCreateBinPosition() + enforceNegativeStockPolicy() pairing
        // serializes correctly under genuine contention, not just under a
        // single connection.
        $argvSets = [];
        for ($i = 0; $i < 6; $i++) {
            $argvSets[] = [$fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $fixture['unit']->id, '10', 'so', 400 + $i, 'so_line', 1, '2026-08-02', $bin->id];
        }

        $outcome = $this->runChildren('post_issue_process.php', $argvSets);

        $this->assertSame([], $outcome['errors'], implode(' | ', $outcome['errors']));
        $successes = array_filter($outcome['results'], fn ($r) => $r['outcome'] === 'success');
        $rejections = array_filter($outcome['results'], fn ($r) => $r['outcome'] === 'rejected');

        $this->assertCount(5, $successes, 'Exactly enough issues must succeed to exhaust the bin.');
        $this->assertCount(1, $rejections, 'The one issue that would take the bin negative must be rejected.');
        $this->assertSame('0.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
        $this->assertSame('0.0000', StockBinPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $bin->id)->quantity_on_hand);
    }

    // -----------------------------------------------------------------
    // Transfer opposite-direction locking
    // -----------------------------------------------------------------

    public function test_opposite_direction_transfers_never_deadlock_across_many_iterations(): void
    {
        $fixture = $this->makePostableCompany();
        $warehouseB = app(WarehouseService::class)->create($fixture['company']->id, ['code' => 'WHB', 'name' => 'Warehouse B']);

        app(InventoryPostingService::class)->postReceipt(new PostingRequest(
            $fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, null, $fixture['unit']->id,
            BigDecimal::of('1000'), 'po', 1, 'po_line', 1, new \DateTimeImmutable('2026-08-01')
        ));
        app(InventoryPostingService::class)->postReceipt(new PostingRequest(
            $fixture['company']->id, $fixture['product']->id, $warehouseB->id, null, $fixture['unit']->id,
            BigDecimal::of('1000'), 'po', 2, 'po_line', 1, new \DateTimeImmutable('2026-08-01')
        ));

        $iterations = 5;

        for ($i = 0; $i < $iterations; $i++) {
            $argvSets = [
                // A -> B
                [$fixture['company']->id, $fixture['product']->id, $fixture['unit']->id, '5', $fixture['warehouse']->id, $warehouseB->id, 'transfer_doc', 1000 + $i, 'transfer_line', 1, '2026-08-04'],
                // B -> A (opposite direction, same instant)
                [$fixture['company']->id, $fixture['product']->id, $fixture['unit']->id, '5', $warehouseB->id, $fixture['warehouse']->id, 'transfer_doc', 2000 + $i, 'transfer_line', 1, '2026-08-04'],
            ];

            $outcome = $this->runChildren('post_transfer_process.php', $argvSets);

            $this->assertSame([], $outcome['errors'], "Iteration {$i}: no deadlock-classified failure may escape uncaught: " . implode(' | ', $outcome['errors']));
            foreach ($outcome['results'] as $result) {
                $this->assertSame('success', $result['outcome'], "Iteration {$i}: both opposite-direction transfers must succeed.");
            }
        }

        // Net effect after equal opposite transfers each iteration: both positions unchanged from their starting 1000.
        $this->assertSame('1000.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
        $this->assertSame('1000.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $warehouseB->id)->quantity_on_hand);
    }

    // -----------------------------------------------------------------
    // Concurrent reversal attempts
    // -----------------------------------------------------------------

    public function test_concurrent_reversal_of_the_same_movement_converges_to_one_reversal(): void
    {
        $fixture = $this->makePostableCompany();
        $movement = app(InventoryPostingService::class)->postReceipt(new PostingRequest(
            $fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, null, $fixture['unit']->id,
            BigDecimal::of('10'), 'po', 1, 'po_line', 1, new \DateTimeImmutable('2026-08-01')
        ));

        $argvSets = array_fill(0, 4, [$fixture['company']->id, $movement->id, 'concurrent undo']);

        $outcome = $this->runChildren('reverse_movement_process.php', $argvSets);

        $this->assertSame([], $outcome['errors'], implode(' | ', $outcome['errors']));
        foreach ($outcome['results'] as $result) {
            $this->assertSame('success', $result['outcome'], 'Every process racing to reverse the same movement must return successfully.');
        }

        $reversalIds = array_unique(array_column($outcome['results'], 'reversal_id'));
        $this->assertCount(1, $reversalIds, 'Exactly one reversal must be created.');
        $this->assertSame(1, StockMovement::withoutGlobalScopes()->where('reverses_movement_id', $movement->id)->count());
    }

    public function test_concurrent_reversal_of_the_same_transfer_group_converges_to_one_reversal_group(): void
    {
        $fixture = $this->makePostableCompany();
        $warehouseB = app(WarehouseService::class)->create($fixture['company']->id, ['code' => 'WHB', 'name' => 'Warehouse B']);
        app(InventoryPostingService::class)->postReceipt(new PostingRequest(
            $fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, null, $fixture['unit']->id,
            BigDecimal::of('50'), 'po', 1, 'po_line', 1, new \DateTimeImmutable('2026-08-01')
        ));
        $original = app(InventoryPostingService::class)->postTransfer(new TransferRequest(
            $fixture['company']->id, $fixture['product']->id, $fixture['unit']->id, BigDecimal::of('20'),
            $fixture['warehouse']->id, null, $warehouseB->id, null, 'transfer_doc', 1, 'transfer_line', 1, new \DateTimeImmutable('2026-08-04')
        ));

        $argvSets = array_fill(0, 4, [$fixture['company']->id, $original->group->id, 'concurrent undo transfer']);

        $outcome = $this->runChildren('reverse_transfer_group_process.php', $argvSets);

        $this->assertSame([], $outcome['errors'], implode(' | ', $outcome['errors']));
        foreach ($outcome['results'] as $result) {
            $this->assertSame('success', $result['outcome']);
        }

        $reversalGroupIds = array_unique(array_column($outcome['results'], 'reversal_group_id'));
        $this->assertCount(1, $reversalGroupIds, 'Exactly one reversal group must be created.');
        $this->assertSame('50.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
        $this->assertSame('0.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $warehouseB->id)->quantity_on_hand);
    }

    // -----------------------------------------------------------------
    // Bin-tracking authority concurrency
    // -----------------------------------------------------------------

    public function test_enabling_bin_tracking_concurrently_with_no_active_bins_never_succeeds(): void
    {
        $fixture = $this->makePostableCompany();

        $argvSets = array_fill(0, 3, [$fixture['company']->id, $fixture['warehouse']->id, 'enable']);
        $outcome = $this->runChildren('toggle_bin_tracking_process.php', $argvSets);

        $this->assertSame([], $outcome['errors'], implode(' | ', $outcome['errors']));
        foreach ($outcome['results'] as $result) {
            $this->assertSame('rejected', $result['outcome'], 'Enabling with zero active bins must never succeed, even under concurrent contention.');
        }
        $this->assertFalse((bool) $fixture['warehouse']->fresh()->bin_tracking_enabled);
    }

    public function test_posting_and_disabling_bin_tracking_serialize_through_the_warehouse_lock(): void
    {
        $fixture = $this->makePostableCompany();
        $bin = app(WarehouseBinService::class)->create($fixture['company']->id, $fixture['warehouse']->id, ['code' => 'B1', 'name' => 'Bin 1']);
        app(WarehouseService::class)->enableBinTracking($fixture['company']->id, $fixture['warehouse']->id);

        // Process A posts a bin-attributed receipt (creating the first
        // stock_bin_positions row, which is exactly what makes a
        // subsequent disable rejected); process B concurrently tries to
        // disable bin tracking. Whichever acquires the warehouse row's
        // lock first determines the outcome deterministically - the
        // proof here is that both complete cleanly (no deadlock, no
        // corruption), and the final state is internally consistent
        // (either bin tracking is still enabled because history now
        // exists, or it was disabled before any history was created).
        $receiptArgs = [$fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $fixture['unit']->id, '5', 'po', 1, 'po_line', 1, '2026-08-01', $bin->id];
        $toggleArgs = [$fixture['company']->id, $fixture['warehouse']->id, 'disable'];

        $scriptPath1 = base_path('tests/Support/post_receipt_process.php');
        $scriptPath2 = base_path('tests/Support/toggle_bin_tracking_process.php');
        $phpBinary = (new PhpExecutableFinder())->find() ?: 'php';

        $p1 = new Process(array_merge([$phpBinary, $scriptPath1], array_map('strval', $receiptArgs)));
        $p2 = new Process(array_merge([$phpBinary, $scriptPath2], array_map('strval', $toggleArgs)));
        $p1->setEnv(['APP_ENV' => 'testing']);
        $p2->setEnv(['APP_ENV' => 'testing']);
        $p1->setTimeout(30);
        $p2->setTimeout(30);
        $p1->start();
        $p2->start();
        $p1->wait();
        $p2->wait();

        $this->assertTrue($p1->isSuccessful(), $p1->getErrorOutput());
        $this->assertTrue($p2->isSuccessful(), $p2->getErrorOutput());

        $warehouse = $fixture['warehouse']->fresh();
        $hasHistory = StockBinPosition::withoutGlobalScopes()->where('warehouse_id', $fixture['warehouse']->id)->exists();

        // Internal consistency: bin tracking can never be disabled while
        // bin-position history exists - whichever order the lock was
        // granted in, this invariant must hold afterward.
        if ($hasHistory) {
            $this->assertTrue((bool) $warehouse->bin_tracking_enabled, 'If bin-position history exists, bin tracking must still be enabled - disable must have been rejected.');
        }
    }

    // -----------------------------------------------------------------
    // Posting versus repair concurrency
    // -----------------------------------------------------------------

    public function test_posting_and_repair_against_the_same_identity_serialize_and_both_effects_land(): void
    {
        $fixture = $this->makePostableCompany();
        app(InventoryPostingService::class)->postReceipt(new PostingRequest(
            $fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, null, $fixture['unit']->id,
            BigDecimal::of('10'), 'po', 1, 'po_line', 1, new \DateTimeImmutable('2026-08-01')
        ));

        $receiptArgs = [$fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $fixture['unit']->id, '5', 'po', 2, 'po_line', 1, '2026-08-02'];
        $repairArgs = [$fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id];

        $scriptPath1 = base_path('tests/Support/post_receipt_process.php');
        $scriptPath2 = base_path('tests/Support/reconcile_repair_process.php');
        $phpBinary = (new PhpExecutableFinder())->find() ?: 'php';

        $p1 = new Process(array_merge([$phpBinary, $scriptPath1], array_map('strval', $receiptArgs)));
        $p2 = new Process(array_merge([$phpBinary, $scriptPath2], array_map('strval', $repairArgs)));
        $p1->setEnv(['APP_ENV' => 'testing']);
        $p2->setEnv(['APP_ENV' => 'testing']);
        $p1->setTimeout(30);
        $p2->setTimeout(30);
        $p1->start();
        $p2->start();
        $p1->wait();
        $p2->wait();

        $this->assertTrue($p1->isSuccessful(), $p1->getErrorOutput());
        $this->assertTrue($p2->isSuccessful(), $p2->getErrorOutput());

        // Regardless of which acquired the lock first, the final
        // position must reflect BOTH the original receipt and the new
        // one (10 + 5 = 15) - repair must never overwrite a concurrent
        // posting's effect with a stale pre-computed value.
        $this->assertSame('15.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
    }

    public function test_repair_does_not_serialize_unrelated_identities(): void
    {
        $fixtureA = $this->makePostableCompany();
        $fixtureB = $this->makePostableCompany();

        app(InventoryPostingService::class)->postReceipt(new PostingRequest(
            $fixtureA['company']->id, $fixtureA['product']->id, $fixtureA['warehouse']->id, null, $fixtureA['unit']->id,
            BigDecimal::of('10'), 'po', 1, 'po_line', 1, new \DateTimeImmutable('2026-08-01')
        ));
        app(InventoryPostingService::class)->postReceipt(new PostingRequest(
            $fixtureB['company']->id, $fixtureB['product']->id, $fixtureB['warehouse']->id, null, $fixtureB['unit']->id,
            BigDecimal::of('20'), 'po', 1, 'po_line', 1, new \DateTimeImmutable('2026-08-01')
        ));

        $repairArgsA = [$fixtureA['company']->id, $fixtureA['product']->id, $fixtureA['warehouse']->id];
        $repairArgsB = [$fixtureB['company']->id, $fixtureB['product']->id, $fixtureB['warehouse']->id];

        $outcome = $this->runChildren('reconcile_repair_process.php', [$repairArgsA, $repairArgsB]);

        $this->assertSame([], $outcome['errors'], implode(' | ', $outcome['errors']));
        $this->assertCount(2, $outcome['results']);
        foreach ($outcome['results'] as $result) {
            $this->assertSame('success', $result['outcome']);
        }
    }
}

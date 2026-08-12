<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Services\WarehouseService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Phase 1A Task 10 (docs/erp/phase-1/proposed-architecture.md §5b).
 * Real multi-process proof that "at most one default receiving bin per
 * warehouse" holds under genuine OS-level contention, not just when
 * called sequentially in a single PHP process.
 *
 * tests/Support/set_default_bin_process.php calls the real
 * WarehouseBinService::setDefaultReceiving() - the same method the
 * controller uses. Several sibling processes each try to make a
 * DIFFERENT bin in the same warehouse the default at the same time.
 *
 * NOT wrapped in DatabaseTransactions: each child process opens its own
 * connection and commits independently. Cleans up its own rows in
 * tearDown().
 */
class WarehouseBinDefaultConcurrencyTest extends TestCase
{
    private const CHILD_COUNT = 6;

    private ?int $warehouseId = null;
    private array $binIds = [];

    protected function tearDown(): void
    {
        if ($this->warehouseId !== null) {
            WarehouseBin::withoutGlobalScopes()->where('warehouse_id', $this->warehouseId)->delete();
            Warehouse::withoutGlobalScopes()->where('id', $this->warehouseId)->delete();
        }

        parent::tearDown();
    }

    private function runChildProcesses(int $companyId, array $binIds): array
    {
        $scriptPath = base_path('tests/Support/set_default_bin_process.php');
        $phpBinary = (new PhpExecutableFinder())->find() ?: 'php';

        $processes = [];
        foreach ($binIds as $binId) {
            $process = new Process([$phpBinary, $scriptPath, (string) $companyId, (string) $binId]);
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

    public function test_concurrent_default_receiving_bin_changes_converge_to_exactly_one_default(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $companyId = $admin->company_id;

        Artisan::call('inventory:prepare-company', ['company' => $companyId]);

        $warehouseService = app(WarehouseService::class);
        $warehouse = $warehouseService->create($companyId, [
            'code' => 'WH-CONCURRENCY-' . uniqid(),
            'name' => 'Concurrency Test Warehouse',
        ]);
        $this->warehouseId = $warehouse->id;

        for ($i = 0; $i < self::CHILD_COUNT; $i++) {
            $bin = new WarehouseBin();
            $bin->company_id = $companyId;
            $bin->warehouse_id = $warehouse->id;
            $bin->code = 'BIN-' . $i;
            $bin->name = 'Bin ' . $i;
            $bin->status = 'active';
            $bin->save();

            $this->binIds[] = $bin->id;
        }

        $outcome = $this->runChildProcesses($companyId, $this->binIds);

        $this->assertSame(
            [],
            $outcome['errors'],
            'Every process racing to become the default receiving bin must either succeed or fail with a clean, caught InventoryValidationException - never an uncaught SQL error: ' . implode(' | ', $outcome['errors'])
        );
        $this->assertCount(self::CHILD_COUNT, $outcome['results'], 'Every child process must complete and report a result.');

        $defaultReceivingBins = WarehouseBin::withoutGlobalScopes()
            ->where('warehouse_id', $warehouse->id)
            ->where('is_default_receiving', true)
            ->get();

        $this->assertCount(
            1,
            $defaultReceivingBins,
            'Exactly one bin must be flagged as the default receiving bin after concurrent contention - found: ' . $defaultReceivingBins->pluck('id')->implode(',')
        );

        // Cross-check at the raw SQL level too - proves the generated
        // column / unique index itself, not just the Eloquent read, agrees.
        $rawCount = DB::table('warehouse_bins')
            ->where('warehouse_id', $warehouse->id)
            ->whereNotNull('default_receiving_key')
            ->count();
        $this->assertSame(1, $rawCount, 'default_receiving_key must be non-null for exactly one row at the raw SQL level.');
    }
}

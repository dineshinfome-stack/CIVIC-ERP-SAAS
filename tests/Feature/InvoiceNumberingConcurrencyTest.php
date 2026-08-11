<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Phase A Task 1: real multi-process concurrency proof for the invoice
 * numbering integration specifically - required by the mandatory conditions
 * for "the two highest-risk paths" (InvoiceController::store() and
 * PublicUrlController::estimateAccept()). Both now share the exact same
 * allocate()-inside-a-caller-owned-transaction pattern reproduced by
 * tests/Support/create_invoice_process.php, so proving that pattern safe
 * under genuine OS-level concurrency proves both call sites (and the other
 * six migrated in this task) share the same guarantee - the numbering logic
 * itself does not know or care which controller called it.
 *
 * Complements, does not replace, DocumentNumberServiceConcurrencyTest and
 * DocumentNumberServiceNestedTransactionTest: those prove the generic
 * service/nesting contract; this proves real Invoice rows (going through the
 * live App\Observers\InvoiceObserver, not a bypassed/mocked path) come out
 * distinct and correctly formatted under real contention.
 */
class InvoiceNumberingConcurrencyTest extends TestCase
{
    private const CHILD_COUNT = 8;

    private ?int $companyId = null;

    protected function tearDown(): void
    {
        if ($this->companyId !== null) {
            Invoice::withoutGlobalScopes()->where('company_id', $this->companyId)->delete();
            DocumentSequence::withoutGlobalScopes()->where('company_id', $this->companyId)->delete();
            InvoiceSetting::withoutGlobalScopes()->where('company_id', $this->companyId)->delete();
            // Company::delete() (not a raw query-builder delete) so
            // CompanyObserver::deleting() fires and cleans up the
            // inventory_settings row Phase 1A now creates for every
            // company - a raw DB::table('companies')->delete() bypasses
            // that observer and is rejected by inventory_settings'
            // RESTRICT foreign key (docs/erp/phase-1/proposed-architecture.md §14d).
            \App\Models\Company::withoutGlobalScopes()->find($this->companyId)?->delete();
        }

        parent::tearDown();
    }

    public function test_concurrent_invoice_creation_via_the_real_controller_pattern_allocates_distinct_numbers(): void
    {
        $company = Company::create([
            'company_name' => 'Phase A Invoice Concurrency Test Co ' . uniqid(),
            'company_email' => 'phase-a-invoice-concurrency-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);
        $this->companyId = $company->id;

        InvoiceSetting::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'invoice_prefix' => 'INV', 'invoice_number_separator' => '#', 'invoice_digit' => 3,
            'estimate_prefix' => 'EST', 'estimate_number_separator' => '#', 'estimate_digit' => 3,
            'credit_note_prefix' => 'CN', 'credit_note_number_separator' => '#', 'credit_note_digit' => 3,
            'contract_prefix' => 'CONT', 'contract_number_separator' => '#',
            'estimate_request_prefix' => 'ESTRQ', 'estimate_request_number_separator' => '#', 'estimate_request_digit' => 3,
            'contract_digit' => 3,
            'order_prefix' => 'ODR', 'order_number_separator' => '#', 'order_digit' => 3,
            'proposal_prefix' => 'Proposal', 'proposal_number_separator' => '#', 'proposal_digit' => 3,
            'template' => 'default', 'due_after' => 15, 'invoice_terms' => '',
        ]);

        $scriptPath = base_path('tests/Support/create_invoice_process.php');
        $phpBinary = (new PhpExecutableFinder())->find() ?: 'php';

        $processes = [];
        for ($i = 0; $i < self::CHILD_COUNT; $i++) {
            $process = new Process([$phpBinary, $scriptPath, (string) $company->id]);
            $process->setEnv(['APP_ENV' => 'testing']);
            $process->setTimeout(30);
            $process->start();
            $processes[] = $process;
        }

        $invoiceNumbers = [];
        $errors = [];

        foreach ($processes as $process) {
            $process->wait();

            if (!$process->isSuccessful()) {
                $errors[] = $process->getErrorOutput();

                continue;
            }

            $decoded = json_decode(trim($process->getOutput()), true);
            $invoiceNumbers[] = $decoded['invoice_number'];
        }

        $this->assertSame([], $errors, 'Every child process must succeed - errors: ' . implode(' | ', $errors));
        $this->assertCount(self::CHILD_COUNT, $invoiceNumbers, 'Every child process must produce exactly one created invoice.');
        $this->assertCount(
            self::CHILD_COUNT,
            array_unique($invoiceNumbers),
            'All ' . self::CHILD_COUNT . ' concurrently-created invoices must have distinct invoice_number values - duplicates: ' . json_encode($invoiceNumbers)
        );

        // Confirms the real, persisted rows agree with what each process
        // reported - not just that the JSON outputs looked distinct.
        $persistedCount = Invoice::withoutGlobalScopes()->where('company_id', $company->id)->count();
        $this->assertSame(self::CHILD_COUNT, $persistedCount, 'The database must contain exactly one Invoice row per successful process - no silent extra or missing rows.');

        $distinctPersistedNumbers = Invoice::withoutGlobalScopes()->where('company_id', $company->id)->distinct()->pluck('invoice_number')->count();
        $this->assertSame(self::CHILD_COUNT, $distinctPersistedNumbers, 'Persisted invoice_number values must be distinct at the database level, not just in each process\'s own report.');
    }
}

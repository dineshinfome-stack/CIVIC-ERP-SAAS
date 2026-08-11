<?php

/**
 * Standalone entry point for Phase A.1's estimate-numbering concurrency tests
 * (tests/Feature/EstimateNumberingConcurrencyTest.php).
 *
 * Reproduces the exact automatic-allocation pattern both real numbering call
 * sites now use (EstimateController::store()'s 'automatic' branch, and the
 * REST API's Modules\RestAPI\Http\Controllers\EstimateController::storing()):
 * a caller-owned DB::transaction($closure, DocumentNumberService::
 * RECOMMENDED_RETRY_ATTEMPTS) that allocates via DocumentNumberService::
 * allocate() and saves a real Estimate row inside it - not just allocate()
 * called in isolation (that generic, document-type-agnostic proof already
 * exists in DocumentNumberServiceConcurrencyTest/
 * DocumentNumberServiceNestedTransactionTest). Both the web and API call
 * sites reduce to this identical core (allocate -> assign estimate_number/
 * original_estimate_number directly -> save, inside one retryable
 * transaction) - the difference between them is HTTP-layer plumbing around
 * this shared core, which itself contains no numbering logic of its own -
 * so one script legitimately proves both, matching the precedent already
 * established by create_invoice_process.php (shared by InvoiceController::
 * store() and PublicUrlController::estimateAccept() in Phase A).
 *
 * Usage: php create_estimate_process.php <companyId>
 * Requires APP_ENV=testing.
 */

require __DIR__ . '/../../vendor/autoload.php';

$appEnv = getenv('APP_ENV');

if ($appEnv !== 'testing') {
    fwrite(STDERR, "Refusing to run: APP_ENV must be 'testing' (was: " . var_export($appEnv, true) . ").\n");
    exit(1);
}

$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$companyId = (int) ($argv[1] ?? 0);

if ($companyId < 1) {
    fwrite(STDERR, "Usage: create_estimate_process.php <companyId>\n");
    exit(1);
}

try {
    App\Support\Testing\DatabaseSafetyGuard::ensureSafeToDestroy();
    $__envSummary = App\Support\Testing\DatabaseSafetyGuard::resolvedEnvironmentSummary();
    fwrite(STDERR, sprintf(
        "[env-check] app_env=%s connection=%s database=%s host=%s\n",
        $__envSummary['app_env'],
        $__envSummary['connection'],
        $__envSummary['database'],
        $__envSummary['host']
    ));
} catch (\App\Support\Testing\UnsafeTestDatabaseException $e) {
    fwrite(STDERR, "Refusing to run: {$e->getMessage()}\n");
    exit(1);
}

try {
    $estimate = \Illuminate\Support\Facades\DB::transaction(function () use ($companyId, $app) {
        // Matches database/seeders/EstimateSeeder.php's own established
        // query shape for finding a company's client user, rather than
        // assuming a specific Eloquent relationship shape.
        $client = \Illuminate\Support\Facades\DB::table('users')
            ->join('role_user', 'role_user.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->join('client_details', 'users.id', '=', 'client_details.user_id')
            ->select('users.id')
            ->where('roles.name', 'client')
            ->where('users.company_id', $companyId)
            ->first();

        $estimate = new App\Models\Estimate();
        $estimate->company_id = $companyId;
        $estimate->client_id = $client->id;
        $estimate->valid_till = now()->addDays(30)->toDateString();
        $estimate->sub_total = 10;
        $estimate->total = 10;
        $estimate->discount = 0;
        $estimate->discount_type = 'fixed';
        $estimate->status = 'waiting';
        $estimate->calculate_tax = 'after_discount';

        $allocation = $app->make(App\Services\DocumentNumberService::class)->allocate(
            $companyId,
            App\Services\DocumentNumberService::TYPE_ESTIMATE
        );
        $estimate->estimate_number = $allocation->formatted;
        $estimate->original_estimate_number = (string) $allocation->number;
        $estimate->save();

        return $estimate;
    }, App\Services\DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS);

    echo json_encode([
        'id' => $estimate->id,
        'estimate_number' => $estimate->estimate_number,
        'original_estimate_number' => $estimate->original_estimate_number,
    ]) . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}

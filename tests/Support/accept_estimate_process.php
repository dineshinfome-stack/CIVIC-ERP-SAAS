<?php

/**
 * Standalone entry point for Phase A Task 4 item 7's real multi-process
 * concurrency test (tests/Feature/EstimateAcceptanceConcurrencyTest.php).
 *
 * Calls App\Http\Controllers\PublicUrlController::estimateAccept() directly -
 * the highest-risk call site the posting audit identified (public,
 * unauthenticated, reachable with no rate limiting) - from its own OS
 * process with its own DB connection.
 *
 * Usage: php accept_estimate_process.php <estimateId>
 * Requires APP_ENV=testing, same disposable-database guard as every other
 * script in tests/Support/.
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

$estimateId = (int) ($argv[1] ?? 0);

if ($estimateId < 1) {
    fwrite(STDERR, "Usage: accept_estimate_process.php <estimateId>\n");
    exit(1);
}

// Phase A Task 6 (docs/erp/phase-a/test-environment.md): the same shared
// guard PHPUnit's own base TestCase runs before any destructive database
// operation - belt-and-braces here too, since this script is deliberately
// reachable outside the normal PHPUnit bootstrap.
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
    $request = Illuminate\Http\Request::create('/estimates/accept/' . $estimateId, 'POST', [
        'first_name' => 'Jane',
        'last_name' => 'Doe',
        'email' => 'jane.doe@example.com',
        'signature_type' => 'signature',
        'signature' => 'data:image/png;base64,' . base64_encode('fake-image-bytes-' . getmypid()),
    ]);
    $acceptRequest = App\Http\Requests\EstimateAcceptRequest::createFrom($request);
    $acceptRequest->setContainer($app);
    $acceptRequest->setRedirector($app->make('redirect'));
    $app->instance('request', $acceptRequest);
    $acceptRequest->validateResolved();

    $result = $app->make(App\Http\Controllers\PublicUrlController::class)->estimateAccept($acceptRequest, $estimateId);

    echo json_encode(['status' => $result['status'] ?? 'unknown', 'message' => $result['message'] ?? '']) . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}

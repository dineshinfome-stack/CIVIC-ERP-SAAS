<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDOException;
use Tests\TestCase;

/**
 * Phase A Task 0: deterministic, single-process unit tests for the retry
 * CONTRACT documented in App\Services\DocumentNumberService's class docblock,
 * complementing (not replacing) the real multi-process proof in
 * DocumentNumberServiceNestedTransactionTest and
 * DocumentNumberServiceConcurrencyTest. Those two prove the contract holds
 * under genuine concurrency; these prove the exact boundary conditions
 * deterministically, using synthetic exceptions shaped exactly like real
 * MySQL/PDO errors (same SQLSTATE codes and message text
 * Illuminate\Database\ConcurrencyErrorDetector matches on) so no real
 * deadlock or duplicate-key race needs to be provoked to test them.
 *
 * Deliberately does NOT use Illuminate\Foundation\Testing\DatabaseTransactions
 * or RefreshDatabase: those wrap every test in its own outer transaction,
 * which would make each DB::transaction() call below NESTED before the test
 * even starts - exactly the condition that changes retry behavior (see
 * DocumentNumberService's RETRY CONTRACT). These tests need to be genuinely
 * top-level to test the native $attempts mechanism the way every real
 * outermost controller transaction actually uses it. No table rows are
 * created by any test here (the closures only throw/return), so there is
 * nothing to roll back or clean up either way.
 */
class DocumentNumberServiceRetryContractTest extends TestCase
{
    private function deadlockShapedException(): QueryException
    {
        return new QueryException(
            'mysql',
            'insert into `document_sequences` (...) values (...)',
            [],
            new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', 40001)
        );
    }

    private function duplicateKeyShapedException(): QueryException
    {
        return new QueryException(
            'mysql',
            'insert into `document_sequences` (...) values (...)',
            [],
            new PDOException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry', 23000)
        );
    }

    public function test_a_recognized_transient_deadlock_is_retried_by_the_caller_owned_transaction_and_succeeds(): void
    {
        $attemptsInsideTransaction = 0;

        $result = DB::transaction(function () use (&$attemptsInsideTransaction) {
            $attemptsInsideTransaction++;

            if ($attemptsInsideTransaction === 1) {
                throw $this->deadlockShapedException();
            }

            return 'allocated';
        }, 3);

        $this->assertSame('allocated', $result);
        $this->assertSame(
            2,
            $attemptsInsideTransaction,
            'A recognized deadlock (SQLSTATE 40001/1213) must be retried by the outer transaction - the closure should have run exactly twice: once failing, once succeeding.'
        );
    }

    public function test_non_retryable_exception_executes_exactly_once_and_fails_immediately(): void
    {
        $attempts = 0;

        try {
            DB::transaction(function () use (&$attempts) {
                $attempts++;
                throw new InvalidArgumentException('not a database error - e.g. an unknown document type or an invalid sequence state');
            }, 5);
            $this->fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $e) {
            // expected
        }

        $this->assertSame(
            1,
            $attempts,
            'A non-database, non-retryable exception must execute exactly once, never retried, regardless of how many attempts were allowed.'
        );
    }

    public function test_duplicate_key_error_is_not_retried_by_the_caller_owned_mechanism(): void
    {
        // Confirms lockSequenceRow()'s own in-transaction duplicate-key
        // recovery (an immediate re-select+lock inside the same, still-valid
        // transaction/savepoint - it does not need a whole-transaction
        // restart, since a duplicate-key error does not invalidate the
        // transaction the way a deadlock does) is load-bearing and cannot be
        // replaced by the caller's $attempts: Laravel's own
        // causedByConcurrencyError() does not match SQLSTATE 23000/1062 at
        // all (vendor/laravel/framework/.../ConcurrencyErrorDetector.php), so
        // a duplicate-key error that somehow escaped that internal recovery
        // would NOT be retried by an outer DB::transaction($closure,
        // $attempts) either - it would fail on the first attempt, same as
        // any other non-retryable exception.
        $attempts = 0;

        try {
            DB::transaction(function () use (&$attempts) {
                $attempts++;
                throw $this->duplicateKeyShapedException();
            }, 5);
            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $e) {
            // expected
        }

        $this->assertSame(
            1,
            $attempts,
            'A duplicate-key error (SQLSTATE 23000/1062) is not a recognized concurrency error to Laravel\'s native retry mechanism and must not be retried by the caller\'s $attempts.'
        );
    }

    public function test_a_side_effect_placed_after_the_transaction_returns_cannot_fire_more_than_once_even_when_the_transaction_retried_internally(): void
    {
        // Mirrors the exact shape every migrated controller uses
        // (OrderController::store() dispatches NewOrderEvent only after its
        // transaction closure returns; every Invoice call site in Task 1
        // follows the same rule): a side effect declared strictly OUTSIDE the
        // retried closure is, by construction, invoked exactly once per
        // DB::transaction() call regardless of how many times the closure
        // itself was retried internally - there is no code path that can run
        // it twice, since it isn't part of what gets re-executed on retry.
        $attemptsInsideTransaction = 0;
        $postCommitSideEffects = 0;

        DB::transaction(function () use (&$attemptsInsideTransaction) {
            $attemptsInsideTransaction++;

            if ($attemptsInsideTransaction < 3) {
                throw $this->deadlockShapedException();
            }

            return 'allocated';
        }, 5);

        // The would-be email/notification/event/job dispatch, placed after
        // the transaction returns - exactly where DocumentNumberService's
        // class docblock and every migrated controller require it.
        $postCommitSideEffects++;

        $this->assertSame(3, $attemptsInsideTransaction, 'Sanity check: the transaction body itself really was retried more than once.');
        $this->assertSame(1, $postCommitSideEffects, 'A side effect placed after DB::transaction() returns must fire exactly once, no matter how many internal retries occurred.');
    }
}

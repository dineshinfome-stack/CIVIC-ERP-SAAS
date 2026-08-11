<?php

namespace Modules\RestAPI\Http\Controllers;

use App\Events\NewEstimateEvent;
use App\Services\DocumentNumberService;
use Froiden\RestAPI\ApiResponse;
use Froiden\RestAPI\Exceptions\ValidationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\RestAPI\Entities\Estimate;
use Modules\RestAPI\Http\Requests\Estimate\CreateRequest;
use Modules\RestAPI\Http\Requests\Estimate\DeleteRequest;
use Modules\RestAPI\Http\Requests\Estimate\IndexRequest;
use Modules\RestAPI\Http\Requests\Estimate\ShowRequest;
use Modules\RestAPI\Http\Requests\Estimate\UpdateRequest;

class EstimateController extends ApiBaseController
{
    protected $model = Estimate::class;

    protected $indexRequest = IndexRequest::class;

    protected $storeRequest = CreateRequest::class;

    protected $updateRequest = UpdateRequest::class;

    protected $showRequest = ShowRequest::class;

    protected $deleteRequest = DeleteRequest::class;

    public function modifyIndex($query)
    {
        return $query->visibility();
    }

    /**
     * Phase A.1 (docs/erp/phase-a1/estimate-numbering-audit.md): completes
     * the estimate-numbering safety work for the REST API creation path,
     * brought into scope by explicit review-gate decision (see
     * docs/erp/phase-a1/final-report.md).
     *
     * Overrides the generic Froiden\RestAPI\ApiController::store() (which
     * manually calls \DB::beginTransaction()/\DB::commit() with no retry
     * parameter at all) with a faithful reimplementation using Laravel's own
     * DB::transaction($closure, $attempts) - identical validate() -> fill()
     * -> storing() hook -> save() -> getMetaData() sequence, identical
     * stored() hook and ApiResponse::make(...) response shape (same message,
     * same ["id" => ...] payload, same meta) - but now with real deadlock
     * retry parity with the web create path, since DocumentNumberService::
     * allocate() is called from inside this same transaction (via the
     * storing() hook below) and needs an outer retry boundary that can
     * re-run the whole attempt, per DocumentNumberService's own RETRY
     * CONTRACT. This is "atomic where the actual architecture permits" -
     * the vendor package's hook points (storing()/stored()) are exactly
     * where this kind of customization is meant to happen; nothing about
     * the package's own public contract changes.
     */
    public function store()
    {
        try {
            [$object, $meta] = DB::transaction(function () {
                $this->validate();

                $object = new $this->model();
                $object->fill(request()->all());

                if (method_exists($this, 'storing')) {
                    $object = call_user_func([$this, 'storing'], $object);
                }

                $object->save();

                return [$object, $this->getMetaData(true)];
            }, DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS);
        } catch (QueryException $e) {
            // Laravel's own transaction() retry never retries a plain
            // duplicate-key violation (only deadlocks - see
            // DocumentNumberService's class docblock), so reaching here means
            // a genuinely concurrent request won a real race against
            // storing()'s own pre-check below - a final conflict, not a
            // transient one. Converted to the same controlled,
            // validation-style response as the ordinary (non-racing)
            // duplicate case, never an uncaught 500.
            if ($this->isDuplicateEstimateNumber($e)) {
                throw new ValidationException(['estimate_number' => ['The estimate number has already been taken.']]);
            }

            throw $e;
        }

        if (method_exists($this, 'stored')) {
            call_user_func([$this, 'stored'], $object);
        }

        return ApiResponse::make('Resource created successfully', ['id' => $object->id], $meta);
    }

    /**
     * Runs inside store()'s transaction, after fill() and before save() -
     * exactly the point CreateRequest's own validation has already passed
     * (client_id/valid_till/sub_total/total/currency_id), but before
     * anything is persisted.
     *
     * estimate_number omitted (empty after fill(), since CreateRequest has
     * no rule for it at all - confirmed by reading that class) -> automatic:
     * allocate a fresh, company-scoped number via DocumentNumberService,
     * exactly the same mechanism the web create path uses. This is a
     * backward-compatible completion of previously-missing behavior, not a
     * breaking contract change - a request that used to succeed with
     * estimate_number omitted (producing a numberless estimate) still
     * succeeds, now with a real number instead of null. estimate_number
     * supplied -> manual: left exactly as the caller submitted it;
     * EstimateObserver::creating() derives original_estimate_number from it
     * deterministically (see EstimateObserver's own docblock).
     *
     * Company identity comes from the authenticated API user's own record
     * (api_user()->company_id), never from any submitted company_id -
     * CreateRequest::rules() has no company_id rule, so one cannot be
     * mass-assigned in via fill() either. api_user() resolves via
     * auth()->user() (Modules/RestAPI/start.php's parseUser()), the same
     * underlying Laravel auth resolution company()/user() rely on elsewhere
     * in this codebase - confirmed reliable for a real authenticated API
     * request by inspection during Phase A.1's audit, not assumed. If it
     * were ever unreliable, the guard below fails the request loudly
     * (a clear, reported condition) rather than silently mis-attributing
     * the estimate to the wrong company or leaving company_id null.
     */
    public function storing($object)
    {
        $user = api_user();
        $companyId = $user?->company_id;

        if (!$companyId) {
            throw new ValidationException(['company_id' => ['Could not determine the authenticated company for this request.']]);
        }

        $object->company_id = $companyId;

        if (empty($object->estimate_number)) {
            $allocation = app(DocumentNumberService::class)->allocate($companyId, DocumentNumberService::TYPE_ESTIMATE);
            $object->estimate_number = $allocation->formatted;
            // Set directly from the known numeric allocation - the observer
            // must NOT re-derive this by re-parsing the formatted display
            // string (see EstimateObserver::creating()).
            $object->original_estimate_number = (string) $allocation->number;
        } else {
            // Manual override. CreateRequest has no unique rule for
            // estimate_number, so this pre-check is the only validation-time
            // guard against the ordinary (non-racing) duplicate-submission
            // case; the DB's own composite unique constraint
            // (estimates_estimate_number_company_id_unique) remains the
            // authoritative, race-safe backstop regardless - see store()'s
            // QueryException catch above for the genuinely concurrent case
            // this pre-check cannot close.
            $exists = \App\Models\Estimate::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('estimate_number', $object->estimate_number)
                ->exists();

            if ($exists) {
                throw new ValidationException(['estimate_number' => ['The estimate number has already been taken.']]);
            }
        }

        return $object;
    }

    /** Matches EstimateController (web)'s own identical private helper - see that class for the rationale. */
    private function isDuplicateEstimateNumber(QueryException $e): bool
    {
        return $e->getCode() === '23000' && (int) ($e->errorInfo[1] ?? 0) === 1062;
    }

    public function sendEstimate($id)
    {
        app()->make($this->indexRequest);

        $estimate = \App\Models\Estimate::findOrFail($id);
        event(new NewEstimateEvent($estimate));

        $estimate->send_status = 1;

        if ($estimate->status == 'draft') {
            $estimate->status = 'waiting';
        }

        $estimate->save();

        return ApiResponse::make(__('messages.estimateSentSuccessfully'));
    }
}

<?php

namespace App\Observers;

use App\Helper\Files;
use App\Models\Estimate;
use Illuminate\Support\Str;
use App\Models\EstimateItem;
use App\Models\Notification;
use App\Models\UniversalSearch;
use App\Events\NewEstimateEvent;
use App\Models\EstimateItemImage;
use App\Traits\UnitTypeSaveTrait;
use App\Events\EstimateAcceptedEvent;
use App\Events\EstimateDeclinedEvent;
use App\Models\EstimateTemplateItemImage;
use function user;
use App\Traits\EmployeeActivityTrait;

class EstimateObserver
{
    use EmployeeActivityTrait;


    use UnitTypeSaveTrait;

    public function saving(Estimate $estimate)
    {
        if (!isRunningInConsoleOrSeeding()) {

            if (user()) {
                $estimate->last_updated_by = user()->id;
            }

            if (request()->has('calculate_tax')) {
                $estimate->calculate_tax = request()->calculate_tax;
            }
        }

    }

    public function creating(Estimate $estimate)
    {
        $estimate->hash = md5(microtime());

        if (user()) {
            $estimate->added_by = user()->id;
        }

        if (request()->type && (request()->type == 'save' || request()->type == 'draft')) {
            $estimate->send_status = 0;
        }

        if (request()->type == 'draft') {
            $estimate->status = 'draft';
        }

        if (company()) {
            $estimate->company_id = company()->id;
        }

        // Phase A.1 (docs/erp/phase-a1/estimate-numbering-audit.md,
        // final-report.md "Observer correction"): this hook no longer
        // allocates numbers or infers automatic-vs-manual intent from
        // is_numeric($estimate->estimate_number) - the field is a plain,
        // always-editable text input, so a user can legitimately type a
        // genuine numeric MANUAL value, making that inference unsafe (the
        // exact review-gate finding this correction addresses). Every real
        // creation call site (EstimateController::store(), the REST API's
        // EstimateController::storing()) now sets number_mode explicitly and
        // either allocates via DocumentNumberService (setting
        // estimate_number AND original_estimate_number directly, from the
        // known numeric allocation - see those methods) or assigns a manual
        // estimate_number and leaves original_estimate_number for this
        // observer to derive deterministically below.
        //
        // The is_null() check is what makes this safe for both cases without
        // the observer needing to know which one happened: an automatic
        // allocation already set original_estimate_number before save(), so
        // this is skipped entirely (never re-parses the formatted display
        // string); a manual submission (or a legacy/seeder call site that
        // only ever set estimate_number) leaves it null, so it's derived
        // here.
        if (is_null($estimate->original_estimate_number)) {
            $estimate->original_estimate_number = $this->deriveOriginalEstimateNumber($estimate);
        }
    }

    /**
     * Deterministic, anchored derivation of the raw sequence identity from a
     * MANUAL estimate_number - replaces the previous naive
     * str($number)->replace($prefix.$separator, ''), which removed the
     * prefix+separator substring wherever it occurred in the string (not
     * just a leading match), and silently produced an empty string - later
     * (int)-cast to 0 by Estimate::lastEstimateNumber() - for any value that
     * didn't contain that exact substring at all.
     *
     * Rules, in order:
     * 1. null/empty estimate_number -> preserved as null/empty. Never guessed.
     * 2. Plain numeric value (e.g. a manually-typed "42", with no
     *    prefix/separator at all) -> the number itself IS the raw identity;
     *    preserved as-is. This is "compatible numeric identity" - the same
     *    value DocumentNumberService's own resolveInitialNextNumber() would
     *    read back via its `^[0-9]+$` filter.
     * 3. A value that starts with EXACTLY the configured
     *    prefix+separator (a plain string comparison, not a regex - so
     *    regex-sensitive characters in the prefix/separator, e.g. `.`, `*`,
     *    `(`, `)`, need no escaping and cannot be misinterpreted) -> only
     *    that leading match is stripped; whatever remains (even if the
     *    separator or prefix text also appears again later in the string) is
     *    the raw identity. Anchored at the start only - never removes
     *    matching text from the middle.
     * 4. Anything else (a non-standard manual value that does not start with
     *    the expected prefix+separator, or an empty configured prefix and
     *    separator with a non-numeric value that therefore has nothing to
     *    anchor against) -> preserved EXACTLY as submitted. Never converted
     *    to zero, never emptied, never guessed - see the class/final-report
     *    documentation for why original_estimate_number intentionally equals
     *    estimate_number verbatim in this case (there is no separate raw
     *    sequence to extract from a value the app never generated), and why
     *    this is safe: DocumentNumberService::resolveInitialNextNumber()
     *    already excludes any non-numeric value from its MAX() lookup
     *    regardless of what is stored here.
     */
    private function deriveOriginalEstimateNumber(Estimate $estimate): ?string
    {
        $estimateNumber = $estimate->estimate_number;

        if ($estimateNumber === null || $estimateNumber === '') {
            return $estimateNumber;
        }

        if (is_numeric($estimateNumber)) {
            return $estimateNumber;
        }

        $invoiceSettings = company() ? company()->invoiceSetting : $estimate->company->invoiceSetting;
        $expectedLeading = ($invoiceSettings->estimate_prefix ?? '') . ($invoiceSettings->estimate_number_separator ?? '');

        if ($expectedLeading !== '' && str_starts_with($estimateNumber, $expectedLeading)) {
            $suffix = substr($estimateNumber, strlen($expectedLeading));

            return $suffix !== '' ? $suffix : $estimateNumber;
        }

        return $estimateNumber;
    }

    public function created(Estimate $estimate)
    {

        if (!isRunningInConsoleOrSeeding()) {
            if (user()) {
                self::createEmployeeActivity(user()->id, 'estimate-created', $estimate->id, 'estimate');
            }

            if (!empty(request()->item_name)) {

                $itemsSummary = request()->item_summary;
                $cost_per_item = request()->cost_per_item;
                $hsn_sac_code = request()->hsn_sac_code;
                $quantity = request()->quantity;
                $unitId = request()->unit_id;
                $product = request()->product_id;
                $amount = request()->amount;
                $tax = request()->taxes;
                $invoice_item_image = request()->invoice_item_image;
                $invoice_item_image_delete = request()->invoice_item_image_delete;
                $invoice_item_image_url = request()->invoice_item_image_url;
                $invoiceOldImage = request()->image_id;
                $invoiceTemplateImage = request()->templateImage_id;

                foreach (request()->item_name as $key => $item) :
                    if (!is_null($item)) {
                        $estimateItem = EstimateItem::create(
                            [
                                'estimate_id' => $estimate->id,
                                'item_name' => $item,
                                'item_summary' => $itemsSummary[$key],
                                'type' => 'item',
                                'unit_id' => (isset($unitId[$key]) && !is_null($unitId[$key])) ? $unitId[$key] : null,
                                'product_id' => (isset($product[$key]) && !is_null($product[$key])) ? $product[$key] : null,
                                'hsn_sac_code' => (isset($hsn_sac_code[$key]) && !is_null($hsn_sac_code[$key])) ? $hsn_sac_code[$key] : null,
                                'quantity' => $quantity[$key],
                                'unit_price' => round($cost_per_item[$key], 2),
                                'amount' => round($amount[$key], 2),
                                'taxes' => ($tax ? (array_key_exists($key, $tax) ? json_encode($tax[$key]) : null) : null),
                                'field_order' => $key + 1
                            ]
                        );


                        /* Invoice file save here */

                        if ((isset($invoice_item_image[$key]) && $invoice_item_image[$key] != 'yes') || isset($invoice_item_image_url[$key])) {
                            EstimateItemImage::create(
                                [
                                    'estimate_item_id' => $estimateItem->id,
                                    'filename' => isset($invoice_item_image[$key]) ? $invoice_item_image[$key]->getClientOriginalName() : null,
                                    'hashname' => isset($invoice_item_image[$key]) ? Files::uploadLocalOrS3($invoice_item_image[$key], EstimateItemImage::FILE_PATH . '/' . $estimateItem->id . '/') : null,
                                    'size' => isset($invoice_item_image[$key]) ? $invoice_item_image[$key]->getSize() : null,
                                    'external_link' => isset($invoice_item_image[$key]) ? null : ($invoice_item_image_url[$key] ?? null),
                                ]
                            );

                        }

                        $image = true;

                        if (isset($invoice_item_image_delete[$key])) {
                            $image = false;
                        }

                        if ($image && (isset(request()->image_id[$key]) && $invoiceOldImage[$key] != '')) {
                            $estimateOldImg = EstimateItemImage::with('item')->where('id', request()->image_id[$key])->first();

                            $this->duplicateImageStore($estimateOldImg, $estimateItem);
                        }

                        if ($image && (isset(request()->templateImage_id[$key]) && $invoiceTemplateImage[$key] != '')) {
                            $estimateTemplateImg = EstimateTemplateItemImage::where('id', request()->templateImage_id[$key])->first();

                            $this->duplicateTemplateImageStore($estimateTemplateImg, $estimateItem);
                        }

                    }

                endforeach;
            }


            if (request()->type != 'save' && request()->type != 'draft') {
                event(new NewEstimateEvent($estimate));
            }
        }
    }

    public function updated(Estimate $estimate)
    {
        if (!isRunningInConsoleOrSeeding()) {
            if (user()) {
                self::createEmployeeActivity(user()->id, 'estimate-updated', $estimate->id, 'estimate');
            }

            if ($estimate->status == 'declined') {
                event(new EstimateDeclinedEvent($estimate));
            }
            elseif ($estimate->status == 'accepted') {
                event(new EstimateAcceptedEvent($estimate));
            }
        }
    }

    public function deleting(Estimate $estimate)
    {
        $universalSearches = UniversalSearch::where('searchable_id', $estimate->id)->where('module_type', 'estimate')->get();

        if ($universalSearches) {
            foreach ($universalSearches as $universalSearch) {
                UniversalSearch::destroy($universalSearch->id);
            }
        }

        $notifyData = ['App\Notifications\NewEstimate'];
        Notification::deleteNotification($notifyData, $estimate->id);

    }

    public function deleted(Estimate $estimate)
    {
        if (user()) {
            self::createEmployeeActivity(user()->id, 'estimate-deleted');

        }
    }

    /**
     * duplicateImageStore
     *
     * @param mixed $estimateOldImg
     * @param mixed $estimateItem
     * @return void
     */
    public function duplicateImageStore($estimateOldImg, $estimateItem)
    {
        if (!is_null($estimateOldImg)) {

            $file = new EstimateItemImage();

            $file->estimate_item_id = $estimateItem->id;

            $fileName = Files::generateNewFileName($estimateOldImg->filename);

            Files::copy(EstimateItemImage::FILE_PATH . '/' . $estimateOldImg->item->id . '/' . $estimateOldImg->hashname, EstimateItemImage::FILE_PATH . '/' . $estimateItem->id . '/' . $fileName);

            $file->filename = $estimateOldImg->filename;
            $file->hashname = $fileName;
            $file->size = $estimateOldImg->size;
            $file->save();

        }
    }

    public function duplicateTemplateImageStore($estimateTemplateImg, $estimateItem)
    {
        if (!is_null($estimateTemplateImg)) {

            $file = new EstimateItemImage();

            $file->estimate_item_id = $estimateItem->id;

            $fileName = Files::generateNewFileName($estimateTemplateImg->filename);

            Files::copy(EstimateTemplateItemImage::FILE_PATH . '/' . $estimateTemplateImg->estimate_template_item_id . '/' . $estimateTemplateImg->hashname, EstimateItemImage::FILE_PATH . '/' . $estimateItem->id . '/' . $fileName);

            $file->filename = $estimateTemplateImg->filename;
            $file->hashname = $fileName;
            $file->size = $estimateTemplateImg->size;
            $file->save();

        }
    }

}

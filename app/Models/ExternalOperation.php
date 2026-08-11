<?php

namespace App\Models;

use App\Traits\HasCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * Phase A Task 4 remediation review point 3: a durable, queryable record of
 * every deferred external/file operation (PO item-image upload, invoice
 * QuickBooks sync, invoice Google Calendar sync). See the
 * 2026_08_10_170001 migration's docblock for the full rationale.
 */
class ExternalOperation extends BaseModel
{
    use HasFactory, HasCompany;

    public const OPERATION_PURCHASE_ORDER_ITEM_IMAGE_UPLOAD = 'purchase_order_item_image_upload';
    public const OPERATION_INVOICE_QUICKBOOKS_SYNC = 'invoice_quickbooks_sync';
    public const OPERATION_INVOICE_CALENDAR_SYNC = 'invoice_calendar_sync';

    /** Phase A Task 5 remediation, item 5 - see App\Jobs\UploadPaymentReceiptJob. */
    public const OPERATION_PAYMENT_RECEIPT_UPLOAD = 'payment_receipt_upload';

    public const STATUS_PENDING = 'pending';
    public const STATUS_SUCCEEDED = 'succeeded';
    public const STATUS_FAILED = 'failed';

    /**
     * Terminal, operationally-visible give-up state. Set only by
     * App\Console\Commands\RecoverExternalOperations once recovery_attempts
     * reaches its cap without the row ever reaching STATUS_SUCCEEDED - never
     * set by any job's own failed() hook. Once here, no code path in this
     * application re-touches the row; a human has to intervene.
     */
    public const STATUS_EXHAUSTED = 'exhausted';

    /**
     * How long a freshly created (or freshly reset-to-pending) row is
     * deliberately NOT eligible for recovery. The normal path dispatches its
     * job within the same request, microseconds after this row commits -
     * this grace period exists purely so RecoverExternalOperations can never
     * race that still-alive, still-succeeding normal dispatch and produce a
     * harmless-but-confusing duplicate. Every creation/reset call site sets
     * `available_at = now()->addMinutes(self::RECOVERY_GRACE_MINUTES)`
     * explicitly - there is no database-level default that can express
     * "now plus an interval" portably on this app's MariaDB version.
     */
    public const RECOVERY_GRACE_MINUTES = 2;

    protected $guarded = ['id'];

    protected $casts = [
        'payload' => 'array',
        'available_at' => 'datetime',
        'locked_at' => 'datetime',
    ];
}

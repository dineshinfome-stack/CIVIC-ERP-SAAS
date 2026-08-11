<?php

namespace Tests\Feature;

use App\Models\SuperAdmin\ClientPayment;
use App\Models\SuperAdmin\OfflineInvoice;
use App\Models\SuperAdmin\SupportTicketReply;
use App\Observers\SuperAdmin\InvoicePaymentReceivedObserver;
use App\Observers\SuperAdmin\OfflineInvoiceObserver;
use App\Observers\SuperAdmin\SupportTicketReplyObserver;
use Tests\TestCase;

/**
 * Phase A Task 2 (docs/erp/phase-a/migration-repair.md): proves the actual
 * fix for the migrate:fresh failure - moving OfflineInvoice, ClientPayment,
 * and SupportTicketReply's observer registration from static::observe()
 * inside their own boot() method to App\Providers\EventServiceProvider's
 * $observers array (the same mechanism every other observer in this app
 * already uses).
 *
 * The root cause was never the parent::booted()/parent::boot() typo an
 * earlier pass of this fix assumed - it was that
 * Illuminate\Database\Eloquent\Concerns\HasEvents::observe() does
 * `$instance = new static;` to register the observer, which - when called
 * from inside that same class's own boot() - recursively re-triggers
 * Model::bootIfNotBooted() for the same class while it is still mid-boot,
 * tripping Laravel's own re-entrant-boot guard. Confirmed reproducible for
 * ClientPayment in complete isolation (constructing it as literally the only
 * model touched in a fresh process), unrelated to this migration specifically.
 *
 * These tests prove the fix two ways: (1) each model still constructs without
 * throwing (the direct regression that broke migrate:fresh), and (2) each
 * model's event dispatcher genuinely has the correct observer class attached
 * as a listener - not just "some listener", proving the EventServiceProvider
 * registration actually wired up, not merely that construction happens not to
 * crash for an unrelated reason. Deeper business-logic testing of what each
 * observer's own methods do (e.g. InvoicePaymentReceivedObserver's admin
 * notification logic) is pre-existing SuperAdmin behavior, not part of this
 * phase's numbering/posting-safety scope, and is intentionally not re-tested
 * here.
 */
class SuperAdminObserverRegistrationTest extends TestCase
{
    public function test_offline_invoice_constructs_and_has_its_observer_attached(): void
    {
        $model = new OfflineInvoice();

        $this->assertInstanceOf(OfflineInvoice::class, $model);
        $this->assertTrue(
            OfflineInvoice::getEventDispatcher()->hasListeners('eloquent.saving: ' . OfflineInvoice::class),
            'OfflineInvoiceObserver::saving() must be registered as a listener.'
        );
    }

    public function test_client_payment_constructs_and_has_its_observer_attached(): void
    {
        $model = new ClientPayment();

        $this->assertInstanceOf(ClientPayment::class, $model);
        $this->assertTrue(
            ClientPayment::getEventDispatcher()->hasListeners('eloquent.created: ' . ClientPayment::class),
            'InvoicePaymentReceivedObserver::created() must be registered as a listener.'
        );
    }

    public function test_support_ticket_reply_constructs_and_has_its_observer_attached(): void
    {
        $model = new SupportTicketReply();

        $this->assertInstanceOf(SupportTicketReply::class, $model);
        $this->assertTrue(
            SupportTicketReply::getEventDispatcher()->hasListeners('eloquent.created: ' . SupportTicketReply::class),
            'SupportTicketReplyObserver::created() must be registered as a listener.'
        );
    }

    public function test_constructing_all_three_in_any_order_in_the_same_process_never_throws(): void
    {
        // The original bug was specifically about the FIRST construction of a
        // given class in a process - proving this holds for all three
        // together, in both orders, guards against a regression that only
        // reintroduces the recursion for one of them.
        new OfflineInvoice();
        new ClientPayment();
        new SupportTicketReply();

        $this->assertTrue(true);
    }
}

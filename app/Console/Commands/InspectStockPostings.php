<?php

namespace App\Console\Commands;

use App\Models\StockMovement;
use Illuminate\Console\Command;

/**
 * Phase 1B (docs/erp/phase-1b/operations-plan.md §3). Read-only -
 * lists `stock_movements` rows matching the supplied filters. At least
 * one of --company or --source-document-type+--source-document-id is
 * required, to prevent an accidental full-table scan on a large
 * install. No write path at all - the operational answer to "what
 * happened to this product/warehouse/document" without direct database
 * access.
 */
class InspectStockPostings extends Command
{
    protected $signature = 'inventory:inspect-postings
        {--company=}
        {--product=}
        {--warehouse=}
        {--from= : Inclusive occurred_at lower bound, Y-m-d}
        {--to= : Inclusive occurred_at upper bound, Y-m-d}
        {--source-document-type=}
        {--source-document-id=}';

    protected $description = 'Read-only report of stock_movements rows matching the supplied filters.';

    public function handle(): int
    {
        $hasCompany = $this->option('company') !== null;
        $hasSourceDocument = $this->option('source-document-type') !== null && $this->option('source-document-id') !== null;

        if (!$hasCompany && !$hasSourceDocument) {
            $this->error('At least --company, or --source-document-type together with --source-document-id, is required - to prevent an accidental full-table scan.');

            return self::FAILURE;
        }

        $query = StockMovement::withoutGlobalScopes()->orderBy('id');

        if ($this->option('company') !== null) {
            $query->where('company_id', (int) $this->option('company'));
        }

        if ($this->option('product') !== null) {
            $query->where('product_id', (int) $this->option('product'));
        }

        if ($this->option('warehouse') !== null) {
            $query->where('warehouse_id', (int) $this->option('warehouse'));
        }

        if ($this->option('from') !== null) {
            $query->where('occurred_at', '>=', $this->option('from'));
        }

        if ($this->option('to') !== null) {
            $query->where('occurred_at', '<=', $this->option('to'));
        }

        if ($this->option('source-document-type') !== null) {
            $query->where('source_document_type', $this->option('source-document-type'));
        }

        if ($this->option('source-document-id') !== null) {
            $query->where('source_document_id', (int) $this->option('source-document-id'));
        }

        $rows = $query->get();

        $this->table(
            ['id', 'type', 'leg', 'product', 'warehouse', 'bin', 'qty', 'source', 'occurred_at', 'posted_at', 'posted_by', 'reverses'],
            $rows->map(fn (StockMovement $m) => [
                $m->id,
                $m->movement_type,
                $m->posting_leg,
                $m->product_id,
                $m->warehouse_id,
                $m->bin_id,
                (string) $m->quantity,
                "{$m->source_document_type}:{$m->source_document_id}/{$m->source_line_type}:{$m->source_line_id}",
                $m->occurred_at?->toDateString(),
                $m->posted_at,
                $m->posted_by,
                $m->reverses_movement_id,
            ])->toArray()
        );

        $this->info("{$rows->count()} row(s).");

        return self::SUCCESS;
    }
}

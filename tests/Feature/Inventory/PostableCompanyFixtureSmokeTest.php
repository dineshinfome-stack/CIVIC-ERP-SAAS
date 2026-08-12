<?php

namespace Tests\Feature\Inventory;

use App\Models\StockPosition;
use App\Services\InventoryPostingService;
use App\Support\Inventory\PostingRequest;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Inventory\Concerns\SetsUpPostableCompany;
use Tests\TestCase;

class PostableCompanyFixtureSmokeTest extends TestCase
{
    use DatabaseTransactions;
    use SetsUpPostableCompany;

    public function test_fixture_produces_a_company_that_can_actually_post(): void
    {
        $fixture = $this->makePostableCompany();
        $posting = app(InventoryPostingService::class);

        $request = new PostingRequest(
            $fixture['company']->id,
            $fixture['product']->id,
            $fixture['warehouse']->id,
            null,
            $fixture['unit']->id,
            BigDecimal::of('10'),
            'po',
            1,
            'po_line',
            1,
            new \DateTimeImmutable('2026-08-01')
        );

        $movement = $posting->postReceipt($request);

        $this->assertNotNull($movement->id);
        $this->assertSame(
            '10.0000',
            StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand
        );
    }
}

<?php

namespace Tests\Feature;

use App\Models\Cashbook;
use App\Models\Item;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\ItemCategorySeeder;
use Database\Seeders\ItemSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class OpeningBalanceModuleTest extends TestCase
{
    use RefreshDatabase;

    private const string CASHBOOK_URL = '/api/v1/admin/opening-balances/cashbooks';

    private const string ITEM_URL = '/api/v1/admin/opening-balances/items';

    public function test_it_creates_a_cashbook_draft_with_multiple_detail_rows(): void
    {
        $user = $this->authenticate();
        $cashbook = Cashbook::query()->create(['code' => 'CASH', 'name' => 'Cash', 'type' => 'cash']);
        $bank = Cashbook::query()->create(['code' => 'BANK', 'name' => 'Bank', 'type' => 'bank']);
        $payload = [
            'date' => '2026-11-27',
            'cashbooks' => [
                ['cashbook_id' => $cashbook->id, 'amount' => '1500000.50'],
                ['cashbook_id' => $bank->id, 'amount' => '250000.00'],
            ],
        ];

        $response = $this->postJson(self::CASHBOOK_URL, $payload)
            ->assertCreated()
            ->assertJsonPath('data.type', 'cashbook')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.created_by', $user->id)
            ->assertJsonPath('data.cashbooks.0.cashbook_id', $cashbook->id)
            ->assertJsonCount(2, 'data.cashbooks');
        $id = $response->json('data.id');
        $reference = $response->json('data.reference_no');
        $secondReference = $this->postJson(self::CASHBOOK_URL, $payload)->assertCreated()->json('data.reference_no');

        $this->assertStringStartsWith('OB-CASH-', $reference);
        $this->assertTrue(Str::isUuid(Str::after($reference, 'OB-CASH-')));
        $this->assertNotSame($reference, $secondReference);
        $this->assertDatabaseHas('opening_balances', ['id' => $id, 'reference_no' => $reference]);
        $this->assertDatabaseCount('opening_balances', 2);
        $this->assertDatabaseHas('opening_balance_cashbooks', ['opening_balance_id' => $id, 'cashbook_id' => $cashbook->id, 'amount' => '1500000.50']);
        $this->assertDatabaseHas('opening_balance_cashbooks', ['opening_balance_id' => $id, 'cashbook_id' => $bank->id, 'amount' => '250000.00']);
        $this->assertDatabaseCount('cashbook_transactions', 0);
    }

    public function test_confirming_a_cashbook_opening_posts_one_income_transaction_per_line(): void
    {
        $actor = $this->authenticate();
        $cashbook = Cashbook::query()->create(['code' => 'CASH', 'name' => 'Cash', 'type' => 'cash']);
        $bank = Cashbook::query()->create(['code' => 'BANK', 'name' => 'Bank', 'type' => 'bank']);
        $payload = [
            'date' => '2026-11-27',
            'remark' => 'Starting balances',
            'cashbooks' => [
                ['cashbook_id' => $cashbook->id, 'amount' => '25.50'],
                ['cashbook_id' => $bank->id, 'amount' => '120.75'],
            ],
        ];
        $id = $this->postJson(self::CASHBOOK_URL, $payload)->assertCreated()->json('data.id');
        $statusUrl = self::CASHBOOK_URL.'/status';

        $this->postJson($statusUrl, ['id' => $id, 'status' => 'confirmed'])
            ->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->postJson($statusUrl, ['id' => $id, 'status' => 'confirmed'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');

        foreach ($payload['cashbooks'] as $line) {
            $this->assertDatabaseHas('cashbook_transactions', [
                'cashbook_id' => $line['cashbook_id'],
                'amount' => $line['amount'],
                'balance_after' => $line['amount'],
                'transaction_type' => 'income',
                'transaction_date' => '2026-11-27 00:00:00',
                'reference_type' => 'opening_balance',
                'reference_id' => $id,
                'created_by' => $actor->id,
                'remark' => 'Starting balances',
            ]);
            $this->assertDatabaseHas('cashbooks', [
                'id' => $line['cashbook_id'],
                'current_balance' => $line['amount'],
                'opening_balance' => '0.00',
            ]);
        }

        $otherId = $this->postJson(self::CASHBOOK_URL, $payload)->assertCreated()->json('data.id');
        $this->postJson($statusUrl, ['id' => $otherId, 'status' => 'confirmed'])
            ->assertUnprocessable()->assertJsonValidationErrors('cashbooks');
        $this->postJson($statusUrl, ['id' => $otherId, 'status' => 'cancelled'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->assertDatabaseCount('cashbook_transactions', 2);
    }

    public function test_an_ineligible_cashbook_rolls_back_the_entire_opening_confirmation(): void
    {
        $this->authenticate();
        $cashbook = Cashbook::query()->create(['code' => 'CASH', 'name' => 'Cash', 'type' => 'cash']);
        $bank = Cashbook::query()->create(['code' => 'BANK', 'name' => 'Bank', 'type' => 'bank']);
        $id = $this->postJson(self::CASHBOOK_URL, [
            'date' => '2026-11-27',
            'cashbooks' => [
                ['cashbook_id' => $cashbook->id, 'amount' => '25.50'],
                ['cashbook_id' => $bank->id, 'amount' => '120.75'],
            ],
        ])->assertCreated()->json('data.id');
        $bank->update(['is_active' => false]);

        $this->postJson(self::CASHBOOK_URL.'/status', ['id' => $id, 'status' => 'confirmed'])
            ->assertUnprocessable()->assertJsonValidationErrors('cashbooks');

        $this->assertDatabaseHas('opening_balances', ['id' => $id, 'status' => 'draft', 'confirmed_at' => null]);
        $this->assertDatabaseHas('cashbooks', ['id' => $cashbook->id, 'current_balance' => '0.00']);
        $this->assertDatabaseCount('cashbook_transactions', 0);
    }

    public function test_it_calculates_item_line_value_and_saves_a_draft(): void
    {
        $this->authenticate();
        $payload = $this->itemPayload();

        $response = $this->postJson(self::ITEM_URL, $payload)
            ->assertCreated()
            ->assertJsonPath('data.type', 'item')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.items.0.warehouse_id', $payload['items'][0]['warehouse_id'])
            ->assertJsonPath('data.items.0.qty', '2.500000')
            ->assertJsonPath('data.items.0.unit_cost', '1.234000')
            ->assertJsonPath('data.items.0.total_value', '3.09');
        $id = $response->json('data.id');
        $reference = $response->json('data.reference_no');

        $this->assertStringStartsWith('OB-ITEM-', $reference);
        $this->assertTrue(Str::isUuid(Str::after($reference, 'OB-ITEM-')));
        $this->assertDatabaseHas('opening_balances', ['id' => $id, 'reference_no' => $reference]);
        $this->assertDatabaseHas('opening_balance_items', [
            'opening_balance_id' => $id,
            'item_id' => $payload['items'][0]['item_id'],
            'warehouse_id' => $payload['items'][0]['warehouse_id'],
            'total_value' => '3.09',
        ]);
        $this->assertDatabaseCount('inventory_ledgers', 0);
    }

    public function test_it_rejects_duplicate_or_overflowing_item_lines_and_mixed_types(): void
    {
        $this->authenticate();
        $payload = $this->itemPayload();
        $duplicate = $payload;
        $duplicate['items'][] = $payload['items'][0];
        $overflow = $payload;
        $overflow['items'][0]['qty'] = '99999999999999';
        $overflow['items'][0]['unit_cost'] = '99999999999999';

        $this->postJson(self::ITEM_URL, $duplicate)->assertUnprocessable()->assertJsonValidationErrors('items.1.warehouse_id');
        $this->postJson(self::ITEM_URL, $overflow)->assertUnprocessable()->assertJsonValidationErrors('items.0.unit_cost');
        $this->postJson(self::ITEM_URL, $payload + ['cashbooks' => []])->assertUnprocessable()->assertJsonValidationErrors('cashbooks');
        $this->postJson(self::ITEM_URL, $payload + ['type' => 'cashbook'])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->postJson(self::ITEM_URL, $payload + ['reference_no' => 'CUSTOM'])->assertUnprocessable()->assertJsonValidationErrors('reference_no');
        $this->postJson(self::CASHBOOK_URL, $payload)->assertUnprocessable()->assertJsonValidationErrors(['cashbooks', 'items']);

        $this->assertDatabaseCount('opening_balances', 0);
        $this->assertDatabaseCount('opening_balance_items', 0);
    }

    public function test_creating_a_draft_requires_the_opening_balance_permission(): void
    {
        $this->postJson(self::CASHBOOK_URL)->assertUnauthorized();
        $this->postJson(self::ITEM_URL)->assertUnauthorized();

        $this->actingAs(User::factory()->create(), 'sanctum');
        $this->postJson(self::CASHBOOK_URL)->assertForbidden();
        $this->postJson(self::ITEM_URL)->assertForbidden();
    }

    public function test_it_lists_each_type_with_detail_rows_and_pagination(): void
    {
        $this->authenticate();
        $cashbook = Cashbook::query()->create(['code' => 'CASH', 'name' => 'Cash', 'type' => 'cash']);
        $cashbookDraft = $this->postJson(self::CASHBOOK_URL, [
            'date' => '2026-11-27',
            'cashbooks' => [['cashbook_id' => $cashbook->id, 'amount' => '25.50']],
        ])->assertCreated()->json('data');
        $itemDraft = $this->postJson(self::ITEM_URL, $this->itemPayload())->assertCreated()->json('data');

        $this->getJson(self::CASHBOOK_URL.'?per_page=1&search='.$cashbookDraft['reference_no'])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $cashbookDraft['id'])
            ->assertJsonPath('data.0.cashbooks.0.amount', '25.50')
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 1);
        $this->getJson(self::ITEM_URL.'?status=draft&date_from=2026-11-27&date_to=2026-11-27')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $itemDraft['id'])
            ->assertJsonPath('data.0.items.0.total_value', '3.09');
        $this->getJson(self::ITEM_URL.'?status=confirmed')
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->getJson(self::ITEM_URL.'?date_to=2026-11-26')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_it_filters_cashbook_openings_by_opening_date_and_cashbook(): void
    {
        $this->authenticate();
        $cashbook = Cashbook::query()->create(['code' => 'CASH', 'name' => 'Cash', 'type' => 'cash']);
        $bank = Cashbook::query()->create(['code' => 'BANK', 'name' => 'Bank', 'type' => 'bank']);

        $id = $this->postJson(self::CASHBOOK_URL, [
            'date' => '2026-11-27',
            'cashbooks' => [
                ['cashbook_id' => $cashbook->id, 'amount' => '25.50'],
                ['cashbook_id' => $bank->id, 'amount' => '10.00'],
            ],
        ])->assertCreated()->json('data.id');
        $this->postJson(self::CASHBOOK_URL, [
            'date' => '2026-11-26',
            'cashbooks' => [['cashbook_id' => $cashbook->id, 'amount' => '10.00']],
        ])->assertCreated();
        $this->postJson(self::CASHBOOK_URL, [
            'date' => '2026-11-27',
            'cashbooks' => [['cashbook_id' => $bank->id, 'amount' => '10.00']],
        ])->assertCreated();

        $this->getJson(self::CASHBOOK_URL.'?cashbook_id='.$cashbook->id.'&date_from=2026-11-27&date_to=2026-11-27')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonCount(2, 'data.0.cashbooks');
        $this->getJson(self::CASHBOOK_URL.'?date_from=2026-11-27&date_to=2026-11-26')
            ->assertUnprocessable()->assertJsonValidationErrors('date_to');
    }

    public function test_it_confirms_or_cancels_only_drafts_of_the_requested_type(): void
    {
        $actor = $this->authenticate();
        $this->freezeSecond();
        $cashbook = Cashbook::query()->create(['code' => 'CASH', 'name' => 'Cash', 'type' => 'cash']);
        $cashbookId = $this->postJson(self::CASHBOOK_URL, [
            'date' => '2026-11-27',
            'cashbooks' => [['cashbook_id' => $cashbook->id, 'amount' => '25.50']],
        ])->assertCreated()->json('data.id');
        $itemId = $this->postJson(self::ITEM_URL, $this->itemPayload())->assertCreated()->json('data.id');
        $cashbookStatus = self::CASHBOOK_URL.'/status';
        $itemStatus = self::ITEM_URL.'/status';

        $this->postJson($itemStatus, ['status' => 'confirmed'])->assertUnprocessable()->assertJsonValidationErrors('id');
        $this->postJson($itemStatus, ['id' => $cashbookId, 'status' => 'confirmed'])->assertNotFound();
        $this->postJson($itemStatus, ['id' => $itemId, 'status' => 'draft'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->postJson($cashbookStatus, ['id' => $cashbookId, 'status' => 'confirmed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.confirmed_by', $actor->id)
            ->assertJsonPath('data.confirmed_at', now()->toDateTimeString());
        $this->postJson($itemStatus, ['id' => $itemId, 'status' => 'cancelled'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancelled_by', $actor->id)
            ->assertJsonPath('data.cancelled_at', now()->toDateTimeString());
        $this->postJson($cashbookStatus, ['id' => $cashbookId, 'status' => 'cancelled'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->postJson($itemStatus, ['id' => $itemId, 'status' => 'confirmed'])->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->assertDatabaseHas('opening_balances', ['id' => $cashbookId, 'status' => 'confirmed', 'confirmed_by' => $actor->id, 'cancelled_by' => null]);
        $this->assertDatabaseHas('opening_balances', ['id' => $itemId, 'status' => 'cancelled', 'cancelled_by' => $actor->id, 'confirmed_by' => null]);
    }

    public function test_creating_drafts_does_not_grant_view_or_status_permissions(): void
    {
        $this->authenticate(['opening_balances.create']);

        $this->getJson(self::ITEM_URL)->assertForbidden();
        $this->postJson(self::CASHBOOK_URL.'/status', ['id' => 1, 'status' => 'confirmed'])->assertForbidden();
    }

    /** @param list<string> $permissions */
    private function authenticate(array $permissions = ['opening_balances.create', 'opening_balances.view', 'opening_balances.update_status']): User
    {
        $user = User::factory()->withPermissions($permissions)->create();
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    private function itemPayload(): array
    {
        $this->seed([UnitSeeder::class, ItemCategorySeeder::class, ItemSeeder::class]);
        $warehouse = Warehouse::query()->create(['code' => 'MAIN', 'name' => 'Main Warehouse']);

        return [
            'date' => '2026-11-27',
            'items' => [[
                'item_id' => Item::query()->firstOrFail()->id,
                'warehouse_id' => $warehouse->id,
                'qty' => '2.5',
                'unit_cost' => '1.234',
            ]],
        ];
    }
}

<?php

namespace Tests\Feature;

use App\Enums\UserRoleEnum;
use App\Models\Booking;
use App\Models\BookingPayment;
use App\Models\Cashbook;
use App\Models\CashbookTransaction;
use App\Models\CashbookTransfer;
use App\Models\FixedAsset;
use App\Models\FixedAssetDepreciation;
use App\Models\FoodOrder;
use App\Models\FoodOrderItem;
use App\Models\InventoryLedger;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\Menu;
use App\Models\MenuCategory;
use App\Models\Room;
use App\Models\RoomCategory;
use App\Models\ServiceOrder;
use App\Models\StockIn;
use App\Models\SupplierApPayment;
use App\Models\Unit;
use App\Models\UnitGroup;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;
use ZipArchive;

class ProfitAndLossReportTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/v1/admin/reports/profit-and-loss';

    private const PERIOD = '?date_from=2026-10-01&date_to=2026-10-31';

    public function test_exports_profit_and_loss_as_numeric_amounts_for_the_selected_period(): void
    {
        $this->cashEntry('expense', 20.25);
        $this->cashEntry('income', 500, date: '2026-11-01 00:00:00');
        $this->inventoryEntry(['total_cost' => null]);
        $this->actingAs(User::factory()->withPermissions()->create(['role' => UserRoleEnum::HotelAdministrator]));

        $response = $this->getJson(self::ENDPOINT.'/export'.self::PERIOD)
            ->assertOk()
            ->assertDownload('profit-and-loss_2026-10-01_2026-10-31.xlsx')
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $path = tempnam(sys_get_temp_dir(), 'profit-and-loss-test-');
        file_put_contents($path, $response->streamedContent());
        $zip = new ZipArchive;
        try {
            $this->assertTrue($zip->open($path));
            $report = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
            $rows = $report->sheetData->row;
            $this->assertCount(11, $rows);
            $this->assertSame('Stock In Expense', (string) $rows[6]->c[0]->is->t);
            $this->assertSame('Total Expense', (string) $rows[9]->c[0]->is->t);
            $this->assertSame('20.25', (string) $rows[9]->c[1]->v);
            $this->assertSame('Profit / Loss', (string) $rows[10]->c[0]->is->t);
            $this->assertSame('-20.25', (string) $rows[10]->c[1]->v);

            $details = simplexml_load_string($zip->getFromName('xl/worksheets/sheet2.xml'));
            $metadata = [];
            foreach ($details->sheetData->row as $row) {
                $metadata[(string) $row->c[0]->is->t] = (string) $row->c[1]->is->t;
            }
            $this->assertSame('2026-10-01', $metadata['Date From']);
            $this->assertSame('2026-10-31', $metadata['Date To']);
            $this->assertSame('MMK', $metadata['Currency']);
            $this->assertSame('1', $metadata['Summary Missing Cost Count']);
        } finally {
            $zip->close();
            unlink($path);
        }
    }

    public function test_returns_revenue_expenses_and_profit_without_double_counting(): void
    {
        $booking = $this->booking();
        $food = FoodOrder::query()->create(['booking_id' => $booking->id, 'order_no' => 'FO-1', 'status' => 'served', 'subtotal' => 50, 'discount_amount' => 5, 'service_charge_amount' => 2, 'tax_amount' => 3, 'total_amount' => 50]);
        ServiceOrder::query()->create(['booking_id' => $booking->id, 'order_no' => 'SO-1', 'status' => 'completed', 'total_amount' => 22, 'tax_amount' => 2]);
        FoodOrder::query()->create(['booking_id' => $booking->id, 'order_no' => 'FO-CANCELLED', 'status' => 'cancelled', 'total_amount' => 900]);
        ServiceOrder::query()->create(['booking_id' => $booking->id, 'order_no' => 'SO-CANCELLED', 'status' => 'cancelled', 'total_amount' => 900]);
        $this->cashEntry('income', 10);
        $this->cashEntry('expense', 20);
        foreach ([BookingPayment::class, CashbookTransfer::class, FixedAsset::class, SupplierApPayment::class, StockIn::class] as $reference) {
            $this->cashEntry('income', 1000, $reference);
            $this->cashEntry('expense', 1000, $reference);
        }
        FixedAssetDepreciation::factory()->create(['period' => '2026-10-01', 'amount' => 5]);
        FixedAssetDepreciation::factory()->create(['period' => '2026-11-01', 'amount' => 500]);
        $stockCost = $this->inventoryEntry(['total_cost' => 12]);
        $foodItem = $this->foodItem($food);
        $stockCost->replicate()->fill(['transaction_type' => 'food_order', 'reference_type' => (new FoodOrderItem)->getMorphClass(), 'reference_id' => $foodItem->id, 'total_cost' => 8, 'transaction_date' => '2026-09-30 12:00:00'])->save();
        $stockCost->replicate()->fill(['transaction_type' => 'transfer_out', 'total_cost' => null])->save();
        $stockCost->replicate()->fill(['transaction_type' => 'in', 'total_cost' => 500])->save();
        $stockCost->replicate()->fill(['transaction_type' => 'adjustment_subtract', 'total_cost' => null])->save();
        $stockCost->replicate()->fill(['transaction_date' => '2026-11-01 00:00:00', 'total_cost' => null])->save();
        $this->actingAs(User::factory()->withPermissions()->create(['role' => UserRoleEnum::HotelAdministrator]));

        $this->getJson(self::ENDPOINT.self::PERIOD)->assertOk()
            ->assertJsonPath('data', [
                ['name' => 'Room Income', 'amount' => '95.00'],
                ['name' => 'Food / Order Income', 'amount' => '47.00'],
                ['name' => 'Other Income', 'amount' => '30.00'],
                ['name' => 'Total Income', 'amount' => '172.00'],
                ['name' => 'Operating Expense', 'amount' => '40.00'],
                ['name' => 'Stock In Expense', 'amount' => '0.00'],
                ['name' => 'Other Expense', 'amount' => '0.00'],
                ['name' => 'Depreciation', 'amount' => '5.00'],
                ['name' => 'Total Expense', 'amount' => '45.00'],
                ['name' => 'Profit / Loss', 'amount' => '127.00'],
            ])
            ->assertJsonPath('meta.has_missing_costs', false)
            ->assertJsonPath('meta.total', 10)
            ->assertJsonMissingPath('meta.notes');
    }

    public function test_stock_in_expense_includes_posted_stock_in_totals_within_the_period_once(): void
    {
        $warehouse = Warehouse::query()->create(['code' => 'MAIN', 'name' => 'Main Warehouse']);
        foreach ([
            ['posted', '2026-10-01 00:00:00', 100.25, 25],
            ['posted', '2026-10-31 23:59:59', 50.50, 0],
            ['posted', '2026-10-15 12:00:00', 20, 20],
            ['draft', '2026-10-15 12:00:00', 300, 0],
            ['cancelled', '2026-10-15 12:00:00', 400, 0],
            ['posted', '2026-09-30 23:59:59', 500, 0],
            ['posted', '2026-11-01 00:00:00', 600, 0],
        ] as [$status, $date, $total, $paid]) {
            StockIn::query()->create([
                'reference_no' => fake()->unique()->bothify('SIN-########'),
                'warehouse_id' => $warehouse->id,
                'status' => $status,
                'transaction_date' => $date,
                'total_amount' => $total,
                'paid_amount' => $paid,
            ]);
        }
        $this->cashEntry('expense', 45, (new StockIn)->getMorphClass());
        $this->cashEntry('expense', 50, (new SupplierApPayment)->getMorphClass());
        $this->cashEntry('expense', 10);
        $this->actingAs(User::factory()->withPermissions()->create(['role' => UserRoleEnum::HotelAdministrator]));

        $this->getJson(self::ENDPOINT.self::PERIOD)->assertOk()
            ->assertJsonPath('data.4.amount', '10.00')
            ->assertJsonPath('data.5', ['name' => 'Stock In Expense', 'amount' => '170.75'])
            ->assertJsonPath('data.8.amount', '180.75')
            ->assertJsonPath('data.9.amount', '-180.75')
            ->assertJsonPath('meta.recorded_total_expense', '180.75')
            ->assertJsonPath('meta.profit_before_unrecorded_costs', '-180.75');
    }

    public function test_uses_inclusive_checkout_dates_and_preserves_archived_revenue(): void
    {
        $this->booking(['checked_out_at' => '2026-10-01 00:00:00'])->delete();
        $this->booking(['checked_out_at' => '2026-10-31 23:59:59']);
        $this->booking(['checked_out_at' => '2026-09-30 23:59:59']);
        $this->booking(['checked_out_at' => '2026-11-01 00:00:00']);
        $this->booking(['checked_out_at' => null, 'status' => 'checked_in']);
        $this->booking(['status' => 'cancelled']);
        $this->cashEntry('income', 10, date: '2026-10-31 23:59:59');
        $this->cashEntry('income', 500, date: '2026-11-01 00:00:00');
        $this->cashEntry('expense', 500, date: '2026-09-30 23:59:59');
        $this->actingAs(User::factory()->withPermissions()->create(['role' => UserRoleEnum::HotelAdministrator]));

        $this->getJson(self::ENDPOINT.self::PERIOD)->assertOk()
            ->assertJsonPath('data.0.amount', '190.00')
            ->assertJsonPath('data.9.amount', '200.00');
    }

    #[TestWith(['out'])]
    #[TestWith(['food_order'])]
    public function test_missing_inventory_costs_return_profit_from_recorded_expenses(string $type): void
    {
        $booking = $this->booking();
        $food = FoodOrder::query()->create(['booking_id' => $booking->id, 'order_no' => 'FO-1', 'status' => 'served', 'total_amount' => 5]);
        $foodItem = $this->foodItem($food);
        $this->inventoryEntry(['transaction_type' => $type, 'reference_type' => (new FoodOrderItem)->getMorphClass(), 'reference_id' => $foodItem->id, 'total_cost' => null]);
        $this->actingAs(User::factory()->withPermissions()->create(['role' => UserRoleEnum::HotelAdministrator]));

        $this->getJson(self::ENDPOINT.self::PERIOD)->assertOk()
            ->assertJsonPath('meta.has_missing_costs', true)
            ->assertJsonPath('meta.missing_cost_count', 1)
            ->assertJsonPath('data.4.amount', '0.00')
            ->assertJsonPath('data.8.amount', '0.00')
            ->assertJsonPath('data.9.amount', '100.00')
            ->assertJsonPath('meta.profit_before_unrecorded_costs', '100.00');
    }

    public function test_empty_period_returns_zero_totals(): void
    {
        $this->actingAs(User::factory()->withPermissions()->create(['role' => UserRoleEnum::HotelAdministrator]));

        $this->getJson(self::ENDPOINT.self::PERIOD)->assertOk()
            ->assertJsonPath('data.3.amount', '0.00')
            ->assertJsonPath('data.8.amount', '0.00')
            ->assertJsonPath('data.9.amount', '0.00')
            ->assertJsonPath('meta.has_missing_costs', false);
    }

    public function test_losses_are_returned_as_negative_amounts(): void
    {
        $this->cashEntry('expense', 20.25);
        $this->actingAs(User::factory()->withPermissions()->create(['role' => UserRoleEnum::HotelAdministrator]));

        $this->getJson(self::ENDPOINT.self::PERIOD)->assertOk()->assertJsonPath('data.9.amount', '-20.25');
    }

    #[TestWith(['', ['date_from', 'date_to']])]
    #[TestWith(['?date_from=invalid&date_to=2026-10-31', ['date_from']])]
    #[TestWith(['?date_from=2026-10-01&date_to=2026-02-30', ['date_to']])]
    #[TestWith(['?date_from=2026-10-31&date_to=2026-10-01', ['date_to']])]
    public function test_invalid_period_returns_422(string $query, array $fields): void
    {
        $this->actingAs(User::factory()->withPermissions()->create(['role' => UserRoleEnum::HotelAdministrator]));

        $this->getJson(self::ENDPOINT.$query)->assertUnprocessable()->assertJsonValidationErrors($fields);
        $this->getJson(self::ENDPOINT.'/export'.$query)->assertUnprocessable()->assertJsonValidationErrors($fields);
    }

    public function test_unauthenticated_request_returns_401(): void
    {
        $this->getJson(self::ENDPOINT.self::PERIOD)->assertUnauthorized();
        $this->getJson(self::ENDPOINT.'/export'.self::PERIOD)->assertUnauthorized();
    }

    #[TestWith(['inventory_administrator'])]
    #[TestWith(['front_office_administrator'])]
    #[TestWith(['reservation_administrator'])]
    #[TestWith(['restaurant_administrator'])]
    #[TestWith(['customer_service_administrator'])]
    public function test_users_without_report_permission_receive_403(string $role): void
    {
        $this->actingAs(User::factory()->create(['role' => $role]));

        $this->getJson(self::ENDPOINT.self::PERIOD)->assertForbidden();
        $this->getJson(self::ENDPOINT.'/export'.self::PERIOD)->assertForbidden();
    }

    /** @param array<string, mixed> $overrides */
    private function booking(array $overrides = []): Booking
    {
        $category = RoomCategory::query()->create(['name' => 'Standard']);
        $room = Room::query()->create(['name' => fake()->unique()->numerify('Room ####'), 'room_category_id' => $category->id, 'price' => 100, 'status' => 'available']);

        return Booking::query()->create(array_replace([
            'booking_no' => fake()->unique()->bothify('BK-########'), 'room_id' => $room->id, 'guest_name' => 'Guest',
            'expected_check_in_at' => '2026-09-30 12:00:00', 'expected_check_out_at' => '2026-10-01 12:00:00',
            'checked_out_at' => '2026-10-01 12:00:00', 'status' => 'checked_out',
            'subtotal' => 100, 'discount_amount' => 10, 'service_charge_amount' => 5, 'tax_amount' => 10, 'total_amount' => 105,
        ], $overrides));
    }

    private function cashEntry(string $type, float $amount, ?string $reference = null, string $date = '2026-10-01 00:00:00'): void
    {
        $cashbook = Cashbook::query()->create(['code' => fake()->unique()->bothify('CB-########'), 'name' => 'Main Cash', 'type' => 'cash']);
        CashbookTransaction::query()->create([
            'reference_no' => fake()->unique()->bothify('CBT-########'), 'cashbook_id' => $cashbook->id,
            'transaction_type' => $type, 'amount' => $amount, 'balance_after' => 0,
            'transaction_date' => $date, 'reference_type' => $reference, 'reference_id' => $reference ? 1 : null,
        ]);
    }

    private function foodItem(FoodOrder $food): FoodOrderItem
    {
        $category = MenuCategory::query()->create(['name' => 'Food', 'slug' => 'food', 'code' => 'FOOD']);
        $warehouse = Warehouse::query()->create(['code' => 'KITCHEN', 'name' => 'Kitchen']);
        $menu = Menu::query()->create(['warehouse_id' => $warehouse->id, 'menu_category_id' => $category->id, 'name' => 'Meal', 'code' => 'MEAL', 'price' => 50]);

        return $food->items()->create(['menu_id' => $menu->id, 'qty' => 1, 'unit_price' => 50, 'total' => 50]);
    }

    /** @param array<string, mixed> $overrides */
    private function inventoryEntry(array $overrides = []): InventoryLedger
    {
        $warehouse = Warehouse::query()->create(['code' => 'MAIN', 'name' => 'Main Warehouse']);
        $group = UnitGroup::query()->create(['name' => 'Quantity', 'slug' => 'quantity']);
        $unit = Unit::query()->create(['unit_group_id' => $group->id, 'name' => 'Piece', 'symbol' => 'pc']);
        $category = ItemCategory::query()->create(['name' => 'Supplies', 'slug' => 'supplies', 'code' => 'SUPPLIES']);
        $item = Item::query()->create(['item_category_id' => $category->id, 'name' => 'Supply', 'code' => 'SUPPLY', 'stock_unit_id' => $unit->id]);

        return InventoryLedger::query()->create(array_replace([
            'item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'unit_id' => $unit->id,
            'transaction_type' => 'out', 'quantity' => 1, 'base_quantity' => -1, 'balance_quantity' => 0,
            'total_cost' => 10, 'transaction_date' => '2026-10-31 23:59:59',
        ], $overrides));
    }
}

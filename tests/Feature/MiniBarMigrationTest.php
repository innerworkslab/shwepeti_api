<?php

namespace Tests\Feature;

use App\Models\RoomCategory;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MiniBarMigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_existing_rooms_receive_mini_bars_and_existing_warehouses_become_other(): void
    {
        $migration = 'database/migrations/2026_12_07_203009_add_room_minibars_and_stock_sources_to_service_orders.php';
        $this->artisan('migrate:rollback', ['--path' => $migration, '--step' => 1])->assertSuccessful();

        $category = RoomCategory::query()->create(['name' => 'Standard']);
        $roomId = DB::table('rooms')->insertGetId(['name' => 'Room 101', 'room_category_id' => $category->id]);
        $archivedRoomId = DB::table('rooms')->insertGetId([
            'name' => 'Room 102', 'room_category_id' => $category->id, 'deleted_at' => now(),
        ]);
        $warehouseId = DB::table('warehouses')->insertGetId(['name' => 'Main Store', 'code' => 'MAIN']);

        $this->artisan('migrate', ['--path' => $migration])->assertSuccessful();

        $this->assertDatabaseCount('warehouses', 3);
        $this->assertDatabaseHas('warehouses', ['id' => $warehouseId, 'type' => 'other', 'room_id' => null]);
        $this->assertDatabaseHas('warehouses', [
            'room_id' => $roomId, 'type' => 'mini_bar', 'name' => 'Room 101 Mini Bar', 'is_active' => true,
        ]);
        $this->assertDatabaseHas('warehouses', [
            'room_id' => $archivedRoomId, 'type' => 'mini_bar', 'is_active' => false,
        ]);
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouses', function (Blueprint $table): void {
            $table->string('type')->default('other')->index();
            $table->foreignId('room_id')->nullable()->unique()->constrained()->restrictOnDelete();
        });

        Schema::table('service_orders', function (Blueprint $table): void {
            $table->foreignId('warehouse_id')->nullable()->constrained()->restrictOnDelete();
            $table->dateTime('stock_posted_at')->nullable();
        });

        DB::table('rooms')->select('id', 'name', 'deleted_at')->chunkById(200, function (Collection $rooms): void {
            $now = now();

            DB::table('warehouses')->insert($rooms->map(fn (object $room): array => [
                'code' => 'MB-'.$room->id.'-'.Str::ulid(),
                'name' => Str::limit($room->name, 246, '').' Mini Bar',
                'type' => 'mini_bar',
                'room_id' => $room->id,
                'is_active' => $room->deleted_at === null,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());
        });
    }

    public function down(): void
    {
        if (DB::table('service_orders')->whereNotNull('warehouse_id')->exists()) {
            throw new RuntimeException('Warehouse service orders must be preserved. Apply a forward migration instead.');
        }

        DB::table('warehouses')->where('type', 'mini_bar')->delete();

        Schema::table('service_orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('warehouse_id');
            $table->dropColumn('stock_posted_at');
        });

        Schema::table('warehouses', function (Blueprint $table): void {
            $table->dropForeign(['room_id']);
        });

        Schema::table('warehouses', function (Blueprint $table): void {
            $table->dropUnique(['room_id']);
            $table->dropIndex(['type']);
            $table->dropColumn(['type', 'room_id']);
        });
    }
};

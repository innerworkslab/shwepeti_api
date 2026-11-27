<?php

use App\Enums\OpeningBalanceStatusEnum;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opening_balances', function (Blueprint $table): void {
            $table->id();
            $table->string('reference_no')->unique();
            $table->date('date');
            $table->string('type');
            $table->string('status')->default(OpeningBalanceStatusEnum::Draft->value);
            $table->text('remark')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('opening_balance_cashbooks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('opening_balance_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cashbook_id')->constrained();
            $table->decimal('amount', 20, 2);
            $table->timestamps();
            $table->unique(['opening_balance_id', 'cashbook_id'], 'opening_balance_cashbook_unique');
        });

        Schema::create('opening_balance_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('opening_balance_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained();
            $table->foreignId('warehouse_id')->constrained();
            $table->decimal('qty', 20, 6);
            $table->decimal('unit_cost', 20, 6);
            $table->decimal('total_value', 20, 2);
            $table->timestamps();
            $table->unique(['opening_balance_id', 'item_id', 'warehouse_id'], 'opening_balance_item_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opening_balance_items');
        Schema::dropIfExists('opening_balance_cashbooks');
        Schema::dropIfExists('opening_balances');
    }
};

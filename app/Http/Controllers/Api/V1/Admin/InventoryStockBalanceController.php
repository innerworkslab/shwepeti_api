<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\WarehouseTypeEnum;
use App\Http\Controllers\Controller;
use App\Http\Resources\InventoryStockBalances\InventoryStockBalanceResource;
use App\Models\InventoryStockBalance;
use App\Services\InventoryStockBalances\InventoryStockBalanceService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InventoryStockBalanceController extends Controller
{
    public function __construct(private readonly InventoryStockBalanceService $inventoryStockBalanceService) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'warehouse_type' => ['nullable', Rule::enum(WarehouseTypeEnum::class)],
            'room_id' => ['nullable', 'integer', 'exists:rooms,id'],
        ]);

        $balances = $this->inventoryStockBalanceService->paginate($request->only(['item_id', 'warehouse_id', 'warehouse_type', 'room_id', 'date_from', 'date_to', 'page', 'per_page']));

        return ApiResponse::resource('Inventory stock balances retrieved successfully.', InventoryStockBalanceResource::collection($balances));
    }

    public function show(InventoryStockBalance $inventoryStockBalance): JsonResponse
    {
        return ApiResponse::resource('Inventory stock balance retrieved successfully.', InventoryStockBalanceResource::make($inventoryStockBalance->load(['item.stockUnit', 'warehouse'])));
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Pos;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pos\ServiceOrders\ListServiceOrderRequest;
use App\Http\Requests\Pos\ServiceOrders\SaveServiceOrderRequest;
use App\Http\Requests\Pos\ServiceOrders\UpdateServiceOrderStatusRequest;
use App\Http\Resources\Pos\ServiceOrders\PosServiceOrderResource;
use App\Http\Resources\Warehouses\WarehouseResource;
use App\Models\ServiceOrder;
use App\Services\ServiceOrders\ServiceOrderService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ServiceOrderController extends Controller
{
    public function __construct(private readonly ServiceOrderService $serviceOrderService) {}

    public function index(ListServiceOrderRequest $request): JsonResponse
    {
        return ApiResponse::resource(
            'Service orders retrieved successfully.',
            PosServiceOrderResource::collection($this->serviceOrderService->paginate($request->validated())),
        );
    }

    public function store(SaveServiceOrderRequest $request): JsonResponse
    {
        $serviceOrder = $this->serviceOrderService->create($request->validated(), $request->user());

        return ApiResponse::resource('Service order saved successfully.', $serviceOrder, status: 201);
    }

    public function show(ServiceOrder $serviceOrder): JsonResponse
    {
        return ApiResponse::resource(
            'Service order retrieved successfully.',
            $this->serviceOrderService->resource($serviceOrder),
        );
    }

    public function warehouses(Request $request): JsonResponse
    {
        $data = $request->validate(['booking_id' => ['required', 'integer', 'exists:bookings,id']]);

        return ApiResponse::resource(
            'Service order warehouses retrieved successfully.',
            WarehouseResource::collection($this->serviceOrderService->warehouses((int) $data['booking_id'])),
        );
    }

    public function status(UpdateServiceOrderStatusRequest $request, ServiceOrder $serviceOrder): JsonResponse
    {
        $serviceOrder = $this->serviceOrderService->updateStatus($serviceOrder, $request->validated('status'), $request->user());

        return ApiResponse::resource('Service order status updated successfully.', $serviceOrder);
    }
}

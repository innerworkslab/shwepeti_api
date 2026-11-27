<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\OpeningBalanceStatusEnum;
use App\Enums\OpeningBalanceTypeEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\OpeningBalances\ListOpeningBalanceRequest;
use App\Http\Requests\OpeningBalances\StoreOpeningBalanceRequest;
use App\Http\Requests\OpeningBalances\UpdateOpeningBalanceStatusRequest;
use App\Services\OpeningBalances\OpeningBalanceService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;

class OpeningBalanceController extends Controller
{
    public function index(ListOpeningBalanceRequest $request, OpeningBalanceService $service, string $openingBalanceType): JsonResponse
    {
        $balances = $service->paginate(OpeningBalanceTypeEnum::from($openingBalanceType), $request->validated());

        return ApiResponse::resource('Opening balances retrieved successfully.', JsonResource::collection($balances));
    }

    public function store(StoreOpeningBalanceRequest $request, OpeningBalanceService $service, string $openingBalanceType): JsonResponse
    {
        return ApiResponse::success(
            'Opening balance draft created successfully.',
            $service->create(OpeningBalanceTypeEnum::from($openingBalanceType), $request->validated(), $request->user()),
            status: 201,
        );
    }

    public function status(UpdateOpeningBalanceStatusRequest $request, OpeningBalanceService $service, string $openingBalanceType): JsonResponse
    {
        $balance = $service->updateStatus(
            OpeningBalanceTypeEnum::from($openingBalanceType),
            (int) $request->validated('id'),
            OpeningBalanceStatusEnum::from($request->validated('status')),
            $request->user(),
        );

        return ApiResponse::success('Opening balance status updated successfully.', $balance);
    }
}

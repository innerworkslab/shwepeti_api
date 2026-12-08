<?php

namespace App\Http\Controllers\Api\V1\Pos;

use App\Enums\BookingStatusEnum;
use App\Enums\RoomStatusEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Pos\Rooms\DailyRoomBoardRequest;
use App\Http\Requests\Pos\Rooms\ListRoomRequest;
use App\Http\Requests\Rooms\SaveRoomRequest;
use App\Http\Requests\Rooms\SaveRoomStatusRequest;
use App\Http\Resources\Pos\Rooms\PosRoomResource;
use App\Models\Room;
use App\Services\Rooms\DailyRoomBoardService;
use App\Services\Rooms\RoomService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class RoomController extends Controller
{
    public function __construct(private readonly RoomService $roomService) {}

    public function index(ListRoomRequest $request): JsonResponse
    {
        $rooms = $this->roomService->posPaginate($request->validated());

        return ApiResponse::resource(
            'Rooms retrieved successfully.',
            PosRoomResource::collection($rooms),
        );
    }

    public function dailyBoard(DailyRoomBoardRequest $request, DailyRoomBoardService $board): JsonResponse
    {
        return ApiResponse::success(
            'Daily room board retrieved successfully.',
            $board->get($request->validated()),
        );
    }

    public function store(SaveRoomRequest $request): JsonResponse
    {
        $room = $this->roomService->save($request->validated(), $request->user());

        return ApiResponse::resource(
            'Room saved successfully.',
            $room,
            status: filled($request->validated('id')) ? 200 : 201,
        );
    }

    public function available(ListRoomRequest $request): JsonResponse
    {
        $rooms = $this->roomService->posPaginate(array_merge($request->validated(), [
            'status' => RoomStatusEnum::Available->value,
        ]));

        return ApiResponse::resource(
            'Available rooms retrieved successfully.',
            PosRoomResource::collection($rooms),
        );
    }

    public function show(Room $room): JsonResponse
    {
        return ApiResponse::resource(
            'Room retrieved successfully.',
            PosRoomResource::make($room->load([
                'roomCategory',
                'beds',
                'miniBar',
                'bookings.foodOrders',
                'bookings.serviceOrders.warehouse',
                'bookings' => fn ($query) => $query
                    ->whereIn('status', [BookingStatusEnum::Reserved->value, BookingStatusEnum::CheckedIn->value])
                    ->orderBy('expected_check_in_at', 'asc'),
            ])),
        );
    }

    public function status(SaveRoomStatusRequest $request, Room $room): JsonResponse
    {
        $room = $this->roomService->updateStatus($room, $request->validated('status'), $request->user());

        return ApiResponse::resource('Room status updated successfully.', $room);
    }
}

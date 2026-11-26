<?php

namespace App\Services\Rooms;

use App\Enums\BookingStatusEnum;
use App\Enums\FoodOrderStatusEnum;
use App\Enums\RoomStatusEnum;
use App\Enums\ServiceOrderStatusEnum;
use App\Http\Resources\Pos\Rooms\DailyRoomBoardBookingResource;
use App\Models\Room;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class DailyRoomBoardService
{
    /**
     * @param  array{date?: ?string, search?: ?string, room_category_id?: int|string|null, status?: ?string, floor?: int|string|null}  $filters
     * @return array<string, mixed>
     */
    public function get(array $filters): array
    {
        $today = CarbonImmutable::today();
        $date = CarbonImmutable::parse($filters['date'] ?? $today)->startOfDay();
        $isToday = $date->isSameDay($today);
        $rooms = Room::query()
            ->with([
                'roomCategory',
                'bookings' => fn ($query) => $query
                    ->whereIn('status', [BookingStatusEnum::Reserved, BookingStatusEnum::CheckedIn, BookingStatusEnum::CheckedOut])
                    ->whereRaw('coalesce(checked_in_at, expected_check_in_at) < ?', [$date->addDay()])
                    ->where(function ($query) use ($date, $today): void {
                        $query->whereRaw('coalesce(checked_out_at, expected_check_out_at) > ?', [$date]);

                        if ($date->lte($today)) {
                            $query->orWhere('status', BookingStatusEnum::CheckedIn);
                        }
                    })
                    ->withSum(['foodOrders as food_order_amount' => fn ($query) => $query
                        ->where('status', '!=', FoodOrderStatusEnum::Cancelled)], 'total_amount')
                    ->withSum(['serviceOrders as service_order_amount' => fn ($query) => $query
                        ->where('status', '!=', ServiceOrderStatusEnum::Cancelled)], 'total_amount')
                    ->orderBy('expected_check_in_at')
                    ->orderBy('id'),
            ])
            ->get()
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->map(fn (Room $room): array => $this->roomPayload($room, $isToday, $date->gt($today)));

        return [
            'date' => $date->toDateString(),
            'summary' => $this->summary($rooms),
            'floors' => $rooms->groupBy(fn (array $room): int => $room['floor'] ?? -1)
                ->sortKeysDesc(SORT_NUMERIC)
                ->map(function (Collection $rooms, int $floor) use ($filters): array {
                    return [
                        'floor' => $floor === -1 ? null : $floor,
                        'summary' => $this->summary($rooms),
                        'rooms' => $rooms->filter(fn (array $room): bool => $this->matches($room, $filters))
                            ->values()->all(),
                    ];
                })
                ->filter(fn (array $floor): bool => $floor['rooms'] !== [])
                ->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function roomPayload(Room $room, bool $isToday, bool $isFuture): array
    {
        $checkedIn = $room->bookings->firstWhere('status', BookingStatusEnum::CheckedIn);
        $checkedOut = $isToday ? null : $room->bookings->firstWhere('status', BookingStatusEnum::CheckedOut);
        $reserved = $room->bookings->firstWhere('status', BookingStatusEnum::Reserved);
        $booking = $checkedIn ?? $checkedOut ?? $reserved;
        $status = match (true) {
            $checkedIn !== null, $checkedOut !== null => RoomStatusEnum::Occupied,
            ($isToday || $isFuture) && in_array($room->status, [RoomStatusEnum::Maintenance, RoomStatusEnum::OutOfService], true) => $room->status,
            $isToday && in_array($room->status, [RoomStatusEnum::Occupied, RoomStatusEnum::Cleaning, RoomStatusEnum::Dirty], true) => $room->status,
            $reserved !== null => RoomStatusEnum::Reserved,
            default => RoomStatusEnum::Available,
        };

        $floor = preg_match('/^(?:Room\s+)?([0-9]{1,3})[0-9]{2}$/i', trim($room->name), $matches)
            ? (int) $matches[1]
            : null;

        return [
            'id' => $room->id,
            'name' => $room->name,
            'floor' => $floor,
            'room_category_id' => $room->room_category_id,
            'room_category' => $room->roomCategory?->only(['id', 'name']),
            'price' => $room->price,
            'status' => $status->value,
            'current_booking' => $booking ? DailyRoomBoardBookingResource::make($booking)->resolve() : null,
            'bookings' => DailyRoomBoardBookingResource::collection($room->bookings)->resolve(),
        ];
    }

    /**
     * @param  array<string, mixed>  $room
     * @param  array<string, mixed>  $filters
     */
    private function matches(array $room, array $filters): bool
    {
        if ((isset($filters['floor']) && $room['floor'] !== (int) $filters['floor'])
            || (isset($filters['room_category_id']) && $room['room_category_id'] !== (int) $filters['room_category_id'])
            || (isset($filters['status']) && $room['status'] !== $filters['status'])) {
            return false;
        }

        $search = $filters['search'] ?? null;

        return $search === null
            || Str::contains($room['name'], $search, ignoreCase: true)
            || collect($room['bookings'])->contains(fn (array $booking): bool => Str::contains($booking['guest_name'], $search, ignoreCase: true)
                || Str::contains($booking['guest_phone'], $search, ignoreCase: true));
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rooms
     * @return array<string, int|float>
     */
    private function summary(Collection $rooms): array
    {
        $total = $rooms->count();
        $counts = $rooms->countBy('status');
        $occupied = $counts->get(RoomStatusEnum::Occupied->value, 0);

        return [
            'total_count' => $total,
            'occupied_count' => $occupied,
            'available_count' => $counts->get(RoomStatusEnum::Available->value, 0),
            'reserved_count' => $counts->get(RoomStatusEnum::Reserved->value, 0),
            'housekeeping_count' => $counts->get(RoomStatusEnum::Dirty->value, 0) + $counts->get(RoomStatusEnum::Cleaning->value, 0),
            'maintenance_count' => $counts->get(RoomStatusEnum::Maintenance->value, 0),
            'out_of_service_count' => $counts->get(RoomStatusEnum::OutOfService->value, 0),
            'occupancy_percentage' => $total === 0 ? 0 : round(100 * $occupied / $total, 1),
        ];
    }
}

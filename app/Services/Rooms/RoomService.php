<?php

namespace App\Services\Rooms;

use App\Enums\BookingStatusEnum;
use App\Enums\RoomStatusEnum;
use App\Http\Resources\Rooms\RoomResource;
use App\Models\Room;
use App\Models\ServiceOrder;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RoomService
{
    public function paginate(array $filters = []): LengthAwarePaginator|Collection
    {
        $query = Room::query()
            ->with(['roomCategory', 'beds', 'miniBar'])
            ->filter($filters)
            ->latest();

        if (! isset($filters['page'])) {
            return $query->get();
        }

        return $query->paginate((int) ($filters['per_page'] ?? 15));
    }

    public function posPaginate(array $filters = []): LengthAwarePaginator|Collection
    {
        $date = isset($filters['date']) ? Carbon::parse($filters['date']) : now();

        $query = Room::query()
            ->with([
                'roomCategory',
                'miniBar',
                'bookings' => fn ($query) => $query
                    ->withOrderAmounts()
                    ->whereIn('status', [BookingStatusEnum::Reserved->value, BookingStatusEnum::CheckedIn->value])
                    ->where('expected_check_in_at', '<', $date->copy()->endOfDay())
                    ->where('expected_check_out_at', '>', $date->copy()->startOfDay())
                    ->orderBy('expected_check_in_at'),
            ])
            ->filter($filters)
            ->latest();

        if (! isset($filters['page'])) {
            return $query->get();
        }

        return $query->paginate((int) ($filters['per_page'] ?? 15));
    }

    public function save(array $data, ?User $actor = null): RoomResource
    {
        return DB::transaction(function () use ($data, $actor): RoomResource {
            $room = isset($data['id'])
                ? Room::query()->lockForUpdate()->findOrFail($data['id'])
                : new Room;

            $values = [
                'name' => $data['name'],
                'room_category_id' => $data['room_category_id'],
                'price' => $data['price'],
            ];

            if (isset($data['status']) || ! $room->exists) {
                $values['status'] = $data['status'] ?? RoomStatusEnum::Available->value;
            }
            if ($actor) {
                $values[$room->exists ? 'updated_by' : 'created_by'] = $actor->id;
            }
            $room->fill($values)->save();

            $bedTypes = collect($data['room_beds'])->pluck('bed_type')->all();
            $room->beds()->whereNotIn('bed_type', $bedTypes)->delete();

            foreach ($data['room_beds'] as $bedData) {
                $room->beds()->updateOrCreate(
                    ['bed_type' => $bedData['bed_type']],
                    ['qty' => $bedData['qty']],
                );
            }

            return new RoomResource($room->refresh()->load(['roomCategory', 'beds', 'miniBar']));
        });
    }

    public function delete(Room $room, ?User $actor = null): void
    {
        DB::transaction(function () use ($room, $actor): void {
            $room = Room::query()->lockForUpdate()->findOrFail($room->id);
            $miniBar = $room->miniBar()->lockForUpdate()->firstOrFail();

            if ($miniBar->stockBalances()->where('quantity', '!=', 0)->exists()
                || ServiceOrder::query()->where('warehouse_id', $miniBar->id)->open()->exists()) {
                throw ValidationException::withMessages([
                    'room' => ['Clear the mini bar stock and resolve its open orders before deleting the room.'],
                ]);
            }

            if ($actor) {
                $room->forceFill(['deleted_by' => $actor->id])->save();
            }

            $room->delete();
            $miniBar->update(['is_active' => false]);
        });
    }

    public function updateStatus(Room $room, string $status, ?User $actor = null): RoomResource
    {
        return DB::transaction(function () use ($room, $status, $actor): RoomResource {
            $values = ['status' => $status];

            if ($actor) {
                $values['updated_by'] = $actor->id;
            }

            $room->update($values);

            return new RoomResource($room->refresh()->load(['roomCategory', 'beds', 'miniBar']));
        });
    }

    public function restore(int $id, ?User $actor = null): RoomResource
    {
        return DB::transaction(function () use ($id, $actor): RoomResource {
            $room = Room::withTrashed()->lockForUpdate()->findOrFail($id);
            $room->restore();
            $room->miniBar()->firstOrFail()->update(['is_active' => true]);

            if ($actor) {
                $room->forceFill([
                    'updated_by' => $actor->id,
                    'deleted_by' => null,
                ])->save();
            }

            return new RoomResource($room->refresh()->load(['roomCategory', 'beds', 'miniBar']));
        });
    }
}

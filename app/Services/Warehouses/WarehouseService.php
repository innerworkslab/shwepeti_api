<?php

namespace App\Services\Warehouses;

use App\Enums\WarehouseTypeEnum;
use App\Http\Resources\Warehouses\WarehouseResource;
use App\Models\Room;
use App\Models\Warehouse;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WarehouseService
{
    public function paginate(array $filters = []): LengthAwarePaginator|Collection
    {
        $query = Warehouse::query()->filter($filters)->latest();

        if (! isset($filters['page'])) {
            return $query->where('is_active', true)->get();
        }

        return $query->paginate((int) ($filters['per_page'] ?? 15));
    }

    public function save(array $data): WarehouseResource
    {
        return DB::transaction(function () use ($data): WarehouseResource {
            $warehouse = isset($data['id'])
                ? Warehouse::query()->lockForUpdate()->findOrFail($data['id'])
                : new Warehouse;
            $type = isset($data['type'])
                ? WarehouseTypeEnum::from($data['type'])
                : ($warehouse->type ?? WarehouseTypeEnum::Other);
            $roomId = array_key_exists('room_id', $data) ? $data['room_id'] : $warehouse->room_id;

            if ($warehouse->exists && ($warehouse->type !== $type || $warehouse->room_id !== ($roomId === null ? null : (int) $roomId))) {
                throw ValidationException::withMessages(['type' => ['An existing warehouse cannot change its type or room.']]);
            }

            if ($type === WarehouseTypeEnum::MiniBar) {
                if ($roomId === null) {
                    throw ValidationException::withMessages(['room_id' => ['A mini bar must have a room.']]);
                }

                if (! $warehouse->exists) {
                    $room = Room::query()->lockForUpdate()->findOrFail($roomId);
                    if ($room->miniBar()->exists()) {
                        throw ValidationException::withMessages(['room_id' => ['This room already has a mini bar.']]);
                    }
                }

                if (array_key_exists('is_active', $data) && (bool) $data['is_active'] !== ($warehouse->is_active ?? true)) {
                    throw ValidationException::withMessages(['is_active' => ['Mini bar availability follows its room.']]);
                }
            } elseif ($roomId !== null) {
                throw ValidationException::withMessages(['room_id' => ['Only a mini bar can be linked to a room.']]);
            }

            $warehouse->fill([
                'code' => $data['code'],
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'is_active' => $data['is_active'] ?? $warehouse->is_active ?? true,
                'type' => $type,
                'room_id' => $roomId,
            ])->save();

            return new WarehouseResource($warehouse->refresh());
        });
    }

    public function delete(Warehouse $warehouse): void
    {
        if ($warehouse->type === WarehouseTypeEnum::MiniBar) {
            throw ValidationException::withMessages(['warehouse' => ['A room mini bar cannot be deleted.']]);
        }

        DB::transaction(fn () => $warehouse->delete());
    }

    public function toggleActive(Warehouse $warehouse, bool $isActive): WarehouseResource
    {
        return DB::transaction(function () use ($warehouse, $isActive): WarehouseResource {
            if ($warehouse->type === WarehouseTypeEnum::MiniBar) {
                throw ValidationException::withMessages(['is_active' => ['Mini bar availability follows its room.']]);
            }

            $warehouse->update(['is_active' => $isActive]);

            return new WarehouseResource($warehouse->refresh());
        });
    }
}

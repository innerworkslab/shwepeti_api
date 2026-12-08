<?php

namespace App\Services\ServiceOrders;

use App\Enums\BookingStatusEnum;
use App\Enums\RoomStatusEnum;
use App\Enums\ServiceOrderStatusEnum;
use App\Enums\ServiceOrderTypeEnum;
use App\Enums\WarehouseTypeEnum;
use App\Http\Resources\Pos\ServiceOrders\PosServiceOrderResource;
use App\Models\Booking;
use App\Models\Item;
use App\Models\ServiceOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Bookings\BookingService;
use App\Services\InventoryLedgers\InventoryLedgerService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ServiceOrderService
{
    public function __construct(
        private readonly InventoryLedgerService $inventoryLedgerService,
        private readonly BookingService $bookingService,
    ) {}

    public function paginate(array $filters = []): LengthAwarePaginator|Collection
    {
        $query = ServiceOrder::query()
            ->with(['booking' => fn ($query) => $query->withOrderAmounts(), 'room.roomCategory', 'warehouse', 'items.item.itemCategory'])
            ->filter($filters)
            ->latest();

        if (! isset($filters['page'])) {
            return $query->get();
        }

        return $query->paginate((int) ($filters['per_page'] ?? 15));
    }

    public function warehouses(int $bookingId): Collection
    {
        $booking = Booking::query()->with('room')->findOrFail($bookingId);
        $this->ensureOrderableBooking($booking);

        return Warehouse::query()->where('is_active', true)
            ->where(fn ($query) => $query->where('type', WarehouseTypeEnum::Other)
                ->orWhere('room_id', $booking->room_id))
            ->orderBy('type')->orderBy('name')->get();
    }

    public function create(array $data, ?User $actor = null): PosServiceOrderResource
    {
        return DB::transaction(function () use ($data, $actor): PosServiceOrderResource {
            $booking = Booking::query()->with('room')->lockForUpdate()->findOrFail($data['booking_id']);
            $this->ensureOrderableBooking($booking);

            $warehouse = $this->sourceWarehouse($booking, $data);
            $items = Item::query()->with('itemCategory')->where('is_active', true)
                ->findMany(array_column($data['items'], 'item_id'))->keyBy('id');

            $lines = collect($data['items'])->map(function (array $line) use ($data, $items): array {
                $item = $items->get($line['item_id']);
                if ($item === null) {
                    throw ValidationException::withMessages(['items' => ['One or more selected items are unavailable.']]);
                }

                if ($data['type'] !== ServiceOrderTypeEnum::Item->value) {
                    $this->ensureItemMatchesType($item, $data['type']);
                }

                $unitPrice = (float) ($item->price ?? 0);
                $qty = (int) $line['qty'];

                return [
                    'item_id' => $item->id,
                    'qty' => $qty,
                    'unit_price' => $unitPrice,
                    'total' => $unitPrice * $qty,
                    'note' => $line['note'] ?? null,
                ];
            });

            $subtotal = (float) $lines->sum('total');
            $discountAmount = (float) ($data['discount_amount'] ?? 0);
            $taxAmount = (float) ($data['tax_amount'] ?? 0);

            $serviceOrder = ServiceOrder::query()->create([
                'booking_id' => $booking->id,
                'room_id' => $booking->room_id,
                'warehouse_id' => $warehouse?->id,
                'order_no' => $this->nextOrderNo(),
                'type' => $data['type'],
                'status' => ServiceOrderStatusEnum::Pending,
                'subtotal' => $subtotal,
                'discount_amount' => $discountAmount,
                'tax_amount' => $taxAmount,
                'total_amount' => max(0, $subtotal - $discountAmount + $taxAmount),
                'note' => $data['note'] ?? null,
                'created_by' => $actor?->id,
            ]);

            $serviceOrder->items()->createMany($lines->all());

            return $this->resource($serviceOrder);
        }, attempts: 3);
    }

    public function updateStatus(ServiceOrder $serviceOrder, string $status, ?User $actor = null): PosServiceOrderResource
    {
        return DB::transaction(function () use ($serviceOrder, $status, $actor): PosServiceOrderResource {
            $booking = $serviceOrder->booking()->with('room')->lockForUpdate()->first();
            $serviceOrder = ServiceOrder::query()->lockForUpdate()->findOrFail($serviceOrder->id);

            if ($serviceOrder->stock_posted_at !== null && $status === ServiceOrderStatusEnum::Completed->value) {
                return $this->resource($serviceOrder);
            }

            $this->ensureStatusTransition($serviceOrder, $status);
            $postedAt = null;

            if ($serviceOrder->warehouse_id !== null && $status === ServiceOrderStatusEnum::Completed->value) {
                $this->ensureOrderableBooking($booking);
                $warehouse = $serviceOrder->warehouse()->lockForUpdate()->firstOrFail();

                if (! $warehouse->is_active || ($warehouse->type === WarehouseTypeEnum::MiniBar && $warehouse->room_id !== $booking->room_id)) {
                    throw ValidationException::withMessages(['warehouse_id' => ['The selected warehouse is no longer available for this booking.']]);
                }

                $postedAt = now();
                $this->inventoryLedgerService->postServiceOrder($serviceOrder, $postedAt, $actor);
            }

            $serviceOrder->update([
                'status' => $status,
                'stock_posted_at' => $postedAt,
                'updated_by' => $actor?->id,
            ]);

            if ($postedAt !== null) {
                $booking->update(['balance_amount' => $this->bookingService->balanceAmount($booking)]);
            }

            return $this->resource($serviceOrder);
        }, attempts: 3);
    }

    public function resource(ServiceOrder $serviceOrder): PosServiceOrderResource
    {
        return new PosServiceOrderResource($serviceOrder->load([
            'booking' => fn ($query) => $query->withOrderAmounts(),
            'room.roomCategory',
            'warehouse',
            'items.item.itemCategory',
        ]));
    }

    /** @param array{warehouse_type?: string, warehouse_id?: int|string|null} $data */
    private function sourceWarehouse(Booking $booking, array $data): ?Warehouse
    {
        $type = $data['warehouse_type'] ?? null;
        if ($type === null) {
            return null;
        }

        $query = Warehouse::query()->where('type', $type)->where('is_active', true);
        $warehouse = $type === WarehouseTypeEnum::MiniBar->value
            ? $query->where('room_id', $booking->room_id)->lockForUpdate()->first()
            : $query->whereKey($data['warehouse_id'])->lockForUpdate()->first();

        if ($warehouse === null) {
            throw ValidationException::withMessages(['warehouse_id' => ['Select an active warehouse of the requested type.']]);
        }

        return $warehouse;
    }

    private function ensureOrderableBooking(?Booking $booking): void
    {
        if ($booking?->status !== BookingStatusEnum::CheckedIn || $booking->room?->status !== RoomStatusEnum::Occupied) {
            throw ValidationException::withMessages([
                'booking_id' => ['Service orders can only be added to checked-in bookings with occupied rooms.'],
            ]);
        }
    }

    private function ensureStatusTransition(ServiceOrder $serviceOrder, string $status): void
    {
        $current = $serviceOrder->status;

        if ($serviceOrder->warehouse_id !== null) {
            if ($current === ServiceOrderStatusEnum::Pending && $status === ServiceOrderStatusEnum::Completed->value) {
                return;
            }

            if ($current === ServiceOrderStatusEnum::Processing && $status === ServiceOrderStatusEnum::Cancelled->value) {
                return;
            }
        }

        $allowed = match ($current) {
            ServiceOrderStatusEnum::Pending => [
                ServiceOrderStatusEnum::Processing->value,
                ServiceOrderStatusEnum::Cancelled->value,
            ],
            ServiceOrderStatusEnum::Processing => [
                ServiceOrderStatusEnum::Completed->value,
            ],
            default => [],
        };

        if (! in_array($status, $allowed, true)) {
            throw ValidationException::withMessages([
                'status' => ['Invalid service order status transition.'],
            ]);
        }
    }

    private function ensureItemMatchesType(Item $item, string $type): void
    {
        $categoryCode = $item->itemCategory?->code;
        $expectedCode = match ($type) {
            ServiceOrderTypeEnum::Amenity->value => 'AMENITIES',
            ServiceOrderTypeEnum::Laundry->value => 'LAUNDRY',
            default => null,
        };

        if ($categoryCode !== $expectedCode) {
            throw ValidationException::withMessages([
                'items' => ['One or more selected items do not match the service order type.'],
            ]);
        }
    }

    private function nextOrderNo(): string
    {
        return 'SO-'.now()->format('YmdHis').'-'.str_pad((string) random_int(1, 999), 3, '0', STR_PAD_LEFT);
    }
}

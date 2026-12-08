<?php

namespace App\Services\Bookings;

use App\Enums\BookingChargeTypeEnum;
use App\Enums\BookingPaymentTypeEnum;
use App\Enums\BookingStatusEnum;
use App\Enums\BookingTypeEnum;
use App\Enums\CashbookTransactionTypeEnum;
use App\Enums\FoodOrderStatusEnum;
use App\Enums\RoomStatusEnum;
use App\Enums\ServiceOrderStatusEnum;
use App\Enums\WarehouseTypeEnum;
use App\Http\Resources\Pos\Bookings\PosBookingResource;
use App\Models\Booking;
use App\Models\BookingPayment;
use App\Models\Room;
use App\Models\User;
use App\Services\CashbookTransactions\CashbookTransactionService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BookingService
{
    public function __construct(private readonly CashbookTransactionService $cashbookTransactionService) {}

    public function paginate(array $filters = []): LengthAwarePaginator|Collection
    {
        $query = Booking::query()
            ->with(['room.roomCategory', 'room.miniBar', 'payments'])
            ->withOrderAmounts()
            ->filter($filters)
            ->latest();

        if (! isset($filters['page'])) {
            return $query->get();
        }

        return $query->paginate((int) ($filters['per_page'] ?? 15));
    }

    public function detail(Booking $booking): PosBookingResource
    {
        $history = DB::table('booking_room_changes')
            ->where('booking_id', $booking->id)
            ->orderBy('id')
            ->get();

        return PosBookingResource::make($booking->load($this->detailRelations()))->withRoomChanges($history);
    }

    public function create(array $data, ?User $actor = null): PosBookingResource
    {
        return DB::transaction(function () use ($data, $actor): PosBookingResource {
            /** @var Room $room */
            $room = Room::query()->lockForUpdate()->findOrFail($data['room_id']);

            $expectedCheckInAt = Carbon::parse($data['expected_check_in_at']);
            $expectedCheckOutAt = Carbon::parse($data['expected_check_out_at']);
            $chargeType = $data['charge_type'] ?? BookingChargeTypeEnum::Day->value;
            $bookingType = $data['booking_type'] ?? null;
            $checkInNow = filter_var($data['check_in_now'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $bookingType ??= $checkInNow ? BookingTypeEnum::WalkIn->value : BookingTypeEnum::Reservation->value;
            $checkInNow = $bookingType === BookingTypeEnum::WalkIn->value || $checkInNow;

            if ($bookingType === BookingTypeEnum::Reservation->value && ! $expectedCheckInAt->isSameDay($expectedCheckOutAt)) {
                $expectedCheckInAt = $this->reservationCheckInAt($expectedCheckInAt);
                $expectedCheckOutAt = $this->reservationCheckOutAt($expectedCheckOutAt);
            }

            $this->ensureExpectedCheckoutAfterCheckin($expectedCheckInAt, $expectedCheckOutAt);
            if ($checkInNow) {
                $this->ensureRoomHasNoCheckedInBooking($room);
            }

            $this->ensureRoomCanAcceptBooking($room);
            $this->ensureRoomHasNoBookingOverlap($room, $expectedCheckInAt, $expectedCheckOutAt);

            $nights = $this->billableNights($expectedCheckInAt, $expectedCheckOutAt);
            $roomRate = (float) $room->price;
            $sessionRate = isset($data['session_rate']) ? (float) $data['session_rate'] : null;
            $subtotal = $chargeType === BookingChargeTypeEnum::Session->value ? (float) $sessionRate : $roomRate * $nights;
            $discountAmount = (float) ($data['discount_amount'] ?? 0);
            $taxAmount = (float) ($data['tax_amount'] ?? 0);
            $serviceChargeAmount = (float) ($data['service_charge_amount'] ?? 0);
            $totalAmount = $this->roomTotal($subtotal, $discountAmount, $taxAmount, $serviceChargeAmount);
            $depositAmount = (float) data_get($data, 'deposit.amount', 0);
            $paidAmount = min($depositAmount, $totalAmount);
            $balanceAmount = max(0, $totalAmount - $paidAmount);

            if ($depositAmount > 0 && $bookingType !== BookingTypeEnum::Reservation->value) {
                throw ValidationException::withMessages([
                    'deposit.amount' => ['Deposit payments can only be added to reservation bookings.'],
                ]);
            }

            if ($depositAmount > $totalAmount) {
                throw ValidationException::withMessages([
                    'deposit.amount' => ['Deposit amount cannot be greater than the booking total.'],
                ]);
            }

            $booking = Booking::query()->create([
                'booking_no' => $this->nextBookingNo(),
                'room_id' => $room->id,
                'booking_type' => $bookingType,
                'charge_type' => $chargeType,
                'guest_name' => $data['guest_name'],
                'guest_phone' => $data['guest_phone'] ?? null,
                'guest_email' => $data['guest_email'] ?? null,
                'expected_check_in_at' => $expectedCheckInAt,
                'expected_check_out_at' => $expectedCheckOutAt,
                'checked_in_at' => $checkInNow ? now() : null,
                'status' => $checkInNow ? BookingStatusEnum::CheckedIn : BookingStatusEnum::Reserved,
                'guest_count' => $data['guest_count'] ?? 1,
                'room_rate' => $roomRate,
                'session_hours' => $chargeType === BookingChargeTypeEnum::Session->value ? $data['session_hours'] : null,
                'session_rate' => $chargeType === BookingChargeTypeEnum::Session->value ? $sessionRate : null,
                'subtotal' => $subtotal,
                'discount_amount' => $discountAmount,
                'tax_amount' => $taxAmount,
                'tax_percentage' => $data['tax_percentage'] ?? 0,
                'service_charge_percentage' => $data['service_charge_percentage'] ?? 0,
                'service_charge_amount' => $serviceChargeAmount,
                'total_amount' => $totalAmount,
                'paid_amount' => $paidAmount,
                'balance_amount' => $balanceAmount,
                'note' => $data['note'] ?? null,
                'created_by' => $actor?->id,
                'checked_in_by' => $checkInNow ? $actor?->id : null,
            ]);

            if ($depositAmount > 0) {
                $this->recordPayment([
                    'booking_id' => $booking->id,
                    'cashbook_id' => (int) data_get($data, 'deposit.cashbook_id'),
                    'payment_type' => BookingPaymentTypeEnum::Deposit->value,
                    'payment_method' => (string) data_get($data, 'deposit.payment_method'),
                    'amount' => $depositAmount,
                    'paid_at' => data_get($data, 'deposit.paid_at') ? Carbon::parse(data_get($data, 'deposit.paid_at')) : now(),
                    'note' => data_get($data, 'deposit.note'),
                ], $actor);
            }

            $room->update([
                'status' => $checkInNow ? RoomStatusEnum::Occupied : RoomStatusEnum::Reserved,
                'updated_by' => $actor?->id,
            ]);

            return new PosBookingResource($booking->refresh()->load($this->detailRelations()));
        }, attempts: 3);
    }

    public function updateAmount(int $bookingId, ?float $requestedBalanceAmount, ?User $actor = null): PosBookingResource
    {
        return DB::transaction(function () use ($bookingId, $requestedBalanceAmount, $actor): PosBookingResource {
            $booking = Booking::query()->lockForUpdate()->findOrFail($bookingId);

            if (! in_array($booking->status, [BookingStatusEnum::Reserved, BookingStatusEnum::CheckedIn], true)) {
                throw ValidationException::withMessages([
                    'id' => ['Only reserved or checked-in bookings can have their amounts updated.'],
                ]);
            }

            $booking->load($this->detailRelations());
            $baseRoomTotal = $this->baseRoomTotal($booking);

            if ($requestedBalanceAmount !== null) {
                $adjustedRoomTotal = round($requestedBalanceAmount + (float) $booking->paid_amount - $this->orderAmount($booking), 2);
                $adjustmentAmount = round($adjustedRoomTotal - $baseRoomTotal, 2);

                if (abs($adjustedRoomTotal) >= 1e16 || abs($adjustmentAmount) >= 1e16) {
                    throw ValidationException::withMessages([
                        'balance_amount' => ['The resulting booking adjustment exceeds the supported amount.'],
                    ]);
                }

                $booking->balance_adjustment_amount = $adjustmentAmount;
            }

            $booking->total_amount = round($baseRoomTotal + (float) $booking->balance_adjustment_amount, 2);
            $booking->update([
                'balance_amount' => $this->balanceAmount($booking),
                'updated_by' => $actor?->id,
            ]);

            return new PosBookingResource($booking);
        });
    }

    public function changeRoom(int $bookingId, int $roomId, ?string $reason, ?User $actor = null): PosBookingResource
    {
        return DB::transaction(function () use ($bookingId, $roomId, $reason, $actor): PosBookingResource {
            $booking = Booking::query()->lockForUpdate()->findOrFail($bookingId);

            if (! in_array($booking->status, [BookingStatusEnum::Reserved, BookingStatusEnum::CheckedIn], true)) {
                throw ValidationException::withMessages([
                    'id' => ['Only reserved or checked-in bookings can change rooms.'],
                ]);
            }

            $sourceRoomId = (int) $booking->room_id;
            if ($sourceRoomId === $roomId) {
                return $this->detail($booking);
            }

            if ($booking->serviceOrders()->open()
                ->whereHas('warehouse', fn ($query) => $query->where('type', WarehouseTypeEnum::MiniBar))->exists()) {
                throw ValidationException::withMessages([
                    'room_id' => ['Confirm or cancel open mini bar orders before changing rooms.'],
                ]);
            }

            $rooms = Room::query()->whereIn('id', [$sourceRoomId, $roomId])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $sourceRoom = $rooms->get($sourceRoomId);
            $destinationRoom = $rooms->get($roomId);

            if ($destinationRoom === null || ! in_array($destinationRoom->status, [RoomStatusEnum::Available, RoomStatusEnum::Reserved], true)) {
                throw ValidationException::withMessages([
                    'room_id' => ['This room is not available for booking.'],
                ]);
            }

            $changedAt = now();
            $checkedIn = $booking->status === BookingStatusEnum::CheckedIn;
            $this->ensureRoomHasNoCheckedInBooking($destinationRoom);
            $this->ensureRoomHasNoBookingOverlap(
                $destinationRoom,
                $checkedIn ? $changedAt : $booking->expected_check_in_at,
                $checkedIn ? $booking->expected_check_out_at->max($changedAt->copy()->addSecond()) : $booking->expected_check_out_at,
            );

            $previousRate = $booking->room_rate;
            $previousSubtotal = $booking->subtotal;
            $booking->subtotal = $this->subtotalAfterRoomChange($booking, $destinationRoom, $changedAt);
            $booking->room_rate = $destinationRoom->price;
            $booking->total_amount = round($this->baseRoomTotal($booking) + (float) $booking->balance_adjustment_amount, 2);
            $booking->update([
                'room_id' => $destinationRoom->id,
                'balance_amount' => $this->balanceAmount($booking),
                'updated_by' => $actor?->id,
            ]);

            if ($checkedIn) {
                $this->moveOpenOrders($booking, $destinationRoom, $actor);
                $sourceRoom?->update(['status' => RoomStatusEnum::Dirty, 'updated_by' => $actor?->id]);
            } elseif ($sourceRoom !== null) {
                $this->releaseRoomReservation($sourceRoom, $actor);
            }

            $destinationRoom->update([
                'status' => $checkedIn ? RoomStatusEnum::Occupied : RoomStatusEnum::Reserved,
                'updated_by' => $actor?->id,
            ]);

            DB::table('booking_room_changes')->insert([
                'booking_id' => $booking->id,
                'from_room_id' => $sourceRoomId,
                'to_room_id' => $destinationRoom->id,
                'changed_at' => $changedAt,
                'changed_by' => $actor?->id,
                'from_room_rate' => $previousRate,
                'to_room_rate' => $booking->room_rate,
                'subtotal_before' => $previousSubtotal,
                'subtotal_after' => $booking->subtotal,
                'reason' => $reason,
            ]);

            return $this->detail($booking);
        }, attempts: 3);
    }

    public function checkIn(Booking $booking, ?User $actor = null): PosBookingResource
    {
        return DB::transaction(function () use ($booking, $actor): PosBookingResource {
            $booking = Booking::query()->lockForUpdate()->findOrFail($booking->id);

            if ($booking->status !== BookingStatusEnum::Reserved) {
                throw ValidationException::withMessages([
                    'booking' => ['Only reserved bookings can be checked in.'],
                ]);
            }

            $room = Room::query()->lockForUpdate()->findOrFail($booking->room_id);
            $this->ensureRoomHasNoCheckedInBooking($room);

            $booking->update([
                'status' => BookingStatusEnum::CheckedIn,
                'checked_in_at' => now(),
                'checked_in_by' => $actor?->id,
                'updated_by' => $actor?->id,
            ]);

            $room->update([
                'status' => RoomStatusEnum::Occupied,
                'updated_by' => $actor?->id,
            ]);

            return new PosBookingResource($booking->refresh()->load($this->detailRelations()));
        }, attempts: 3);
    }

    public function checkOut(Booking $booking, ?User $actor = null): PosBookingResource
    {
        return DB::transaction(function () use ($booking, $actor): PosBookingResource {
            $booking = Booking::query()->with('room')->lockForUpdate()->findOrFail($booking->id);

            if ($booking->status !== BookingStatusEnum::CheckedIn) {
                throw ValidationException::withMessages([
                    'booking' => ['Only checked-in bookings can be checked out.'],
                ]);
            }

            $this->ensureWarehouseOrdersResolved($booking);

            $booking->update([
                'status' => BookingStatusEnum::CheckedOut,
                'checked_out_at' => now(),
                'checked_out_by' => $actor?->id,
                'updated_by' => $actor?->id,
            ]);

            $booking->room->update([
                'status' => RoomStatusEnum::Dirty,
                'updated_by' => $actor?->id,
            ]);

            return new PosBookingResource($booking->refresh()->load($this->detailRelations()));
        });
    }

    public function checkoutWithPayment(Booking $booking, array $data, ?User $actor = null): PosBookingResource
    {
        return DB::transaction(function () use ($booking, $data, $actor): PosBookingResource {
            $booking = Booking::query()
                ->with(['room', 'foodOrders', 'serviceOrders'])
                ->lockForUpdate()
                ->findOrFail($booking->id);

            if ($booking->status !== BookingStatusEnum::CheckedIn) {
                throw ValidationException::withMessages([
                    'booking' => ['Only checked-in bookings can be checked out.'],
                ]);
            }

            $this->ensureWarehouseOrdersResolved($booking);

            $booking->fill(collect($data)->only([
                'tax_percentage',
                'tax_amount',
                'service_charge_percentage',
                'service_charge_amount',
            ])->all());
            $booking->total_amount = round($this->baseRoomTotal($booking) + (float) $booking->balance_adjustment_amount, 2);

            $amount = (float) $data['amount'];
            $balanceAmount = $this->balanceAmount($booking);

            if ($amount < $balanceAmount) {
                throw ValidationException::withMessages([
                    'amount' => ['Checkout payment must cover the remaining balance.'],
                ]);
            }

            $this->recordPayment([
                'booking_id' => $booking->id,
                'cashbook_id' => $data['cashbook_id'],
                'payment_type' => BookingPaymentTypeEnum::Checkout->value,
                'payment_method' => $data['payment_method'],
                'amount' => $amount,
                'paid_at' => isset($data['paid_at']) ? Carbon::parse($data['paid_at']) : now(),
                'note' => $data['note'] ?? null,
            ], $actor);

            $paidAmount = (float) $booking->paid_amount + $amount;

            $booking->update([
                'paid_amount' => $paidAmount,
                'balance_amount' => max(0, $this->payableAmount($booking) - $paidAmount),
                'status' => BookingStatusEnum::CheckedOut,
                'checked_out_at' => now(),
                'checked_out_by' => $actor?->id,
                'updated_by' => $actor?->id,
            ]);

            $booking->room->update([
                'status' => RoomStatusEnum::Dirty,
                'updated_by' => $actor?->id,
            ]);

            return new PosBookingResource($booking->refresh()->load($this->detailRelations()));
        });
    }

    public function addPartialPayment(Booking $booking, array $data, ?User $actor = null): PosBookingResource
    {
        return DB::transaction(function () use ($booking, $data, $actor): PosBookingResource {
            $booking = Booking::query()
                ->with(['room', 'foodOrders', 'serviceOrders'])
                ->lockForUpdate()
                ->findOrFail($booking->id);

            if ($booking->status !== BookingStatusEnum::CheckedIn) {
                throw ValidationException::withMessages([
                    'booking' => ['Only checked-in bookings can receive partial payments.'],
                ]);
            }

            $amount = (float) $data['amount'];
            $balanceAmount = $this->balanceAmount($booking);

            if ($amount > $balanceAmount) {
                throw ValidationException::withMessages([
                    'amount' => ['Partial payment cannot be greater than the remaining balance.'],
                ]);
            }

            $this->recordPayment([
                'booking_id' => $booking->id,
                'cashbook_id' => $data['cashbook_id'],
                'payment_type' => BookingPaymentTypeEnum::Partial->value,
                'payment_method' => $data['payment_method'],
                'amount' => $amount,
                'paid_at' => isset($data['paid_at']) ? Carbon::parse($data['paid_at']) : now(),
                'note' => $data['note'] ?? null,
            ], $actor);

            $paidAmount = (float) $booking->paid_amount + $amount;

            $booking->update([
                'paid_amount' => $paidAmount,
                'balance_amount' => max(0, $this->payableAmount($booking) - $paidAmount),
                'updated_by' => $actor?->id,
            ]);

            return new PosBookingResource($booking->refresh()->load($this->detailRelations()));
        });
    }

    public function cancel(Booking $booking, ?User $actor = null): PosBookingResource
    {
        return DB::transaction(function () use ($booking, $actor): PosBookingResource {
            $booking = Booking::query()->lockForUpdate()->findOrFail($booking->id);

            if ($booking->status !== BookingStatusEnum::Reserved) {
                throw ValidationException::withMessages([
                    'booking' => ['Only reserved bookings can be cancelled.'],
                ]);
            }

            $room = Room::query()->lockForUpdate()->findOrFail($booking->room_id);
            $booking->update([
                'status' => BookingStatusEnum::Cancelled,
                'updated_by' => $actor?->id,
            ]);

            $this->releaseRoomReservation($room, $actor);

            return new PosBookingResource($booking->refresh()->load($this->detailRelations()));
        }, attempts: 3);
    }

    private function releaseRoomReservation(Room $room, ?User $actor): void
    {
        if ($room->status !== RoomStatusEnum::Reserved) {
            return;
        }

        $activeStatuses = $room->bookings()
            ->whereIn('status', [BookingStatusEnum::Reserved, BookingStatusEnum::CheckedIn])
            ->distinct()
            ->pluck('status');

        $roomStatus = match (true) {
            $activeStatuses->containsStrict(BookingStatusEnum::CheckedIn) => RoomStatusEnum::Occupied,
            $activeStatuses->containsStrict(BookingStatusEnum::Reserved) => RoomStatusEnum::Reserved,
            default => RoomStatusEnum::Available,
        };

        if ($roomStatus !== $room->status) {
            $room->update(['status' => $roomStatus, 'updated_by' => $actor?->id]);
        }
    }

    private function moveOpenOrders(Booking $booking, Room $destination, ?User $actor): void
    {
        $attributes = ['room_id' => $destination->id, 'updated_by' => $actor?->id];

        $booking->foodOrders()->whereIn('status', [FoodOrderStatusEnum::Pending, FoodOrderStatusEnum::Preparing])
            ->update($attributes);
        $booking->serviceOrders()->whereIn('status', [ServiceOrderStatusEnum::Pending, ServiceOrderStatusEnum::Processing])
            ->update($attributes);
    }

    private function ensureWarehouseOrdersResolved(Booking $booking): void
    {
        if ($booking->serviceOrders()->open()->whereNotNull('warehouse_id')->exists()) {
            throw ValidationException::withMessages([
                'booking' => ['Confirm or cancel open warehouse service orders before checking out.'],
            ]);
        }
    }

    private function billableNights(Carbon $checkInAt, Carbon $checkOutAt): int
    {
        return max(1, (int) ceil($checkInAt->diffInDays($checkOutAt)));
    }

    private function subtotalAfterRoomChange(Booking $booking, Room $destination, Carbon $changedAt): float
    {
        if ($booking->charge_type === BookingChargeTypeEnum::Session) {
            return (float) $booking->subtotal;
        }

        $nights = $this->billableNights($booking->expected_check_in_at, $booking->expected_check_out_at);
        if ($booking->status === BookingStatusEnum::Reserved) {
            return (float) $destination->price * $nights;
        }

        $elapsedNights = max(0, (int) $booking->expected_check_in_at->copy()->startOfDay()
            ->diffInDays($changedAt->copy()->startOfDay()));
        $remainingNights = max(0, $nights - $elapsedNights);

        return round((float) $booking->subtotal + ((float) $destination->price - (float) $booking->room_rate) * $remainingNights, 2);
    }

    /**
     * @return array<int, string>
     */
    private function detailRelations(): array
    {
        return [
            'room.roomCategory',
            'room.miniBar',
            'payments',
            'foodOrders.items.menu.menuCategory',
            'serviceOrders.items.item.itemCategory',
            'serviceOrders.warehouse',
        ];
    }

    private function roomTotal(float $subtotal, float $discountAmount, float $taxAmount, float $serviceChargeAmount): float
    {
        return max(0, $subtotal - $discountAmount + $taxAmount + $serviceChargeAmount);
    }

    private function baseRoomTotal(Booking $booking): float
    {
        return $this->roomTotal(
            (float) $booking->subtotal,
            (float) $booking->discount_amount,
            (float) $booking->tax_amount,
            (float) $booking->service_charge_amount,
        );
    }

    private function payableAmount(Booking $booking): float
    {
        return (float) $booking->total_amount + $this->orderAmount($booking);
    }

    private function orderAmount(Booking $booking): float
    {
        return $this->foodOrderAmount($booking) + $this->serviceOrderAmount($booking);
    }

    public function balanceAmount(Booking $booking): float
    {
        return max(0, round($this->payableAmount($booking) - (float) $booking->paid_amount, 2));
    }

    private function foodOrderAmount(Booking $booking): float
    {
        if (! $booking->relationLoaded('foodOrders')) {
            $booking->load('foodOrders');
        }

        return (float) $booking->foodOrders
            ->reject(fn ($foodOrder) => $foodOrder->status === FoodOrderStatusEnum::Cancelled)
            ->sum(fn ($foodOrder) => (float) $foodOrder->total_amount);
    }

    private function serviceOrderAmount(Booking $booking): float
    {
        if (! $booking->relationLoaded('serviceOrders')) {
            $booking->load('serviceOrders');
        }

        return (float) $booking->serviceOrders
            ->filter(fn ($serviceOrder) => $serviceOrder->isBillable())
            ->sum(fn ($serviceOrder) => (float) $serviceOrder->total_amount);
    }

    private function nextBookingNo(): string
    {
        return 'BK-'.now()->format('YmdHis').'-'.str_pad((string) random_int(1, 999), 3, '0', STR_PAD_LEFT);
    }

    private function reservationCheckInAt(Carbon $date): Carbon
    {
        return $date->copy()->setTime(12, 30);
    }

    private function reservationCheckOutAt(Carbon $date): Carbon
    {
        return $date->copy()->setTime(11, 30);
    }

    private function ensureExpectedCheckoutAfterCheckin(Carbon $expectedCheckInAt, Carbon $expectedCheckOutAt): void
    {

        if ($expectedCheckOutAt->gt($expectedCheckInAt)) {
            return;
        }

        throw ValidationException::withMessages([
            'expected_check_out_at' => ['The expected check out time must be after the expected check in time.'],
        ]);
    }

    private function ensureRoomCanAcceptBooking(Room $room): void
    {
        if (in_array($room->status, [RoomStatusEnum::Available, RoomStatusEnum::Reserved], true)) {
            return;
        }

        if ($room->status === RoomStatusEnum::Occupied && $this->roomHasActiveBooking($room)) {
            return;
        }

        throw ValidationException::withMessages([
            'room_id' => ['This room is not available for booking.'],
        ]);
    }

    private function roomHasActiveBooking(Room $room): bool
    {
        return Booking::query()
            ->where('room_id', $room->id)
            ->whereIn('status', [BookingStatusEnum::Reserved->value, BookingStatusEnum::CheckedIn->value])
            ->exists();
    }

    private function ensureRoomHasNoCheckedInBooking(Room $room): void
    {
        $hasCheckedInBooking = Booking::query()
            ->where('room_id', $room->id)
            ->where('status', BookingStatusEnum::CheckedIn->value)
            ->lockForUpdate()
            ->exists();

        if ($hasCheckedInBooking) {
            throw ValidationException::withMessages([
                'room_id' => ['This room already has a checked-in booking. Please check out the current booking before checking in.'],
            ]);
        }
    }

    private function ensureRoomHasNoBookingOverlap(Room $room, Carbon $expectedCheckInAt, Carbon $expectedCheckOutAt): void
    {
        $hasOverlap = Booking::query()
            ->where('room_id', $room->id)
            ->whereIn('status', [BookingStatusEnum::Reserved->value, BookingStatusEnum::CheckedIn->value])
            ->where('expected_check_in_at', '<', $expectedCheckOutAt)
            ->where('expected_check_out_at', '>', $expectedCheckInAt)
            ->lockForUpdate()
            ->exists();

        if (! $hasOverlap) {
            return;
        }

        throw ValidationException::withMessages([
            'room_id' => ['This room already has a booking for the selected date and time.'],
        ]);
    }

    private function nextPaymentNo(): string
    {
        return 'BP-'.now()->format('YmdHis').'-'.str_pad((string) random_int(1, 999), 3, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array{
     *     booking_id:int,
     *     cashbook_id:int,
     *     payment_type:string,
     *     payment_method:string,
     *     amount:float,
     *     paid_at:Carbon,
     *     note:?string
     * }  $data
     */
    private function recordPayment(array $data, ?User $actor = null): BookingPayment
    {
        $payment = BookingPayment::query()->create([
            'booking_id' => $data['booking_id'],
            'cashbook_id' => $data['cashbook_id'],
            'payment_no' => $this->nextPaymentNo(),
            'payment_type' => $data['payment_type'],
            'payment_method' => $data['payment_method'],
            'amount' => $data['amount'],
            'paid_at' => $data['paid_at'],
            'note' => $data['note'],
            'created_by' => $actor?->id,
        ]);

        $this->cashbookTransactionService->post([
            'cashbook_id' => $payment->cashbook_id,
            'transaction_type' => CashbookTransactionTypeEnum::Income->value,
            'amount' => $payment->amount,
            'transaction_date' => $payment->paid_at->format('Y-m-d H:i:s'),
            'remark' => $this->paymentRemark($payment),
        ], $actor, $payment);

        return $payment;
    }

    private function paymentRemark(BookingPayment $payment): string
    {
        $type = $payment->payment_type instanceof BookingPaymentTypeEnum
            ? $payment->payment_type->value
            : (string) $payment->payment_type;

        return "Booking payment {$payment->payment_no} ({$type})";
    }
}

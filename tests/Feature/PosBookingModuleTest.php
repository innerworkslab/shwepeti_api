<?php

namespace Tests\Feature;

use App\Enums\BookingChargeTypeEnum;
use App\Enums\BookingPaymentTypeEnum;
use App\Enums\BookingStatusEnum;
use App\Enums\BookingTypeEnum;
use App\Enums\CashbookTransactionTypeEnum;
use App\Enums\CashbookTypeEnum;
use App\Enums\FoodOrderStatusEnum;
use App\Enums\PaymentMethodEnum;
use App\Enums\RoomBedTypeEnum;
use App\Enums\RoomStatusEnum;
use App\Enums\ServiceOrderStatusEnum;
use App\Enums\UserPortalAccessEnum;
use App\Enums\UserRoleEnum;
use App\Models\Booking;
use App\Models\Cashbook;
use App\Models\FoodOrder;
use App\Models\Room;
use App\Models\RoomCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PosBookingModuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_lists_rooms_for_pos_portal(): void
    {
        $category = RoomCategory::query()->create([
            'name' => 'Standard',
            'is_active' => true,
        ]);

        Room::query()->create([
            'name' => 'Room 101',
            'room_category_id' => $category->id,
            'price' => 100,
            'status' => RoomStatusEnum::Available->value,
        ]);

        $this->withHeaders($this->posAuthHeaders())
            ->getJson('/api/v1/pos/rooms')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Room 101')
            ->assertJsonPath('data.0.status', RoomStatusEnum::Available->value);
    }

    public function test_it_creates_a_pos_room_with_beds(): void
    {
        $category = RoomCategory::query()->create(['name' => 'Suite', 'is_active' => true]);
        $headers = $this->posAuthHeaders(['rooms.create']);

        $response = $this->withHeaders($headers)->postJson('/api/v1/pos/rooms', [
            'name' => 'Room 301',
            'room_category_id' => $category->id,
            'price' => 150,
            'room_beds' => [['bed_type' => RoomBedTypeEnum::KingBed->value, 'qty' => 1]],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.name', 'Room 301')
            ->assertJsonPath('data.status', RoomStatusEnum::Available->value)
            ->assertJsonPath('data.room_beds.0.bed_type', RoomBedTypeEnum::KingBed->value);
        $this->assertDatabaseHas('room_beds', [
            'room_id' => $response->json('data.id'),
            'bed_type' => RoomBedTypeEnum::KingBed->value,
            'qty' => 1,
        ]);
    }

    public function test_it_updates_pos_room_details_and_preserves_availability_status(): void
    {
        $room = $this->createAvailableRoom(['status' => RoomStatusEnum::Occupied->value]);
        $headers = $this->posAuthHeaders(['rooms.update', 'rooms.view']);

        $this->withHeaders($headers)->postJson('/api/v1/pos/rooms', [
            'id' => $room->id,
            'name' => $room->name,
            'room_category_id' => $room->room_category_id,
            'price' => 175,
            'status' => RoomStatusEnum::Available->value,
            'room_beds' => [['bed_type' => RoomBedTypeEnum::QueenBed->value, 'qty' => 2]],
        ])->assertOk()->assertJsonPath('data.id', $room->id);

        $this->withHeaders($headers)->getJson("/api/v1/pos/rooms/{$room->id}")
            ->assertOk()
            ->assertJsonPath('data.status', RoomStatusEnum::Occupied->value)
            ->assertJsonPath('data.room_beds.0.qty', 2);
        $this->assertDatabaseHas('rooms', ['id' => $room->id, 'price' => 175]);
    }

    public function test_it_updates_pos_room_status_with_status_permission(): void
    {
        $room = $this->createAvailableRoom(['status' => RoomStatusEnum::Dirty->value]);
        $headers = $this->posAuthHeaders(['rooms.update_status']);

        $this->withHeaders($headers)->postJson("/api/v1/pos/rooms/{$room->id}/status", [
            'status' => RoomStatusEnum::Cleaning->value,
        ])->assertOk()->assertJsonPath('data.status', RoomStatusEnum::Cleaning->value);

        $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => RoomStatusEnum::Cleaning->value]);
    }

    public function test_it_returns_403_for_a_pos_room_edit_with_only_create_permission(): void
    {
        $room = $this->createAvailableRoom();

        $this->withHeaders($this->posAuthHeaders(['rooms.create']))
            ->postJson('/api/v1/pos/rooms', ['id' => $room->id])
            ->assertForbidden();
    }

    public function test_it_returns_422_for_a_deleted_pos_room_id(): void
    {
        $room = $this->createAvailableRoom();
        $room->delete();

        $this->withHeaders($this->posAuthHeaders(['rooms.update']))
            ->postJson('/api/v1/pos/rooms', [
                'id' => $room->id,
                'name' => $room->name,
                'room_category_id' => $room->room_category_id,
                'price' => 100,
                'room_beds' => [['bed_type' => RoomBedTypeEnum::SingleBed->value, 'qty' => 1]],
            ])->assertUnprocessable()->assertJsonValidationErrors('id');

        $this->assertSoftDeleted($room);
    }

    public function test_it_lists_pos_rooms_with_bookings_filtered_by_date(): void
    {
        $room = $this->createAvailableRoom([
            'name' => 'Room 201',
            'status' => RoomStatusEnum::Reserved->value,
        ]);

        $matchingBooking = Booking::query()->create([
            'booking_no' => 'BK-DATE-001',
            'room_id' => $room->id,
            'booking_type' => BookingTypeEnum::Reservation->value,
            'charge_type' => BookingChargeTypeEnum::Day->value,
            'guest_name' => 'Date Filter Guest',
            'expected_check_in_at' => '2026-10-14 12:30:00',
            'expected_check_out_at' => '2026-10-15 11:30:00',
            'status' => BookingStatusEnum::Reserved->value,
            'room_rate' => 100,
            'subtotal' => 100,
            'total_amount' => 100,
            'paid_amount' => 0,
            'balance_amount' => 100,
        ]);

        Booking::query()->create([
            'booking_no' => 'BK-DATE-002',
            'room_id' => $room->id,
            'booking_type' => BookingTypeEnum::Reservation->value,
            'charge_type' => BookingChargeTypeEnum::Day->value,
            'guest_name' => 'Other Date Guest',
            'expected_check_in_at' => '2026-10-16 12:30:00',
            'expected_check_out_at' => '2026-10-17 11:30:00',
            'status' => BookingStatusEnum::Reserved->value,
            'room_rate' => 100,
            'subtotal' => 100,
            'total_amount' => 100,
            'paid_amount' => 0,
            'balance_amount' => 100,
        ]);

        $this->withHeaders($this->posAuthHeaders())
            ->getJson('/api/v1/pos/rooms?date=2026-10-14')
            ->assertOk()
            ->assertJsonPath('data.0.id', $room->id)
            ->assertJsonPath('data.0.current_booking.id', $matchingBooking->id)
            ->assertJsonCount(1, 'data.0.bookings')
            ->assertJsonPath('data.0.bookings.0.id', $matchingBooking->id)
            ->assertJsonPath('data.0.bookings.0.guest_name', 'Date Filter Guest')
            ->assertJsonMissing(['guest_name' => 'Other Date Guest']);
    }

    public function test_it_returns_todays_room_board_with_live_statuses_and_floor_totals(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 21)->setTime(15, 0));
        $occupied = $this->createAvailableRoom(['name' => 'Room 301']);
        $cleaning = $this->createAvailableRoom(['name' => 'Room 302', 'status' => RoomStatusEnum::Cleaning]);
        $reserved = $this->createAvailableRoom(['name' => 'Room 202']);
        $this->createAvailableRoom(['name' => '001']);
        $this->createAvailableRoom(['name' => 'Garden Suite']);
        $deleted = $this->createAvailableRoom(['name' => 'Room 601']);
        $deleted->delete();

        $stay = $this->createBoardBooking($occupied, [
            'guest_name' => 'Overdue Guest',
            'status' => BookingStatusEnum::CheckedIn,
            'expected_check_in_at' => '2026-11-19 14:00:00',
            'expected_check_out_at' => '2026-11-20 12:00:00',
            'checked_in_at' => '2026-11-19 14:00:00',
            'paid_amount' => 40,
        ]);
        $this->createBoardBooking($occupied, ['guest_name' => 'Next Guest']);
        $this->createBoardBooking($reserved);
        $this->createBoardBooking($cleaning, [
            'status' => BookingStatusEnum::CheckedOut,
            'checked_in_at' => '2026-11-20 14:00:00',
            'checked_out_at' => '2026-11-21 10:00:00',
        ]);
        foreach ([FoodOrderStatusEnum::Served, FoodOrderStatusEnum::Cancelled] as $status) {
            FoodOrder::query()->create([
                'order_no' => "BOARD-{$status->value}",
                'booking_id' => $stay->id,
                'room_id' => $occupied->id,
                'status' => $status,
                'subtotal' => 20,
                'total_amount' => 20,
            ]);
        }

        $this->withHeaders($this->posAuthHeaders(['rooms.view']))
            ->getJson('/api/v1/pos/rooms/daily-board')
            ->assertOk()
            ->assertJsonPath('meta.date', '2026-11-21')
            ->assertJsonPath('meta.summary.total_count', 5)
            ->assertJsonPath('meta.summary.occupied_count', 1)
            ->assertJsonPath('meta.summary.available_count', 2)
            ->assertJsonPath('meta.summary.reserved_count', 1)
            ->assertJsonPath('meta.summary.housekeeping_count', 1)
            ->assertJsonPath('meta.summary.occupancy_percentage', 20)
            ->assertJsonPath('data.0.floor', 3)
            ->assertJsonPath('data.0.summary.occupancy_percentage', 50)
            ->assertJsonPath('data.0.rooms.0.status', 'occupied')
            ->assertJsonPath('data.0.rooms.0.current_booking.id', $stay->id)
            ->assertJsonPath('data.0.rooms.0.current_booking.balance_amount', '80.00')
            ->assertJsonCount(2, 'data.0.rooms.0.bookings')
            ->assertJsonPath('data.0.rooms.1.status', 'cleaning')
            ->assertJsonPath('data.0.rooms.1.bookings.0.status', 'checked_out')
            ->assertJsonPath('data.1.floor', 2)
            ->assertJsonPath('data.2.floor', 0)
            ->assertJsonPath('data.3.floor', null);
    }

    public function test_it_filters_room_board_cards_using_bookings_for_the_selected_date(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 19));
        $room = $this->createAvailableRoom(['name' => 'Room 001', 'status' => RoomStatusEnum::Reserved]);
        $this->createAvailableRoom(['name' => 'Room 101', 'room_category_id' => $room->room_category_id]);
        $this->createAvailableRoom(['name' => 'Room 102', 'status' => RoomStatusEnum::Maintenance]);
        $matching = $this->createBoardBooking($room, ['guest_name' => 'Board Guest', 'guest_phone' => '09981234']);
        $this->createBoardBooking($room, [
            'guest_name' => 'Earlier Guest',
            'expected_check_in_at' => '2026-11-20 14:00:00',
            'expected_check_out_at' => '2026-11-21 00:00:00',
        ]);
        $this->createBoardBooking($room, ['guest_name' => 'Cancelled Guest', 'status' => BookingStatusEnum::Cancelled]);
        $this->withHeaders($this->posAuthHeaders());
        $path = '/api/v1/pos/rooms/daily-board';

        foreach (['board+guest', '981234', '001'] as $search) {
            $this->getJson("{$path}?date=2026-11-21&floor=0&status=reserved&room_category_id={$room->room_category_id}&search={$search}")
                ->assertOk()
                ->assertJsonPath('meta.summary.total_count', 3)
                ->assertJsonCount(1, 'data')
                ->assertJsonCount(1, 'data.0.rooms')
                ->assertJsonPath('data.0.rooms.0.current_booking.id', $matching->id)
                ->assertJsonCount(1, 'data.0.rooms.0.bookings');
        }

        $this->getJson("{$path}?date=2026-11-22&status=reserved")
            ->assertOk()
            ->assertJsonPath('meta.summary.available_count', 2)
            ->assertJsonPath('meta.summary.maintenance_count', 1)
            ->assertJsonPath('data', []);
    }

    public function test_it_uses_actual_stay_dates_for_the_past_room_board(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 25));
        $room = $this->createAvailableRoom(['name' => 'Room 201', 'status' => RoomStatusEnum::Cleaning]);
        $booking = $this->createBoardBooking($room, [
            'status' => BookingStatusEnum::CheckedOut,
            'expected_check_out_at' => '2026-11-24 12:00:00',
            'checked_in_at' => '2026-11-22 14:00:00',
            'checked_out_at' => '2026-11-23 12:00:00',
        ]);
        $this->withHeaders($this->posAuthHeaders());
        $path = '/api/v1/pos/rooms/daily-board';

        $this->getJson("{$path}?date=2026-11-23")
            ->assertOk()
            ->assertJsonPath('meta.summary.occupied_count', 1)
            ->assertJsonPath('data.0.rooms.0.current_booking.id', $booking->id);

        $this->getJson("{$path}?date=2026-11-24")
            ->assertOk()
            ->assertJsonPath('meta.summary.available_count', 1)
            ->assertJsonPath('data.0.rooms.0.bookings', []);
    }

    public function test_it_returns_422_for_invalid_room_board_filters(): void
    {
        $this->withHeaders($this->posAuthHeaders())
            ->getJson('/api/v1/pos/rooms/daily-board?date=2026-02-30&floor=-1&status=unknown&room_category_id=99999')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date', 'floor', 'status', 'room_category_id']);
    }

    public function test_it_requires_pos_room_view_access_for_the_room_board(): void
    {
        $path = '/api/v1/pos/rooms/daily-board';

        $this->getJson($path)->assertUnauthorized();
        $this->withHeaders($this->posAuthHeaders(['rooms.update_status']))->getJson($path)->assertForbidden();
    }

    #[TestWith(['reserved', 'confirmed', '#3b82f6'])]
    #[TestWith(['checked_in', 'checked-in', '#10b981'])]
    public function test_it_returns_booking_dashboard_grouped_by_room_category(string $status, string $expectedStatus, string $expectedColor): void
    {
        $category = RoomCategory::query()->create([
            'name' => 'Standard',
            'is_active' => true,
        ]);

        $roomOne = Room::query()->create([
            'name' => 'Room 101',
            'room_category_id' => $category->id,
            'price' => 100,
            'status' => RoomStatusEnum::Available->value,
        ]);

        Room::query()->create([
            'name' => 'Room 102',
            'room_category_id' => $category->id,
            'price' => 100,
            'status' => RoomStatusEnum::Available->value,
        ]);

        $response = $this->withHeaders($this->posAuthHeaders())
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $roomOne->id,
                'booking_type' => BookingTypeEnum::Reservation->value,
                'guest_name' => 'Dashboard Guest',
                'guest_count' => 2,
                'expected_check_in_at' => '2026-10-07 14:00:00',
                'expected_check_out_at' => '2026-10-08 12:00:00',
            ])->assertCreated();

        Booking::query()->findOrFail($response->json('data.id'))->update(['status' => $status]);

        RoomCategory::query()->create([
            'name' => 'Suite',
            'is_active' => true,
        ]);

        $this->withHeaders($this->posAuthHeaders())
            ->getJson('/api/v1/pos/booking-dashboard?start_date=2026-10-07&end_date=2026-10-08')
            ->assertOk()
            ->assertJsonPath('data.start_date', '2026-10-07')
            ->assertJsonPath('data.end_date', '2026-10-08')
            ->assertJsonPath('data.dates.0.date', '2026-10-07')
            ->assertJsonPath('data.room_categories.0.name', 'Standard')
            ->assertJsonPath('data.room_categories.0.availability.0.total_count', 2)
            ->assertJsonPath('data.room_categories.0.availability.0.booked_count', 1)
            ->assertJsonPath('data.room_categories.0.availability.0.available_count', 1)
            ->assertJsonCount(2, 'data.room_categories.0.rooms')
            ->assertJsonMissingPath('data.room_categories.0.rooms.0.bookings')
            ->assertJsonMissingPath('data.room_categories.0.rooms.1.bookings')
            ->assertJsonPath('data.room_categories.0.bookings', [[
                'roomId' => (string) $roomOne->id,
                'guestName' => 'Dashboard Guest',
                'start_date_time' => '2026-10-07 12:30',
                'end_date_time' => '2026-10-08 11:30',
                'status' => $expectedStatus,
                'totalGuests' => 2,
                'colorCode' => $expectedColor,
            ]])
            ->assertJsonPath('data.room_categories.1.bookings', []);
    }

    public function test_it_lists_cancelled_bookings_on_the_dashboard_without_counting_them_as_booked(): void
    {
        $room = $this->createAvailableRoom();
        $cancelled = $this->createBoardBooking($room, ['status' => BookingStatusEnum::Cancelled]);
        $reservedRoom = Room::query()->create([
            'name' => 'Reserved Room',
            'room_category_id' => $room->room_category_id,
            'price' => 100,
            'status' => RoomStatusEnum::Reserved,
        ]);
        $reserved = $this->createBoardBooking($reservedRoom);
        $dashboardPath = '/api/v1/pos/booking-dashboard?start_date=2026-11-21&end_date=2026-11-21';
        $headers = $this->posAuthHeaders(['booking_dashboard.view']);

        $this->withHeaders($headers)->getJson($dashboardPath.'&status=cancelled')
            ->assertOk()
            ->assertJsonCount(1, 'data.room_categories.0.bookings')
            ->assertJsonPath('data.room_categories.0.bookings.0.bookingId', $cancelled->id)
            ->assertJsonPath('data.room_categories.0.bookings.0.status', BookingStatusEnum::Cancelled->value)
            ->assertJsonPath('data.room_categories.0.availability.0.booked_count', 1)
            ->assertJsonPath('data.room_categories.0.availability.0.available_count', 1);

        $this->withHeaders($headers)->getJson($dashboardPath)
            ->assertOk()
            ->assertJsonCount(1, 'data.room_categories.0.bookings')
            ->assertJsonPath('data.room_categories.0.bookings.0.bookingId', $reserved->id);
    }

    public function test_it_accepts_per_page_as_camel_case_for_pos_booking_lists(): void
    {
        $room = $this->createAvailableRoom();

        Booking::query()->create([
            'booking_no' => 'BK-TEST-001',
            'room_id' => $room->id,
            'booking_type' => BookingTypeEnum::Reservation->value,
            'charge_type' => BookingChargeTypeEnum::Day->value,
            'guest_name' => 'First Guest',
            'expected_check_in_at' => now()->addHour(),
            'expected_check_out_at' => now()->addDay(),
            'status' => BookingStatusEnum::Reserved->value,
            'room_rate' => 100,
            'subtotal' => 100,
            'total_amount' => 100,
            'paid_amount' => 0,
            'balance_amount' => 100,
        ]);

        Booking::query()->create([
            'booking_no' => 'BK-TEST-002',
            'room_id' => $room->id,
            'booking_type' => BookingTypeEnum::Reservation->value,
            'charge_type' => BookingChargeTypeEnum::Day->value,
            'guest_name' => 'Second Guest',
            'expected_check_in_at' => now()->addHours(2),
            'expected_check_out_at' => now()->addDays(2),
            'status' => BookingStatusEnum::Reserved->value,
            'room_rate' => 100,
            'subtotal' => 100,
            'total_amount' => 100,
            'paid_amount' => 0,
            'balance_amount' => 100,
        ]);

        $this->withHeaders($this->posAuthHeaders())
            ->getJson('/api/v1/pos/bookings?page=1&perPage=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.per_page', 1);
    }

    public function test_reserved_room_change_reprices_the_entire_stay_and_records_history_once(): void
    {
        $source = $this->createAvailableRoom(['status' => RoomStatusEnum::Reserved]);
        $destination = $this->createAvailableRoom(['price' => 150]);
        $booking = $this->createBoardBooking($source, [
            'expected_check_in_at' => '2026-12-01 12:30:00',
            'expected_check_out_at' => '2026-12-03 11:30:00',
            'subtotal' => 200,
            'paid_amount' => 20,
            'balance_adjustment_amount' => -10,
        ]);
        $headers = $this->posAuthHeaders(['bookings.update', 'bookings.view']);
        $payload = ['id' => $booking->id, 'room_id' => $destination->id, 'reason' => 'Guest requested an upgrade.'];

        $this->withHeaders($headers)->postJson('/api/v1/pos/bookings', $payload)
            ->assertOk()
            ->assertJsonPath('data.room_id', $destination->id)
            ->assertJsonPath('data.room.status', RoomStatusEnum::Reserved->value)
            ->assertJsonPath('data.subtotal', '300.00')
            ->assertJsonPath('data.balance_amount', '270.00');
        $this->withHeaders($headers)->postJson('/api/v1/pos/bookings', $payload)->assertOk();

        $this->withHeaders($headers)->getJson("/api/v1/pos/bookings/{$booking->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data.room_changes')
            ->assertJsonPath('data.room_changes.0.from_room_id', $source->id)
            ->assertJsonPath('data.room_changes.0.to_room_id', $destination->id)
            ->assertJsonPath('data.room_changes.0.from_room_rate', '100.00')
            ->assertJsonPath('data.room_changes.0.to_room_rate', '150.00')
            ->assertJsonPath('data.room_changes.0.subtotal_before', '200.00')
            ->assertJsonPath('data.room_changes.0.subtotal_after', '300.00')
            ->assertJsonPath('data.room_changes.0.reason', $payload['reason']);
        $this->assertDatabaseHas('rooms', ['id' => $source->id, 'status' => RoomStatusEnum::Available->value]);
        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'room_id' => $destination->id, 'balance_amount' => 270]);
    }

    public function test_checked_in_room_changes_bill_each_night_once_and_carry_the_new_total_into_checkout(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(14, 0));
        $source = $this->createAvailableRoom(['status' => RoomStatusEnum::Occupied]);
        $second = $this->createAvailableRoom(['price' => 150]);
        $third = $this->createAvailableRoom(['price' => 170]);
        $fourth = $this->createAvailableRoom(['price' => 200]);
        $booking = $this->createBoardBooking($source, [
            'status' => BookingStatusEnum::CheckedIn,
            'expected_check_in_at' => '2026-12-01 12:30:00',
            'expected_check_out_at' => '2026-12-04 11:30:00',
            'checked_in_at' => '2026-12-01 12:30:00',
            'subtotal' => 300,
            'total_amount' => 300,
        ]);
        $headers = $this->posAuthHeaders(['bookings.update', 'bookings.checkout']);

        $this->withHeaders($headers)->postJson('/api/v1/pos/bookings', ['id' => $booking->id, 'room_id' => $second->id])
            ->assertOk()
            ->assertJsonPath('data.subtotal', '400.00')
            ->assertJsonPath('data.room_changes.0.changed_at', '2026-12-02 14:00:00');
        $this->withHeaders($headers)->postJson('/api/v1/pos/bookings', ['id' => $booking->id, 'room_id' => $third->id])
            ->assertOk()
            ->assertJsonPath('data.subtotal', '440.00');

        $this->travel(1)->day();
        $this->withHeaders($headers)->postJson('/api/v1/pos/bookings', ['id' => $booking->id, 'room_id' => $fourth->id])
            ->assertOk()
            ->assertJsonCount(3, 'data.room_changes')
            ->assertJsonPath('data.room_changes.2.subtotal_before', '440.00')
            ->assertJsonPath('data.room_changes.2.subtotal_after', '470.00')
            ->assertJsonPath('data.room.status', RoomStatusEnum::Occupied->value)
            ->assertJsonPath('data.balance_amount', '470.00');

        $this->assertDatabaseHas('rooms', ['id' => $source->id, 'status' => RoomStatusEnum::Dirty->value]);
        $this->assertDatabaseHas('rooms', ['id' => $third->id, 'status' => RoomStatusEnum::Dirty->value]);
        $this->withHeaders($headers)->postJson("/api/v1/pos/bookings/{$booking->id}/checkout", [
            'cashbook_id' => $this->createCashbook()->id,
            'payment_method' => PaymentMethodEnum::Cash->value,
            'amount' => 470,
        ])->assertOk()
            ->assertJsonPath('data.room_id', $fourth->id)
            ->assertJsonPath('data.total_amount', '470.00')
            ->assertJsonPath('data.balance_amount', '0.00');
    }

    public function test_checked_in_room_change_moves_open_orders_and_preserves_completed_order_locations(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 21)->setTime(15, 0));
        $source = $this->createAvailableRoom(['status' => RoomStatusEnum::Occupied]);
        $destination = $this->createAvailableRoom(['price' => 150]);
        $booking = $this->createBoardBooking($source, [
            'status' => BookingStatusEnum::CheckedIn,
            'charge_type' => BookingChargeTypeEnum::Session,
            'session_rate' => 100,
        ]);
        $food = $booking->foodOrders()->create([
            'room_id' => $source->id, 'order_no' => 'FO-MOVE', 'status' => FoodOrderStatusEnum::Preparing, 'total_amount' => 20,
        ]);
        $served = $booking->foodOrders()->create([
            'room_id' => $source->id, 'order_no' => 'FO-SERVED', 'status' => FoodOrderStatusEnum::Served, 'total_amount' => 10,
        ]);
        $service = $booking->serviceOrders()->create([
            'room_id' => $source->id, 'order_no' => 'SO-MOVE', 'status' => ServiceOrderStatusEnum::Processing, 'total_amount' => 5,
        ]);
        $completed = $booking->serviceOrders()->create([
            'room_id' => $source->id, 'order_no' => 'SO-COMPLETED', 'status' => ServiceOrderStatusEnum::Completed, 'total_amount' => 15,
        ]);

        $this->withHeaders($this->posAuthHeaders(['bookings.update']))
            ->postJson('/api/v1/pos/bookings', ['id' => $booking->id, 'room_id' => $destination->id])
            ->assertOk()
            ->assertJsonPath('data.subtotal', '100.00')
            ->assertJsonPath('data.session_rate', '100.00')
            ->assertJsonPath('data.grand_total_amount', '150.00');

        $this->assertDatabaseHas('food_orders', ['id' => $food->id, 'room_id' => $destination->id]);
        $this->assertDatabaseHas('food_orders', ['id' => $served->id, 'room_id' => $source->id]);
        $this->assertDatabaseHas('service_orders', ['id' => $service->id, 'room_id' => $destination->id]);
        $this->assertDatabaseHas('service_orders', ['id' => $completed->id, 'room_id' => $source->id]);
    }

    public function test_room_change_rejects_overlapping_reservation_without_updating_booking_or_history(): void
    {
        $source = $this->createAvailableRoom(['status' => RoomStatusEnum::Reserved]);
        $destination = $this->createAvailableRoom(['status' => RoomStatusEnum::Reserved]);
        $booking = $this->createBoardBooking($source);
        $this->createBoardBooking($destination);

        $this->withHeaders($this->posAuthHeaders(['bookings.update']))
            ->postJson('/api/v1/pos/bookings', ['id' => $booking->id, 'room_id' => $destination->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['room_id' => 'This room already has a booking for the selected date and time.']);

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'room_id' => $source->id]);
        $this->assertDatabaseCount('booking_room_changes', 0);
    }

    #[TestWith([RoomStatusEnum::Occupied])]
    #[TestWith([RoomStatusEnum::Maintenance])]
    #[TestWith([RoomStatusEnum::Dirty])]
    public function test_room_change_rejects_an_unavailable_destination(RoomStatusEnum $status): void
    {
        $booking = $this->createBoardBooking($this->createAvailableRoom());
        $destination = $this->createAvailableRoom(['status' => $status]);

        $this->withHeaders($this->posAuthHeaders(['bookings.update']))
            ->postJson('/api/v1/pos/bookings', ['id' => $booking->id, 'room_id' => $destination->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['room_id' => 'This room is not available for booking.']);
    }

    #[TestWith([BookingStatusEnum::CheckedOut])]
    #[TestWith([BookingStatusEnum::Cancelled])]
    public function test_room_change_rejects_a_closed_booking(BookingStatusEnum $status): void
    {
        $booking = $this->createBoardBooking($this->createAvailableRoom(), ['status' => $status]);
        $destination = $this->createAvailableRoom();

        $this->withHeaders($this->posAuthHeaders(['bookings.update']))
            ->postJson('/api/v1/pos/bookings', ['id' => $booking->id, 'room_id' => $destination->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['id' => 'Only reserved or checked-in bookings can change rooms.']);
    }

    public function test_room_change_requires_booking_update_permission(): void
    {
        $booking = $this->createBoardBooking($this->createAvailableRoom());
        $destination = $this->createAvailableRoom();

        $this->withHeaders($this->posAuthHeaders(['bookings.create']))
            ->postJson('/api/v1/pos/bookings', ['id' => $booking->id, 'room_id' => $destination->id])
            ->assertForbidden();
    }

    public function test_it_recalculates_booking_amount_and_balance_from_an_id_only_payload(): void
    {
        $room = $this->createAvailableRoom(['status' => RoomStatusEnum::Occupied]);
        $booking = $this->createBoardBooking($room, [
            'status' => BookingStatusEnum::CheckedIn,
            'discount_amount' => 10,
            'tax_amount' => 5,
            'service_charge_amount' => 2,
            'paid_amount' => 40,
            'balance_amount' => 60,
        ]);
        $booking->foodOrders()->create([
            'room_id' => $room->id,
            'order_no' => 'FO-ACTIVE',
            'status' => FoodOrderStatusEnum::Pending,
            'total_amount' => 25,
        ]);
        $booking->foodOrders()->create([
            'room_id' => $room->id,
            'order_no' => 'FO-CANCELLED',
            'status' => FoodOrderStatusEnum::Cancelled,
            'total_amount' => 15,
        ]);

        $this->withHeaders($this->posAuthHeaders(['bookings.update']))
            ->postJson('/api/v1/pos/bookings', ['id' => $booking->id])
            ->assertOk()
            ->assertJsonPath('data.id', $booking->id)
            ->assertJsonPath('data.status', BookingStatusEnum::CheckedIn->value)
            ->assertJsonPath('data.total_amount', '97.00')
            ->assertJsonPath('data.grand_total_amount', '122.00')
            ->assertJsonPath('data.balance_amount', '82.00');

        $this->assertDatabaseCount('bookings', 1);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'total_amount' => 97,
            'paid_amount' => 40,
            'balance_amount' => 82,
        ]);
        $this->assertDatabaseCount('booking_payments', 0);
    }

    public function test_it_honors_a_changed_balance_amount_in_booking_details_and_checkout(): void
    {
        $room = $this->createAvailableRoom(['status' => RoomStatusEnum::Occupied]);
        $booking = $this->createBoardBooking($room, [
            'status' => BookingStatusEnum::CheckedIn,
            'room_rate' => 45000,
            'subtotal' => 45000,
            'total_amount' => 45000,
            'paid_amount' => 20000,
            'balance_amount' => 29500,
        ]);
        $booking->foodOrders()->create([
            'room_id' => $room->id,
            'order_no' => 'FO-BALANCE',
            'status' => FoodOrderStatusEnum::Served,
            'total_amount' => 4500,
        ]);
        $cashbook = $this->createCashbook();
        $headers = $this->posAuthHeaders(['bookings.update', 'bookings.view', 'bookings.checkout']);
        $payload = ['id' => $booking->id, 'balance_amount' => '25000.00'];

        $this->withHeaders($headers)->postJson('/api/v1/pos/bookings', $payload)
            ->assertOk()
            ->assertJsonPath('data.balance_amount', '25000.00')
            ->assertJsonPath('data.grand_total_amount', '45000.00')
            ->assertJsonPath('data.paid_amount', '20000.00');

        $this->withHeaders($headers)->postJson('/api/v1/pos/bookings', $payload)->assertOk();
        $this->withHeaders($headers)->postJson('/api/v1/pos/bookings', ['id' => $booking->id])->assertOk();
        $this->withHeaders($headers)->getJson("/api/v1/pos/bookings/{$booking->id}")
            ->assertOk()
            ->assertJsonPath('data.balance_amount', '25000.00')
            ->assertJsonPath('data.balance_adjustment_amount', '-4500.00');
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'balance_amount' => 25000,
            'balance_adjustment_amount' => -4500,
        ]);
        $this->assertDatabaseCount('booking_payments', 0);

        $this->withHeaders($headers)
            ->postJson("/api/v1/pos/bookings/{$booking->id}/checkout", [
                'cashbook_id' => $cashbook->id,
                'payment_method' => PaymentMethodEnum::Cash->value,
                'amount' => 25000,
            ])
            ->assertOk()
            ->assertJsonPath('data.balance_amount', '0.00')
            ->assertJsonPath('data.grand_total_amount', '45000.00');
    }

    #[TestWith(['0', '0.00', '-100.00'])]
    #[TestWith(['120.25', '120.25', '20.25'])]
    public function test_it_sets_a_reserved_booking_to_the_requested_balance_amount(string $requestedBalance, string $expectedBalance, string $adjustment): void
    {
        $booking = $this->createBoardBooking($this->createAvailableRoom(['status' => RoomStatusEnum::Reserved]));

        $this->withHeaders($this->posAuthHeaders(['bookings.update']))
            ->postJson('/api/v1/pos/bookings', ['id' => $booking->id, 'balance_amount' => $requestedBalance])
            ->assertOk()
            ->assertJsonPath('data.balance_amount', $expectedBalance)
            ->assertJsonPath('data.balance_adjustment_amount', $adjustment);
    }

    #[TestWith([-1])]
    #[TestWith(['0.001'])]
    #[TestWith(['100000000000000000.00'])]
    #[TestWith([null])]
    public function test_it_returns_422_for_an_invalid_booking_balance_amount(int|string|null $balanceAmount): void
    {
        $booking = $this->createBoardBooking($this->createAvailableRoom());

        $this->withHeaders($this->posAuthHeaders(['bookings.update']))
            ->postJson('/api/v1/pos/bookings', ['id' => $booking->id, 'balance_amount' => $balanceAmount])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('balance_amount');
    }

    #[TestWith([BookingStatusEnum::CheckedOut])]
    #[TestWith([BookingStatusEnum::Cancelled])]
    public function test_it_cannot_recalculate_booking_amount_for_a_closed_booking(BookingStatusEnum $status): void
    {
        $booking = $this->createBoardBooking($this->createAvailableRoom(), ['status' => $status]);

        $this->withHeaders($this->posAuthHeaders(['bookings.update']))
            ->postJson('/api/v1/pos/bookings', ['id' => $booking->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'id' => 'Only reserved or checked-in bookings can have their amounts updated.',
            ]);
    }

    public function test_it_requires_update_permission_to_recalculate_booking_amount(): void
    {
        $booking = $this->createBoardBooking($this->createAvailableRoom());

        $this->withHeaders($this->posAuthHeaders(['bookings.create']))
            ->postJson('/api/v1/pos/bookings', ['id' => $booking->id])
            ->assertForbidden();
    }

    public function test_it_returns_422_when_recalculating_booking_amount_with_an_invalid_id(): void
    {
        $this->withHeaders($this->posAuthHeaders(['bookings.update']))
            ->postJson('/api/v1/pos/bookings', ['id' => 'invalid'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['id' => 'The id field must be an integer.']);
    }

    public function test_it_recalculates_booking_amount_for_a_reserved_booking_with_a_deposit(): void
    {
        $booking = $this->createBoardBooking($this->createAvailableRoom(['status' => RoomStatusEnum::Reserved]), [
            'paid_amount' => 25,
        ]);

        $this->withHeaders($this->posAuthHeaders(['bookings.update']))
            ->postJson('/api/v1/pos/bookings', ['id' => $booking->id])
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatusEnum::Reserved->value)
            ->assertJsonPath('data.balance_amount', '75.00');

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'balance_amount' => 75]);
    }

    public function test_it_returns_404_when_recalculating_booking_amount_for_an_unknown_id(): void
    {
        $this->withHeaders($this->posAuthHeaders(['bookings.update']))
            ->postJson('/api/v1/pos/bookings', ['id' => 1])
            ->assertNotFound();
    }

    public function test_it_creates_a_reserved_booking_and_marks_room_reserved(): void
    {
        $room = $this->createAvailableRoom();

        $response = $this->withHeaders($this->posAuthHeaders())
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'booking_type' => BookingTypeEnum::Reservation->value,
                'guest_name' => ' Mg Mg ',
                'guest_phone' => '09123456789',
                'expected_check_in_at' => now()->addHour()->toDateTimeString(),
                'expected_check_out_at' => now()->addDay()->toDateTimeString(),
                'guest_count' => 2,
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.guest_name', 'Mg Mg')
            ->assertJsonPath('data.booking_type', BookingTypeEnum::Reservation->value)
            ->assertJsonPath('data.charge_type', BookingChargeTypeEnum::Day->value)
            ->assertJsonPath('data.status', BookingStatusEnum::Reserved->value)
            ->assertJsonPath('data.room.status', RoomStatusEnum::Reserved->value);

        $this->assertDatabaseHas('rooms', [
            'id' => $room->id,
            'status' => RoomStatusEnum::Reserved->value,
        ]);
    }

    public function test_it_creates_a_reservation_booking_with_deposit_payment(): void
    {
        $room = $this->createAvailableRoom([
            'price' => 100,
        ]);
        $cashbook = $this->createCashbook();

        $response = $this->withHeaders($this->posAuthHeaders())
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'booking_type' => BookingTypeEnum::Reservation->value,
                'guest_name' => 'Deposit Guest',
                'expected_check_in_at' => now()->addHour()->toDateTimeString(),
                'expected_check_out_at' => now()->addDay()->toDateTimeString(),
                'deposit' => [
                    'cashbook_id' => $cashbook->id,
                    'amount' => 40,
                    'payment_method' => PaymentMethodEnum::Cash->value,
                    'note' => 'Reservation deposit',
                ],
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.booking_type', BookingTypeEnum::Reservation->value)
            ->assertJsonPath('data.status', BookingStatusEnum::Reserved->value)
            ->assertJsonPath('data.total_amount', '100.00')
            ->assertJsonPath('data.paid_amount', '40.00')
            ->assertJsonPath('data.balance_amount', '60.00')
            ->assertJsonPath('data.payments.0.payment_type', BookingPaymentTypeEnum::Deposit->value)
            ->assertJsonPath('data.payments.0.cashbook_id', $cashbook->id)
            ->assertJsonPath('data.payments.0.payment_method', PaymentMethodEnum::Cash->value)
            ->assertJsonPath('data.payments.0.amount', '40.00');

        $this->assertDatabaseHas('booking_payments', [
            'booking_id' => $response->json('data.id'),
            'cashbook_id' => $cashbook->id,
            'payment_type' => BookingPaymentTypeEnum::Deposit->value,
            'payment_method' => PaymentMethodEnum::Cash->value,
            'amount' => 40,
        ]);

        $this->assertDatabaseHas('cashbook_transactions', [
            'cashbook_id' => $cashbook->id,
            'transaction_type' => CashbookTransactionTypeEnum::Income->value,
            'amount' => 40,
            'balance_after' => 40,
            'reference_type' => 'booking_payment',
        ]);
        $this->assertDatabaseHas('cashbooks', [
            'id' => $cashbook->id,
            'current_balance' => 40,
        ]);
    }

    public function test_it_normalizes_reservation_times_and_blocks_overlapping_room_booking(): void
    {
        $room = $this->createAvailableRoom();
        $headers = $this->posAuthHeaders();

        $bookingId = $this->withHeaders($headers)
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'booking_type' => BookingTypeEnum::Reservation->value,
                'guest_name' => 'Reservation Guest',
                'expected_check_in_at' => '2026-10-14 08:00:00',
                'expected_check_out_at' => '2026-10-15 20:00:00',
            ])
            ->assertCreated()
            ->assertJsonPath('data.expected_check_in_at', '2026-10-14 12:30:00')
            ->assertJsonPath('data.expected_check_out_at', '2026-10-15 11:30:00')
            ->json('data.id');

        $this->assertDatabaseHas('bookings', [
            'id' => $bookingId,
            'expected_check_in_at' => '2026-10-14 12:30:00',
            'expected_check_out_at' => '2026-10-15 11:30:00',
        ]);

        $this->withHeaders($headers)
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'booking_type' => BookingTypeEnum::Reservation->value,
                'guest_name' => 'Overlapping Guest',
                'expected_check_in_at' => '2026-10-14',
                'expected_check_out_at' => '2026-10-16',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('room_id');

        $this->withHeaders($headers)
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'booking_type' => BookingTypeEnum::Reservation->value,
                'guest_name' => 'Next Reservation Guest',
                'expected_check_in_at' => '2026-10-15',
                'expected_check_out_at' => '2026-10-16',
            ])
            ->assertCreated()
            ->assertJsonPath('data.expected_check_in_at', '2026-10-15 12:30:00')
            ->assertJsonPath('data.expected_check_out_at', '2026-10-16 11:30:00');
    }

    public function test_it_preserves_same_day_reservation_times(): void
    {
        $room = $this->createAvailableRoom();

        $response = $this->withHeaders($this->posAuthHeaders())
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'guest_name' => 'Same-Day Reservation Guest',
                'expected_check_in_at' => '2026-11-26 13:47:31',
                'expected_check_out_at' => '2026-11-26 17:47:38',
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.booking_type', BookingTypeEnum::Reservation->value)
            ->assertJsonPath('data.status', BookingStatusEnum::Reserved->value)
            ->assertJsonPath('data.expected_check_in_at', '2026-11-26 13:47:31')
            ->assertJsonPath('data.expected_check_out_at', '2026-11-26 17:47:38');

        $this->assertDatabaseHas('bookings', [
            'id' => $response->json('data.id'),
            'expected_check_in_at' => '2026-11-26 13:47:31',
            'expected_check_out_at' => '2026-11-26 17:47:38',
        ]);
    }

    public function test_it_returns_422_when_same_day_reservation_checkout_is_before_checkin(): void
    {
        $room = $this->createAvailableRoom();

        $this->withHeaders($this->posAuthHeaders())
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'booking_type' => BookingTypeEnum::Reservation->value,
                'guest_name' => 'Invalid Reservation Guest',
                'expected_check_in_at' => '2026-10-14 20:00:00',
                'expected_check_out_at' => '2026-10-14 08:00:00',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expected_check_out_at');
    }

    public function test_it_creates_a_session_booking_using_session_rate(): void
    {
        $room = $this->createAvailableRoom([
            'price' => 100,
        ]);

        $this->withHeaders($this->posAuthHeaders())
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'booking_type' => BookingTypeEnum::WalkIn->value,
                'charge_type' => BookingChargeTypeEnum::Session->value,
                'guest_name' => 'Session Guest',
                'expected_check_in_at' => now()->toDateTimeString(),
                'expected_check_out_at' => now()->addHours(3)->toDateTimeString(),
                'session_hours' => 3,
                'session_rate' => 25000,
                'check_in_now' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.booking_type', BookingTypeEnum::WalkIn->value)
            ->assertJsonPath('data.charge_type', BookingChargeTypeEnum::Session->value)
            ->assertJsonPath('data.session_hours', 3)
            ->assertJsonPath('data.session_rate', '25000.00')
            ->assertJsonPath('data.subtotal', '25000.00')
            ->assertJsonPath('data.total_amount', '25000.00');
    }

    public function test_it_blocks_overlapping_walk_in_session_and_blocks_back_to_back_session_until_checkout(): void
    {
        $room = $this->createAvailableRoom();
        $headers = $this->posAuthHeaders();

        $this->withHeaders($headers)
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'booking_type' => BookingTypeEnum::WalkIn->value,
                'charge_type' => BookingChargeTypeEnum::Session->value,
                'guest_name' => 'First Session Guest',
                'expected_check_in_at' => '2026-10-14 12:00:00',
                'expected_check_out_at' => '2026-10-14 14:00:00',
                'session_hours' => 2,
                'session_rate' => 20000,
            ])
            ->assertCreated();

        $this->withHeaders($headers)
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'booking_type' => BookingTypeEnum::WalkIn->value,
                'charge_type' => BookingChargeTypeEnum::Session->value,
                'guest_name' => 'Overlapping Session Guest',
                'expected_check_in_at' => '2026-10-14 13:00:00',
                'expected_check_out_at' => '2026-10-14 15:00:00',
                'session_hours' => 2,
                'session_rate' => 20000,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('room_id');

        $this->withHeaders($headers)
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'booking_type' => BookingTypeEnum::WalkIn->value,
                'charge_type' => BookingChargeTypeEnum::Session->value,
                'guest_name' => 'Back To Back Session Guest',
                'expected_check_in_at' => '2026-10-14 14:00:00',
                'expected_check_out_at' => '2026-10-14 16:00:00',
                'session_hours' => 2,
                'session_rate' => 20000,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'room_id' => 'This room already has a checked-in booking. Please check out the current booking before checking in.',
            ]);

        $this->assertDatabaseCount('bookings', 1);
    }

    public function test_it_requires_session_fields_for_session_booking(): void
    {
        $room = $this->createAvailableRoom();

        $this->withHeaders($this->posAuthHeaders())
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'booking_type' => BookingTypeEnum::WalkIn->value,
                'charge_type' => BookingChargeTypeEnum::Session->value,
                'guest_name' => 'Session Guest',
                'expected_check_in_at' => now()->toDateTimeString(),
                'expected_check_out_at' => now()->addHours(3)->toDateTimeString(),
                'check_in_now' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('success', false);
    }

    public function test_it_blocks_deposit_payment_for_walk_in_booking(): void
    {
        $room = $this->createAvailableRoom();
        $cashbook = $this->createCashbook();

        $this->withHeaders($this->posAuthHeaders())
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'booking_type' => BookingTypeEnum::WalkIn->value,
                'guest_name' => 'Walk In Guest',
                'expected_check_in_at' => now()->toDateTimeString(),
                'expected_check_out_at' => now()->addDay()->toDateTimeString(),
                'check_in_now' => true,
                'deposit' => [
                    'cashbook_id' => $cashbook->id,
                    'amount' => 40,
                    'payment_method' => PaymentMethodEnum::Cash->value,
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonPath('success', false);
    }

    public function test_it_cancels_a_reservation_and_releases_the_room_for_the_same_dates(): void
    {
        $room = $this->createAvailableRoom(['status' => RoomStatusEnum::Reserved]);
        $booking = $this->createBoardBooking($room);
        $headers = $this->posAuthHeaders(['bookings.cancel', 'bookings.create']);

        $this->withHeaders($headers)->postJson('/api/v1/pos/bookings/status', [
            'id' => $booking->id,
            'status' => BookingStatusEnum::Cancelled->value,
        ])
            ->assertOk()
            ->assertJsonPath('data.id', $booking->id)
            ->assertJsonPath('data.status', BookingStatusEnum::Cancelled->value)
            ->assertJsonPath('data.room.status', RoomStatusEnum::Available->value);

        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => BookingStatusEnum::Cancelled->value,
        ]);

        $this->withHeaders($headers)->postJson('/api/v1/pos/bookings', [
            'room_id' => $room->id,
            'guest_name' => 'Replacement Guest',
            'expected_check_in_at' => '2026-11-21 14:00:00',
            'expected_check_out_at' => '2026-11-21 18:00:00',
        ])->assertCreated();
    }

    #[TestWith([[], ['id', 'status']])]
    #[TestWith([['id' => 'invalid', 'status' => 'checked_in'], ['id', 'status']])]
    #[TestWith([['id' => 0, 'status' => 'cancelled'], ['id']])]
    public function test_it_returns_422_for_an_invalid_booking_cancellation_payload(array $payload, array $errors): void
    {
        $this->withHeaders($this->posAuthHeaders(['bookings.cancel']))
            ->postJson('/api/v1/pos/bookings/status', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($errors);
    }

    public function test_it_returns_404_for_a_missing_booking_in_the_cancellation_payload(): void
    {
        $this->withHeaders($this->posAuthHeaders(['bookings.cancel']))
            ->postJson('/api/v1/pos/bookings/status', [
                'id' => 1,
                'status' => BookingStatusEnum::Cancelled->value,
            ])
            ->assertNotFound();
    }

    public function test_it_returns_403_for_a_booking_cancellation_payload_without_cancel_permission(): void
    {
        $booking = $this->createBoardBooking($this->createAvailableRoom());

        $this->withHeaders($this->posAuthHeaders(['bookings.view']))
            ->postJson('/api/v1/pos/bookings/status', [
                'id' => $booking->id,
                'status' => BookingStatusEnum::Cancelled->value,
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => BookingStatusEnum::Reserved->value,
        ]);
    }

    public function test_booking_status_endpoint_returns_422_when_cancelling_a_checked_in_booking(): void
    {
        $room = $this->createAvailableRoom(['status' => RoomStatusEnum::Occupied]);
        $booking = $this->createBoardBooking($room, ['status' => BookingStatusEnum::CheckedIn]);

        $this->withHeaders($this->posAuthHeaders(['bookings.cancel']))
            ->postJson('/api/v1/pos/bookings/status', [
                'id' => $booking->id,
                'status' => BookingStatusEnum::Cancelled->value,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['booking' => 'Only reserved bookings can be cancelled.']);

        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => BookingStatusEnum::CheckedIn->value,
        ]);
        $this->assertDatabaseHas('rooms', [
            'id' => $room->id,
            'status' => RoomStatusEnum::Occupied->value,
        ]);
    }

    #[TestWith([BookingStatusEnum::Reserved, RoomStatusEnum::Reserved])]
    #[TestWith([BookingStatusEnum::CheckedIn, RoomStatusEnum::Occupied])]
    public function test_it_keeps_the_room_assigned_to_another_active_booking_on_cancellation(
        BookingStatusEnum $otherBookingStatus,
        RoomStatusEnum $expectedRoomStatus,
    ): void {
        $room = $this->createAvailableRoom(['status' => RoomStatusEnum::Reserved]);
        $booking = $this->createBoardBooking($room);
        $this->createBoardBooking($room, [
            'status' => $otherBookingStatus,
            'expected_check_in_at' => '2026-11-20 14:00:00',
            'expected_check_out_at' => '2026-11-20 18:00:00',
        ]);

        $this->withHeaders($this->posAuthHeaders(['bookings.cancel']))
            ->postJson("/api/v1/pos/bookings/{$booking->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatusEnum::Cancelled->value)
            ->assertJsonPath('data.room.status', $expectedRoomStatus->value);
    }

    public function test_it_keeps_a_room_under_maintenance_on_cancellation(): void
    {
        $room = $this->createAvailableRoom(['status' => RoomStatusEnum::Maintenance]);
        $booking = $this->createBoardBooking($room);

        $this->withHeaders($this->posAuthHeaders(['bookings.cancel']))
            ->postJson("/api/v1/pos/bookings/{$booking->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatusEnum::Cancelled->value)
            ->assertJsonPath('data.room.status', RoomStatusEnum::Maintenance->value);
    }

    #[TestWith([BookingStatusEnum::CheckedIn])]
    #[TestWith([BookingStatusEnum::CheckedOut])]
    #[TestWith([BookingStatusEnum::Cancelled])]
    public function test_it_returns_422_when_cancelling_a_booking_that_is_not_reserved(BookingStatusEnum $status): void
    {
        $booking = $this->createBoardBooking($this->createAvailableRoom(), ['status' => $status]);

        $this->withHeaders($this->posAuthHeaders(['bookings.cancel']))
            ->postJson("/api/v1/pos/bookings/{$booking->id}/cancel")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['booking' => 'Only reserved bookings can be cancelled.']);

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => $status->value]);
    }

    public function test_it_blocks_check_in_until_the_previous_room_booking_is_checked_out(): void
    {
        $room = $this->createAvailableRoom();
        $headers = $this->posAuthHeaders();

        $currentBookingId = $this->withHeaders($headers)
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'booking_type' => BookingTypeEnum::WalkIn->value,
                'guest_name' => 'Current Guest',
                'expected_check_in_at' => '2026-10-14 12:30:00',
                'expected_check_out_at' => '2026-10-15 11:30:00',
            ])->assertCreated()->json('data.id');

        $nextBookingId = $this->withHeaders($headers)
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'booking_type' => BookingTypeEnum::Reservation->value,
                'guest_name' => 'Next Guest',
                'expected_check_in_at' => '2026-10-15 12:30:00',
                'expected_check_out_at' => '2026-10-16 11:30:00',
            ])->assertCreated()->json('data.id');

        $this->withHeaders($headers)
            ->postJson("/api/v1/pos/bookings/{$nextBookingId}/check-in")
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'room_id' => 'This room already has a checked-in booking. Please check out the current booking before checking in.',
            ]);

        $this->assertDatabaseHas('bookings', [
            'id' => $nextBookingId,
            'status' => BookingStatusEnum::Reserved->value,
            'checked_in_at' => null,
            'checked_in_by' => null,
        ]);
        $this->assertDatabaseHas('rooms', [
            'id' => $room->id,
            'status' => RoomStatusEnum::Reserved->value,
        ]);

        $this->withHeaders($headers)
            ->postJson("/api/v1/pos/bookings/{$currentBookingId}/check-out")
            ->assertOk();

        $this->withHeaders($headers)
            ->postJson("/api/v1/pos/bookings/{$nextBookingId}/check-in")
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatusEnum::CheckedIn->value);

        $this->assertDatabaseHas('bookings', [
            'id' => $nextBookingId,
            'status' => BookingStatusEnum::CheckedIn->value,
        ]);
    }

    #[TestWith(['walk_in', false])]
    #[TestWith(['reservation', true])]
    public function test_it_blocks_immediate_check_in_for_an_occupied_room(string $bookingType, bool $checkInNow): void
    {
        $room = $this->createAvailableRoom();
        $headers = $this->posAuthHeaders();

        $this->withHeaders($headers)
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'booking_type' => BookingTypeEnum::WalkIn->value,
                'guest_name' => 'Current Guest',
                'expected_check_in_at' => '2026-10-14 12:30:00',
                'expected_check_out_at' => '2026-10-15 11:30:00',
            ])->assertCreated();

        $this->withHeaders($headers)
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'booking_type' => $bookingType,
                'check_in_now' => $checkInNow,
                'guest_name' => 'Next Guest',
                'expected_check_in_at' => '2026-10-15 12:30:00',
                'expected_check_out_at' => '2026-10-16 11:30:00',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'room_id' => 'This room already has a checked-in booking. Please check out the current booking before checking in.',
            ]);

        $this->assertDatabaseCount('bookings', 1);
        $this->assertDatabaseHas('rooms', [
            'id' => $room->id,
            'status' => RoomStatusEnum::Occupied->value,
        ]);
    }

    public function test_it_checks_in_and_checks_out_a_booking(): void
    {
        $room = $this->createAvailableRoom();
        $headers = $this->posAuthHeaders();

        $this->withHeaders($headers)
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $this->createAvailableRoom()->id,
                'booking_type' => BookingTypeEnum::WalkIn->value,
                'guest_name' => 'Other Room Guest',
                'expected_check_in_at' => now()->toDateTimeString(),
                'expected_check_out_at' => now()->addDay()->toDateTimeString(),
            ])->assertCreated();

        $bookingId = $this->withHeaders($headers)
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'guest_name' => 'Aung Aung',
                'expected_check_in_at' => now()->toDateTimeString(),
                'expected_check_out_at' => now()->addDay()->toDateTimeString(),
            ])->json('data.id');

        $this->withHeaders($headers)
            ->postJson("/api/v1/pos/bookings/{$bookingId}/check-in")
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatusEnum::CheckedIn->value)
            ->assertJsonPath('data.room.status', RoomStatusEnum::Occupied->value);

        $this->assertDatabaseHas('rooms', [
            'id' => $room->id,
            'status' => RoomStatusEnum::Occupied->value,
        ]);

        $this->withHeaders($headers)
            ->postJson("/api/v1/pos/bookings/{$bookingId}/check-out")
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatusEnum::CheckedOut->value)
            ->assertJsonPath('data.room.status', RoomStatusEnum::Dirty->value);

        $this->assertDatabaseHas('rooms', [
            'id' => $room->id,
            'status' => RoomStatusEnum::Dirty->value,
        ]);
    }

    #[TestWith([172500, true])]
    #[TestWith([150000, false])]
    public function test_checkout_includes_frontend_calculated_charges(int $paymentAmount, bool $succeeds): void
    {
        $room = $this->createAvailableRoom([
            'price' => 150000,
        ]);
        $headers = $this->posAuthHeaders();
        $cashbook = $this->createCashbook();

        $bookingId = $this->withHeaders($headers)
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'guest_name' => 'Checkout Guest',
                'expected_check_in_at' => now()->toDateTimeString(),
                'expected_check_out_at' => now()->addDay()->toDateTimeString(),
                'check_in_now' => true,
            ])->json('data.id');

        $response = $this->withHeaders($headers)
            ->postJson("/api/v1/pos/bookings/{$bookingId}/checkout", [
                'cashbook_id' => $cashbook->id,
                'payment_method' => PaymentMethodEnum::Cash->value,
                'amount' => $paymentAmount,
                'tax_percentage' => 10,
                'tax_amount' => 15000,
                'service_charge_percentage' => 5,
                'service_charge_amount' => 7500,
            ]);

        if (! $succeeds) {
            $response->assertUnprocessable()->assertJsonValidationErrors('amount');
            $this->assertDatabaseHas('bookings', [
                'id' => $bookingId,
                'status' => BookingStatusEnum::CheckedIn->value,
                'tax_amount' => 0,
                'service_charge_amount' => 0,
                'total_amount' => 150000,
            ]);
            $this->assertDatabaseMissing('booking_payments', ['booking_id' => $bookingId]);
            $this->assertDatabaseHas('cashbooks', ['id' => $cashbook->id, 'current_balance' => 0]);

            return;
        }

        $response->assertOk()
            ->assertJsonPath('data.tax_percentage', '10.00')
            ->assertJsonPath('data.tax_amount', '15000.00')
            ->assertJsonPath('data.service_charge_percentage', '5.00')
            ->assertJsonPath('data.service_charge_amount', '7500.00')
            ->assertJsonPath('data.total_amount', '172500.00')
            ->assertJsonPath('data.balance_amount', '0.00');
        $this->assertDatabaseHas('bookings', [
            'id' => $bookingId,
            'tax_percentage' => 10,
            'service_charge_percentage' => 5,
            'total_amount' => 172500,
            'paid_amount' => 172500,
        ]);
        $this->assertDatabaseHas('cashbooks', ['id' => $cashbook->id, 'current_balance' => 172500]);
    }

    public function test_checkout_preserves_charges_saved_on_booking(): void
    {
        $room = $this->createAvailableRoom([
            'price' => 150000,
        ]);
        $headers = $this->posAuthHeaders();
        $cashbook = $this->createCashbook();

        $bookingId = $this->withHeaders($headers)
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'guest_name' => 'Checkout Guest',
                'expected_check_in_at' => now()->toDateTimeString(),
                'expected_check_out_at' => now()->addDay()->toDateTimeString(),
                'check_in_now' => true,
                'tax_percentage' => 10,
                'tax_amount' => 15000,
                'service_charge_percentage' => 5,
                'service_charge_amount' => 7500,
            ])->json('data.id');

        $this->assertDatabaseHas('bookings', [
            'id' => $bookingId,
            'tax_percentage' => 10,
            'service_charge_percentage' => 5,
            'total_amount' => 172500,
            'balance_amount' => 172500,
        ]);

        $this->withHeaders($headers)
            ->postJson("/api/v1/pos/bookings/{$bookingId}/checkout", [
                'cashbook_id' => $cashbook->id,
                'payment_method' => PaymentMethodEnum::Cash->value,
                'amount' => 172500,
            ])->assertOk()
            ->assertJsonPath('data.tax_amount', '15000.00')
            ->assertJsonPath('data.service_charge_amount', '7500.00')
            ->assertJsonPath('data.total_amount', '172500.00')
            ->assertJsonPath('data.balance_amount', '0.00');
    }

    public function test_it_checks_out_with_checkout_payment(): void
    {
        $room = $this->createAvailableRoom([
            'price' => 100,
        ]);
        $headers = $this->posAuthHeaders();
        $cashbook = $this->createCashbook();

        $bookingId = $this->withHeaders($headers)
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'guest_name' => 'Checkout Guest',
                'expected_check_in_at' => now()->toDateTimeString(),
                'expected_check_out_at' => now()->addDay()->toDateTimeString(),
                'check_in_now' => true,
            ])->json('data.id');

        $this->withHeaders($headers)
            ->postJson("/api/v1/pos/bookings/{$bookingId}/checkout", [
                'cashbook_id' => $cashbook->id,
                'payment_method' => PaymentMethodEnum::Cash->value,
                'amount' => 100,
                'note' => 'Final payment',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatusEnum::CheckedOut->value)
            ->assertJsonPath('data.paid_amount', '100.00')
            ->assertJsonPath('data.balance_amount', '0.00')
            ->assertJsonPath('data.room.status', RoomStatusEnum::Dirty->value)
            ->assertJsonPath('data.payments.0.payment_type', BookingPaymentTypeEnum::Checkout->value)
            ->assertJsonPath('data.payments.0.cashbook_id', $cashbook->id)
            ->assertJsonPath('data.payments.0.payment_method', PaymentMethodEnum::Cash->value);

        $this->assertDatabaseHas('booking_payments', [
            'booking_id' => $bookingId,
            'cashbook_id' => $cashbook->id,
            'payment_type' => BookingPaymentTypeEnum::Checkout->value,
            'payment_method' => PaymentMethodEnum::Cash->value,
            'amount' => 100,
        ]);

        $this->assertDatabaseHas('cashbook_transactions', [
            'cashbook_id' => $cashbook->id,
            'transaction_type' => CashbookTransactionTypeEnum::Income->value,
            'amount' => 100,
            'balance_after' => 100,
            'reference_type' => 'booking_payment',
        ]);
        $this->assertDatabaseHas('cashbooks', [
            'id' => $cashbook->id,
            'current_balance' => 100,
        ]);
    }

    public function test_it_adds_partial_payment_to_checked_in_booking(): void
    {
        $room = $this->createAvailableRoom([
            'price' => 100,
        ]);
        $headers = $this->posAuthHeaders();
        $cashbook = $this->createCashbook();

        $bookingId = $this->withHeaders($headers)
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'guest_name' => 'Partial Guest',
                'expected_check_in_at' => now()->toDateTimeString(),
                'expected_check_out_at' => now()->addDay()->toDateTimeString(),
                'check_in_now' => true,
            ])->json('data.id');

        $this->withHeaders($headers)
            ->postJson("/api/v1/pos/bookings/{$bookingId}/payments", [
                'cashbook_id' => $cashbook->id,
                'payment_method' => PaymentMethodEnum::KPay->value,
                'amount' => 40,
                'note' => 'Partial payment',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatusEnum::CheckedIn->value)
            ->assertJsonPath('data.paid_amount', '40.00')
            ->assertJsonPath('data.balance_amount', '60.00')
            ->assertJsonPath('data.payments.0.payment_type', BookingPaymentTypeEnum::Partial->value)
            ->assertJsonPath('data.payments.0.cashbook_id', $cashbook->id)
            ->assertJsonPath('data.payments.0.payment_method', PaymentMethodEnum::KPay->value);

        $this->assertDatabaseHas('booking_payments', [
            'booking_id' => $bookingId,
            'cashbook_id' => $cashbook->id,
            'payment_type' => BookingPaymentTypeEnum::Partial->value,
            'payment_method' => PaymentMethodEnum::KPay->value,
            'amount' => 40,
        ]);

        $this->assertDatabaseHas('cashbook_transactions', [
            'cashbook_id' => $cashbook->id,
            'transaction_type' => CashbookTransactionTypeEnum::Income->value,
            'amount' => 40,
            'balance_after' => 40,
            'reference_type' => 'booking_payment',
        ]);
        $this->assertDatabaseHas('cashbooks', [
            'id' => $cashbook->id,
            'current_balance' => 40,
        ]);
    }

    public function test_it_blocks_partial_payment_above_remaining_balance(): void
    {
        $room = $this->createAvailableRoom([
            'price' => 100,
        ]);
        $headers = $this->posAuthHeaders();
        $cashbook = $this->createCashbook();

        $bookingId = $this->withHeaders($headers)
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'guest_name' => 'Partial Guest',
                'expected_check_in_at' => now()->toDateTimeString(),
                'expected_check_out_at' => now()->addDay()->toDateTimeString(),
                'check_in_now' => true,
            ])->json('data.id');

        $this->withHeaders($headers)
            ->postJson("/api/v1/pos/bookings/{$bookingId}/payments", [
                'cashbook_id' => $cashbook->id,
                'payment_method' => PaymentMethodEnum::Cash->value,
                'amount' => 120,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('success', false);
    }

    public function test_it_blocks_checkout_payment_below_remaining_balance(): void
    {
        $room = $this->createAvailableRoom([
            'price' => 100,
        ]);
        $headers = $this->posAuthHeaders();
        $cashbook = $this->createCashbook();

        $bookingId = $this->withHeaders($headers)
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'guest_name' => 'Checkout Guest',
                'expected_check_in_at' => now()->toDateTimeString(),
                'expected_check_out_at' => now()->addDay()->toDateTimeString(),
                'check_in_now' => true,
            ])->json('data.id');

        $this->withHeaders($headers)
            ->postJson("/api/v1/pos/bookings/{$bookingId}/checkout", [
                'cashbook_id' => $cashbook->id,
                'payment_method' => PaymentMethodEnum::Cash->value,
                'amount' => 50,
                'note' => 'Final payment',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('success', false);
    }

    public function test_it_blocks_booking_a_room_that_is_not_available(): void
    {
        $room = $this->createAvailableRoom([
            'status' => RoomStatusEnum::Occupied->value,
        ]);

        $this->withHeaders($this->posAuthHeaders())
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'guest_name' => 'Aung Aung',
                'expected_check_in_at' => now()->toDateTimeString(),
                'expected_check_out_at' => now()->addDay()->toDateTimeString(),
            ])
            ->assertUnprocessable()
            ->assertJsonPath('success', false);
    }

    public function test_it_defaults_immediate_check_in_to_walk_in_booking_type(): void
    {
        $room = $this->createAvailableRoom();

        $this->withHeaders($this->posAuthHeaders())
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'guest_name' => 'Walk In Guest',
                'expected_check_in_at' => now()->toDateTimeString(),
                'expected_check_out_at' => now()->addDay()->toDateTimeString(),
                'check_in_now' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.booking_type', BookingTypeEnum::WalkIn->value)
            ->assertJsonPath('data.status', BookingStatusEnum::CheckedIn->value);
    }

    public function test_it_checks_in_walk_in_booking_even_without_check_in_now_flag(): void
    {
        $room = $this->createAvailableRoom();

        $this->withHeaders($this->posAuthHeaders())
            ->postJson('/api/v1/pos/bookings', [
                'room_id' => $room->id,
                'booking_type' => BookingTypeEnum::WalkIn->value,
                'guest_name' => 'Walk In Guest',
                'expected_check_in_at' => now()->toDateTimeString(),
                'expected_check_out_at' => now()->addDay()->toDateTimeString(),
            ])
            ->assertCreated()
            ->assertJsonPath('data.booking_type', BookingTypeEnum::WalkIn->value)
            ->assertJsonPath('data.status', BookingStatusEnum::CheckedIn->value)
            ->assertJsonPath('data.room.status', RoomStatusEnum::Occupied->value);

        $this->assertDatabaseHas('rooms', [
            'id' => $room->id,
            'status' => RoomStatusEnum::Occupied->value,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createAvailableRoom(array $overrides = []): Room
    {
        $category = RoomCategory::query()->create([
            'name' => fake()->unique()->word(),
            'is_active' => true,
        ]);

        return Room::query()->create(array_merge([
            'name' => fake()->unique()->numerify('Room ###'),
            'room_category_id' => $category->id,
            'price' => 100,
            'status' => RoomStatusEnum::Available->value,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createBoardBooking(Room $room, array $overrides = []): Booking
    {
        return Booking::query()->create(array_merge([
            'booking_no' => fake()->unique()->bothify('BK-###??'),
            'room_id' => $room->id,
            'booking_type' => BookingTypeEnum::Reservation,
            'charge_type' => BookingChargeTypeEnum::Day,
            'guest_name' => 'Board Guest',
            'expected_check_in_at' => '2026-11-21 14:00:00',
            'expected_check_out_at' => '2026-11-21 18:00:00',
            'status' => BookingStatusEnum::Reserved,
            'room_rate' => 100,
            'subtotal' => 100,
            'total_amount' => 100,
        ], $overrides));
    }

    private function createCashbook(): Cashbook
    {
        return Cashbook::query()->create([
            'code' => fake()->unique()->bothify('CB-###'),
            'name' => fake()->unique()->words(2, true),
            'type' => CashbookTypeEnum::Cash->value,
            'opening_balance' => 0,
            'current_balance' => 0,
            'is_active' => true,
        ]);
    }

    /**
     * @param  list<string>|null  $permissions
     * @return array<string, string>
     */
    private function posAuthHeaders(?array $permissions = null): array
    {
        $user = User::factory()->withPermissions($permissions)->create([
            'email' => fake()->unique()->safeEmail(),
            'password' => 'password',
            'role' => UserRoleEnum::RestaurantAdministrator->value,
            'portal_access' => UserPortalAccessEnum::Pos->value,
        ]);

        $token = $this->postJson('/api/v1/pos/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->json('data.token');

        return ['Authorization' => "Bearer {$token}"];
    }
}

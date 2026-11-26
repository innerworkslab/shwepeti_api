<?php

namespace App\Http\Resources\Pos\Rooms;

use App\Http\Resources\Concerns\FormatsDateTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DailyRoomBoardBookingResource extends JsonResource
{
    use FormatsDateTime;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $total = (float) $this->total_amount + (float) $this->food_order_amount + (float) $this->service_order_amount;

        return [
            'id' => $this->id,
            'booking_no' => $this->booking_no,
            'status' => $this->status->value,
            'guest_name' => $this->guest_name,
            'guest_phone' => $this->guest_phone,
            'expected_check_in_at' => $this->dateTime($this->expected_check_in_at),
            'expected_check_out_at' => $this->dateTime($this->expected_check_out_at),
            'checked_in_at' => $this->dateTime($this->checked_in_at),
            'checked_out_at' => $this->dateTime($this->checked_out_at),
            'room_rate' => $this->room_rate,
            'grand_total_amount' => number_format($total, 2, '.', ''),
            'paid_amount' => $this->paid_amount,
            'balance_amount' => number_format(max(0, $total - (float) $this->paid_amount), 2, '.', ''),
        ];
    }
}

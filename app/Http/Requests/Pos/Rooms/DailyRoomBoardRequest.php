<?php

namespace App\Http\Requests\Pos\Rooms;

use App\Enums\RoomStatusEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DailyRoomBoardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'date' => ['nullable', 'date_format:Y-m-d'],
            'search' => ['nullable', 'string', 'max:255'],
            'room_category_id' => ['nullable', 'integer', 'exists:room_categories,id'],
            'status' => ['nullable', Rule::in(RoomStatusEnum::values())],
            'floor' => ['nullable', 'integer', 'min:0'],
        ];
    }
}

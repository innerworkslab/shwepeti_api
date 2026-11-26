<?php

namespace App\Http\Requests\Rooms;

use App\Enums\RoomStatusEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveRoomStatusRequest extends FormRequest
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
            'status' => ['required', Rule::in([
                RoomStatusEnum::Available->value,
                RoomStatusEnum::Maintenance->value,
                RoomStatusEnum::Cleaning->value,
                RoomStatusEnum::OutOfService->value,
            ])],
        ];
    }
}

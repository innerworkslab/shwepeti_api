<?php

namespace App\Http\Requests\OpeningBalances;

use App\Enums\OpeningBalanceStatusEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateOpeningBalanceStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'id' => ['required', 'integer', 'min:1'],
            'status' => ['required', Rule::enum(OpeningBalanceStatusEnum::class)->only([
                OpeningBalanceStatusEnum::Confirmed,
                OpeningBalanceStatusEnum::Cancelled,
            ])],
        ];
    }
}

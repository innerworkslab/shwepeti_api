<?php

namespace App\Http\Requests\OpeningBalances;

use App\Enums\OpeningBalanceStatusEnum;
use App\Enums\OpeningBalanceTypeEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListOpeningBalanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $forCashbook = $this->route('openingBalanceType') === OpeningBalanceTypeEnum::Cashbook->value;

        return [
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::enum(OpeningBalanceStatusEnum::class)],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', Rule::when($this->filled('date_from'), 'after_or_equal:date_from')],
            'cashbook_id' => $forCashbook ? ['nullable', 'integer', 'exists:cashbooks,id'] : ['missing'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}

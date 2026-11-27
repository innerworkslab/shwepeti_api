<?php

namespace App\Http\Requests\OpeningBalances;

use App\Enums\OpeningBalanceTypeEnum;
use Illuminate\Foundation\Http\FormRequest;

class StoreOpeningBalanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $forCashbook = $this->route('openingBalanceType') === OpeningBalanceTypeEnum::Cashbook->value;

        return [
            'reference_no' => ['missing'],
            'type' => ['missing'],
            'date' => ['required', 'date_format:Y-m-d'],
            'remark' => ['nullable', 'string'],
            'cashbooks' => $forCashbook ? ['required', 'array', 'list', 'min:1'] : ['missing'],
            'cashbooks.*' => ['required', 'array:cashbook_id,amount'],
            'cashbooks.*.cashbook_id' => ['required', 'integer', 'distinct', 'exists:cashbooks,id'],
            'cashbooks.*.amount' => ['required', 'numeric', 'regex:/^\d{1,18}(\.\d{1,2})?$/D'],
            'items' => $forCashbook ? ['missing'] : ['required', 'array', 'list', 'min:1'],
            'items.*' => ['required', 'array:item_id,warehouse_id,qty,unit_cost'],
            'items.*.item_id' => ['required', 'integer', 'exists:items,id'],
            'items.*.warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'items.*.qty' => ['required', 'numeric', 'regex:/^\d{1,14}(\.\d{1,6})?$/D', 'gt:0'],
            'items.*.unit_cost' => ['required', 'numeric', 'regex:/^\d{1,14}(\.\d{1,6})?$/D'],
        ];
    }
}

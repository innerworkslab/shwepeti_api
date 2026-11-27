<?php

namespace App\Services\OpeningBalances;

use App\Enums\CashbookTransactionTypeEnum;
use App\Enums\OpeningBalanceStatusEnum;
use App\Enums\OpeningBalanceTypeEnum;
use App\Models\Cashbook;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

class OpeningBalanceService
{
    /**
     * @param  array{search?: ?string, status?: ?string, date_from?: ?string, date_to?: ?string, cashbook_id?: int|string|null, page?: int|string|null, per_page?: int|string|null}  $filters
     */
    public function paginate(OpeningBalanceTypeEnum $type, array $filters): LengthAwarePaginator
    {
        $query = DB::table('opening_balances')->where('type', $type->value);

        if (filled($filters['search'] ?? null)) {
            $query->whereLike('reference_no', '%'.$filters['search'].'%');
        }

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (isset($filters['date_from'])) {
            $query->where('date', '>=', $filters['date_from']);
        }

        if (isset($filters['date_to'])) {
            $query->where('date', '<=', $filters['date_to']);
        }

        if (isset($filters['cashbook_id'])) {
            $query->whereIn('id', DB::table('opening_balance_cashbooks')
                ->select('opening_balance_id')
                ->where('cashbook_id', $filters['cashbook_id']));
        }

        $balances = $query->orderByDesc('id')->paginate(
            (int) ($filters['per_page'] ?? 15),
            page: (int) ($filters['page'] ?? 1),
        );

        if ($balances->isEmpty()) {
            return $balances;
        }

        $forCashbook = $type === OpeningBalanceTypeEnum::Cashbook;
        $detailKey = $forCashbook ? 'cashbooks' : 'items';
        $detailTable = $forCashbook ? 'opening_balance_cashbooks' : 'opening_balance_items';
        $decimalScales = $forCashbook ? ['amount' => 2] : ['qty' => 6, 'unit_cost' => 6, 'total_value' => 2];
        $idColumns = $forCashbook ? ['cashbook_id'] : ['item_id', 'warehouse_id'];
        $details = DB::table($detailTable)
            ->whereIn('opening_balance_id', $balances->pluck('id'))
            ->orderBy('id')
            ->get(['opening_balance_id', ...$idColumns, ...array_keys($decimalScales)])
            ->groupBy('opening_balance_id');

        return $balances->through(function (stdClass $header) use ($details, $detailKey, $decimalScales): array {
            $lines = $details->get($header->id, collect())->map(function (stdClass $detail) use ($decimalScales): array {
                $line = (array) $detail;
                unset($line['opening_balance_id']);

                foreach ($decimalScales as $column => $scale) {
                    $line[$column] = (string) BigDecimal::of((string) $line[$column])->toScale($scale, RoundingMode::HalfUp);
                }

                return $line;
            });

            return (array) $header + [$detailKey => $lines->all()];
        });
    }

    /**
     * @param  array{date: string, remark?: ?string, cashbooks?: list<array{cashbook_id: int|string, amount: int|float|string}>, items?: list<array{item_id: int|string, warehouse_id: int|string, qty: int|float|string, unit_cost: int|float|string}>}  $data
     * @return array<string, mixed>
     */
    public function create(OpeningBalanceTypeEnum $type, array $data, User $actor): array
    {
        $forCashbook = $type === OpeningBalanceTypeEnum::Cashbook;
        $detailKey = $forCashbook ? 'cashbooks' : 'items';
        $detailTable = $forCashbook ? 'opening_balance_cashbooks' : 'opening_balance_items';
        $details = $forCashbook
            ? array_map(fn (array $line): array => [
                'cashbook_id' => (int) $line['cashbook_id'],
                'amount' => (string) BigDecimal::of((string) $line['amount'])->toScale(2),
            ], $data['cashbooks'])
            : $this->itemDetails($data['items']);
        $header = [
            'reference_no' => ($forCashbook ? 'OB-CASH-' : 'OB-ITEM-').Str::uuid(),
            'date' => $data['date'],
            'type' => $type->value,
            'status' => OpeningBalanceStatusEnum::Draft->value,
            'remark' => $data['remark'] ?? null,
            'created_by' => $actor->id,
        ];

        return DB::transaction(function () use ($header, $details, $detailKey, $detailTable): array {
            $timestamp = now();
            $timestamps = ['created_at' => $timestamp, 'updated_at' => $timestamp];
            $id = DB::table('opening_balances')->insertGetId($header + $timestamps);

            DB::table($detailTable)->insert(array_map(
                fn (array $line): array => $line + ['opening_balance_id' => $id] + $timestamps,
                $details,
            ));

            return ['id' => $id] + $header + [$detailKey => $details];
        }, 3);
    }

    /** @return array<string, mixed> */
    public function updateStatus(OpeningBalanceTypeEnum $type, int $id, OpeningBalanceStatusEnum $status, User $actor): array
    {
        return DB::transaction(function () use ($type, $id, $status, $actor): array {
            $query = DB::table('opening_balances')->where('id', $id)->where('type', $type->value);
            $balance = (clone $query)->lockForUpdate()->firstOrFail();

            if ($balance->status !== OpeningBalanceStatusEnum::Draft->value || $status === OpeningBalanceStatusEnum::Draft) {
                throw ValidationException::withMessages(['status' => ['Only draft opening balances can be confirmed or cancelled.']]);
            }

            if ($type === OpeningBalanceTypeEnum::Cashbook && $status === OpeningBalanceStatusEnum::Confirmed) {
                $this->postCashbookOpening($id, $balance->date, $balance->remark, $actor);
            }

            $timestamp = now()->toDateTimeString();
            $changes = [
                'status' => $status->value,
                $status->value.'_by' => $actor->id,
                $status->value.'_at' => $timestamp,
                'updated_at' => $timestamp,
            ];
            $query->update($changes);

            return array_replace((array) $balance, $changes);
        }, 3);
    }

    private function postCashbookOpening(int $id, string $date, ?string $remark, User $actor): void
    {
        $lines = DB::table('opening_balance_cashbooks')->where('opening_balance_id', $id)->orderBy('cashbook_id')->get();

        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['cashbooks' => ['Add a cashbook before confirming the opening balance.']]);
        }

        $cashbooks = Cashbook::query()->whereKey($lines->pluck('cashbook_id')->all())
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        foreach ($lines as $line) {
            $cashbook = $cashbooks->get($line->cashbook_id);

            if (! $cashbook?->is_active) {
                throw ValidationException::withMessages(['cashbooks' => ["Cashbook {$line->cashbook_id} must be active to post an opening balance."]]);
            }

            if ($cashbook->opening_balance !== '0.00' || $cashbook->current_balance !== '0.00'
                || $cashbook->transactions()->lockForUpdate()->first(['id']) !== null
                || $cashbook->closings()->lockForUpdate()->first(['id']) !== null) {
                throw ValidationException::withMessages(['cashbooks' => ["Cashbook {$cashbook->id} must have a zero balance and no prior transactions or daily closings."]]);
            }

            $amount = BigDecimal::of((string) $line->amount)->toScale(2);

            if ($amount->isNegative() || $amount->isGreaterThan('9999999999999999.99')) {
                throw ValidationException::withMessages(['cashbooks' => ["The opening amount for cashbook {$cashbook->id} exceeds the supported range."]]);
            }

            $cashbook->transactions()->create([
                'reference_no' => 'CBT-'.Str::uuid(),
                'transaction_type' => CashbookTransactionTypeEnum::Income,
                'amount' => (string) $amount,
                'balance_after' => (string) $amount,
                'transaction_date' => $date,
                'reference_type' => 'opening_balance',
                'reference_id' => $id,
                'remark' => $remark,
                'created_by' => $actor->id,
            ]);

            $cashbook->current_balance = (string) $amount;
            $cashbook->save();
        }
    }

    /**
     * @param  list<array{item_id: int|string, warehouse_id: int|string, qty: int|float|string, unit_cost: int|float|string}>  $items
     * @return list<array{item_id: int, warehouse_id: int, qty: string, unit_cost: string, total_value: string}>
     */
    private function itemDetails(array $items): array
    {
        $details = [];
        $seen = [];

        foreach ($items as $index => $line) {
            $itemId = (int) $line['item_id'];
            $warehouseId = (int) $line['warehouse_id'];
            $key = "$itemId:$warehouseId";

            if (isset($seen[$key])) {
                throw ValidationException::withMessages(["items.$index.warehouse_id" => ['Each item and warehouse combination may appear only once.']]);
            }

            $qty = BigDecimal::of((string) $line['qty'])->toScale(6);
            $unitCost = BigDecimal::of((string) $line['unit_cost'])->toScale(6);
            $totalValue = $qty->multipliedBy($unitCost)->toScale(2, RoundingMode::HalfUp);

            if ($totalValue->isGreaterThan('999999999999999999.99')) {
                throw ValidationException::withMessages(["items.$index.unit_cost" => ['The item total value exceeds the supported limit.']]);
            }

            $seen[$key] = true;
            $details[] = [
                'item_id' => $itemId,
                'warehouse_id' => $warehouseId,
                'qty' => (string) $qty,
                'unit_cost' => (string) $unitCost,
                'total_value' => (string) $totalValue,
            ];
        }

        return $details;
    }
}

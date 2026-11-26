<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reports\ProfitAndLossReportRequest;
use App\Services\Reports\HotelReportExportService;
use App\Services\Reports\ProfitAndLossReportService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProfitAndLossReportController extends Controller
{
    public function __construct(private readonly ProfitAndLossReportService $profitAndLossReportService) {}

    public function index(ProfitAndLossReportRequest $request): JsonResponse
    {
        $report = $this->profitAndLossReportService->get($request->validated());

        return ApiResponse::success(
            'Profit and loss report retrieved successfully.',
            $report['rows'],
            $report['meta'],
        );
    }

    public function export(ProfitAndLossReportRequest $request, HotelReportExportService $exporter): StreamedResponse
    {
        $report = $this->profitAndLossReportService->get($request->validated());
        $meta = $report['meta'];

        return $exporter->download([
            'report' => 'profit-and-loss',
            'date_from' => $meta['date_from'],
            'date_to' => $meta['date_to'],
            'currency' => $meta['currency'],
            'rows' => $report['rows'],
            'summary' => [
                'basis' => $meta['basis'],
                'missing_cost_count' => $meta['missing_cost_count'],
                'recorded_total_expense' => $meta['recorded_total_expense'],
                'profit_before_unrecorded_costs' => $meta['profit_before_unrecorded_costs'],
            ],
        ], "profit-and-loss_{$meta['date_from']}_{$meta['date_to']}.xlsx");
    }
}

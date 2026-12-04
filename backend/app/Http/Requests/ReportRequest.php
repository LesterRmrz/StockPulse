<?php

namespace App\Http\Requests;

use App\Queries\SalesAnalytics;
use App\Support\ReportPeriod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The filters every report shares: ?days=7|30|90 and an optional ?warehouse_id.
 * Used by the dashboard, the analytics page and the CSV exports, so they always
 * agree on what "the last 30 days in MNL-01" means.
 */
class ReportRequest extends FormRequest
{
    public const RANGES = [7, 30, 90];

    public function rules(): array
    {
        return [
            'days' => ['sometimes', 'integer', Rule::in(self::RANGES)],
            'warehouse_id' => ['sometimes', 'nullable', 'integer', Rule::exists('warehouses', 'id')],
        ];
    }

    public function period(): ReportPeriod
    {
        return ReportPeriod::lastDays((int) $this->validated('days', 30));
    }

    public function warehouseId(): ?int
    {
        $id = $this->validated('warehouse_id');

        return $id === null ? null : (int) $id;
    }

    public function analytics(): SalesAnalytics
    {
        return new SalesAnalytics($this->period(), $this->warehouseId());
    }

    /** What the response says it covers, so the page can label it. */
    public function periodSummary(): array
    {
        $period = $this->period();

        return [
            'from' => $period->from->toDateString(),
            'to' => $period->to->toDateString(),
            'days' => $period->days(),
            'timezone' => ReportPeriod::timezone(),
            'warehouse_id' => $this->warehouseId(),
        ];
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Services\LeaveRules;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * "Hạn mức phép" — balanceEditor của app cũ (index.html:1959-1978). Chỉ HR (chính sách balances_hr);
 * người khác chỉ thấy hạn mức của chính mình ở phần tóm tắt của GET /api/leave-requests.
 */
class LeaveBalanceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->isHr(), 403, 'Chỉ HR xem được hạn mức phép của mọi người.');
        [$year, $typeKey] = $this->period($request);

        return response()->json($this->payload($year, $typeKey));
    }

    /** Lưu một lượt: mỗi nhân sự đang làm một dòng (employee_id, năm, loại) — upsert như app cũ. */
    public function update(Request $request): JsonResponse
    {
        abort_unless($request->user()->isHr(), 403, 'Chỉ HR sửa được hạn mức phép.');
        [$year, $typeKey] = $this->period($request);
        $data = $request->validate([
            'rows' => ['required', 'array', 'max:2000'],
            'rows.*.employee_id' => ['required', 'uuid', 'distinct', Rule::exists('employees', 'id')],
            'rows.*.days_total' => ['nullable', 'numeric', 'min:0', 'max:999.9'],
        ], [], ['rows' => 'danh sách hạn mức', 'rows.*.employee_id' => 'nhân sự', 'rows.*.days_total' => 'số ngày phép']);

        $rows = array_map(fn ($r) => [
            'employee_id' => $r['employee_id'], 'year' => $year, 'type_key' => $typeKey,
            'days_total' => round((float) ($r['days_total'] ?? 0), 1),
        ], $data['rows']);
        DB::transaction(fn () => LeaveBalance::upsert($rows, ['employee_id', 'year', 'type_key'], ['days_total']));
        Audit::log('leave.balances', 'leave_balances', ['year' => $year, 'type_key' => $typeKey, 'rows' => count($rows)]);

        return response()->json($this->payload($year, $typeKey) + ['message' => 'Đã lưu hạn mức phép']);
    }

    /** @return array{int, string} */
    private function period(Request $request): array
    {
        $v = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'type_key' => ['nullable', 'string', Rule::exists('leave_types', 'key')],
        ], [], ['year' => 'năm', 'type_key' => 'loại nghỉ']);

        return [(int) ($v['year'] ?? now(config('app.timezone'))->year), $v['type_key'] ?? 'annual'];
    }

    /**
     * Nhân sự chưa nghỉ việc (như app cũ) + người đã nghỉ nhưng có hạn mức trong kỳ, kèm số ngày đã dùng
     * (đơn đã duyệt cùng loại, ngày bắt đầu trong năm; đơn từ Form chỉ tính phần hưởng lương) và còn lại.
     */
    private function payload(int $year, string $typeKey): array
    {
        $type = LeaveType::find($typeKey);
        $default = (float) ($type?->default_days ?? 0);
        $balances = LeaveBalance::where(['year' => $year, 'type_key' => $typeKey])->pluck('days_total', 'employee_id');
        $used = LeaveRequest::where(['type_key' => $typeKey, 'status' => 'approved'])->whereYear('start_date', $year)
            ->selectRaw('employee_id, sum('.LeaveRules::USED_SQL.') as d')->groupBy('employee_id')->pluck('d', 'employee_id');

        $rows = Employee::where(fn ($q) => $q->where('status', '!=', 'left')->orWhereNull('status')
            ->orWhereIn('id', $balances->keys()))
            ->orderBy('full_name')->get(['id', 'full_name', 'employee_code', 'department', 'status'])
            ->map(function (Employee $e) use ($balances, $used, $default) {
                $saved = isset($balances[$e->id]) ? (float) $balances[$e->id] : null;
                $total = $saved ?? $default;
                $u = (float) ($used[$e->id] ?? 0);

                return [
                    'employee_id' => $e->id, 'full_name' => $e->full_name, 'employee_code' => $e->employee_code,
                    'department' => $e->department, 'status' => $e->status,
                    'days_total' => $saved, 'total' => $total, 'used' => $u, 'left' => $total - $u,
                ];
            });

        return [
            'year' => $year, 'type_key' => $typeKey, 'type_label' => $type?->label ?? $typeKey,
            'default_days' => $default, 'data' => $rows->values(),
        ];
    }
}

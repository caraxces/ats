<?php

namespace App\Excel\Sheets;

use App\Excel\Column;
use App\Excel\Sheet;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Services\LeaveRules;
use Illuminate\Support\Collection;

/**
 * Đơn nghỉ phép — chỉ xuất. Cột giữ đúng SHEETS.leave của app cũ (index.html:1152-1165): "Loại nghỉ" là mã
 * thô (annual, sick…), không phải nhãn. Xuất đúng phạm vi người xem thấy trên màn hình.
 */
final class LeaveSheet extends Sheet
{
    /** @var Collection<string, string>|null id → họ tên */
    private ?Collection $names = null;

    public static function entity(): string
    {
        return 'leave';
    }

    public function label(): string
    {
        return 'Đơn nghỉ phép';
    }

    public function stem(): string
    {
        return 'don-nghi-phep';
    }

    public function module(): string
    {
        return 'leave';
    }

    public function columns(): array
    {
        return [
            new Column('Nhân sự', 'employee_id', 'lookup', display: fn ($id) => $this->names()[$id] ?? ''),
            new Column('Loại nghỉ', 'type_key'),
            new Column('Từ ngày', 'start_date', 'date'),
            new Column('Đến ngày', 'end_date', 'date'),
            new Column('Số ngày', 'days', 'num'),
            new Column('Trạng thái', 'status', 'map', options: LeaveRequest::STATUSES),
            new Column('Lý do', 'reason', 'longtext'),
            new Column('Người duyệt', 'approver_name'),
        ];
    }

    public function exportRows(): Collection
    {
        return LeaveRules::scope(LeaveRequest::query(), auth()->user())
            ->orderByDesc('start_date')->orderByDesc('created_at')->get()
            ->map(fn (LeaveRequest $l) => [
                'employee_id' => $l->employee_id, 'type_key' => $l->type_key,
                'start_date' => $l->start_date?->format('Y-m-d'), 'end_date' => $l->end_date?->format('Y-m-d'),
                'days' => $l->days, 'status' => $l->status, 'reason' => $l->reason, 'approver_name' => $l->approver_name,
            ]);
    }

    private function names(): Collection
    {
        return $this->names ??= Employee::pluck('full_name', 'id');
    }
}

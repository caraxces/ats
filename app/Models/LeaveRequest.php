<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Đơn nghỉ phép (app cũ: leave_requests). Quy tắc ghi ở App\Services\LeaveRules. */
class LeaveRequest extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    /** Nhãn trạng thái — LEAVE_STATUS của app cũ (index.html:1844). */
    public const STATUSES = ['pending' => 'Chờ duyệt', 'approved' => 'Đã duyệt', 'rejected' => 'Từ chối', 'cancelled' => 'Đã huỷ'];

    /** Nguồn đơn: tạo trong app, hoặc kéo về từ Google Form (App\Services\LeaveSheet\Sync). */
    public const SOURCES = ['app' => 'Ứng dụng', 'form' => 'Form'];

    protected $fillable = ['employee_id', 'type_key', 'start_date', 'end_date', 'days', 'reason', 'status', 'approver_name', 'decided_at', 'decision_note', 'created_by',
        'source', 'source_ref', 'start_time', 'end_time', 'paid_days', 'unpaid_days', 'trip_days', 'ot_hours', 'ot_kind', 'ot_pay',
        'women_benefit', 'paid_kind', 'unpaid_reason', 'trip_reason', 'other_reason', 'form_department', 'submitter_email',
        'approver_emails', 'submitted_at'];

    protected $attributes = ['source' => 'app'];

    protected function casts(): array
    {
        return ['start_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d', 'decided_at' => 'datetime', 'days' => 'float',
            'paid_days' => 'float', 'hr_paid_days' => 'float', 'hr_unpaid_days' => 'float', 'hr_adjusted_at' => 'datetime', 'unpaid_days' => 'float', 'trip_days' => 'float', 'ot_hours' => 'float',
            'approver_emails' => 'array', 'submitted_at' => 'datetime'];
    }

    public function sheetRow(): HasOne
    {
        return $this->hasOne(LeaveSheetRow::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class, 'type_key', 'key');
    }
}

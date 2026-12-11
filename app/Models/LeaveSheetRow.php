<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Một dòng của Google Sheet đơn nghỉ (bảng tạm). Khoá nguồn = hash(tab | timestamp | email), xem
 * App\Services\LeaveSheet\Parser::sourceKey(). match_status: imported | unmatched | ignored | removed | error.
 */
class LeaveSheetRow extends Model
{
    use HasUuids;

    public const STATUSES = [
        'imported' => 'Đã nhập', 'unmatched' => 'Chưa khớp nhân sự', 'ignored' => 'Bỏ qua',
        'removed' => 'Đã xoá khỏi Sheet', 'error' => 'Lỗi dữ liệu',
    ];

    protected $fillable = ['source_key', 'tab', 'row_number', 'raw', 'content_hash', 'match_status', 'leave_request_id',
        'emp_code', 'emp_email', 'emp_name', 'submitted_at', 'error', 'warnings', 'last_seen_at', 'ignored_at', 'ignored_by',
        'writeback_pending', 'writeback_error', 'written_back_at'];

    protected function casts(): array
    {
        return ['raw' => 'array', 'warnings' => 'array', 'submitted_at' => 'datetime', 'last_seen_at' => 'datetime',
            'ignored_at' => 'datetime', 'written_back_at' => 'datetime', 'writeback_pending' => 'boolean', 'row_number' => 'integer'];
    }

    public function leaveRequest(): BelongsTo
    {
        return $this->belongsTo(LeaveRequest::class);
    }
}

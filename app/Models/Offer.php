<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Offer extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    /** Nháp → Đã gửi (tự chuyển khi gửi email) → Đồng ý / Từ chối / Hết hạn (chọn tay), như app cũ. */
    public const STATUSES = ['draft' => 'Nháp', 'sent' => 'Đã gửi', 'accepted' => 'Đồng ý', 'declined' => 'Từ chối', 'expired' => 'Hết hạn'];

    protected $fillable = [
        'candidate_id', 'job_id', 'candidate_name', 'candidate_email', 'position_title', 'department', 'salary_gross',
        'allowance', 'start_date', 'probation_months', 'probation_salary_pct', 'work_location', 'work_time',
        'manager_name', 'signer_name', 'signer_title', 'expires_on', 'status', 'note', 'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d', 'expires_on' => 'date:Y-m-d', 'sent_at' => 'datetime', 'created_at' => 'datetime',
            'salary_gross' => 'integer', 'probation_months' => 'float', 'probation_salary_pct' => 'integer',
        ];
    }

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class);
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(JobOpening::class, 'job_id');
    }

    public function emails(): HasMany
    {
        return $this->hasMany(EmailLog::class);
    }

    /** Sau khi gửi thư (Gmail hoặc máy chủ): offer đang Nháp → Đã gửi + sent_at. Trạng thái khác giữ nguyên. */
    public function markSent(): void
    {
        if ($this->status === 'draft') {
            $this->forceFill(['status' => 'sent', 'sent_at' => now()])->save();
        }
    }
}

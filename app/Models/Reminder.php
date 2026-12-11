<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Nhắc việc trên Tổng quan (bảng `notifications`, giữ tên như Supabase). */
class Reminder extends Model
{
    use HasUuids;

    protected $table = 'notifications';

    public const UPDATED_AT = null;

    public const KINDS = [
        'contract_expiring' => 'Hợp đồng',
        'probation_due' => 'Thử việc',
        'onboarding_overdue' => 'Onboarding',
        'offer_expiring' => 'Offer',
        'leave_pending' => 'Nghỉ phép',
    ];

    protected $fillable = ['kind', 'title', 'body', 'due_date', 'ref_table', 'ref_id', 'status', 'resolved_by', 'resolved_at'];

    protected function casts(): array
    {
        return ['due_date' => 'date:Y-m-d', 'resolved_at' => 'datetime'];
    }
}

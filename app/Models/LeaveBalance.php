<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Hạn mức phép theo nhân sự × năm × loại (app cũ: leave_balances, khoá chính ghép
 * employee_id + year + type_key). Ghi bằng upsert theo khoá đó.
 */
class LeaveBalance extends Model
{
    protected $table = 'leave_balances';

    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['employee_id', 'year', 'type_key', 'days_total', 'note'];

    protected function casts(): array
    {
        return ['year' => 'integer', 'days_total' => 'float'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}

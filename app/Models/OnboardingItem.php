<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Việc onboarding của một nhân sự (sao từ mẫu: hạn = ngày bắt đầu + day_offset). */
class OnboardingItem extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['employee_id', 'title', 'owner_role', 'due_date', 'done', 'done_at', 'sort_order'];

    protected function casts(): array
    {
        return ['due_date' => 'date:Y-m-d', 'done' => 'boolean', 'done_at' => 'datetime', 'sort_order' => 'integer'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}

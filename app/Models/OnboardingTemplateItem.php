<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Một việc trong mẫu onboarding. day_offset: số ngày so với ngày bắt đầu (âm = trước ngày vào làm). */
class OnboardingTemplateItem extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $fillable = ['template_id', 'title', 'owner_role', 'day_offset', 'sort_order'];

    protected function casts(): array
    {
        return ['day_offset' => 'integer', 'sort_order' => 'integer'];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(OnboardingTemplate::class, 'template_id');
    }
}

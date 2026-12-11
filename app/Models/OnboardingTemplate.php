<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Mẫu checklist onboarding (app cũ: onboarding_templates). Xoá mẫu xoá luôn các việc của mẫu (FK cascade). */
class OnboardingTemplate extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['name', 'department'];

    public function items(): HasMany
    {
        return $this->hasMany(OnboardingTemplateItem::class, 'template_id')->orderBy('sort_order');
    }
}

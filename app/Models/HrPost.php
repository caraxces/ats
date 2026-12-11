<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Chính sách (policy) hoặc thông báo nội bộ (notice). */
class HrPost extends Model
{
    use HasUuids;

    public const KINDS = ['policy', 'notice'];

    protected $fillable = [
        'kind', 'code', 'title', 'body', 'start_date', 'end_date', 'pinned',
        'file_path', 'file_name', 'created_by',
    ];

    protected $hidden = ['file_path'];

    protected $appends = ['has_file', 'effective_status', 'status_label'];

    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'pinned' => 'boolean',
        ];
    }

    protected function hasFile(): Attribute
    {
        return Attribute::get(fn () => filled($this->file_path));
    }

    /** active | expired | pending — theo ngày hệ thống. */
    protected function effectiveStatus(): Attribute
    {
        return Attribute::get(function () {
            $today = now()->startOfDay();
            $start = $this->start_date?->startOfDay();
            if ($start && $start->gt($today)) {
                return 'pending';
            }
            $end = $this->end_date?->startOfDay();
            if ($end && $end->lt($today)) {
                return 'expired';
            }

            return 'active';
        });
    }

    protected function statusLabel(): Attribute
    {
        return Attribute::get(fn () => match ($this->effective_status) {
            'pending' => 'Chưa hiệu lực',
            'expired' => 'Hết hiệu lực',
            default => 'Đang hiệu lực',
        });
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** HR thấy mọi bài; người khác chỉ bài đang hiệu lực / đang hiển thị. */
    public function scopeVisibleTo(Builder $q, User $u): Builder
    {
        if ($u->isHr()) {
            return $q;
        }
        $today = now()->toDateString();

        return $q->where('start_date', '<=', $today)
            ->where(fn (Builder $w) => $w->whereNull('end_date')->orWhere('end_date', '>=', $today));
    }

    public function scopeOfKind(Builder $q, string $kind): Builder
    {
        return $q->where('kind', $kind);
    }

    public function scopeOrderedForList(Builder $q, string $kind): Builder
    {
        if ($kind === 'notice') {
            return $q->orderByDesc('pinned')->orderByDesc('start_date')->orderByDesc('id');
        }

        return $q->orderBy('code')->orderBy('title')->orderBy('id');
    }
}
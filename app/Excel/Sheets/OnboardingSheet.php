<?php

namespace App\Excel\Sheets;

use App\Excel\Column;
use App\Excel\Sheet;
use App\Http\Controllers\Api\NewHireScope;
use App\Models\OnboardingItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Checklist onboarding — chỉ xuất; cột giữ đúng SHEETS.onboarding của app cũ (index.html:1141-1151). */
final class OnboardingSheet extends Sheet
{
    /** @var Collection<string,string>|null id → họ tên */
    private ?Collection $names = null;

    public static function entity(): string
    {
        return 'onboarding';
    }

    public function label(): string
    {
        return 'Onboarding';
    }

    public function stem(): string
    {
        return 'onboarding';
    }

    public function module(): string
    {
        return 'onboarding';
    }

    public function columns(): array
    {
        return [
            new Column('Nhân sự', 'employee_id', 'lookup', display: fn ($id) => $this->names()[$id] ?? ''),
            new Column('Việc cần làm', 'title'),
            new Column('Phụ trách', 'owner_role'),
            new Column('Hạn', 'due_date', 'date'),
            new Column('Đã xong (Có/Không)', 'done', 'bool'),
        ];
    }

    /** Trong phạm vi người xuất (HR: tất cả; khác: mình + cấp dưới trực tiếp), theo nhân sự rồi thứ tự việc. */
    public function exportRows(): Collection
    {
        $rows = NewHireScope::apply(auth()->user(), OnboardingItem::query())->orderBy('sort_order')->get();

        return $rows->sortBy(fn ($r) => mb_strtolower($this->names()[$r->employee_id] ?? ''), SORT_STRING)->values();
    }

    private function names(): Collection
    {
        return $this->names ??= DB::table('employees')->pluck('full_name', 'id');
    }
}

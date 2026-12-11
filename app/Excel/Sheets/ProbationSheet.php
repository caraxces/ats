<?php

namespace App\Excel\Sheets;

use App\Excel\Column;
use App\Excel\Sheet;
use App\Http\Controllers\Api\NewHireScope;
use App\Models\ProbationReview;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Đánh giá thử việc — chỉ xuất; cột giữ đúng SHEETS.probation của app cũ (index.html:1166-1178). */
final class ProbationSheet extends Sheet
{
    /** @var Collection<string,string>|null id → họ tên */
    private ?Collection $names = null;

    public static function entity(): string
    {
        return 'probation';
    }

    public function label(): string
    {
        return 'Đánh giá thử việc';
    }

    public function stem(): string
    {
        return 'danh-gia-thu-viec';
    }

    public function module(): string
    {
        return 'probation';
    }

    public function columns(): array
    {
        return [
            new Column('Nhân sự', 'employee_id', 'lookup', display: fn ($id) => $this->names()[$id] ?? ''),
            new Column('Ngày đánh giá', 'review_date', 'date'),
            new Column('Người đánh giá', 'reviewer'),
            new Column('Điểm trung bình', 'total', 'num'),
            new Column('Kết luận', 'result', 'map', options: ProbationReview::RESULTS),
            new Column('Điểm mạnh', 'strengths', 'longtext'),
            new Column('Cần cải thiện', 'improvements', 'longtext'),
        ];
    }

    /** Trong phạm vi người xuất, mới nhất trước (app cũ: state.reviews order review_date desc). */
    public function exportRows(): Collection
    {
        return NewHireScope::apply(auth()->user(), ProbationReview::query())
            ->orderByDesc('review_date')->orderByDesc('created_at')->get();
    }

    private function names(): Collection
    {
        return $this->names ??= DB::table('employees')->pluck('full_name', 'id');
    }
}

<?php

namespace App\Excel\Sheets;

use App\Excel\Column;
use App\Excel\Sheet;
use App\Models\JobOpening;
use Illuminate\Support\Collection;

/** Danh mục vị trí & JD — nhập/xuất Excel. */
final class JobsSheet extends Sheet
{
    public static function entity(): string
    {
        return 'jobs';
    }

    public function label(): string
    {
        return 'Vị trí & JD';
    }

    public function stem(): string
    {
        return 'vi-tri-jd';
    }

    public function module(): string
    {
        return 'jobs';
    }

    public function importable(): bool
    {
        return true;
    }

    public function model(): string
    {
        return JobOpening::class;
    }

    public function columns(): array
    {
        return [
            new Column('Vị trí công việc *', 'title', required: true, sample: 'Chuyên viên kế toán'),
            new Column('Job Position', 'title_en', sample: 'Accountant'),
            new Column('Bộ phận', 'department', sample: 'Kế toán'),
            new Column('Dept', 'dept_code', sample: 'ACC'),
            new Column('No', 'position_no', 'text', sample: '02'),
            new Column('Level', 'level_code', sample: 'S'),
            new Column('Mã vị trí (Job Position Code)', 'position_code', sample: 'ACC-JD-02.S'),
            new Column('Report to', 'report_to', sample: 'Accounting Manager'),
            new Column('Ngày bắt đầu (yyyy-mm-dd)', 'started_on', 'date', sample: '2024-01-01'),
            new Column('Ngày kết thúc (yyyy-mm-dd)', 'ended_on', 'date', sample: ''),
            new Column('Country', 'country', 'enum', options: JobOpening::COUNTRIES, sample: 'VNM'),
            new Column('Status', 'position_status', 'enum', options: JobOpening::POSITION_STATUSES, sample: 'Active'),
            new Column('Số lượng', 'headcount', 'int', default: 1, sample: '2'),
            new Column('Nơi làm việc', 'location', sample: 'HCM'),
            new Column('Loại hình', 'employment_type', 'enum', options: JobOpening::EMPLOYMENT_TYPES, sample: 'Full-time'),
            new Column('Quản lý tuyển dụng', 'hiring_manager', sample: 'Nguyễn Văn A'),
            new Column('Dải lương', 'salary_range', sample: '15-20tr'),
            new Column('Hạn tuyển xong (yyyy-mm-dd)', 'target_date', 'date', sample: '2026-12-31'),
            new Column('Đang tuyển (Có/Không)', 'is_open', 'bool', default: true, sample: 'Có'),
            new Column('Mô tả chung', 'jd_summary', 'longtext'),
            new Column('Trách nhiệm chính', 'jd_responsibilities', 'longtext'),
            new Column('Yêu cầu', 'jd_requirements', 'longtext'),
            new Column('Quyền lợi', 'jd_benefits', 'longtext'),
        ];
    }

    public function exportRows(): Collection
    {
        return JobOpening::orderBy('dept_code')->orderBy('position_no')->orderBy('title')->get();
    }

    public function keyOf(array $row): ?string
    {
        $code = trim((string) ($row['position_code'] ?? ''));
        if ($code !== '') {
            return mb_strtolower($code);
        }

        $title = mb_strtolower(trim((string) ($row['title'] ?? '')));
        if ($title === '') {
            return null;
        }

        return $title.' | '.mb_strtolower(trim((string) ($row['department'] ?? '')));
    }

    public function keyLabel(): string
    {
        return 'mã vị trí (hoặc tên vị trí + bộ phận nếu không có mã)';
    }

    public function extraOnCreate(): array
    {
        return ['created_by' => auth()->id()];
    }
}
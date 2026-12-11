<?php

namespace App\Excel\Sheets;

use App\Excel\Column;
use App\Excel\Sheet;
use App\Models\Employee;
use App\Models\JobOpening;
use App\Services\EmployeeLookup;
use Illuminate\Support\Collection;

/** Danh bạ nhân sự — cột giữ đúng SHEETS.employees của app cũ (index.html:1064-1085). */
final class EmployeesSheet extends Sheet
{
    private EmployeeLookup $lookup;

    public function __construct()
    {
        $this->lookup = new EmployeeLookup;
    }

    public static function entity(): string
    {
        return 'employees';
    }

    public function label(): string
    {
        return 'Danh bạ nhân sự';
    }

    public function stem(): string
    {
        return 'danh-ba-nhan-su';
    }

    public function module(): string
    {
        return 'employees';
    }

    /** Ghi hồ sơ nhân sự chỉ HR/Quản trị (RLS employees_rw = is_hr), ngoài quyền employees.create + edit. */
    public function importable(): bool
    {
        return (bool) auth()->user()?->isHr();
    }

    public function model(): string
    {
        return Employee::class;
    }

    public function columns(): array
    {
        return [
            new Column('Họ tên *', 'full_name', required: true, sample: 'Nguyễn Văn A'),
            new Column('Mã nhân viên', 'employee_code', 'text', sample: 'NV001'),
            new Column('Chức danh', 'title', sample: 'Content Executive'),
            new Column('Cấp bậc', 'level', sample: 'Staff', hint: implode(' / ', Employee::LEVELS).' (hoặc giá trị khác)'),
            new Column('Phòng ban', 'department', sample: 'Marketing'),
            new Column('Ngành hàng / BU', 'business_unit', sample: 'HEL'),
            new Column('Email', 'email', sample: 'a.nguyen@helidirect.com'),
            new Column('Điện thoại', 'phone', 'phone', sample: '0901234567'),
            new Column('Quản lý trực tiếp (họ tên)', 'manager_id', 'lookup',
                lookup: fn (string $v) => $this->lookup->pick($v),
                display: fn ($id) => $this->lookup->display($id),
                sample: ''),
            new Column('Ngày vào làm (yyyy-mm-dd)', 'start_date', 'date', sample: '2026-10-01'),
            new Column('Loại hình', 'employment_type', 'enum', options: JobOpening::EMPLOYMENT_TYPES, sample: 'Full-time'),
            new Column('Trạng thái', 'status', 'map', default: 'probation', options: Employee::STATUS_LABELS, sample: 'Thử việc'),
            new Column('Nơi làm việc', 'location', sample: 'HCM'),
            new Column('Ghi chú', 'note', 'longtext'),
        ];
    }

    public function exportRows(): Collection
    {
        return Employee::sortByName(Employee::orderBy('full_name')->orderBy('id')->get());
    }

    /** Chống trùng theo email (chữ thường, bỏ khoảng trắng); không có email = luôn thêm mới. */
    public function keyOf(array $row): ?string
    {
        $email = mb_strtolower(trim((string) ($row['email'] ?? '')));

        return $email === '' ? null : $email;
    }

    public function keyLabel(): string
    {
        return 'email';
    }
}

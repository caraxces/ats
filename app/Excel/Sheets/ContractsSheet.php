<?php

namespace App\Excel\Sheets;

use App\Excel\Column;
use App\Excel\Sheet;
use App\Models\Contract;
use App\Services\EmployeeLookup;
use Illuminate\Support\Collection;

/** Hợp đồng — cột giữ đúng SHEETS.contracts của app cũ (index.html:1125-1140). Không có khoá chống trùng: luôn thêm mới. */
final class ContractsSheet extends Sheet
{
    private EmployeeLookup $lookup;

    public function __construct()
    {
        $this->lookup = new EmployeeLookup;
    }

    public static function entity(): string
    {
        return 'contracts';
    }

    public function label(): string
    {
        return 'Hợp đồng';
    }

    public function stem(): string
    {
        return 'hop-dong';
    }

    public function module(): string
    {
        return 'contracts';
    }

    /** Ghi hợp đồng chỉ HR/Quản trị (RLS contracts_rw = is_hr). */
    public function importable(): bool
    {
        return (bool) auth()->user()?->isHr();
    }

    public function model(): string
    {
        return Contract::class;
    }

    public function columns(): array
    {
        return [
            new Column('Nhân sự (họ tên) *', 'employee_id', 'lookup', required: true,
                lookup: fn (string $v) => $this->lookup->pick($v),
                display: fn ($id) => $this->lookup->display($id),
                sample: 'Nguyễn Văn A'),
            new Column('Số hợp đồng', 'contract_no', sample: 'HD-2026-001'),
            new Column('Loại hợp đồng', 'type', 'map', default: 'thu_viec', options: Contract::TYPES, sample: 'Thử việc'),
            new Column('Trạng thái', 'status', 'map', default: 'active', options: Contract::STATUSES, sample: 'Hiệu lực'),
            new Column('Ngày ký (yyyy-mm-dd)', 'signed_date', 'date', sample: '2026-10-01'),
            new Column('Hiệu lực từ (yyyy-mm-dd)', 'start_date', 'date', sample: '2026-10-01'),
            new Column('Hết hạn (yyyy-mm-dd)', 'end_date', 'date', sample: '2026-12-01', hint: 'để trống = không xác định thời hạn'),
            new Column('Lương cơ bản', 'base_salary', 'int', sample: '15000000'),
            new Column('Ghi chú', 'note', 'longtext'),
        ];
    }

    /** Xuất theo đúng phạm vi đọc: HR thấy toàn bộ, người khác chỉ hợp đồng của chính mình. */
    public function exportRows(): Collection
    {
        $u = auth()->user();

        return $u ? Contract::visibleTo($u)->orderByEnd()->get() : collect();
    }
}

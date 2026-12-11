<?php

namespace App\Excel\Sheets;

use App\Excel\Column;
use App\Excel\Sheet;
use App\Models\Contract;
use App\Services\EmployeeLookup;
use Illuminate\Support\Collection;

/**
 * Hợp đồng — thứ tự cột: Contract Number, Doc.Date, Doc.Name, Emp Code, Emp Name, Title, Department,
 * Catogories, PIC, Doc.Seg, Contract Start/End/Sign, Contract Status, Contract Receive, Contract Title,
 * Contract Dept, Amount. Emp Code/Title/Department lấy từ hồ sơ nhân sự khi xuất, bỏ qua khi nhập.
 * Loại hợp đồng không có trong file: tạo mới nhận mặc định của DB (thu_viec).
 * Không có khoá chống trùng (hợp đồng và phụ lục có thể cùng số): luôn thêm mới.
 */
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
            new Column('Contract Number', 'contract_no', sample: 'HD-2026-001'),
            new Column('Doc.Date', 'doc_date', 'date', sample: '2026-10-01'),
            new Column('Doc.Name', 'doc_name', sample: 'Contract 1'),
            new Column('Emp Code', 'emp_code'),
            new Column('Emp Name *', 'employee_id', 'lookup', required: true,
                lookup: fn (string $v) => $this->lookup->pick($v),
                display: fn ($id) => $this->lookup->display($id),
                sample: 'Nguyễn Văn A'),
            new Column('Title', 'emp_title'),
            new Column('Department', 'emp_department'),
            new Column('Catogories', 'category'),
            new Column('PIC', 'pic'),
            new Column('Doc.Seg', 'doc_seg'),
            new Column('Contract Start', 'start_date', 'date', sample: '2026-10-01'),
            new Column('Contract End', 'end_date', 'date', sample: '2026-12-01', hint: 'để trống = không xác định thời hạn'),
            new Column('Contract Sign', 'signed_date', 'date', sample: '2026-10-01'),
            new Column('Contract Status', 'status', 'map', default: 'active', options: Contract::STATUSES, sample: 'Hiệu lực'),
            new Column('Contract Receive', 'received_date', 'date'),
            new Column('Contract Title', 'contract_title'),
            new Column('Contract Dept', 'contract_dept'),
            new Column('Amount', 'base_salary', 'int', sample: '15000000'),
        ];
    }

    /** Xuất theo đúng phạm vi đọc: HR thấy toàn bộ, người khác chỉ hợp đồng của chính mình. */
    public function exportRows(): Collection
    {
        $u = auth()->user();
        if (! $u) {
            return collect();
        }

        return Contract::visibleTo($u)->with('employee:id,full_name,employee_code,title,department')->orderByEnd()->get()
            ->map(fn (Contract $c) => $c->toArray() + [
                'emp_code' => $c->employee?->employee_code,
                'emp_title' => $c->employee?->title,
                'emp_department' => $c->employee?->department,
            ]);
    }
}

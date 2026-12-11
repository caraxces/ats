<?php

namespace Tests\Feature\People;

use App\Models\AuditLog;
use App\Models\Contract;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Tests\TestCase;

/** Excel "employees" + "contracts" — selftest nhóm F (F4-F8, F10-F12, F14). */
class PeopleExcelTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = ['Họ tên *', 'Mã nhân viên', 'Email', 'Điện thoại', 'Quản lý trực tiếp (họ tên)', 'Ngày vào làm (yyyy-mm-dd)', 'Trạng thái', 'Cấp bậc'];

    private function payload(array $rows, ?array $headers = null): array
    {
        return [
            'headers' => $headers ?? self::HEADERS,
            'rows' => array_map(fn ($r) => array_map(fn ($v) => is_array($v) ? $v : ['v' => $v, 's' => $v === null ? '' : (string) $v], $r), $rows),
        ];
    }

    private function hr(): User
    {
        return User::factory()->role('hr')->create();
    }

    public function test_f4_missing_required_column(): void
    {
        $this->actingAs($this->hr())->postJson('/api/excel/employees/preview', $this->payload([['x']], ['Email']))
            ->assertOk()->assertJsonPath('errors.0.line', 1)->assertJsonPath('errors.0.message', 'thiếu cột bắt buộc: Họ tên');
    }

    public function test_f5_f6_f7_row_errors_with_line_numbers(): void
    {
        $res = $this->actingAs($this->hr())->postJson('/api/excel/employees/preview', $this->payload([
            ['A', null, null, null, null, null, 'Chính thức', null],
            [null, 'NV9', null, null, null, null, null, null],
            ['C', null, null, null, null, null, 'Nghỉ việc', null],
            ['D', null, null, null, 'Không có ai', null, null, null],
            ['E', null, null, null, null, '31/02/2026', null, null],
        ]))->assertOk()->assertJsonPath('valid', 1)->assertJsonPath('error_count', 4);
        $this->assertSame([
            ['line' => 3, 'message' => 'thiếu "Họ tên"'],
            ['line' => 4, 'message' => '"Trạng thái" chỉ nhận: Thử việc / Chính thức / Đã nghỉ'],
            ['line' => 5, 'message' => 'không tìm thấy nhân sự "Không có ai"'],
            ['line' => 6, 'message' => 'ngày "31/02/2026" không tồn tại'],
        ], $res->json('errors'));
    }

    public function test_f8_f14_manager_lookup_with_duplicate_names(): void
    {
        $boss = Employee::create(['full_name' => 'Trần Văn Sếp', 'employee_code' => 'NV100']);
        Employee::create(['full_name' => 'Lê Trùng', 'employee_code' => 'NV201']);
        $dup2 = Employee::create(['full_name' => 'Lê Trùng', 'employee_code' => 'NV202']);
        $this->actingAs($this->hr());

        $res = $this->postJson('/api/excel/employees/preview', $this->payload([
            ['X', null, null, null, 'Lê Trùng', null, null, null],
        ]))->assertOk();
        $this->assertSame('có 2 nhân sự trùng tên "Lê Trùng" — ghi rõ dạng "Lê Trùng (NV201)". Đang có: NV201 / NV202', $res->json('errors.0.message'));

        $this->postJson('/api/excel/employees/import', $this->payload([
            ['Nhân viên 1', null, 'nv1@helidirect.com', null, 'trần văn sếp', null, null, 'Chuyên gia'],
            ['Nhân viên 2', null, 'nv2@helidirect.com', null, 'Lê Trùng (nv202)', null, 'Chính thức', null],
            ['Nhân viên 3', null, null, null, 'Lê Trùng [NV202]', null, null, null],
        ]))->assertOk()->assertJsonPath('inserted', 3);
        $n1 = Employee::where('email', 'nv1@helidirect.com')->sole();
        $this->assertSame([$boss->id, 'probation', 'Chuyên gia'], [$n1->manager_id, $n1->status, $n1->level]);
        $n2 = Employee::where('email', 'nv2@helidirect.com')->sole();
        $this->assertSame([$dup2->id, 'active'], [$n2->manager_id, $n2->status]);
        $this->assertTrue(AuditLog::where('action', 'employees.import')->exists());
    }

    public function test_dedup_by_email_updates_only_present_columns(): void
    {
        $e = Employee::create(['full_name' => 'Cũ', 'email' => 'A@Helidirect.com', 'title' => 'Giữ nguyên', 'status' => 'active']);
        $this->actingAs($this->hr());
        $this->postJson('/api/excel/employees/preview', $this->payload([
            ['Mới', null, ' a@helidirect.com ', null, null, null, null, null],
            ['Trùng trong file', null, 'b@helidirect.com', null, null, null, null, null],
            ['Trùng trong file 2', null, 'B@helidirect.com', null, null, null, null, null],
        ]))->assertOk()->assertJsonPath('duplicates', 2)->assertJsonPath('key_label', 'email');
        $this->postJson('/api/excel/employees/import', $this->payload([
            ['Mới', null, ' a@helidirect.com ', null, null, null, null, null],
            ['Trùng trong file', null, 'b@helidirect.com', null, null, null, null, null],
            ['Trùng trong file 2', null, 'B@helidirect.com', null, null, null, null, null],
        ]))->assertOk()->assertJsonPath('inserted', 1)->assertJsonPath('updated', 2);
        $e->refresh();
        $this->assertSame(['Mới', 'Giữ nguyên', 'active'], [$e->full_name, $e->title, $e->status]); // ô trống không ghi đè
        $this->assertSame('Trùng trong file 2', Employee::whereRaw('lower(email) = ?', ['b@helidirect.com'])->sole()->full_name);
    }

    public function test_f11_f12_leading_zeros_and_phone_repair(): void
    {
        $this->actingAs($this->hr())->postJson('/api/excel/employees/import', $this->payload([
            ['A', ['v' => 1, 's' => '001'], 'a@x.com', ['v' => 901234567, 's' => '0901234567'], null, null, null, null],
            ['B', 'NV002', 'b@x.com', ['v' => 901234567, 's' => '901234567'], null, null, null, null],
            ['C', null, 'c@x.com', '+84 912 345 678', null, null, null, null],
            ['D', null, 'd@x.com', ['v' => 281234567, 's' => '0281234567'], null, null, null, null],
        ]))->assertOk()->assertJsonPath('inserted', 4);
        $by = Employee::pluck('phone', 'full_name');
        $this->assertSame('001', Employee::where('full_name', 'A')->value('employee_code'));
        $this->assertSame(['0901234567', '0901234567', '0912345678', '0281234567'], [$by['A'], $by['B'], $by['C'], $by['D']]);
    }

    public function test_import_rejects_duplicate_code_and_manager_cycle_atomically(): void
    {
        Employee::create(['full_name' => 'Có mã', 'employee_code' => 'NV001', 'email' => 'co@x.com']);
        $a = Employee::create(['full_name' => 'A', 'email' => 'a@x.com']);
        Employee::create(['full_name' => 'B', 'email' => 'b@x.com', 'manager_id' => $a->id]);
        $this->actingAs($this->hr());

        $this->postJson('/api/excel/employees/import', $this->payload([
            ['Mới 1', null, 'moi1@x.com', null, null, null, null, null],
            ['Mới 2', 'NV001', 'moi2@x.com', null, null, null, null, null],
        ]))->assertStatus(422)->assertJsonPath('message', 'Mã nhân viên "NV001" đã dùng cho nhân sự Có mã.');
        $this->assertSame(0, Employee::where('email', 'moi1@x.com')->count()); // cả lần nhập bị huỷ

        $this->postJson('/api/excel/employees/import', $this->payload([
            ['A', null, 'a@x.com', null, 'B', null, null, null],
        ]))->assertStatus(422)->assertJsonPath('message', 'Quản lý trực tiếp tạo thành vòng lặp: A → B → A.');
        $this->assertNull($a->fresh()->manager_id);
    }

    public function test_f10_export_then_reimport_round_trip(): void
    {
        $boss = Employee::create(['full_name' => 'Sếp', 'employee_code' => 'S1', 'status' => 'active', 'email' => 's@helidirect.com']);
        Employee::create(['full_name' => 'Trùng', 'employee_code' => 'T1', 'email' => 't1@helidirect.com']);
        $t2 = Employee::create(['full_name' => 'Trùng', 'employee_code' => 'T2', 'email' => 't2@helidirect.com']);
        Employee::create([
            'full_name' => 'Nhân viên', 'employee_code' => '007', 'title' => 'Content', 'level' => 'Staff', 'department' => 'Marketing',
            'business_unit' => 'HEL', 'email' => 'nv@helidirect.com', 'phone' => '0901234567', 'manager_id' => $t2->id,
            'start_date' => '2026-10-01', 'employment_type' => 'Thực tập', 'status' => 'left', 'location' => 'HCM', 'note' => 'ghi chú',
        ]);
        $this->actingAs($this->hr());
        $exp = $this->getJson('/api/excel/employees/export')->assertOk();
        $this->assertSame('Danh bạ nhân sự', $exp->json('sheet'));
        $this->assertStringStartsWith('danh-ba-nhan-su-', $exp->json('filename'));
        $headers = $exp->json('headers');
        $this->assertSame('Họ tên', $headers[0]);
        $row = collect($exp->json('rows'))->first(fn ($r) => $r[0] === 'Nhân viên');
        $this->assertSame(['Nhân viên', '007', 'Content', 'Staff', 'Marketing', 'HEL', 'nv@helidirect.com', '0901234567',
            'Trùng (T2)', '2026-10-01', 'Thực tập', 'Đã nghỉ', 'HCM', 'ghi chú'], $row);
        $this->assertContains('Sếp', collect($exp->json('rows'))->pluck(0)->all());

        // Nhập lại đúng file vừa xuất: chỉ cập nhật, không sai lệch.
        $before = Employee::orderBy('id')->get()->map->only(['full_name', 'employee_code', 'phone', 'manager_id', 'status', 'start_date', 'level'])->all();
        $this->postJson('/api/excel/employees/import', $this->payload($exp->json('rows'), $headers))
            ->assertOk()->assertJsonPath('inserted', 0)->assertJsonPath('updated', 4);
        $after = Employee::orderBy('id')->get()->map->only(['full_name', 'employee_code', 'phone', 'manager_id', 'status', 'start_date', 'level'])->all();
        $this->assertEquals($before, $after);
        $this->assertNotNull($boss->fresh());
    }

    public function test_import_is_hr_only_but_export_follows_view(): void
    {
        Employee::create(['full_name' => 'A']);
        $mgr = $this->userWithPerms(['employees.view', 'employees.create', 'employees.edit'], 'manager');
        $this->actingAs($mgr);
        $this->getJson('/api/excel/employees/template')->assertOk()->assertJsonPath('importable', false);
        $this->postJson('/api/excel/employees/import', $this->payload([['X', null, null, null, null, null, null, null]]))->assertStatus(422);
        $this->assertSame(1, Employee::count());
        $this->getJson('/api/excel/employees/export')->assertOk()->assertJsonCount(1, 'rows');

        $staff = User::factory()->role('staff')->create();
        $this->actingAs($staff)->getJson('/api/excel/employees/export')->assertOk();
        $this->postJson('/api/excel/employees/preview', $this->payload([['X']]))->assertForbidden();
    }

    public function test_contracts_sheet_maps_labels_and_scopes_export(): void
    {
        $a = Employee::create(['full_name' => 'Nguyễn Văn A', 'employee_code' => 'NV1', 'title' => 'Kế toán', 'department' => 'Tài chính']);
        $b = Employee::create(['full_name' => 'B']);
        $h = ['Emp Name *', 'Contract Number', 'Contract Status', 'Contract End', 'Amount'];
        $this->actingAs($this->hr());
        $res = $this->postJson('/api/excel/contracts/preview', $this->payload([
            ['Nguyễn Văn A', 'HD-1', 'Hiệu lực', '01/11/2026', '15.000.000'],
            ['B', 'HD-2', null, null, null],
            ['B', 'HD-3', 'Vô hiệu', null, '15 triệu'],
            [null, 'HD-4', null, null, null],
        ], $h))->assertOk()->assertJsonPath('valid', 2)->assertJsonPath('duplicates', 0);
        $this->assertSame([
            ['line' => 4, 'message' => '"Contract Status" chỉ nhận: Nháp / Hiệu lực / Progress / Hết hạn / Đã chấm dứt; "Amount" phải là số, đang là "15 triệu"'],
            ['line' => 5, 'message' => 'thiếu "Emp Name"'],
        ], $res->json('errors'));

        $this->postJson('/api/excel/contracts/import', $this->payload([
            ['Nguyễn Văn A', 'HD-1', 'Hiệu lực', '01/11/2026', '15.000.000'],
            ['B', 'HD-2', null, null, null],
            ['B', 'HD-2', 'Đã chấm dứt', null, null],
        ], $h))->assertOk()->assertJsonPath('inserted', 3); // không có khoá chống trùng: luôn thêm mới
        $c1 = Contract::where('contract_no', 'HD-1')->sole();
        $this->assertSame(['thu_viec', 'active', '2026-11-01', 15000000], [$c1->type, $c1->status, $c1->end_date->toDateString(), $c1->base_salary]);
        $this->assertEqualsCanonicalizing([['thu_viec', 'active'], ['thu_viec', 'terminated']],
            Contract::where('employee_id', $b->id)->get()->map(fn ($c) => [$c->type, $c->status])->all());

        $exp = $this->getJson('/api/excel/contracts/export')->assertOk();
        $this->assertSame('hop-dong-'.now()->format('Y-m-d').'.xlsx', $exp->json('filename'));
        $row = collect($exp->json('rows'))->first(fn ($r) => $r[0] === 'HD-1');
        $this->assertSame(['HD-1', '', '', 'NV1', 'Nguyễn Văn A', 'Kế toán', 'Tài chính', '', '', '', '', '2026-11-01', '', 'Hiệu lực', '', '', '', 15000000], $row);

        // Staff đã gắn hồ sơ: không có contracts.view → không xuất được; HR quản lý mới nhập được.
        $staff = User::factory()->role('staff')->create(['employee_id' => $a->id]);
        $this->actingAs($staff)->getJson('/api/excel/contracts/export')->assertForbidden();
        $mgr = $this->userWithPerms(['contracts.view', 'contracts.create', 'contracts.edit'], 'manager');
        $this->actingAs($mgr)->postJson('/api/excel/contracts/import', $this->payload([['B', 'HD-9']], ['Emp Name *', 'Contract Number']))
            ->assertStatus(422);
        $this->assertSame(0, Contract::where('contract_no', 'HD-9')->count());
        $mgr->update(['employee_id' => $a->id]);
        $this->actingAs($mgr->fresh())->getJson('/api/excel/contracts/export')->assertOk()->assertJsonCount(1, 'rows');
    }

    public function test_contracts_export_columns_round_trip_and_ignored_employee_cells(): void
    {
        $a = Employee::create(['full_name' => 'Nguyễn Văn A', 'employee_code' => 'NV1', 'title' => 'Kế toán', 'department' => 'Tài chính']);
        $orig = Contract::create([
            'employee_id' => $a->id, 'contract_no' => 'HD-5', 'doc_date' => '2026-09-30', 'doc_name' => 'Contract 1 (Resign)',
            'category' => 'Labor', 'pic' => 'Chị Hoa', 'doc_seg' => 'HCM', 'start_date' => '2026-10-01', 'end_date' => '2027-09-30',
            'signed_date' => '2026-09-29', 'status' => 'progress', 'received_date' => '2026-10-02', 'contract_title' => 'Accountant',
            'contract_dept' => 'Finance', 'base_salary' => 20000000,
        ]);
        $this->actingAs($this->hr());

        $exp = $this->getJson('/api/excel/contracts/export')->assertOk();
        $headers = $exp->json('headers');
        $this->assertSame(['Contract Number', 'Doc.Date', 'Doc.Name', 'Emp Code', 'Emp Name', 'Title', 'Department', 'Catogories', 'PIC',
            'Doc.Seg', 'Contract Start', 'Contract End', 'Contract Sign', 'Contract Status', 'Contract Receive', 'Contract Title',
            'Contract Dept', 'Amount'], $headers);
        $this->assertSame([['HD-5', '2026-09-30', 'Contract 1 (Resign)', 'NV1', 'Nguyễn Văn A', 'Kế toán', 'Tài chính', 'Labor', 'Chị Hoa',
            'HCM', '2026-10-01', '2027-09-30', '2026-09-29', 'Progress', '2026-10-02', 'Accountant', 'Finance', 20000000]], $exp->json('rows'));

        // Nhập lại đúng file vừa xuất: không chống trùng → thêm một dòng giống hệt.
        $this->postJson('/api/excel/contracts/import', $this->payload($exp->json('rows'), $headers))->assertOk()
            ->assertJsonPath('inserted', 1)->assertJsonPath('updated', 0);
        $keys = ['employee_id', 'contract_no', 'doc_date', 'doc_name', 'category', 'pic', 'doc_seg', 'start_date', 'end_date', 'signed_date',
            'status', 'received_date', 'contract_title', 'contract_dept', 'base_salary'];
        $copy = Contract::where('id', '!=', $orig->id)->sole();
        $this->assertSame(Arr::only($orig->fresh()->toArray(), $keys), Arr::only($copy->toArray(), $keys));
        $this->assertSame('progress', $copy->status);

        // Emp Code/Title/Department trong file lệch hồ sơ: không lỗi, không sửa nhân sự.
        $row = ['HD-6', null, null, 'SAI-MA', 'Nguyễn Văn A', 'Giám đốc', 'Phòng khác', null, null, null, null, null, null, 'Progress', null, null, null, null];
        $this->postJson('/api/excel/contracts/preview', $this->payload([$row], $headers))->assertOk()
            ->assertJsonPath('valid', 1)->assertJsonPath('error_count', 0);
        $this->postJson('/api/excel/contracts/import', $this->payload([$row], $headers))->assertOk()->assertJsonPath('inserted', 1);
        $c6 = Contract::where('contract_no', 'HD-6')->sole();
        $this->assertSame([$a->id, 'progress'], [$c6->employee_id, $c6->status]);
        $a->refresh();
        $this->assertSame(['NV1', 'Kế toán', 'Tài chính'], [$a->employee_code, $a->title, $a->department]);
    }
}

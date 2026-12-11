<?php

namespace Tests\Feature\People;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmployeeAsset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Tài sản bàn giao cho nhân sự — chỉ HR/Quản trị. */
class EmployeeAssetsTest extends TestCase
{
    use RefreshDatabase;

    private function hr(): User
    {
        return User::factory()->role('hr')->create();
    }

    private function asset(Employee $e, array $attrs = []): EmployeeAsset
    {
        return EmployeeAsset::create($attrs + ['employee_id' => $e->id, 'asset_type' => 'laptop', 'received_on' => '2026-01-01']);
    }

    public function test_hr_crud_happy_path_with_audit(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $other = Employee::create(['full_name' => 'B']);
        $this->actingAs($this->hr());
        $this->getJson("/api/employees/{$e->id}/assets")->assertOk()->assertJsonPath('assets', []);

        $res = $this->postJson("/api/employees/{$e->id}/assets", [
            'employee_id' => $other->id, // bị bỏ qua: lấy từ route
            'asset_type' => 'laptop', 'brand' => ' Dell ', 'serial_no' => 'SN-1', 'asset_code' => 'TS-001',
            'received_on' => '2026-03-01', 'returned_on' => '', 'note' => 'mới',
        ])->assertCreated()
            ->assertJsonPath('data.employee_id', $e->id)
            ->assertJsonPath('data.asset_type', 'laptop')
            ->assertJsonPath('data.brand', 'Dell')
            ->assertJsonPath('data.received_on', '2026-03-01')
            ->assertJsonPath('data.returned_on', null)
            ->assertJsonCount(1, 'assets');
        $id = $res->json('data.id');
        $this->assertSame(0, EmployeeAsset::where('employee_id', $other->id)->count());
        $log = AuditLog::where('action', 'employees.asset_create')->sole();
        $this->assertSame([$e->id, $id, 'TS-001'], [$log->subject_id, $log->meta['asset_id'], $log->meta['asset_code']]);

        // Nhận gần nhất lên trước.
        $this->postJson("/api/employees/{$e->id}/assets", ['asset_type' => 'sac', 'received_on' => '2026-05-01'])->assertCreated();
        $this->postJson("/api/employees/{$e->id}/assets", ['asset_type' => 'chuot', 'received_on' => '2025-12-31'])->assertCreated();
        $this->assertSame(['sac', 'laptop', 'chuot'],
            collect($this->getJson("/api/employees/{$e->id}/assets")->assertOk()->json('assets'))->pluck('asset_type')->all());

        $this->patchJson("/api/employee-assets/{$id}", ['returned_on' => '2026-06-30', 'employee_id' => $other->id])->assertOk()
            ->assertJsonPath('data.returned_on', '2026-06-30')
            ->assertJsonPath('data.received_on', '2026-03-01')
            ->assertJsonPath('data.employee_id', $e->id)
            ->assertJsonCount(3, 'assets');
        $log = AuditLog::where('action', 'employees.asset_update')->sole();
        $this->assertSame($e->id, $log->subject_id);
        $this->assertSame(['returned_on'], $log->meta['fields']);

        $this->deleteJson("/api/employee-assets/{$id}")->assertOk()->assertJsonPath('message', 'Đã xoá')->assertJsonCount(2, 'assets');
        $this->assertNull(EmployeeAsset::find($id));
        $log = AuditLog::where('action', 'employees.asset_delete')->sole();
        $this->assertSame([$e->id, $id], [$log->subject_id, $log->meta['asset_id']]);
    }

    public function test_validation(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $this->actingAs($this->hr());
        $url = "/api/employees/{$e->id}/assets";
        $this->postJson($url, ['received_on' => '2026-01-01'])->assertStatus(422)
            ->assertJsonPath('errors.asset_type.0', 'Chọn loại tài sản.');
        $this->postJson($url, ['asset_type' => 'xe_may', 'received_on' => '2026-01-01'])->assertStatus(422)
            ->assertJsonValidationErrors('asset_type');
        $this->postJson($url, ['asset_type' => 'laptop'])->assertStatus(422)
            ->assertJsonPath('errors.received_on.0', 'Nhập ngày nhận tài sản.');
        $this->postJson($url, ['asset_type' => 'laptop', 'received_on' => '01/02/2026'])->assertStatus(422)
            ->assertJsonValidationErrors('received_on');
        $this->postJson($url, ['asset_type' => 'laptop', 'received_on' => '2026-02-01', 'returned_on' => '2026-01-31'])->assertStatus(422)
            ->assertJsonPath('errors.returned_on.0', 'Ngày trả không được trước ngày nhận.');
        $this->assertSame(0, EmployeeAsset::count());

        // PATCH chỉ gửi một ngày: so với ngày đang lưu.
        $a = $this->asset($e, ['received_on' => '2026-02-01']);
        $this->patchJson("/api/employee-assets/{$a->id}", ['returned_on' => '2026-01-31'])->assertStatus(422)
            ->assertJsonPath('errors.returned_on.0', 'Ngày trả không được trước ngày nhận.');
        $this->patchJson("/api/employee-assets/{$a->id}", ['returned_on' => '2026-02-01'])->assertOk();
        $this->patchJson("/api/employee-assets/{$a->id}", ['received_on' => '2026-02-02'])->assertStatus(422)
            ->assertJsonPath('errors.received_on.0', 'Ngày nhận không được sau ngày trả.');
        $this->patchJson("/api/employee-assets/{$a->id}", ['received_on' => ''])->assertStatus(422)->assertJsonValidationErrors('received_on');
        $this->patchJson("/api/employee-assets/{$a->id}", ['asset_type' => 'xe_may'])->assertStatus(422)->assertJsonValidationErrors('asset_type');
        $this->assertSame(['2026-02-01', '2026-02-01', 'laptop'],
            [$a->fresh()->received_on->toDateString(), $a->fresh()->returned_on->toDateString(), $a->fresh()->asset_type]);
    }

    public function test_hr_only(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $a = $this->asset($e);

        // Chính nhân sự đó (staff) hay quản lý có đủ quyền ma trận employees.* cũng không xem/sửa được.
        $self = User::factory()->role('staff')->create(['employee_id' => $e->id]);
        $mgr = $this->userWithPerms(['employees.view', 'employees.create', 'employees.edit', 'employees.delete'], 'manager');
        foreach ([$self, $mgr] as $u) {
            $this->actingAs($u);
            $this->getJson("/api/employees/{$e->id}/assets")->assertForbidden();
            $this->postJson("/api/employees/{$e->id}/assets", ['asset_type' => 'sac', 'received_on' => '2026-01-01'])->assertForbidden();
            $this->patchJson("/api/employee-assets/{$a->id}", ['brand' => 'X'])->assertForbidden();
            $this->deleteJson("/api/employee-assets/{$a->id}")->assertForbidden();
        }
        $this->assertSame(1, EmployeeAsset::count());
        $this->assertNull($a->fresh()->brand);
        $this->assertFalse(AuditLog::where('action', 'like', 'employees.asset_%')->exists());
    }

    public function test_hr_needs_matrix_perms(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $a = $this->asset($e);
        $u = $this->userWithPerms(['employees.view', 'employees.edit'], 'hr');
        $this->actingAs($u)->getJson("/api/employees/{$e->id}/assets")->assertOk()->assertJsonCount(1, 'assets');
        $this->postJson("/api/employees/{$e->id}/assets", ['asset_type' => 'sac', 'received_on' => '2026-01-01'])->assertForbidden();
        $this->deleteJson("/api/employee-assets/{$a->id}")->assertForbidden();
        $this->patchJson("/api/employee-assets/{$a->id}", ['brand' => 'HP'])->assertOk()->assertJsonPath('data.brand', 'HP');
        $this->assertSame(1, EmployeeAsset::count());
    }

    public function test_assets_cascade_when_employee_deleted(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $keep = Employee::create(['full_name' => 'B']);
        $a = $this->asset($e);
        $b = $this->asset($keep);
        Employee::find($e->id)->delete();
        $this->assertNull(EmployeeAsset::find($a->id));
        $this->assertNotNull(EmployeeAsset::find($b->id));
    }

    public function test_migration_adds_columns_and_table(): void
    {
        $this->assertTrue(Schema::hasColumn('employee_documents', 'year'));
        $this->assertTrue(Schema::hasColumns('employee_assets',
            ['id', 'employee_id', 'asset_type', 'brand', 'serial_no', 'asset_code', 'received_on', 'returned_on', 'note', 'created_at', 'updated_at']));
        $this->assertTrue(Schema::hasColumns('contracts',
            ['doc_date', 'doc_name', 'category', 'pic', 'doc_seg', 'received_date', 'contract_title', 'contract_dept']));
    }
}

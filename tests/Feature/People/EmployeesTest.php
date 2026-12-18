<?php

namespace Tests\Feature\People;

use App\Models\AuditLog;
use App\Models\Contract;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\EmployeePrivate;
use App\Models\OnboardingItem;
use App\Models\ProbationReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Danh bạ nhân sự + selftest nhóm D (D1-D3, D11-D13). */
class EmployeesTest extends TestCase
{
    use RefreshDatabase;

    private function hr(): User
    {
        return User::factory()->role('hr')->create();
    }

    public function test_d1_create_with_manager_and_defaults(): void
    {
        $boss = Employee::create(['full_name' => 'Sếp A', 'status' => 'active']);
        $this->actingAs($this->hr())->postJson('/api/employees', [
            'full_name' => '  Nhân viên B ', 'employee_code' => '001', 'manager_id' => $boss->id, 'level' => '',
            'email' => 'b@helidirect.com',
        ])->assertCreated()
            ->assertJsonPath('data.full_name', 'Nhân viên B')
            ->assertJsonPath('data.employee_code', '001')
            ->assertJsonPath('data.manager_id', $boss->id)
            ->assertJsonPath('data.level', null)
            ->assertJsonPath('data.status', 'probation'); // mặc định của form "Thêm nhân sự"
        $this->assertTrue(AuditLog::where('action', 'employees.create')->exists());
    }

    public function test_d2_update_touches_updated_at(): void
    {
        $e = Employee::create(['full_name' => 'A', 'status' => 'active']);
        DB::table('employees')->where('id', $e->id)->update(['updated_at' => now()->subDay()]);
        $before = $e->fresh()->updated_at;
        $this->actingAs($this->hr())->patchJson("/api/employees/{$e->id}", ['title' => 'Kế toán'])
            ->assertOk()->assertJsonPath('data.title', 'Kế toán');
        $this->assertTrue($e->fresh()->updated_at->gt($before));
    }

    public function test_d3_invalid_status_and_required_name(): void
    {
        $this->actingAs($this->hr());
        $this->postJson('/api/employees', ['full_name' => 'A', 'status' => 'fired'])
            ->assertStatus(422)->assertJsonValidationErrors('status');
        $this->postJson('/api/employees', ['full_name' => ''])
            ->assertStatus(422)->assertJsonPath('errors.full_name.0', 'Cần nhập họ tên.');
    }

    public function test_patch_with_name_present_or_empty(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $this->actingAs($this->hr());
        $this->patchJson("/api/employees/{$e->id}", ['full_name' => 'A mới', 'status' => 'active'])
            ->assertOk()->assertJsonPath('data.full_name', 'A mới');
        $this->patchJson("/api/employees/{$e->id}", ['full_name' => ''])
            ->assertStatus(422)->assertJsonPath('errors.full_name.0', 'Cần nhập họ tên.');
        $this->assertSame('A mới', $e->fresh()->full_name);
    }

    public function test_level_keeps_odd_value_but_employment_type_must_be_known(): void
    {
        $e = Employee::create(['full_name' => 'A', 'level' => 'Senior Lead', 'employment_type' => 'Freelance']);
        $this->actingAs($this->hr());
        // Gửi lại đúng giá trị đang lưu (ngoài danh sách) vẫn lưu được.
        $this->patchJson("/api/employees/{$e->id}", ['level' => 'Senior Lead', 'employment_type' => 'Freelance', 'note' => 'x'])
            ->assertOk()->assertJsonPath('data.level', 'Senior Lead')->assertJsonPath('data.employment_type', 'Freelance');
        $this->patchJson("/api/employees/{$e->id}", ['employment_type' => 'Hợp đồng miệng'])
            ->assertStatus(422)->assertJsonValidationErrors('employment_type');
        $this->patchJson("/api/employees/{$e->id}", ['level' => 'Bất kỳ', 'employment_type' => 'Thực tập'])->assertOk();
    }

    public function test_employee_code_unique(): void
    {
        Employee::create(['full_name' => 'A', 'employee_code' => 'NV001']);
        $b = Employee::create(['full_name' => 'B', 'employee_code' => 'NV002']);
        $this->actingAs($this->hr());
        $this->postJson('/api/employees', ['full_name' => 'C', 'employee_code' => 'NV001'])
            ->assertStatus(422)->assertJsonPath('errors.employee_code.0', 'Mã nhân viên đã được dùng cho nhân sự khác.');
        $this->patchJson("/api/employees/{$b->id}", ['employee_code' => 'NV002', 'title' => 'x'])->assertOk();
    }

    public function test_d13_self_manager_and_cycle_rejected(): void
    {
        $a = Employee::create(['full_name' => 'A']);
        $b = Employee::create(['full_name' => 'B', 'manager_id' => $a->id]);
        $c = Employee::create(['full_name' => 'C', 'manager_id' => $b->id]);
        $this->actingAs($this->hr());
        $this->patchJson("/api/employees/{$a->id}", ['manager_id' => $a->id])
            ->assertStatus(422)->assertJsonPath('errors.manager_id.0', 'A không thể là quản lý trực tiếp của chính mình.');
        $this->patchJson("/api/employees/{$a->id}", ['manager_id' => $c->id])
            ->assertStatus(422)->assertJsonPath('errors.manager_id.0', 'Quản lý trực tiếp tạo thành vòng lặp: A → C → B → A.');
        $this->assertNull($a->fresh()->manager_id);
        $this->patchJson("/api/employees/{$c->id}", ['manager_id' => $a->id])->assertOk();
    }

    public function test_d11_d12_j4_delete_cascades_purges_files_and_unlinks_account(): void
    {
        Storage::fake('local');
        $boss = Employee::create(['full_name' => 'Sếp']);
        $e = Employee::create(['full_name' => 'Người nghỉ', 'manager_id' => $boss->id]);
        $sub = Employee::create(['full_name' => 'Cấp dưới', 'manager_id' => $e->id]);
        OnboardingItem::create(['employee_id' => $e->id, 'title' => 'Cấp laptop']);
        ProbationReview::create(['employee_id' => $e->id, 'review_date' => '2026-10-01']);
        EmployeePrivate::create(['employee_id' => $e->id, 'tax_code' => '0123']);
        EmployeeDocument::create(['employee_id' => $e->id, 'doc_type' => 'cccd', 'file_path' => "{$e->id}/1-a.pdf", 'file_name' => 'a.pdf', 'uploaded_at' => now()]);
        Storage::disk('local')->put("hr-docs/{$e->id}/1-a.pdf", 'x');
        Storage::disk('local')->put("hr-docs/{$boss->id}/1-b.pdf", 'x');
        $linked = User::factory()->role('staff')->create(['employee_id' => $e->id]);

        $this->actingAs($this->hr())->deleteJson("/api/employees/{$e->id}")->assertNoContent();

        $this->assertNull(Employee::find($e->id));
        foreach (['contracts', 'onboarding_items', 'probation_reviews', 'employee_private', 'employee_documents'] as $t) {
            $this->assertSame(0, DB::table($t)->where('employee_id', $e->id)->count(), $t);
        }
        $this->assertNotNull(Employee::find($boss->id));           // D12: quản lý không bị xoá lây
        $this->assertNull($sub->fresh()->manager_id);               // cấp dưới về "không có quản lý"
        $this->assertNull($linked->fresh()->employee_id);           // tài khoản bỏ gắn
        Storage::disk('local')->assertMissing("hr-docs/{$e->id}/1-a.pdf");
        Storage::disk('local')->assertExists("hr-docs/{$boss->id}/1-b.pdf");
        $this->assertTrue(AuditLog::where('action', 'employees.delete')->where('subject_id', $e->id)->exists());
    }

    public function test_employee_with_contracts_cannot_be_deleted(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $c = Contract::create(['employee_id' => $e->id]);
        $c->delete();   // kể cả hợp đồng đã lưu trữ
        $this->actingAs($this->hr())->deleteJson("/api/employees/{$e->id}")->assertStatus(422);
        $this->assertNotNull(Employee::find($e->id));
        $this->assertNotNull(Contract::withTrashed()->find($c->id));
    }

    public function test_writes_need_perm_and_hr_base(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        // Có quyền trong ma trận nhưng vai trò gốc manager: RLS employees_rw = is_hr() vẫn chặn.
        $mgr = $this->userWithPerms(['employees.view', 'employees.create', 'employees.edit', 'employees.delete'], 'manager');
        $this->actingAs($mgr)->postJson('/api/employees', ['full_name' => 'X'])->assertForbidden()->assertJsonPath('code', 'forbidden');
        $this->patchJson("/api/employees/{$e->id}", ['title' => 'x'])->assertForbidden();
        $this->deleteJson("/api/employees/{$e->id}")->assertForbidden();

        // Vai trò gốc hr nhưng thiếu quyền trong ma trận: trigger perm_employees chặn.
        $hrView = $this->userWithPerms(['employees.view'], 'hr');
        $this->actingAs($hrView)->postJson('/api/employees', ['full_name' => 'X'])
            ->assertForbidden()->assertJsonPath('message', 'Vai trò của bạn không có quyền tạo mới ở nhóm "Hồ sơ nhân sự".');
        $this->patchJson("/api/employees/{$e->id}", ['title' => 'x'])->assertForbidden();
        $this->deleteJson("/api/employees/{$e->id}")->assertForbidden();
        $this->assertNotNull(Employee::find($e->id));

        $hrAll = $this->userWithPerms(['employees.create', 'employees.edit', 'employees.delete'], 'hr');
        $this->actingAs($hrAll)->postJson('/api/employees', ['full_name' => 'X'])->assertCreated();
        $this->getJson('/api/employees')->assertForbidden(); // thiếu employees.view
    }

    public function test_list_for_staff_and_drawer_scope(): void
    {
        $boss = Employee::create(['full_name' => 'Sếp', 'status' => 'active']);
        $me = Employee::create(['full_name' => 'Tôi', 'manager_id' => $boss->id, 'status' => 'probation']);
        $peer = Employee::create(['full_name' => 'Đồng nghiệp', 'manager_id' => $boss->id, 'status' => 'left']);
        Contract::create(['employee_id' => $me->id, 'base_salary' => 15000000]);
        Contract::create(['employee_id' => $peer->id, 'base_salary' => 20000000]);
        OnboardingItem::create(['employee_id' => $me->id, 'title' => 'a', 'done' => true]);
        OnboardingItem::create(['employee_id' => $me->id, 'title' => 'b']);
        ProbationReview::create(['employee_id' => $peer->id, 'review_date' => '2026-10-01', 'total' => 4.4, 'result' => 'pass']);

        $staff = User::factory()->role('staff')->create(['employee_id' => $me->id]);
        $this->actingAs($staff);
        // Danh bạ: mọi trạng thái, xếp theo tên.
        $this->assertSame(['Đồng nghiệp', 'Sếp', 'Tôi'], collect($this->getJson('/api/employees')->assertOk()->json('data'))->pluck('full_name')->all());

        $mine = $this->getJson("/api/employees/{$me->id}")->assertOk();
        $this->assertCount(1, $mine->json('contracts'));
        $this->assertSame(15000000, $mine->json('contracts.0.base_salary'));
        $this->assertSame(['total' => 2, 'done' => 1], $mine->json('onboarding'));

        $other = $this->getJson("/api/employees/{$peer->id}")->assertOk();
        $this->assertSame([], $other->json('contracts'));   // lương người khác không lộ
        $this->assertNull($other->json('onboarding'));
        $this->assertNull($other->json('reviews'));

        // Quản lý trực tiếp thấy onboarding/thử việc của cấp dưới, nhưng không thấy hợp đồng.
        $mgr = User::factory()->role('manager')->create(['employee_id' => $boss->id]);
        $r = $this->actingAs($mgr)->getJson("/api/employees/{$peer->id}")->assertOk();
        $this->assertSame([], $r->json('contracts'));
        $this->assertSame('pass', $r->json('reviews.0.result'));

        $r = $this->actingAs($this->hr())->getJson("/api/employees/{$peer->id}")->assertOk();
        $this->assertCount(1, $r->json('contracts'));
    }
}

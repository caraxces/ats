<?php

namespace Tests\Feature\Dashboard;

use App\Models\Candidate;
use App\Models\Contract;
use App\Models\Employee;
use App\Models\JobOpening;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Offer;
use App\Models\Reminder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Tổng quan: công thức các ô số liệu như app cũ, và phạm vi theo quyền người xem. */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Asia/Ho_Chi_Minh')->setDate(2026, 10, 21)->setTime(9, 0));
        $boss = Employee::create(['full_name' => 'Sếp', 'department' => 'MKT', 'status' => 'active']);
        $this->staffEmp = Employee::create(['full_name' => 'Nhân viên', 'department' => 'MKT', 'status' => 'probation', 'manager_id' => $boss->id]);
        $this->boss = $boss;
        Employee::create(['full_name' => 'Đã nghỉ', 'department' => 'ACC', 'status' => 'left']);
        Employee::create(['full_name' => 'Chưa phòng', 'status' => 'active']);

        $job = JobOpening::create(['title' => 'BI', 'is_open' => true]);
        JobOpening::create(['title' => 'Đóng', 'is_open' => false]);
        Candidate::create(['full_name' => 'A', 'job_id' => $job->id, 'stage' => 'new', 'source' => 'TopCV']);
        Candidate::create(['full_name' => 'B', 'job_id' => $job->id, 'stage' => 'phone']);
        Candidate::create(['full_name' => 'C', 'stage' => 'new', 'status' => 'rejected']);
        $hired = Candidate::create(['full_name' => 'D', 'stage' => 'hired']);
        $hired->forceFill(['created_at' => now()->subDays(20), 'stage_changed_at' => now()->subDays(6)])->saveQuietly(); // 14 ngày

        Offer::create(['candidate_name' => 'A', 'position_title' => 'BI', 'status' => 'sent']);
        Offer::create(['candidate_name' => 'B', 'position_title' => 'BI', 'status' => 'accepted']);
        Offer::create(['candidate_name' => 'C', 'position_title' => 'BI', 'status' => 'declined']);
        Contract::create(['employee_id' => $boss->id, 'status' => 'active', 'end_date' => '2026-11-05']);
        LeaveType::firstOrCreate(['key' => 'annual'], ['label' => 'Phép năm']);
        LeaveRequest::create(['employee_id' => $this->staffEmp->id, 'type_key' => 'annual', 'start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'status' => 'pending']);
        LeaveRequest::create(['employee_id' => $boss->id, 'type_key' => 'annual', 'start_date' => '2026-11-03', 'end_date' => '2026-11-03', 'status' => 'pending']);
    }

    private Employee $staffEmp;

    private Employee $boss;

    public function test_hr_sees_every_tile_with_legacy_formulas(): void
    {
        $r = $this->actingAs(User::factory()->role('hr')->create())->getJson('/api/dashboard')->assertOk();

        $this->assertSame([
            'employees_working' => 3, 'employees_probation' => 1, 'jobs_open' => 1, 'candidates_active' => 3,
            'time_to_hire_days' => 14, 'offers_sent' => 1, 'contracts_expiring' => 1, 'leave_pending' => 2,
        ], $r->json('tiles'));
        $this->assertSame([['MKT', 2], ['Chưa gán', 1]], $r->json('panels.by_department'));
        $this->assertSame(['New', 1], $r->json('panels.by_stage.0'));        // A (C bị loại: không tính)
        $this->assertSame(['Hired', 1], $r->json('panels.by_stage.6'));
        $this->assertEqualsCanonicalizing([['TopCV', 1], ['Chưa rõ', 2]], $r->json('panels.by_source'));
        $this->assertSame([['Đồng ý', 1], ['Từ chối', 1], ['Chờ phản hồi', 1]], $r->json('panels.offers'));
        $this->assertSame(['see_reminders' => true, 'refresh' => true, 'resolve' => true], $r->json('can'));
    }

    public function test_staff_sees_only_permitted_tiles_and_own_leave(): void
    {
        $staff = User::factory()->create(['employee_id' => $this->staffEmp->id]);
        $r = $this->actingAs($staff)->getJson('/api/dashboard')->assertOk();

        // Ma trận mặc định: staff xem nhân sự, vị trí, nghỉ phép; không xem ứng viên, offer, hợp đồng, báo cáo.
        $this->assertSame(['employees_working', 'employees_probation', 'jobs_open', 'leave_pending'], array_keys($r->json('tiles')));
        $this->assertSame(1, $r->json('tiles.leave_pending')); // chỉ đơn của chính mình
        $this->assertArrayNotHasKey('by_stage', $r->json('panels'));
        $this->assertNull($r->json('reminders'));
        $this->assertFalse($r->json('can.see_reminders'));
        $this->postJson('/api/reminders/refresh')->assertForbidden();
    }

    public function test_manager_sees_reports_leave_scope_but_cannot_resolve(): void
    {
        $manager = User::factory()->role('manager')->create(['employee_id' => $this->boss->id]);
        $r = $this->actingAs($manager)->getJson('/api/dashboard')->assertOk();
        $this->assertSame(2, $r->json('tiles.leave_pending')); // của mình + cấp dưới trực tiếp
        $this->assertArrayNotHasKey('contracts_expiring', $r->json('tiles')); // hợp đồng chỉ HR
        $this->assertSame(['see_reminders' => true, 'refresh' => true, 'resolve' => false], $r->json('can'));

        $this->postJson('/api/reminders/refresh')->assertOk();
        $reminder = Reminder::firstOrFail();
        $this->postJson("/api/reminders/{$reminder->id}/done")->assertForbidden();
    }

    public function test_user_without_linked_employee_sees_no_leave(): void
    {
        $r = $this->actingAs(User::factory()->role('manager')->create())->getJson('/api/dashboard')->assertOk();
        $this->assertSame(0, $r->json('tiles.leave_pending'));
    }

    public function test_approver_by_form_email_counts_pending_leave(): void
    {
        // Đơn từ Google Form: người duyệt là email ở cột "quản lý duyệt", chưa chắc đã đặt manager_id.
        LeaveRequest::where('employee_id', $this->staffEmp->id)->update(['approver_emails' => json_encode(['duyet@helidirect.com'])]);
        $r = $this->actingAs(User::factory()->role('manager')->create(['email' => 'duyet@helidirect.com']))->getJson('/api/dashboard')->assertOk();
        $this->assertSame(1, $r->json('tiles.leave_pending'));
    }

    public function test_hr_refreshes_and_resolves_reminders(): void
    {
        $hr = User::factory()->role('hr')->create();
        $this->actingAs($hr)->postJson('/api/reminders/refresh')->assertOk()->assertJsonPath('open', 1); // hợp đồng hết hạn 05/11
        $r = $this->getJson('/api/dashboard')->assertOk();
        $this->assertSame('Hợp đồng', $r->json('reminders.0.kind_label'));
        $this->assertSame('Hợp đồng sắp hết hạn: Sếp', $r->json('reminders.0.title'));

        $this->postJson('/api/reminders/'.$r->json('reminders.0.id').'/done')->assertNoContent();
        $this->assertSame(0, $this->getJson('/api/dashboard')->json('reminders_open'));
        $this->assertSame($hr->id, Reminder::firstOrFail()->resolved_by);
    }

    public function test_guest_is_rejected(): void
    {
        $this->getJson('/api/dashboard')->assertUnauthorized();
    }
}

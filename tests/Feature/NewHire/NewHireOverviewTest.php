<?php

namespace Tests\Feature\NewHire;

use App\Models\Contract;
use App\Models\Employee;
use App\Models\OnboardingItem;
use App\Models\ProbationReview;
use App\Models\User;

/** GET /api/newhire: thẻ nhân sự thử việc (obStat, probDue, lastReview, canConfirm) theo phạm vi người xem. */
class NewHireOverviewTest extends NewHireTestCase
{
    private function card(array $r, string $name): array
    {
        return collect($r['employees'])->firstWhere('full_name', $name);
    }

    public function test_cards_list_only_probation_employees_with_checklist_stats(): void
    {
        Employee::create(['full_name' => 'Đã chính thức', 'status' => 'active']);
        OnboardingItem::create(['employee_id' => $this->newbie->id, 'title' => 'A', 'done' => true, 'due_date' => '2026-10-01']);
        OnboardingItem::create(['employee_id' => $this->newbie->id, 'title' => 'B', 'done' => false, 'due_date' => '2026-10-20']); // quá hạn
        OnboardingItem::create(['employee_id' => $this->newbie->id, 'title' => 'C', 'done' => false, 'due_date' => '2026-10-21']); // hôm nay: chưa quá hạn
        OnboardingItem::create(['employee_id' => $this->newbie->id, 'title' => 'D', 'done' => false]);

        $r = $this->actingAs($this->hr())->getJson('/api/newhire')->assertOk()->json();

        $this->assertSame(['An Khác', 'Bình Mới'], array_column($r['employees'], 'full_name'));
        $this->assertSame(['total' => 4, 'done' => 1, 'late' => 1, 'complete' => false], $this->card($r, 'Bình Mới')['ob']);
        $this->assertSame(['total' => 0, 'done' => 0, 'late' => 0, 'complete' => false], $this->card($r, 'An Khác')['ob']);
        $this->assertSame('2026-10-21', $r['today']);
        $this->assertSame('Onboarding chuẩn', $r['templates'][0]['name']);
        $this->assertArrayHasKey('chuyen_mon', $r['criteria']);
        $this->assertTrue($r['can']['onboarding_create'] && $r['can']['review_create'] && $r['can']['confirm']);
    }

    public function test_probation_due_uses_latest_probation_contract_else_start_plus_60(): void
    {
        Contract::create(['employee_id' => $this->newbie->id, 'type' => 'thu_viec', 'start_date' => '2026-08-01', 'end_date' => '2026-09-30']);
        Contract::create(['employee_id' => $this->newbie->id, 'type' => 'thu_viec', 'start_date' => '2026-10-01', 'end_date' => '2026-11-30']);
        Contract::create(['employee_id' => $this->newbie->id, 'type' => 'xd_12', 'start_date' => '2026-12-01', 'end_date' => '2027-11-30']);
        Contract::create(['employee_id' => $this->other->id, 'type' => 'thu_viec', 'start_date' => '2026-09-15']); // không có ngày hết hạn: bỏ qua

        $r = $this->actingAs($this->hr())->getJson('/api/newhire')->json();
        $this->assertSame('2026-11-30', $this->card($r, 'Bình Mới')['prob_due']);
        $this->assertSame('2026-11-14', $this->card($r, 'An Khác')['prob_due']); // 15/09 + 60 ngày

        $this->other->update(['start_date' => null]);
        $r = $this->getJson('/api/newhire')->json();
        $this->assertNull($this->card($r, 'An Khác')['prob_due']);
    }

    public function test_last_review_and_can_confirm(): void
    {
        OnboardingItem::create(['employee_id' => $this->newbie->id, 'title' => 'A', 'done' => true]);
        ProbationReview::create(['employee_id' => $this->newbie->id, 'review_date' => '2026-10-05', 'result' => 'extend', 'total' => 3, 'scores' => []]);
        ProbationReview::create(['employee_id' => $this->newbie->id, 'review_date' => '2026-10-19', 'result' => 'pass', 'total' => 4.2, 'scores' => []]);

        $r = $this->actingAs($this->hr())->getJson('/api/newhire')->json();
        $c = $this->card($r, 'Bình Mới');
        $this->assertSame(['2026-10-19', 'pass', 4.2], [$c['last_review']['review_date'], $c['last_review']['result'], $c['last_review']['total']]);
        $this->assertTrue($c['can_confirm']);
        $this->assertFalse($this->card($r, 'An Khác')['can_confirm']);
        $this->assertCount(2, $r['reviews']); // lịch sử: mọi đánh giá, mới nhất trước
        $this->assertSame('2026-10-19', $r['reviews'][0]['review_date']);
        $this->assertSame('Bình Mới', $r['reviews'][0]['employee_name']);

        // Không có quyền duyệt thì không có nút xác nhận.
        $r = $this->actingAs($this->userWithPerms(['employees.view', 'onboarding.view', 'probation.view'], 'hr'))->getJson('/api/newhire')->json();
        $this->assertFalse($this->card($r, 'Bình Mới')['can_confirm']);
    }

    public function test_non_hr_sees_only_self_and_direct_reports(): void
    {
        ProbationReview::create(['employee_id' => $this->other->id, 'review_date' => '2026-10-05', 'scores' => []]);
        ProbationReview::create(['employee_id' => $this->newbie->id, 'review_date' => '2026-10-06', 'scores' => []]);

        $r = $this->actingAs($this->managerOf($this->boss))->getJson('/api/newhire')->assertOk()->json();
        $this->assertSame(['Bình Mới'], array_column($r['employees'], 'full_name'));
        $this->assertSame(['Bình Mới'], array_column($r['reviews'], 'employee_name'));
        $this->assertFalse($r['can']['onboarding_create']); // không phải HR
        $this->assertFalse($r['can']['review_create']);

        // Nhân viên mặc định: thấy thẻ của chính mình, không thấy đánh giá (không có probation.view).
        $r = $this->actingAs($this->staffOf($this->other))->getJson('/api/newhire')->assertOk()->json();
        $this->assertSame(['An Khác'], array_column($r['employees'], 'full_name'));
        $this->assertSame([], $r['reviews']);
        $this->assertNull($this->card($r, 'An Khác')['last_review']);

        // Tài khoản chưa gắn hồ sơ: danh sách rỗng, không lỗi.
        $r = $this->actingAs(User::factory()->create())->getJson('/api/newhire')->assertOk()->json();
        $this->assertSame([], $r['employees']);
    }

    public function test_role_without_any_view_gets_empty_lists_not_403(): void
    {
        $r = $this->actingAs($this->userWithPerms(['jobs.view'], 'hr'))->getJson('/api/newhire')->assertOk()->json();
        $this->assertSame([], $r['employees']);
        $this->assertSame([], $r['reviews']);
    }
}

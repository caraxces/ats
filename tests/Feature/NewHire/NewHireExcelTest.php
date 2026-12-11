<?php

namespace Tests\Feature\NewHire;

use App\Models\OnboardingItem;
use App\Models\ProbationReview;

/** Excel "onboarding" và "probation": chỉ xuất (SHEETS của app cũ, importable: false), theo phạm vi người xuất. */
class NewHireExcelTest extends NewHireTestCase
{
    public function test_onboarding_export_columns_and_values(): void
    {
        OnboardingItem::create(['employee_id' => $this->newbie->id, 'title' => 'Ký hợp đồng', 'owner_role' => 'HR', 'due_date' => '2026-10-01', 'done' => true, 'sort_order' => 2]);
        OnboardingItem::create(['employee_id' => $this->newbie->id, 'title' => 'Tạo email', 'owner_role' => 'IT', 'sort_order' => 1]);
        OnboardingItem::create(['employee_id' => $this->other->id, 'title' => 'Giao mục tiêu', 'sort_order' => 1]);

        $r = $this->actingAs($this->hr())->getJson('/api/excel/onboarding/export')->assertOk();
        $this->assertSame(['Nhân sự', 'Việc cần làm', 'Phụ trách', 'Hạn', 'Đã xong (Có/Không)'], $r->json('headers'));
        $this->assertSame([
            ['An Khác', 'Giao mục tiêu', '', '', 'Không'],
            ['Bình Mới', 'Tạo email', 'IT', '', 'Không'],
            ['Bình Mới', 'Ký hợp đồng', 'HR', '2026-10-01', 'Có'],
        ], $r->json('rows'));
        $this->assertStringStartsWith('onboarding-', $r->json('filename'));
        $this->assertSame('Onboarding', $r->json('sheet'));

        // Quản lý chỉ xuất được checklist của cấp dưới trực tiếp.
        $r = $this->actingAs($this->managerOf($this->boss))->getJson('/api/excel/onboarding/export')->assertOk();
        $this->assertSame(['Bình Mới'], array_values(array_unique(array_column($r->json('rows'), 0))));
    }

    public function test_probation_export_columns_and_values(): void
    {
        ProbationReview::create(['employee_id' => $this->newbie->id, 'review_date' => '2026-10-20', 'reviewer' => 'Sếp Lan',
            'total' => 4.4, 'result' => 'pass', 'strengths' => 'Nhanh', 'improvements' => 'Cẩn thận hơn', 'scores' => []]);
        ProbationReview::create(['employee_id' => $this->other->id, 'review_date' => '2026-10-01', 'scores' => []]);

        $r = $this->actingAs($this->hr())->getJson('/api/excel/probation/export')->assertOk();
        $this->assertSame(['Nhân sự', 'Ngày đánh giá', 'Người đánh giá', 'Điểm trung bình', 'Kết luận', 'Điểm mạnh', 'Cần cải thiện'], $r->json('headers'));
        $this->assertSame(['Bình Mới', '2026-10-20', 'Sếp Lan', 4.4, 'Đạt — ký chính thức', 'Nhanh', 'Cẩn thận hơn'], $r->json('rows.0'));
        $this->assertSame(['An Khác', '2026-10-01', '', '', '', '', ''], $r->json('rows.1'));
        $this->assertStringStartsWith('danh-gia-thu-viec-', $r->json('filename'));
    }

    public function test_sheets_are_export_only_and_need_view_perm(): void
    {
        $this->actingAs($this->hr());
        foreach (['onboarding', 'probation'] as $entity) {
            $this->getJson("/api/excel/{$entity}/template")->assertOk()->assertJsonPath('importable', false);
            $this->postJson("/api/excel/{$entity}/preview", ['headers' => ['Nhân sự'], 'rows' => []])->assertStatus(422);
            $this->postJson("/api/excel/{$entity}/import", ['headers' => ['Nhân sự'], 'rows' => []])->assertStatus(422);
        }

        // Nhân viên mặc định: có onboarding.view, không có probation.view.
        $this->actingAs($this->staffOf($this->newbie));
        $this->getJson('/api/excel/onboarding/export')->assertOk();
        $this->getJson('/api/excel/probation/export')->assertForbidden();
    }
}

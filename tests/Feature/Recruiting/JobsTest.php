<?php

namespace Tests\Feature\Recruiting;

use App\Models\AuditLog;
use App\Models\JobOpening;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class JobsTest extends TestCase
{
    use RefreshDatabase;

    private function hr(): User
    {
        return User::factory()->role('hr')->create();
    }

    public function test_hr_creates_job_with_defaults(): void
    {
        $res = $this->actingAs($this->hr())->postJson('/api/jobs', ['title' => 'Data Analyst', 'department' => ''])
            ->assertCreated()
            ->assertJsonPath('data.title', 'Data Analyst')
            ->assertJsonPath('data.department', null)
            ->assertJsonPath('data.headcount', 1)
            ->assertJsonPath('data.is_open', true);
        $this->assertTrue(AuditLog::where('action', 'jobs.create')->where('subject_id', $res->json('data.id'))->exists());
    }

    public function test_validation(): void
    {
        $this->actingAs($this->hr())->postJson('/api/jobs', ['title' => '', 'employment_type' => 'Freelance', 'target_date' => '31/12/2026'])
            ->assertStatus(422)->assertJsonValidationErrors(['title', 'employment_type', 'target_date']);
    }

    public function test_update_and_delete(): void
    {
        $hr = $this->hr();
        $job = JobOpening::create(['title' => 'Kế toán']);
        $this->actingAs($hr)->patchJson("/api/jobs/{$job->id}", ['is_open' => false, 'target_date' => '2026-12-31'])
            ->assertOk()->assertJsonPath('data.is_open', false)->assertJsonPath('data.target_date', '2026-12-31');
        $this->deleteJson("/api/jobs/{$job->id}")->assertNoContent();
        $this->assertDatabaseMissing('jobs', ['id' => $job->id]);
    }

    public function test_staff_can_view_but_not_change(): void
    {
        $job = JobOpening::create(['title' => 'Kế toán']);
        $staff = User::factory()->create();
        $this->actingAs($staff)->getJson('/api/jobs')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/jobs', ['title' => 'X'])->assertForbidden();
        $this->patchJson("/api/jobs/{$job->id}", ['title' => 'Y'])->assertForbidden();
        $this->deleteJson("/api/jobs/{$job->id}")->assertForbidden();
    }

    public function test_guest_cannot_read_jobs(): void
    {
        $this->getJson('/api/jobs')->assertUnauthorized();
    }

    public function test_drawer_save_sends_every_field_including_title(): void
    {
        $job = JobOpening::create(['title' => 'Kế toán']);
        $this->actingAs($this->hr())->patchJson("/api/jobs/{$job->id}", ['title' => 'Kế toán tổng hợp', 'headcount' => 2])
            ->assertOk()->assertJsonPath('data.title', 'Kế toán tổng hợp');
        $this->patchJson("/api/jobs/{$job->id}", ['title' => ''])->assertStatus(422)->assertJsonValidationErrors('title');
    }

    public function test_position_code_is_generated_and_is_open_follows_status(): void
    {
        $res = $this->actingAs($this->hr())->postJson('/api/jobs', [
            'title' => 'Thử nghiệm',
            'dept_code' => 'ACC',
            'position_no' => '09',
            'level_code' => 'S',
            'position_status' => 'Closed',
        ])->assertCreated();

        $this->assertSame('ACC-JD-09.S', $res->json('data.position_code'));
        $this->assertFalse($res->json('data.is_open'));

        $job = JobOpening::find($res->json('data.id'));
        $this->actingAs($this->hr())->patchJson("/api/jobs/{$job->id}", ['position_status' => 'Open'])
            ->assertOk()->assertJsonPath('data.is_open', true);
        // Active = vị trí đang có người làm, không phải tin tuyển dụng.
        $this->actingAs($this->hr())->patchJson("/api/jobs/{$job->id}", ['position_status' => 'Active'])
            ->assertOk()->assertJsonPath('data.is_open', false);
    }

    public function test_position_code_unique(): void
    {
        JobOpening::create(['title' => 'A', 'position_code' => 'X-JD-01.M']);
        $this->actingAs($this->hr())->postJson('/api/jobs', [
            'title' => 'B',
            'position_code' => 'X-JD-01.M',
        ])->assertStatus(422)->assertJsonValidationErrors('position_code');
    }

    public function test_migration_seeds_position_catalog(): void
    {
        JobOpening::seedPositionCatalog();
        $this->assertSame(count(JobOpening::positionCatalogRows()), JobOpening::whereNotNull('position_code')->count());
        $this->assertTrue(JobOpening::where('position_code', 'TSD-JD-03.M-IT')->exists());
        $this->assertTrue(JobOpening::where('position_code', 'BUD-JD-07.S-WH')->where('position_status', 'Closed')->where('is_open', false)->exists());
        $closed = JobOpening::where('position_code', 'BUD-JD-07.S-WH')->first();
        $this->assertSame('2025-10-01', $closed->ended_on->format('Y-m-d'));
    }

    public function test_list_follows_hr_department_order_and_uncoded_jobs_last(): void
    {
        foreach ([['Tin tuyển cũ', null], ['Kế toán', 'ACC'], ['Giám đốc', 'BOD'], ['Nhân sự', 'HRD']] as [$t, $d]) {
            JobOpening::create(['title' => $t, 'dept_code' => $d]);
        }
        $titles = collect($this->actingAs($this->hr())->getJson('/api/jobs')->assertOk()->json('data'))->pluck('title')->all();
        $this->assertSame(['Giám đốc', 'Nhân sự', 'Kế toán', 'Tin tuyển cũ'], $titles);
    }
}

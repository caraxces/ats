<?php

namespace Tests\Feature\Recruiting;

use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** "Giữ hồ sơ": pool nhân sự dự phòng, độc lập với vòng và trạng thái của ứng viên. */
class TalentPoolTest extends TestCase
{
    use RefreshDatabase;

    private function hr(): User
    {
        return User::factory()->role('hr')->create(['name' => 'Chị HR']);
    }

    public function test_keep_profile_adds_to_pool_with_tags_note_and_history(): void
    {
        $c = Candidate::create(['full_name' => 'Trần B', 'status' => 'rejected']);
        $hr = $this->hr();

        $this->actingAs($hr)->postJson("/api/candidates/{$c->id}/pool", [
            'tags' => [' Data Analyst ', 'BI', 'BI', ''], 'note' => 'Giỏi SQL, mong 20tr', 'review_on' => '2027-04-01',
        ])->assertOk()
            ->assertJsonPath('data.pool_tags', ['Data Analyst', 'BI'])
            ->assertJsonPath('data.pool_note', 'Giỏi SQL, mong 20tr')
            ->assertJsonPath('data.pool_review_on', '2027-04-01')
            ->assertJsonPath('data.pooler.name', 'Chị HR')
            ->assertJsonPath('data.status', 'rejected') // không đổi trạng thái
            ->assertJsonPath('events.0.type', 'pool')
            ->assertJsonPath('message', 'Đã giữ hồ sơ vào pool dự phòng');
        $this->assertStringContainsString('Data Analyst, BI', $c->events()->where('type', 'pool')->sole()->body);
        $this->assertTrue(AuditLog::where('action', 'candidates.pool_add')->where('subject_id', $c->id)->exists());

        $list = $this->getJson('/api/candidates')->assertOk()->json('data.0');
        $this->assertNotNull($list['pool_at']);
        $this->assertSame('Chị HR', $list['pooler']['name']);
    }

    public function test_updating_keeps_original_date_and_keeper(): void
    {
        $c = Candidate::create(['full_name' => 'Lê C']);
        $first = $this->hr();
        $this->actingAs($first)->postJson("/api/candidates/{$c->id}/pool", ['tags' => ['Kế toán']])->assertOk();
        $at = $c->fresh()->pool_at;

        $this->travel(2)->days();
        $this->actingAs($this->hr())->postJson("/api/candidates/{$c->id}/pool", ['note' => 'Đã gọi lại, vẫn quan tâm'])
            ->assertOk()->assertJsonPath('message', 'Đã cập nhật pool dự phòng')->assertJsonPath('data.pool_tags', null);
        $c->refresh();
        $this->assertTrue($at->eq($c->pool_at));
        $this->assertSame($first->id, $c->pool_by);
        $this->assertTrue(AuditLog::where('action', 'candidates.pool_update')->exists());
    }

    public function test_remove_from_pool_clears_fields_and_logs(): void
    {
        $c = Candidate::create(['full_name' => 'Phạm D']);
        $this->actingAs($this->hr())->postJson("/api/candidates/{$c->id}/pool", ['tags' => ['Sales']])->assertOk();

        $this->deleteJson("/api/candidates/{$c->id}/pool", ['reason' => 'Đã nhận việc nơi khác'])->assertOk()
            ->assertJsonPath('data.pool_at', null)->assertJsonPath('data.pool_tags', null);
        $this->assertSame("Bỏ khỏi pool dự phòng\nĐã nhận việc nơi khác", $c->events()->where('type', 'pool')->latest('id')->first()->body);
        $this->deleteJson("/api/candidates/{$c->id}/pool")->assertStatus(422);
    }

    public function test_pool_does_not_touch_stage_timer(): void
    {
        $c = Candidate::create(['full_name' => 'Võ E', 'stage' => 'technical']);
        $before = $c->fresh()->stage_changed_at;
        $this->travel(3)->days();
        $this->actingAs($this->hr())->postJson("/api/candidates/{$c->id}/pool", [])->assertOk();
        $this->assertTrue($before->eq($c->fresh()->stage_changed_at));
    }

    public function test_validation(): void
    {
        $c = Candidate::create(['full_name' => 'X']);
        $this->actingAs($this->hr())->postJson("/api/candidates/{$c->id}/pool", [
            'review_on' => '01/04/2027', 'tags' => array_fill(0, 21, 'a'), 'note' => str_repeat('x', 5001),
        ])->assertStatus(422)->assertJsonValidationErrors(['review_on', 'tags', 'note']);
    }

    public function test_requires_candidates_edit(): void
    {
        $c = Candidate::create(['full_name' => 'X']);
        $viewer = $this->userWithPerms(['candidates.view']);
        $this->actingAs($viewer)->postJson("/api/candidates/{$c->id}/pool", [])->assertForbidden();
        $this->deleteJson("/api/candidates/{$c->id}/pool")->assertForbidden();
        $this->getJson("/api/candidates/{$c->id}")->assertOk()->assertJsonPath('data.pool_at', null);

        $editor = $this->userWithPerms(['candidates.view', 'candidates.edit']);
        $this->actingAs($editor)->postJson("/api/candidates/{$c->id}/pool", [])->assertOk();
    }

    public function test_pool_fields_cannot_be_set_through_normal_update(): void
    {
        $c = Candidate::create(['full_name' => 'X']);
        $this->actingAs($this->hr())->patchJson("/api/candidates/{$c->id}", ['pool_at' => '2026-01-01 00:00:00', 'pool_note' => 'hack'])->assertOk();
        $this->assertNull($c->fresh()->pool_at);
        $this->assertNull($c->fresh()->pool_note);
    }
}

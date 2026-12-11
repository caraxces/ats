<?php

namespace Tests\Feature\Posts;

use App\Models\AuditLog;
use App\Models\HrPost;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class HrPostsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function hr(): User
    {
        return User::factory()->role('hr')->create();
    }

    private function staff(): User
    {
        return User::factory()->role('staff')->create();
    }

    private function upload(string $postId, string $name, string $bytes): TestResponse
    {
        return $this->post("/api/hr-posts/{$postId}/file", [
            'file' => UploadedFile::fake()->createWithContent($name, $bytes),
        ], ['Accept' => 'application/json']);
    }

    public function test_hr_creates_policy_with_audit(): void
    {
        $res = $this->actingAs($this->hr())->postJson('/api/hr-posts', [
            'kind' => 'policy',
            'code' => 'CS-01',
            'title' => 'Nội quy lao động',
            'start_date' => '2026-01-01',
            'body' => 'Ghi chú',
        ])->assertCreated()
            ->assertJsonPath('data.kind', 'policy')
            ->assertJsonPath('data.effective_status', 'active');
        $this->assertTrue(AuditLog::where('action', 'posts.create')->where('subject_id', $res->json('data.id'))->exists());
    }

    public function test_staff_sees_only_active_posts(): void
    {
        Carbon::setTestNow('2026-06-15');
        HrPost::create(['kind' => 'notice', 'title' => 'Đang hiện', 'start_date' => '2026-06-01']);
        HrPost::create(['kind' => 'notice', 'title' => 'Chưa tới', 'start_date' => '2026-07-01']);
        HrPost::create(['kind' => 'notice', 'title' => 'Đã hết', 'start_date' => '2026-01-01', 'end_date' => '2026-05-31']);

        $this->actingAs($this->staff())->getJson('/api/hr-posts?kind=notice')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Đang hiện');

        $this->actingAs($this->hr())->getJson('/api/hr-posts?kind=notice')->assertJsonCount(3, 'data');
        Carbon::setTestNow();
    }

    public function test_staff_cannot_mutate(): void
    {
        $post = HrPost::create(['kind' => 'policy', 'code' => 'A', 'title' => 'X', 'start_date' => '2026-01-01']);
        $staff = $this->staff();
        $this->actingAs($staff)->postJson('/api/hr-posts', [
            'kind' => 'policy', 'code' => 'B', 'title' => 'Y', 'start_date' => '2026-01-01',
        ])->assertForbidden();
        $this->patchJson("/api/hr-posts/{$post->id}", ['title' => 'Z'])->assertForbidden();
        $this->deleteJson("/api/hr-posts/{$post->id}")->assertForbidden();
    }

    public function test_notice_order_pinned_first(): void
    {
        Carbon::setTestNow('2026-06-15');
        $old = HrPost::create(['kind' => 'notice', 'title' => 'Cũ', 'start_date' => '2026-06-10', 'pinned' => false]);
        $pin = HrPost::create(['kind' => 'notice', 'title' => 'Ghim', 'start_date' => '2026-06-01', 'pinned' => true]);
        $new = HrPost::create(['kind' => 'notice', 'title' => 'Mới', 'start_date' => '2026-06-14', 'pinned' => false]);

        $ids = collect($this->actingAs($this->hr())->getJson('/api/hr-posts?kind=notice')->json('data'))->pluck('id')->all();
        $this->assertSame([$pin->id, $new->id, $old->id], $ids);
        Carbon::setTestNow();
    }

    public function test_effective_status_labels(): void
    {
        Carbon::setTestNow('2026-06-15');
        $pending = HrPost::create(['kind' => 'policy', 'code' => 'P', 'title' => 'T', 'start_date' => '2026-07-01']);
        $expired = HrPost::create(['kind' => 'policy', 'code' => 'E', 'title' => 'T', 'start_date' => '2026-01-01', 'end_date' => '2026-05-01']);
        $active = HrPost::create(['kind' => 'policy', 'code' => 'A', 'title' => 'T', 'start_date' => '2026-06-01']);

        $this->actingAs($this->hr())->getJson("/api/hr-posts/{$pending->id}")
            ->assertJsonPath('data.effective_status', 'pending')
            ->assertJsonPath('data.status_label', 'Chưa hiệu lực');
        $this->getJson("/api/hr-posts/{$expired->id}")
            ->assertJsonPath('data.effective_status', 'expired')
            ->assertJsonPath('data.status_label', 'Hết hiệu lực');
        $this->getJson("/api/hr-posts/{$active->id}")
            ->assertJsonPath('data.effective_status', 'active')
            ->assertJsonPath('data.status_label', 'Đang hiệu lực');
        Carbon::setTestNow();
    }

    public function test_hr_uploads_policy_file(): void
    {
        $post = HrPost::create(['kind' => 'policy', 'code' => 'F', 'title' => 'T', 'start_date' => '2026-01-01']);
        $body = "%PDF-1.4\nchinh sach\n";
        $this->actingAs($this->hr());
        $this->upload($post->id, 'quy che.pdf', $body)->assertOk()->assertJsonPath('data.has_file', true);
        $path = $post->fresh()->file_path;
        $this->assertMatchesRegularExpression('#^posts/'.$post->id.'/\d{13}-quy_che\.pdf$#', $path);
        Storage::disk('local')->assertExists('hr-docs/'.$path);
        $this->get("/api/hr-posts/{$post->id}/file")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertTrue(AuditLog::where('action', 'posts.file_uploaded')->where('subject_id', $post->id)->exists());
    }

    public function test_staff_cannot_see_expired_post_detail(): void
    {
        Carbon::setTestNow('2026-06-15');
        $post = HrPost::create([
            'kind' => 'notice', 'title' => 'Hết hạn', 'start_date' => '2026-01-01', 'end_date' => '2026-05-01',
        ]);
        $this->actingAs($this->staff())->getJson("/api/hr-posts/{$post->id}")->assertNotFound();
        Carbon::setTestNow();
    }

    public function test_guest_unauthorized(): void
    {
        $this->getJson('/api/hr-posts?kind=policy')->assertUnauthorized();
    }
}
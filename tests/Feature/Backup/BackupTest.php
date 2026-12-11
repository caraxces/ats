<?php

namespace Tests\Feature\Backup;

use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Candidate;
use App\Models\Employee;
use App\Models\User;
use App\Services\Backups;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Sao lưu — selftest nhóm L + quy tắc của make_backup(). */
class BackupTest extends TestCase
{
    use RefreshDatabase;

    private function hr(): User
    {
        return User::factory()->role('hr')->create();
    }

    private function seedData(): void
    {
        Employee::create(['full_name' => 'Nguyễn Văn A', 'status' => 'active']);
        Candidate::create(['full_name' => 'Trần Thị B']);
    }

    public function test_l1_l2_guest_cannot_read_or_make_backups(): void
    {
        $this->getJson('/api/backups')->assertUnauthorized();
        $this->postJson('/api/backups')->assertUnauthorized();
        $this->getJson('/api/backups/1/download')->assertUnauthorized();
        $this->assertSame(0, Backup::count());
    }

    public function test_l3_l4_make_backup_now_contains_everything_needed(): void
    {
        $this->seedData();
        $hr = $this->hr();
        $r = $this->actingAs($hr)->postJson('/api/backups')->assertCreated();
        $this->assertGreaterThan(0, $r->json('data.size_kb'));
        $this->assertSame(1, $r->json('data.row_counts.employees'));
        $this->assertSame(1, $r->json('data.row_counts.candidates'));
        $this->assertSame(7, $r->json('data.row_counts.stages'));

        $b = Backup::sole();
        $data = json_decode($b->getRawOriginal('data'), true);
        foreach (['employees', 'candidates', 'jobs', 'stages', 'contracts', 'leave_requests', 'users', 'roles', 'role_perms', 'offers', 'email_log'] as $t) {
            $this->assertIsArray($data[$t] ?? null, "thiếu bảng {$t}");
        }
        $this->assertSame(array_map('count', $data), $b->row_counts);
        $this->assertSame($hr->id, $b->taken_by);
        $this->assertTrue(AuditLog::where('action', 'backups.create')->exists());
    }

    public function test_backup_never_contains_password_hashes_2fa_secrets_or_sessions(): void
    {
        User::factory()->admin()->create(['email' => 'boss@helidirect.com']);
        app(Backups::class)->make();
        $raw = Backup::sole()->getRawOriginal('data');
        $data = json_decode($raw, true);
        $this->assertArrayNotHasKey('sessions', $data);
        $this->assertArrayNotHasKey('password_reset_tokens', $data);
        $this->assertArrayNotHasKey('backups', $data);
        $boss = collect($data['users'])->firstWhere('email', 'boss@helidirect.com');
        $this->assertNotNull($boss);
        foreach (['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'] as $col) {
            $this->assertArrayNotHasKey($col, $boss);
        }
        $this->assertStringNotContainsString('$2y$', $raw);
    }

    public function test_slot_is_day_of_month_in_vietnam_and_same_day_overwrites(): void
    {
        // 20/10 19:10 UTC = 21/10 02:10 giờ Việt Nam → ô 21 (bản cũ theo UTC sẽ ghi ô 20).
        $this->travelTo(CarbonImmutable::parse('2026-10-20 19:10:00', 'UTC'));
        $this->seedData();
        $svc = app(Backups::class);
        $this->assertSame(21, $svc->make()['slot']);
        Employee::create(['full_name' => 'Người thứ hai', 'status' => 'active']);
        $this->travelTo(CarbonImmutable::parse('2026-10-21 10:00:00', 'Asia/Ho_Chi_Minh'));
        $svc->make();
        $this->assertSame(1, Backup::count());
        $this->assertSame(2, Backup::find(21)->row_counts['employees']);

        $this->travelTo(CarbonImmutable::parse('2026-11-01 02:10:00', 'Asia/Ho_Chi_Minh'));
        $this->assertSame(1, $svc->make()['slot']);
        $this->assertSame([1, 21], Backup::orderBy('slot')->pluck('slot')->all());
    }

    public function test_list_and_download(): void
    {
        $this->seedData();
        $this->travelTo(CarbonImmutable::parse('2026-10-21 02:10:00', 'Asia/Ho_Chi_Minh'));
        app(Backups::class)->make();
        $hr = $this->hr();
        $this->actingAs($hr)->getJson('/api/backups')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slot', 21)
            ->assertJsonPath('data.0.row_counts.employees', 1)
            ->assertJsonMissingPath('data.0.data')
            ->assertJsonStructure(['data' => [['slot', 'taken_at', 'row_counts', 'total_rows', 'size_kb', 'taken_by']]]);

        $res = $this->get('/api/backups/21/download')->assertOk();
        $this->assertStringContainsString('hdrc-backup-2026-10-21.json', $res->headers->get('content-disposition'));
        $json = json_decode($res->streamedContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(21, $json['slot']);
        $this->assertSame('Nguyễn Văn A', $json['data']['employees'][0]['full_name']);
        $this->assertSame(1, $json['row_counts']['candidates']);
        $this->assertTrue(AuditLog::where('action', 'backups.download')->exists());

        $this->getJson('/api/backups/5/download')->assertNotFound();
    }

    /** RLS cũ: bảng backups chỉ is_hr(); trigger has_perm('backups', …). */
    public function test_permission_matrix(): void
    {
        app(Backups::class)->make();
        $slot = Backup::sole()->slot;

        $mgr = $this->userWithPerms(['backups.view', 'backups.create'], 'manager');
        $this->actingAs($mgr)->getJson('/api/backups')->assertForbidden();
        $this->postJson('/api/backups')->assertForbidden();
        $this->get("/api/backups/{$slot}/download")->assertForbidden();

        $hrView = $this->userWithPerms(['backups.view'], 'hr');
        $this->actingAs($hrView)->getJson('/api/backups')->assertOk();
        $this->postJson('/api/backups')->assertForbidden();

        $hrNo = $this->userWithPerms(['settings.view'], 'hr');
        $this->actingAs($hrNo)->getJson('/api/backups')->assertForbidden();
        $this->get("/api/backups/{$slot}/download")->assertForbidden();

        $this->actingAs(User::factory()->create())->getJson('/api/backups')->assertForbidden();
    }

    public function test_artisan_command_and_l5_daily_schedule(): void
    {
        $this->artisan('hr:backup')->assertSuccessful();
        $this->assertSame(1, Backup::count());

        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', 'hr:backup'));
        $this->assertNotNull($event, 'chưa lên lịch hr:backup');
        $this->assertSame('10 2 * * *', $event->expression);
        $this->assertSame('Asia/Ho_Chi_Minh', $event->timezone);
    }
}

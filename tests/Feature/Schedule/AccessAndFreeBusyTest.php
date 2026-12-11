<?php

namespace Tests\Feature\Schedule;

use App\Models\Appointment;
use App\Models\Employee;
use App\Models\User;
use App\Services\Google\GoogleApi;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Quyền tạo / sửa theo loại lịch, phạm vi xem, lọc "Của tôi", giờ bận (Google freeBusy + lịch trong hệ thống). */
class AccessAndFreeBusyTest extends ScheduleTestCase
{
    public function test_create_permission_depends_on_kind(): void
    {
        $c = $this->candidate();
        $mailOnly = $this->userWithPerms(['mail.create']);
        $this->actingAs($mailOnly)->postJson('/api/appointments', $this->payload(['candidate_id' => $c->id]))
            ->assertForbidden()->assertJsonPath('message', 'Đặt lịch phỏng vấn cần quyền sửa ứng viên.');
        $this->postJson('/api/appointments', $this->payload(['kind' => 'meeting', 'title' => 'Họp']))->assertCreated();

        $candOnly = $this->userWithPerms(['candidates.view', 'candidates.edit']);
        $this->actingAs($candOnly)->postJson('/api/appointments', $this->payload(['kind' => 'onboarding', 'title' => 'Hội nhập']))
            ->assertForbidden();
        $this->postJson('/api/appointments', $this->payload(['candidate_id' => $c->id]))->assertCreated();

        $staff = User::factory()->role('staff')->create();
        $this->actingAs($staff)->postJson('/api/appointments', $this->payload(['kind' => 'meeting', 'title' => 'x']))->assertForbidden();
        $this->postJson('/api/appointments/free-busy', ['emails' => ['a@helidirect.com'], 'date' => '2026-10-22'])->assertForbidden();
        $this->postJson('/api/appointments')->assertForbidden(); // kiểm quyền trước khi validate
        $this->assertSame(2, Appointment::count());
    }

    public function test_view_scope_organizer_guest_candidate_viewer_and_hr(): void
    {
        $org = $this->userWithPerms(['mail.create']);
        $guestEmp = Employee::create(['full_name' => 'Lê Văn Khách', 'email' => 'Khach.Le@helidirect.com']);
        $guest = $this->userWithPerms(['mail.view']);
        $guest->forceFill(['employee_id' => $guestEmp->id])->save(); // khách qua email hồ sơ nhân sự đã gắn
        $stranger = $this->userWithPerms(['mail.create', 'mail.view']);
        $candViewer = $this->userWithPerms(['candidates.view']);
        $hr = $this->hr();
        $c = $this->candidate();

        $meeting = $this->make($org, ['attendees' => [['email' => 'khach.le@helidirect.com', 'role' => 'guest']]]);
        $interview = $this->make($hr, ['kind' => 'interview', 'title' => 'PV', 'candidate_id' => $c->id]);
        $private = $this->make($hr, ['title' => 'Họp riêng HR']);

        $ids = fn (User $u) => collect($this->actingAs($u)->getJson('/api/appointments')->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $this->assertSame([$meeting->id], $ids($org));
        $this->assertSame([$meeting->id], $ids($guest));
        $this->assertSame([], $ids($stranger));
        $this->assertSame([$interview->id], $ids($candViewer));
        $this->assertCount(3, $ids($hr));

        $this->actingAs($stranger)->getJson("/api/appointments/{$meeting->id}")->assertForbidden();
        $this->get("/api/appointments/{$meeting->id}/ics")->assertForbidden();
        $this->actingAs($guest)->getJson("/api/appointments/{$meeting->id}")->assertOk()->assertJsonPath('data.can_manage', false);
        // khách xem được nhưng không sửa / huỷ được
        $this->postJson("/api/appointments/{$meeting->id}/cancel")->assertForbidden();
        $this->actingAs($candViewer)->getJson("/api/appointments/{$private->id}")->assertForbidden();

        // "Của tôi" của HR: chỉ lịch mình tổ chức / là khách
        $mine = collect($this->actingAs($hr)->getJson('/api/appointments?mine=1')->json('data'))->pluck('id')->sort()->values()->all();
        $this->assertEqualsCanonicalizing([$interview->id, $private->id], $mine);
        $this->assertCount(1, $this->getJson('/api/appointments?kind=interview')->json('data'));
        $this->assertCount(1, $this->getJson("/api/appointments?candidate_id={$c->id}")->json('data'));
        $this->assertCount(3, $this->getJson('/api/appointments?from=2026-10-22T00:00&to=2026-10-23T00:00')->json('data'));
        $this->assertCount(0, $this->getJson('/api/appointments?from=2026-10-23T00:00')->json('data'));
    }

    public function test_underscore_in_email_is_not_a_wildcard(): void
    {
        $hr = $this->hr();
        $a = $this->make($hr, ['attendees' => [['email' => 'annxnguyen@helidirect.com']]]);
        $tricky = $this->userWithPerms(['mail.view']);
        $tricky->forceFill(['email' => 'ann_nguyen@helidirect.com'])->save();
        $this->actingAs($tricky)->getJson("/api/appointments/{$a->id}")->assertForbidden();
    }

    public function test_manage_rules_organizer_or_hr(): void
    {
        $org = $this->userWithPerms(['mail.create']);
        $other = $this->userWithPerms(['mail.create', 'mail.view']);
        $a = $this->make($org, ['attendees' => [['email' => $other->email]]]);
        $p = $this->payload(['kind' => 'meeting', 'title' => 'Đổi tên']);

        $this->actingAs($other)->patchJson("/api/appointments/{$a->id}", $p)->assertForbidden(); // khách, không phải người tổ chức
        $this->actingAs($org)->patchJson("/api/appointments/{$a->id}", $p)->assertOk()->assertJsonPath('data.title', 'Đổi tên');
        $this->actingAs($this->hr())->patchJson("/api/appointments/{$a->id}", $p + ['location' => 'Phòng 2'])->assertOk()
            ->assertJsonPath('google', 'system_only'); // chưa có sự kiện Google → chỉ lưu hệ thống, không cảnh báo
        // người tổ chức không có quyền phỏng vấn thì không đổi lịch sang phỏng vấn được
        $c = $this->candidate();
        $this->actingAs($org)->patchJson("/api/appointments/{$a->id}", $this->payload(['candidate_id' => $c->id]))->assertForbidden();
    }

    public function test_free_busy_merges_google_and_system_busy(): void
    {
        $hr = $this->hr();
        $this->connect($hr, ['calendar', 'freebusy']);
        $this->make($hr, ['title' => 'Lịch nội bộ', 'starts_at' => '2026-10-22 06:00:00', 'ends_at' => '2026-10-22 08:00:00',
            'attendees' => [['email' => 'one@helidirect.com']]]);
        $this->make($hr, ['title' => 'Đã huỷ', 'status' => 'cancelled', 'starts_at' => '2026-10-22 13:00:00', 'ends_at' => '2026-10-22 14:00:00',
            'attendees' => [['email' => 'one@helidirect.com']]]);
        Http::fake([GoogleApi::CAL.'/freeBusy' => Http::response(['calendars' => [
            'one@helidirect.com' => ['busy' => [['start' => '2026-10-22T03:00:00Z', 'end' => '2026-10-22T04:30:00Z']]],
            'outside@gmail.com' => ['errors' => [['domain' => 'global', 'reason' => 'notFound']], 'busy' => []],
        ]])]);

        $r = $this->actingAs($hr)->postJson('/api/appointments/free-busy', [
            'emails' => ['One@helidirect.com', 'outside@gmail.com'], 'date' => '2026-10-22',
        ])->assertOk()->assertJsonPath('source', 'google')->assertJsonPath('from', '2026-10-22T07:00:00+07:00')
            ->assertJsonPath('to', '2026-10-22T19:00:00+07:00');
        $one = $r->json('people.0');
        $this->assertSame('one@helidirect.com', $one['email']);
        $this->assertSame([
            ['start' => '2026-10-22T07:00:00+07:00', 'end' => '2026-10-22T08:00:00+07:00', 'source' => 'system'], // cắt theo khung 7:00
            ['start' => '2026-10-22T10:00:00+07:00', 'end' => '2026-10-22T11:30:00+07:00', 'source' => 'google'],
        ], array_map(fn ($b) => array_intersect_key($b, array_flip(['start', 'end', 'source'])), $one['busy']));
        $this->assertStringContainsString('ngoài công ty', $r->json('people.1.error'));
        Http::assertSent(fn (Request $q) => $q->data()['timeMin'] === '2026-10-22T07:00:00+07:00'
            && $q->data()['timeZone'] === 'Asia/Ho_Chi_Minh' && $q->data()['items'] === [['id' => 'one@helidirect.com'], ['id' => 'outside@gmail.com']]);
    }

    public function test_free_busy_without_permission_uses_system_only(): void
    {
        $hr = $this->hr();
        $this->connect($hr, ['calendar']); // chưa cấp quyền freebusy
        $this->make($hr, ['starts_at' => '2026-10-22 09:00:00', 'ends_at' => '2026-10-22 09:30:00']);
        $r = $this->actingAs($hr)->postJson('/api/appointments/free-busy', ['emails' => [$hr->email], 'date' => '2026-10-22'])
            ->assertOk()->assertJsonPath('source', 'system')->assertJsonPath('google.freebusy', false);
        $this->assertSame('Họp thử', $r->json('people.0.busy.0.title')); // người tổ chức cũng bận
        Http::assertNothingSent();
        $this->postJson('/api/appointments/free-busy', ['emails' => ['sai'], 'date' => '22/10/2026'])->assertStatus(422)
            ->assertJsonValidationErrors(['emails.0', 'date']);
    }
}

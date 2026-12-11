<?php

namespace Tests\Feature\Schedule;

use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\CandidateEvent;
use App\Services\Google\GoogleApi;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/** Đặt lịch, đồng bộ Google Calendar, đổi giờ, huỷ, kết quả, trùng giờ, .ics, lịch sử ứng viên, validate. */
class AppointmentsTest extends ScheduleTestCase
{
    public function test_create_without_google_saves_in_system_with_calendar_link_and_ics(): void
    {
        $hr = $this->hr();
        $c = $this->candidate();
        $res = $this->actingAs($hr)->postJson('/api/appointments', $this->payload(['candidate_id' => $c->id]))
            ->assertCreated()
            ->assertJsonPath('google', 'not_connected')
            ->assertJsonPath('warning', null)
            ->assertJsonPath('data.calendar_synced', false)
            ->assertJsonPath('data.title', 'Phỏng vấn Trần Thị B – Kế toán tổng hợp')
            ->assertJsonPath('data.starts_at', '2026-10-22T09:00:00+07:00')
            ->assertJsonPath('data.when', '09:00 – 10:00, Thứ Năm 22/10/2026')
            ->assertJsonPath('data.job.title', 'Kế toán tổng hợp')
            // ứng viên tự được thêm làm khách, email chuẩn hoá chữ thường
            ->assertJsonPath('data.attendees.0', ['email' => 'tran.b@gmail.com', 'name' => 'Trần Thị B', 'role' => 'candidate'])
            ->assertJsonPath('data.attendees.1.email', 'interviewer.one@helidirect.com');
        Http::assertNothingSent();

        $url = $res->json('data.gcal_template_url');
        $this->assertStringStartsWith('https://calendar.google.com/calendar/render?action=TEMPLATE', $url);
        $this->assertStringContainsString('dates=20261022T020000Z%2F20261022T030000Z', $url);
        $this->assertStringContainsString('ctz=Asia%2FHo_Chi_Minh', $url);
        $this->assertStringContainsString('tran.b%40gmail.com', $url);

        $a = Appointment::sole();
        $this->assertSame('2026-10-22 09:00:00', $a->getRawOriginal('starts_at'));
        $ics = $this->get("/api/appointments/{$a->id}/ics")->assertOk()
            ->assertHeader('Content-Type', 'text/calendar; charset=UTF-8')->getContent();
        $this->assertStringContainsString("BEGIN:VEVENT\r\n", $ics);
        $this->assertStringContainsString("DTSTART:20261022T020000Z\r\n", $ics);
        $this->assertStringContainsString("METHOD:PUBLISH\r\n", $ics);
        $this->assertStringContainsString('ATTENDEE;CN="Trần Thị B";ROLE=REQ-PARTICIPANT:mailto:tran.b@gmail.com', $ics);
        $this->assertStringContainsString('TRIGGER:-PT30M', $ics);

        $ev = CandidateEvent::where('candidate_id', $c->id)->where('type', 'appointment')->sole();
        $this->assertStringContainsString('Đặt lịch: "Phỏng vấn Trần Thị B – Kế toán tổng hợp" · 09:00 – 10:00, Thứ Năm 22/10/2026', $ev->body);
        $this->assertStringContainsString('Người phỏng vấn: Người PV Một', $ev->body);
        $this->assertTrue(AuditLog::where('action', 'appointments.create')->exists());
        // drawer ứng viên hiển thị được sự kiện mới
        $this->getJson("/api/candidates/{$c->id}")->assertOk()->assertJsonFragment(['type' => 'appointment']);
    }

    public function test_create_with_google_creates_event_with_meet_timezone_attendees_and_reminder(): void
    {
        $hr = $this->hr();
        $this->connect($hr, ['calendar']);
        $c = $this->candidate();
        Http::fake([self::EVENTS => Http::response(self::event(['hangoutLink' => 'https://meet.google.com/abc-defg-hij']))]);

        $this->actingAs($hr)->postJson('/api/appointments', $this->payload(['candidate_id' => $c->id, 'online' => true]))
            ->assertCreated()
            ->assertJsonPath('google', 'synced')
            ->assertJsonPath('data.calendar_synced', true)
            ->assertJsonPath('data.meet_url', 'https://meet.google.com/abc-defg-hij')
            ->assertJsonPath('data.google_html_link', 'https://www.google.com/calendar/event?eid=ev1')
            ->assertJsonPath('data.attendees.1.response_status', 'accepted');

        Http::assertSent(function (Request $r) {
            $b = $r->data();

            return $r->method() === 'POST'
                && str_contains($r->url(), 'sendUpdates=all') && str_contains($r->url(), 'conferenceDataVersion=1')
                && $r->hasHeader('Authorization', 'Bearer at-1')
                && $b['start'] === ['dateTime' => '2026-10-22T09:00:00+07:00', 'timeZone' => 'Asia/Ho_Chi_Minh']
                && $b['end']['dateTime'] === '2026-10-22T10:00:00+07:00'
                && array_column($b['attendees'], 'email') === ['tran.b@gmail.com', 'interviewer.one@helidirect.com']
                && $b['conferenceData']['createRequest']['conferenceSolutionKey']['type'] === 'hangoutsMeet'
                && $b['reminders'] === ['useDefault' => false, 'overrides' => [['method' => 'popup', 'minutes' => 30]]]
                && $b['location'] === 'Phòng họp tầng 3';
        });
        $a = Appointment::sole();
        $this->assertSame('ev1', $a->google_event_id);
        $this->assertSame('ev1@google.com', $a->google_ical_uid);
        // .ics dùng đúng UID của sự kiện Google để lịch người nhận không bị trùng
        $this->assertStringContainsString('UID:ev1@google.com', $this->get("/api/appointments/{$a->id}/ics")->getContent());
    }

    public function test_guests_not_notified_when_send_updates_off(): void
    {
        $hr = $this->hr();
        $this->connect($hr, ['calendar']);
        Http::fake([self::EVENTS => Http::response(self::event())]);
        $this->actingAs($hr)->postJson('/api/appointments', $this->payload([
            'kind' => 'meeting', 'title' => 'Họp phòng', 'send_updates' => false,
        ]))->assertCreated()->assertJsonPath('data.send_updates', false);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'sendUpdates=none') && str_contains($r->url(), 'conferenceDataVersion=0')
            && ! isset($r->data()['conferenceData']));
    }

    public function test_google_error_still_saves_and_retry_syncs(): void
    {
        $hr = $this->hr();
        $this->connect($hr, ['calendar']);
        Http::fake([self::EVENTS => Http::sequence()
            ->push(['error' => ['message' => 'Backend Error']], 503)
            ->push(self::event())]);

        $res = $this->actingAs($hr)->postJson('/api/appointments', $this->payload(['kind' => 'meeting', 'title' => 'Họp tuần']))
            ->assertCreated()
            ->assertJsonPath('google', 'failed')
            ->assertJsonPath('data.calendar_synced', false);
        $this->assertStringContainsString('chưa đồng bộ được Google Calendar', $res->json('warning'));
        $this->assertStringContainsString('Backend Error', $res->json('data.sync_error'));
        $a = Appointment::sole();

        $this->postJson("/api/appointments/{$a->id}/sync")->assertOk()
            ->assertJsonPath('google', 'synced')
            ->assertJsonPath('data.calendar_synced', true)
            ->assertJsonPath('data.sync_error', null);
        $this->assertSame('ev1', $a->fresh()->google_event_id);
        Http::assertSentCount(2);
    }

    public function test_reschedule_patches_google_event_and_writes_history(): void
    {
        $hr = $this->hr();
        $this->connect($hr, ['calendar']);
        $c = $this->candidate();
        Http::fake([self::EVENTS => Http::response(self::event())]);
        $id = $this->actingAs($hr)->postJson('/api/appointments', $this->payload(['candidate_id' => $c->id]))->json('data.id');

        $this->patchJson("/api/appointments/{$id}", $this->payload([
            'candidate_id' => $c->id, 'starts_at' => '2026-10-23T14:00', 'ends_at' => '2026-10-23T14:45',
        ]))->assertOk()->assertJsonPath('moved', true)->assertJsonPath('google', 'synced')
            ->assertJsonPath('data.when', '14:00 – 14:45, Thứ Sáu 23/10/2026');

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && str_contains($r->url(), '/calendars/primary/events/ev1?') && str_contains($r->url(), 'sendUpdates=all')
            && $r->data()['start']['dateTime'] === '2026-10-23T14:00:00+07:00');
        $a = Appointment::find($id);
        $this->assertSame(1, $a->sequence);
        // trạng thái phản hồi cũ được giữ khi sửa
        $this->assertSame('accepted', collect($a->attendees)->firstWhere('email', 'interviewer.one@helidirect.com')['response_status']);
        $this->assertTrue(CandidateEvent::where('candidate_id', $c->id)->where('body', 'like', 'Đổi giờ: 09:00 – 10:00, Thứ Năm 22/10/2026 → 14:00 – 14:45, Thứ Sáu 23/10/2026%')->exists());
    }

    public function test_cancel_deletes_google_event_with_reason(): void
    {
        $hr = $this->hr();
        $this->connect($hr, ['calendar']);
        $c = $this->candidate();
        Http::fake([self::EVENTS => Http::response(self::event())]);
        $id = $this->actingAs($hr)->postJson('/api/appointments', $this->payload(['candidate_id' => $c->id]))->json('data.id');
        Http::fake([GoogleApi::CAL.'/calendars/primary/events/ev1*' => Http::response(null, 204)]);

        $this->postJson("/api/appointments/{$id}/cancel", ['reason' => 'Ứng viên xin dời', 'send_updates' => true])->assertOk()
            ->assertJsonPath('data.status', 'cancelled')->assertJsonPath('google', 'synced')->assertJsonPath('data.google_event', false);
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), 'events/ev1?sendUpdates=all'));
        $this->assertTrue(CandidateEvent::where('candidate_id', $c->id)->where('body', 'like', 'Huỷ lịch:%Lý do: Ứng viên xin dời')->exists());
        $this->postJson("/api/appointments/{$id}/cancel")->assertStatus(422);
        $this->patchJson("/api/appointments/{$id}", $this->payload(['candidate_id' => $c->id]))->assertStatus(422);
        $this->assertTrue(AuditLog::where('action', 'appointments.cancel')->exists());
    }

    public function test_only_organizer_updates_their_google_event(): void
    {
        $mgr = $this->userWithPerms(['candidates.view', 'candidates.edit', 'mail.create']);
        $this->connect($mgr, ['calendar']);
        $c = $this->candidate();
        Http::fake([self::EVENTS => Http::response(self::event())]);
        $id = $this->actingAs($mgr)->postJson('/api/appointments', $this->payload(['candidate_id' => $c->id]))
            ->assertCreated()->json('data.id');
        Http::assertSentCount(1);

        $hr = $this->hr();
        $this->connect($hr, ['calendar']); // HR có Google riêng nhưng không được sửa lịch Google của người khác
        $res = $this->actingAs($hr)->patchJson("/api/appointments/{$id}", $this->payload([
            'candidate_id' => $c->id, 'starts_at' => '2026-10-22T15:00', 'ends_at' => '2026-10-22T16:00',
        ]))->assertOk()->assertJsonPath('google', 'not_organizer')->assertJsonPath('data.calendar_synced', false);
        $this->assertStringContainsString('Thử đồng bộ lại', $res->json('warning'));
        Http::assertSentCount(1); // không có request Google nào từ HR
        $this->postJson("/api/appointments/{$id}/sync")->assertForbidden();

        // người tổ chức bấm "Thử đồng bộ lại" → cập nhật giờ mới lên Google
        $this->actingAs($mgr)->postJson("/api/appointments/{$id}/sync")->assertOk()->assertJsonPath('data.calendar_synced', true);
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data()['start']['dateTime'] === '2026-10-22T15:00:00+07:00');
    }

    public function test_overlap_with_same_interviewer_or_candidate_is_warned_not_blocked(): void
    {
        $hr = $this->hr();
        $c = $this->candidate();
        $this->actingAs($hr)->postJson('/api/appointments', $this->payload(['candidate_id' => $c->id]))->assertCreated()
            ->assertJsonPath('conflicts', []);

        $res = $this->postJson('/api/appointments', $this->payload([
            'kind' => 'meeting', 'title' => 'Họp khác', 'starts_at' => '2026-10-22T09:30', 'ends_at' => '2026-10-22T10:30',
            'attendees' => [['email' => 'interviewer.one@helidirect.com']],
        ]))->assertCreated();
        $this->assertCount(1, $res->json('conflicts'));
        $this->assertSame(['interviewer.one@helidirect.com', 'hr.ann@helidirect.com'], $res->json('conflicts.0.who'));

        // liền kề (10:00–11:00) không tính là trùng; khác người cũng không
        $this->postJson('/api/appointments', $this->payload([
            'kind' => 'meeting', 'title' => 'Liền kề', 'starts_at' => '2026-10-22T10:30', 'ends_at' => '2026-10-22T11:00',
            'attendees' => [['email' => 'someone@helidirect.com']],
        ]))->assertCreated();
        $other = $this->userWithPerms(['mail.create']);
        $this->actingAs($other)->postJson('/api/appointments', $this->payload([
            'kind' => 'meeting', 'title' => 'Người khác', 'attendees' => [['email' => 'x@helidirect.com']],
        ]))->assertCreated()->assertJsonPath('conflicts', []);

        // cùng ứng viên, người phỏng vấn khác → vẫn cảnh báo
        $this->actingAs($hr)->postJson('/api/appointments', $this->payload([
            'candidate_id' => $c->id, 'starts_at' => '2026-10-22T09:15', 'ends_at' => '2026-10-22T09:45',
            'attendees' => [['email' => 'two@helidirect.com', 'role' => 'interviewer']],
        ]))->assertCreated()->assertJsonCount(2, 'conflicts'); // lịch đầu (cùng ứng viên) + "Họp khác" (cùng người tổ chức)
        $this->assertSame(5, Appointment::count());
    }

    public function test_complete_records_result_only_after_start(): void
    {
        $hr = $this->hr();
        $c = $this->candidate();
        $id = $this->actingAs($hr)->postJson('/api/appointments', $this->payload(['candidate_id' => $c->id]))->json('data.id');
        $this->postJson("/api/appointments/{$id}/complete", ['status' => 'done'])->assertStatus(422);

        $this->travelTo(Carbon::parse('2026-10-22 10:05', 'Asia/Ho_Chi_Minh'));
        $this->postJson("/api/appointments/{$id}/complete", ['status' => 'maybe'])->assertStatus(422)->assertJsonValidationErrors(['status']);
        $this->postJson("/api/appointments/{$id}/complete", ['status' => 'no_show', 'result_note' => 'Không liên lạc được'])->assertOk()
            ->assertJsonPath('data.status', 'no_show')->assertJsonPath('data.status_label', 'Không đến');
        $ev = CandidateEvent::where('candidate_id', $c->id)->where('body', 'like', 'Kết quả phỏng vấn%')->sole();
        $this->assertStringContainsString("Không đến\nKhông liên lạc được", $ev->body);
    }

    public function test_validation_messages(): void
    {
        $hr = $this->hr();
        $c = $this->candidate();
        $this->actingAs($hr);
        $this->postJson('/api/appointments', $this->payload(['candidate_id' => $c->id, 'ends_at' => '2026-10-22T08:00']))
            ->assertStatus(422)->assertJsonPath('errors.ends_at.0', 'Giờ kết thúc phải sau giờ bắt đầu.');
        $this->postJson('/api/appointments', $this->payload(['candidate_id' => $c->id, 'ends_at' => '2026-10-23T09:00']))
            ->assertStatus(422)->assertJsonPath('errors.ends_at.0', 'Một lịch hẹn dài tối đa 12 giờ.');
        $this->postJson('/api/appointments', $this->payload())
            ->assertStatus(422)->assertJsonPath('errors.candidate_id.0', 'Lịch phỏng vấn cần chọn ứng viên.');
        $this->postJson('/api/appointments', $this->payload(['kind' => 'meeting']))
            ->assertStatus(422)->assertJsonPath('errors.title.0', 'Cần nhập tiêu đề.');
        $this->postJson('/api/appointments', $this->payload(['candidate_id' => $c->id, 'attendees' => [['email' => 'sai@']]]))
            ->assertStatus(422)->assertJsonPath('errors', fn ($e) => str_contains($e['attendees.0.email'][0], 'Email khách mời chưa hợp lệ: sai@'));
        $many = array_map(fn ($i) => ['email' => "g{$i}@helidirect.com"], range(1, 51));
        $this->postJson('/api/appointments', $this->payload(['candidate_id' => $c->id, 'attendees' => $many]))
            ->assertStatus(422)->assertJsonPath('errors.attendees.0', 'Tối đa 50 khách mời.');
        $this->postJson('/api/appointments', $this->payload(['kind' => 'party', 'title' => 'x']))->assertStatus(422)->assertJsonValidationErrors(['kind']);
        // dòng trống và email trùng bị bỏ
        $this->postJson('/api/appointments', $this->payload(['candidate_id' => $c->id, 'attendees' => [
            ['email' => 'A@helidirect.com'], ['email' => 'a@helidirect.com '], ['email' => '', 'name' => ''],
        ]]))->assertCreated()->assertJsonCount(2, 'data.attendees');
        $this->assertSame(1, Appointment::count());
    }

    public function test_refresh_reads_guest_responses_for_organizer(): void
    {
        $hr = $this->hr();
        $this->connect($hr, ['calendar']);
        $c = $this->candidate();
        Http::fake([self::EVENTS => fn (Request $r) => Http::response($r->method() === 'GET'
            ? self::event(['attendees' => [['email' => 'tran.b@gmail.com', 'responseStatus' => 'declined']]]) : self::event())]);
        $id = $this->actingAs($hr)->postJson('/api/appointments', $this->payload(['candidate_id' => $c->id]))->json('data.id');
        $this->getJson("/api/appointments/{$id}?refresh=1")->assertOk()->assertJsonPath('data.attendees.0.response_status', 'needsAction');
        Http::assertSentCount(1); // vừa lấy lúc tạo — chưa gọi lại
        $this->travel(5)->minutes();
        $this->getJson("/api/appointments/{$id}?refresh=1")->assertOk()->assertJsonPath('data.attendees.0.response_status', 'declined');
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_ends_with($r->url(), '/events/ev1'));
    }
}

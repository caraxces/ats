<?php

namespace Tests\Feature\Schedule;

use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\CandidateEvent;
use App\Models\EmailLog;
use App\Models\EmailTemplate;
use App\Services\Google\GoogleApi;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/** Thư mời / báo đổi giờ / báo huỷ của lịch hẹn: điền biến, gửi qua Gmail API (kèm .ics), SMTP, Gmail soạn sẵn. */
class AppointmentMailTest extends ScheduleTestCase
{
    private function interview(array $payload = []): Appointment
    {
        $c = $this->candidate();
        $id = $this->postJson('/api/appointments', $this->payload(['candidate_id' => $c->id] + $payload))->assertCreated()->json('data.id');

        return Appointment::find($id);
    }

    /** Giải mã thư MIME Gmail API đã gửi. */
    private static function raw(Request $r): string
    {
        return base64_decode(strtr($r->data()['raw'], '-_', '+/'));
    }

    public function test_draft_fills_appointment_variables(): void
    {
        $this->actingAs($this->hr());
        $a = $this->interview();
        $r = $this->postJson("/api/appointments/{$a->id}/mail/draft")->assertOk()
            ->assertJsonPath('template_key', 'interview_invite')
            ->assertJsonPath('to', 'tran.b@gmail.com')
            ->assertJsonPath('subject', 'Thư mời phỏng vấn vị trí Kế toán tổng hợp - HeliDirect')
            ->assertJsonPath('missing', [])
            ->assertJsonPath('channels.preferred', 'smtp'); // HR chưa kết nối Gmail, SMTP (môi trường test) sẵn sàng
        $this->assertStringContainsString('lúc 09:00 – 10:00, Thứ Năm 22/10/2026.', $r->json('body'));

        // mẫu có sẵn cho đổi giờ / huỷ (bảng mẫu chưa có), đủ biến mới
        $r = $this->postJson("/api/appointments/{$a->id}/mail/draft", ['purpose' => 'reschedule'])->assertOk()
            ->assertJsonPath('template_key', 'appointment_reschedule')->assertJsonPath('missing', []);
        $this->assertStringContainsString('- Địa điểm: Phòng họp tầng 3', $r->json('body'));
        $this->assertContains('appointment_cancel', array_column($r->json('templates'), 'key'));
        $r = $this->postJson("/api/appointments/{$a->id}/mail/draft", ['template_key' => 'appointment_invite'])->assertOk();
        $this->assertSame('Phỏng vấn Trần Thị B – Kế toán tổng hợp - Thứ Năm 22/10/2026', $r->json('subject'));
        $this->assertSame([], $r->json('warnings'));
    }

    public function test_template_without_time_variables_is_flagged(): void
    {
        // mẫu thật của HR viết cứng ngày giờ — thư mời sẽ sai giờ nếu không sửa
        EmailTemplate::where('key', 'interview_invite')->update(['body' => "Dear Hoa,\nThời gian: lúc 14 giờ ngày thứ ba 20/10/2026"]);
        $this->actingAs($this->hr());
        $a = $this->interview();
        $r = $this->postJson("/api/appointments/{$a->id}/mail/draft")->assertOk()->assertJsonPath('template_key', 'interview_invite');
        $this->assertStringContainsString('không dùng biến ngày giờ hẹn', $r->json('warnings.0'));
        $this->assertContains('appointment_interview', array_column($r->json('templates'), 'key'));
        $r = $this->postJson("/api/appointments/{$a->id}/mail/draft", ['template_key' => 'appointment_interview'])->assertOk()
            ->assertJsonPath('warnings', []);
        $this->assertStringContainsString('- Thời gian: 09:00 – 10:00, Thứ Năm 22/10/2026', $r->json('body'));
        $this->assertStringContainsString('- Người phỏng vấn: Người PV Một', $r->json('body'));

        // bảng chưa có mẫu phỏng vấn → dùng mẫu có sẵn
        EmailTemplate::where('key', 'interview_invite')->delete();
        $this->postJson("/api/appointments/{$a->id}/mail/draft")->assertOk()->assertJsonPath('template_found', true)
            ->assertJsonPath('warnings', []);
    }

    public function test_send_via_gmail_api_with_ics_and_vietnamese_subject(): void
    {
        $hr = $this->hr();
        $this->connect($hr, ['gmail']);
        Http::fake([GoogleApi::GMAIL.'/users/me/messages/send' => Http::response(['id' => 'msg-1'])]);
        $this->actingAs($hr);
        $a = $this->interview(['online' => true]);
        $subject = 'Thư mời phỏng vấn — Kế toán tổng hợp';

        $this->postJson("/api/appointments/{$a->id}/mail/send", [
            'to' => 'tran.b@gmail.com', 'cc' => 'interviewer.one@helidirect.com', 'subject' => $subject,
            'body' => "Chào Trần Thị B,\nMời bạn phỏng vấn lúc 09:00 – 10:00, Thứ Năm 22/10/2026.", 'template_key' => 'interview_invite',
            'attach_ics' => true,
        ])->assertCreated()->assertJsonPath('channel', 'gmail_api')
            ->assertJsonPath('data.channel', 'gmail_api')->assertJsonPath('data.status', 'sent');

        Http::assertSent(function (Request $r) use ($subject, $hr) {
            $raw = self::raw($r);
            if (! preg_match('/boundary="([^"]+)"/', $raw, $m)) {
                return false;
            }
            $parts = explode('--'.$m[1], $raw);
            $ics = collect($parts)->first(fn ($p) => str_contains($p, 'Content-Type: text/calendar'));
            $icsBody = $ics ? base64_decode(trim(substr($ics, strpos($ics, "\r\n\r\n")))) : '';

            return str_contains($raw, 'Subject: =?UTF-8?B?'.base64_encode($subject).'?=')
                && str_contains($raw, 'From: '.$hr->email)
                && str_contains($raw, 'To: tran.b@gmail.com')
                && str_contains($raw, 'Cc: interviewer.one@helidirect.com')
                && str_contains($raw, 'method=PUBLISH')
                && str_contains($icsBody, 'BEGIN:VCALENDAR')
                && str_contains($icsBody, 'DTSTART:20261022T020000Z');
        });
        $log = EmailLog::sole();
        $this->assertSame($a->id, $log->appointment_id);
        $this->assertSame($a->candidate_id, $log->candidate_id);
        $this->assertTrue(CandidateEvent::where('candidate_id', $a->candidate_id)->where('body', 'like', 'Gửi thư mời tới tran.b@gmail.com (Gmail)%')->exists());
        $this->assertTrue(AuditLog::where('action', 'appointments.mail')->exists());
    }

    public function test_cancel_mail_attaches_cancel_ics(): void
    {
        $hr = $this->hr();
        $this->connect($hr, ['gmail']);
        Http::fake([GoogleApi::GMAIL.'/*' => Http::response(['id' => 'msg-2'])]);
        $this->actingAs($hr);
        $a = $this->interview();
        $this->postJson("/api/appointments/{$a->id}/cancel", ['reason' => 'Đổi kế hoạch'])->assertOk();
        $d = $this->postJson("/api/appointments/{$a->id}/mail/draft")->assertOk()->assertJsonPath('purpose', 'cancel');
        $this->assertStringContainsString('đã được huỷ (Đổi kế hoạch)', $d->json('body'));
        $this->postJson("/api/appointments/{$a->id}/mail/send", [
            'to' => $d->json('to'), 'subject' => $d->json('subject'), 'body' => $d->json('body'), 'purpose' => 'cancel',
        ])->assertCreated();
        Http::assertSent(fn (Request $r) => str_contains(self::raw($r), 'method=CANCEL'));
    }

    public function test_gmail_error_is_logged_as_failed(): void
    {
        $hr = $this->hr();
        $this->connect($hr, ['gmail']);
        Http::fake([GoogleApi::GMAIL.'/*' => Http::response(['error' => ['message' => 'Daily sending quota exceeded']], 429)]);
        $this->actingAs($hr);
        $a = $this->interview();
        $this->postJson("/api/appointments/{$a->id}/mail/send", ['to' => 'tran.b@gmail.com', 'subject' => 'Mời PV', 'body' => 'Nội dung thư mời đủ dài.'])
            ->assertStatus(502)->assertJsonPath('code', 'send_failed')->assertJsonPath('data.status', 'failed');
        $this->assertStringContainsString('quota', EmailLog::sole()->error);
        $this->assertFalse(CandidateEvent::where('body', 'like', 'Gửi thư%')->exists());
    }

    public function test_falls_back_to_smtp_for_hr_without_gmail(): void
    {
        Event::fake([MessageSent::class]);
        $this->actingAs($this->hr());
        $a = $this->interview();
        $this->postJson("/api/appointments/{$a->id}/mail/send", [
            'to' => 'tran.b@gmail.com', 'subject' => 'Thư mời phỏng vấn', 'body' => 'Nội dung thư mời đủ dài.',
        ])->assertCreated()->assertJsonPath('channel', 'smtp')->assertJsonPath('data.channel', 'smtp');
        Event::assertDispatched(MessageSent::class, function (MessageSent $e) {
            $att = $e->message->getAttachments();

            return $e->message->getTo()[0]->getAddress() === 'tran.b@gmail.com' && count($att) === 1
                && str_ends_with($att[0]->getFilename(), '.ics') && str_contains($att[0]->getBody(), 'BEGIN:VEVENT');
        });
        Http::assertNothingSent();
    }

    public function test_manager_without_gmail_uses_compose_and_cannot_use_smtp(): void
    {
        $mgr = $this->userWithPerms(['candidates.view', 'candidates.edit']);
        $this->actingAs($mgr);
        $a = $this->interview();
        $this->postJson("/api/appointments/{$a->id}/mail/draft")->assertOk()
            ->assertJsonPath('channels.preferred', 'compose')->assertJsonPath('channels.smtp', false);
        $mail = ['to' => 'tran.b@gmail.com', 'subject' => 'Thư mời phỏng vấn', 'body' => 'Nội dung thư mời đủ dài.'];
        $this->postJson("/api/appointments/{$a->id}/mail/send", $mail)->assertStatus(422)->assertJsonPath('code', 'no_channel');
        $this->postJson("/api/appointments/{$a->id}/mail/send", $mail + ['via' => 'smtp'])->assertForbidden();
        $this->postJson("/api/appointments/{$a->id}/mail/send", $mail + ['via' => 'gmail_api'])->assertStatus(422)
            ->assertJsonPath('code', 'gmail_not_connected');
        $this->postJson("/api/appointments/{$a->id}/mail/send", $mail + ['via' => 'compose'])->assertCreated()
            ->assertJsonPath('data.channel', 'gmail')->assertJsonPath('data.status', 'opened_in_gmail');
        $this->assertSame($a->id, EmailLog::sole()->appointment_id);
    }

    public function test_mail_validation(): void
    {
        $this->actingAs($this->hr());
        $a = $this->interview();
        $url = "/api/appointments/{$a->id}/mail/send";
        $this->postJson($url, ['to' => 'a@x.com, sai', 'subject' => 'S', 'body' => 'Nội dung đủ dài rồi.'])->assertStatus(422)
            ->assertJsonPath('errors.to.0', 'Người nhận có địa chỉ chưa hợp lệ: sai');
        $this->postJson($url, ['to' => 'a@x.com', 'subject' => "S\r\nBcc: x@evil.com", 'body' => 'ngan'])->assertStatus(422)
            ->assertJsonValidationErrors(['body']);
        $this->postJson($url, ['to' => 'a@x.com', 'subject' => '', 'body' => 'Nội dung đủ dài rồi.'])->assertStatus(422)
            ->assertJsonPath('errors.subject.0', 'Chưa có tiêu đề.');
        $this->assertSame(0, EmailLog::count());
    }
}

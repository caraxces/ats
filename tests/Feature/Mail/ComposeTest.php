<?php

namespace Tests\Feature\Mail;

use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\EmailLog;
use App\Models\EmailTemplate;
use App\Models\Employee;
use App\Models\JobOpening;
use App\Models\Offer;
use App\Models\ProbationReview;
use App\Models\User;
use App\Services\MailTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Soạn & gửi email — selftest nhóm G (G6–G11) + chuyển offer Nháp → Đã gửi + quyền máy chủ (app cũ chỉ chặn ở giao diện). */
class ComposeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        OfferTest::seedTemplates();
    }

    private function hr(): User
    {
        return User::firstWhere('email', 'ann.nguyen@helidirect.com')
            ?? User::factory()->role('hr')->create(['email' => 'ann.nguyen@helidirect.com', 'name' => 'Ann Nguyen']);
    }

    private function offer(array $a = []): Offer
    {
        return Offer::create($a + ['candidate_name' => 'Trần Thị B', 'candidate_email' => 'b@gmail.com', 'position_title' => 'Kế toán',
            'salary_gross' => 20000000, 'start_date' => '2026-11-04']);
    }

    private function mail(array $a = []): array
    {
        return $a + ['to' => 'b@gmail.com', 'subject' => 'Thư mời nhận việc - Kế toán',
            'body' => "Kính gửi Trần Thị B,\nCông ty trân trọng mời bạn nhận việc.", 'template_key' => 'offer_letter'];
    }

    public function test_draft_for_offer_uses_offer_letter_and_recipient(): void
    {
        $o = $this->offer(['probation_months' => null]);
        $r = $this->actingAs($this->hr())->postJson('/api/mail/draft', ['offer_id' => $o->id])->assertOk()
            ->assertJsonPath('template_key', 'offer_letter')
            ->assertJsonPath('to', 'b@gmail.com')
            ->assertJsonPath('subject', 'Thư mời nhận việc - Kế toán');
        $this->assertStringContainsString('Lương 20.000.000 VNĐ', $r->json('body'));
        $this->assertSame(['thời gian thử việc (mặc định 2 tháng)'], $r->json('defaulted'));
    }

    public function test_draft_for_candidate_uses_live_values_and_interview_invite(): void
    {
        $job = JobOpening::create(['title' => 'Data Analyst', 'department' => 'BI', 'location' => 'Hà Nội', 'hiring_manager' => 'Chị H']);
        $r = $this->actingAs($this->hr())->postJson('/api/mail/draft', ['candidate' => [
            'full_name' => 'Lê Văn E (chưa lưu)', 'email' => 'e@gmail.com', 'job_id' => $job->id, 'current_title' => 'Analyst',
        ]])->assertOk()
            ->assertJsonPath('template_key', 'interview_invite')
            ->assertJsonPath('to', 'e@gmail.com')
            ->assertJsonPath('subject', 'Thư mời phỏng vấn vị trí Data Analyst - HeliDirect');
        $this->assertSame("Chào Lê Văn E (chưa lưu),\nMời bạn phỏng vấn vị trí Data Analyst, phòng BI lúc ….\nann.nguyen", $r->json('body'));
        $this->assertSame(['thoi_gian_phong_van'], $r->json('missing'));

        // Đổi mẫu: dựng lại từ mẫu khác.
        $this->postJson('/api/mail/draft', ['template_key' => 'rejection', 'candidate' => ['full_name' => 'E']])
            ->assertOk()->assertJsonPath('body', 'Cảm ơn E đã ứng tuyển.')->assertJsonPath('subject', 'Kết quả ứng tuyển vị trí … - HeliDirect');
    }

    public function test_draft_for_employee(): void
    {
        $manager = Employee::create(['full_name' => 'Nguyễn Sếp', 'email' => 'sep@helidirect.com']);
        $e = Employee::create([
            'full_name' => 'Phạm F',
            'title' => 'Kế toán',
            'department' => 'Tài chính',
            'email' => 'f@helidirect.com',
            'status' => 'active',
            'start_date' => '2026-11-01',
            'location' => 'Hà Nội',
            'manager_id' => $manager->id,
        ]);

        ProbationReview::forceCreate([
            'employee_id' => $e->id,
            'review_date' => '2026-10-15',
            'result' => 'extend',
            'created_at' => now()->subDays(5),
        ]);
        ProbationReview::forceCreate([
            'employee_id' => $e->id,
            'review_date' => '2026-11-01',
            'result' => 'pass',
            'created_at' => now(),
        ]);

        EmailTemplate::create([
            'key' => 'employee_welcome',
            'name' => 'Chào mừng nhân sự',
            'subject' => 'Chào mừng {{ung_vien}} - {{vi_tri}}',
            'body' => 'Nhân sự: {{ung_vien}}, Vị trí: {{vi_tri}}, Bắt đầu: {{ngay_bat_dau}}, Quản lý: {{quan_ly}}, Địa điểm: {{noi_lam_viec}}, Kết quả thử việc: {{ket_qua_thu_viec}}',
        ]);

        $this->actingAs($this->hr())->postJson('/api/mail/draft', ['employee_id' => $e->id, 'template_key' => 'employee_welcome'])
            ->assertOk()
            ->assertJsonPath('to', 'f@helidirect.com')
            ->assertJsonPath('subject', 'Chào mừng Phạm F - Kế toán')
            ->assertJsonPath('body', 'Nhân sự: Phạm F, Vị trí: Kế toán, Bắt đầu: 01/11/2026, Quản lý: Nguyễn Sếp, Địa điểm: Hà Nội, Kết quả thử việc: Đạt — ký chính thức');
    }

    public function test_draft_for_employee_probation_review_mappings_and_ordering(): void
    {
        $hr = $this->hr();
        $e = Employee::create(['full_name' => 'Trần Nhân Sự', 'email' => 'ns@helidirect.com']);

        EmailTemplate::create([
            'key' => 'probation_result_notice',
            'name' => 'Thông báo thử việc',
            'subject' => 'Kết quả thử việc {{ung_vien}}',
            'body' => 'Kết quả: {{ket_qua_thu_viec}}',
        ]);

        // 1. Kết quả 'fail' -> 'Không đạt'
        ProbationReview::forceCreate([
            'employee_id' => $e->id,
            'review_date' => '2026-10-01',
            'result' => 'fail',
            'created_at' => '2026-10-01 08:00:00',
        ]);
        $this->actingAs($hr)->postJson('/api/mail/draft', ['employee_id' => $e->id, 'template_key' => 'probation_result_notice'])
            ->assertOk()
            ->assertJsonPath('body', 'Kết quả: Không đạt');

        // 2. review_date mới hơn ('2026-10-20' so với '2026-10-01') với 'extend' -> 'Gia hạn thử việc'
        ProbationReview::forceCreate([
            'employee_id' => $e->id,
            'review_date' => '2026-10-20',
            'result' => 'extend',
            'created_at' => '2026-10-10 08:00:00',
        ]);
        $this->actingAs($hr)->postJson('/api/mail/draft', ['employee_id' => $e->id, 'template_key' => 'probation_result_notice'])
            ->assertOk()
            ->assertJsonPath('body', 'Kết quả: Gia hạn thử việc');

        // 3. Cùng review_date ('2026-10-20'), nhưng created_at mới hơn ('2026-10-20 15:00:00') với 'pass' -> 'Đạt — ký chính thức'
        ProbationReview::forceCreate([
            'employee_id' => $e->id,
            'review_date' => '2026-10-20',
            'result' => 'pass',
            'created_at' => '2026-10-20 15:00:00',
        ]);
        $this->actingAs($hr)->postJson('/api/mail/draft', ['employee_id' => $e->id, 'template_key' => 'probation_result_notice'])
            ->assertOk()
            ->assertJsonPath('body', 'Kết quả: Đạt — ký chính thức');
    }

    public function test_draft_for_employee_edge_cases_empty_fields(): void
    {
        $e = Employee::create([
            'full_name' => 'Nguyễn Trống',
            'email' => 'trong@helidirect.com',
            'manager_id' => null,
            'start_date' => null,
            'location' => null,
            'title' => null,
        ]);

        EmailTemplate::create([
            'key' => 'employee_edge_test',
            'name' => 'Edge test',
            'subject' => 'Nhân sự {{ung_vien}}',
            'body' => 'Bắt đầu: {{ngay_bat_dau}}, Quản lý: {{quan_ly}}, Địa điểm: {{noi_lam_viec}}, Kết quả: {{ket_qua_thu_viec}}',
        ]);

        $res = $this->actingAs($this->hr())
            ->postJson('/api/mail/draft', ['employee_id' => $e->id, 'template_key' => 'employee_edge_test'])
            ->assertOk()
            ->assertJsonPath('to', 'trong@helidirect.com')
            ->assertJsonPath('subject', 'Nhân sự Nguyễn Trống')
            ->assertJsonPath('body', 'Bắt đầu: …, Quản lý: …, Địa điểm: …, Kết quả: …');

        $missing = $res->json('missing');
        $this->assertContains('ngay_bat_dau', $missing);
        $this->assertContains('quan_ly', $missing);
        $this->assertContains('noi_lam_viec', $missing);
        $this->assertContains('ket_qua_thu_viec', $missing);

        // Trường hợp nhân sự không có email
        $eNoEmail = Employee::create(['full_name' => 'Không Email', 'email' => null]);
        $this->actingAs($this->hr())
            ->postJson('/api/mail/draft', ['employee_id' => $eNoEmail->id])
            ->assertOk()
            ->assertJsonPath('to', '');
    }

    public function test_draft_for_employee_permission(): void
    {
        $e = Employee::create(['full_name' => 'Phạm F', 'email' => 'f@helidirect.com']);
        $userWithoutPerm = $this->userWithPerms(['mail.view', 'mail.create'], 'manager');

        $this->actingAs($userWithoutPerm)
            ->postJson('/api/mail/draft', ['employee_id' => $e->id])
            ->assertForbidden()
            ->assertJsonPath('message', 'Không có quyền xem thông tin nhân sự.');

        $userWithPerm = $this->userWithPerms(['mail.view', 'mail.create', 'employees.view'], 'manager');
        $this->actingAs($userWithPerm)
            ->postJson('/api/mail/draft', ['employee_id' => $e->id])
            ->assertOk();

        // HR có quyền mặc định
        $this->actingAs($this->hr())
            ->postJson('/api/mail/draft', ['employee_id' => $e->id])
            ->assertOk();
    }

    public function test_employee_vars_with_relation_loaded_and_missing_values(): void
    {
        $manager = Employee::create(['full_name' => 'Trần Quản Lý', 'email' => 'ql@helidirect.com']);
        $e = Employee::create([
            'full_name' => 'Vũ Nhân Viên',
            'manager_id' => $manager->id,
            'start_date' => null,
            'location' => null,
            'title' => null,
        ]);

        // Relation loaded:
        $e->load('manager');
        $this->assertTrue($e->relationLoaded('manager'));
        $vars = MailTemplates::employeeVars($e, 'hr@helidirect.com');
        $this->assertSame('Trần Quản Lý', $vars['quan_ly']);
        $this->assertSame('', $vars['vi_tri']);
        $this->assertSame('', $vars['ngay_bat_dau']);
        $this->assertSame('', $vars['noi_lam_viec']);
        $this->assertSame('', $vars['ket_qua_thu_viec']);

        // Without relation preloaded (query by manager_id):
        $eUnloaded = Employee::find($e->id);
        $this->assertFalse($eUnloaded->relationLoaded('manager'));
        $varsUnloaded = MailTemplates::employeeVars($eUnloaded, 'hr@helidirect.com');
        $this->assertSame('Trần Quản Lý', $varsUnloaded['quan_ly']);

        // Without manager:
        $e2 = Employee::create(['full_name' => 'Không Quản Lý']);
        $vars2 = MailTemplates::employeeVars($e2, null);
        $this->assertSame('', $vars2['quan_ly']);
        $this->assertSame('', $vars2['luong']);
        $this->assertSame('', $vars2['phu_cap']);

        // Same review_date, later created_at:
        ProbationReview::forceCreate([
            'employee_id' => $e2->id,
            'review_date' => '2026-11-01',
            'result' => 'fail',
            'created_at' => '2026-11-01 10:00:00',
        ]);
        ProbationReview::forceCreate([
            'employee_id' => $e2->id,
            'review_date' => '2026-11-01',
            'result' => 'extend',
            'created_at' => '2026-11-01 11:00:00',
        ]);
        $vars3 = MailTemplates::employeeVars($e2, null);
        $this->assertSame('Gia hạn thử việc', $vars3['ket_qua_thu_viec']);
    }

    /** Mẫu HR tự soạn để chỗ trống "[Tên Nhân Viên]" / "[Company Name]": chọn người nhận là điền luôn. */
    public function test_bracket_placeholders_are_filled_like_variables(): void
    {
        EmailTemplate::updateOrCreate(['key' => 'probation_result'], ['name' => 'Kết quả thử việc',
            'subject' => 'Kết quả thử việc - [Tên Nhân Viên]',
            'body' => "Thân gửi [Tên Nhân Viên],\nDear [ Employee  Name ],\nTại [Tên Công ty] / [Company Name] — vị trí [Position Name].\nQuản lý: [Quản lý trực tiếp]. Giữ nguyên: [Ngày ký] và [x]."]);
        $e = Employee::create(['full_name' => 'Phạm F', 'title' => 'Kế toán', 'email' => 'f@helidirect.com']);

        $d = $this->actingAs($this->hr())->postJson('/api/mail/draft', ['employee_id' => $e->id, 'template_key' => 'probation_result'])
            ->assertOk()->json();
        $this->assertSame('Kết quả thử việc - Phạm F', $d['subject']);
        $this->assertStringContainsString("Thân gửi Phạm F,\nDear Phạm F,", $d['body']);
        $this->assertStringContainsString('Tại '.MailTemplates::COMPANY.' / '.MailTemplates::COMPANY.' — vị trí Kế toán.', $d['body']);
        $this->assertStringContainsString('Quản lý: [Quản lý trực tiếp]. Giữ nguyên: [Ngày ký] và [x].', $d['body']); // chưa có dữ liệu / không nhận ra
        $this->assertContains('quan_ly', $d['missing']);

        // Tên IN HOA từ danh bạ → viết thường có hoa đầu chữ trong thư; tên gõ thường giữ nguyên.
        $this->assertSame('Hoàng Thị Hoa', MailTemplates::personName('HOÀNG THỊ HOA'));
        $this->assertSame('Lê Văn B', MailTemplates::personName('Lê Văn B'));
    }

    public function test_draft_from_offer_needs_hr(): void
    {
        $o = $this->offer();
        $mgr = $this->userWithPerms(['mail.view', 'mail.create', 'offers.view'], 'manager');
        $this->actingAs($mgr)->postJson('/api/mail/draft', ['offer_id' => $o->id])->assertForbidden();
        $this->postJson('/api/mail/draft', ['candidate' => ['full_name' => 'X']])->assertOk();
    }

    public function test_g6_gmail_log_round_trip_and_offer_becomes_sent(): void
    {
        $cand = Candidate::create(['full_name' => 'Trần Thị B']);
        $o = $this->offer(['candidate_id' => $cand->id]);
        $hr = $this->hr();
        $this->actingAs($hr)->postJson('/api/mail/gmail', $this->mail(['offer_id' => $o->id, 'cc' => '']))->assertCreated()
            ->assertJsonPath('data.channel', 'gmail')
            ->assertJsonPath('data.status', 'opened_in_gmail')
            ->assertJsonPath('data.candidate_id', $cand->id) // lấy từ offer như app cũ
            ->assertJsonPath('data.cc_email', null);
        $o->refresh();
        $this->assertSame('sent', $o->status);
        $this->assertNotNull($o->sent_at);

        $this->getJson("/api/email-log?offer_id={$o->id}")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.subject', 'Thư mời nhận việc - Kế toán')
            ->assertJsonPath('data.0.created_by', $hr->id);
        $id = EmailLog::sole()->id;
        $this->getJson("/api/email-log/{$id}")->assertOk()->assertJsonPath('data.body', "Kính gửi Trần Thị B,\nCông ty trân trọng mời bạn nhận việc.");
        $this->assertTrue(AuditLog::where('action', 'mail.gmail')->exists());
    }

    public function test_only_draft_offers_change_status(): void
    {
        $o = $this->offer(['status' => 'accepted']);
        $this->actingAs($this->hr())->postJson('/api/mail/gmail', $this->mail(['offer_id' => $o->id]))->assertCreated();
        $this->assertSame('accepted', $o->fresh()->status);
        $this->assertNull($o->fresh()->sent_at);
    }

    public function test_g7_g10_g11_validation(): void
    {
        $hr = $this->hr();
        $this->actingAs($hr);
        foreach (['khong-phai-email', 'a@b', 'a b@c.com', ''] as $bad) {
            $this->postJson('/api/mail/send', $this->mail(['to' => $bad]))->assertStatus(422)
                ->assertJsonPath('errors.to.0', 'Email người nhận chưa hợp lệ.');
            $this->postJson('/api/mail/gmail', $this->mail(['to' => $bad]))->assertStatus(422)->assertJsonValidationErrors(['to']);
        }
        $this->postJson('/api/mail/send', $this->mail(['subject' => '  ']))->assertStatus(422)->assertJsonPath('errors.subject.0', 'Chưa có tiêu đề.');
        $this->postJson('/api/mail/send', $this->mail(['body' => 'ngan']))->assertStatus(422)->assertJsonValidationErrors(['body']);
        $this->postJson('/api/mail/send', $this->mail(['cc' => 'ok@gmail.com, sai']))->assertStatus(422)->assertJsonValidationErrors(['cc']);
        // Gmail: nội dung ngắn vẫn được (người dùng còn sửa trong Gmail), như app cũ.
        $this->postJson('/api/mail/gmail', $this->mail(['body' => '']))->assertCreated();
        $this->assertSame(1, EmailLog::count());
        $this->assertSame(['gmail'], EmailLog::pluck('channel')->all());
    }

    public function test_g9_status_probe(): void
    {
        $this->actingAs($this->hr())->getJson('/api/mail/status')->assertOk()
            ->assertJsonPath('configured', true) // môi trường test: mailer "array", không phải production
            ->assertJsonPath('test_mode', true)
            ->assertJsonStructure(['configured', 'from', 'test_mode']);
        $this->actingAs(User::factory()->create())->getJson('/api/mail/status')->assertForbidden();
    }

    public function test_server_send_is_plain_text_logged_and_marks_offer(): void
    {
        Event::fake([MessageSent::class]);
        $o = $this->offer();
        $hr = $this->hr();
        $body = "Kính gửi <b>Trần Thị B</b>,\n<script>alert(1)</script> lương 20.000.000";
        $this->actingAs($hr)->postJson('/api/mail/send', $this->mail([
            'offer_id' => $o->id, 'cc' => 'boss@helidirect.com; hr2@helidirect.com', 'body' => $body,
            'subject' => "Tiêu đề\r\nBcc: hacker@evil.com",
        ]))->assertCreated()
            ->assertJsonPath('data.channel', 'smtp')
            ->assertJsonPath('data.status', 'sent')
            ->assertJsonPath('data.subject', 'Tiêu đề Bcc: hacker@evil.com');

        Event::assertDispatched(MessageSent::class, function (MessageSent $e) use ($body) {
            $m = $e->message;

            return $m->getTo()[0]->getAddress() === 'b@gmail.com'
                && count($m->getCc()) === 2
                && $m->getBcc() === []
                && $m->getReplyTo()[0]->getAddress() === 'ann.nguyen@helidirect.com'
                && $m->getHtmlBody() === null
                && $m->getTextBody() === $body
                && $m->getSubject() === 'Tiêu đề Bcc: hacker@evil.com';
        });
        $this->assertSame('sent', $o->fresh()->status);
        $this->assertTrue(AuditLog::where('action', 'mail.send')->exists());
    }

    public function test_server_send_failure_is_logged_and_offer_stays_draft(): void
    {
        Mail::shouldReceive('raw')->once()->andThrow(new \RuntimeException('Connection could not be established with host smtp.x'));
        $o = $this->offer();
        $this->actingAs($this->hr())->postJson('/api/mail/send', $this->mail(['offer_id' => $o->id]))
            ->assertStatus(502)
            ->assertJsonPath('code', 'send_failed')
            ->assertJsonPath('data.status', 'failed');
        $log = EmailLog::sole();
        $this->assertSame('smtp', $log->channel);
        $this->assertStringContainsString('Connection could not be established', $log->error);
        $this->assertSame('draft', $o->fresh()->status);
    }

    public function test_server_send_is_rate_limited(): void
    {
        Mail::fake();
        $this->actingAs($this->hr());
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/mail/send', $this->mail())->assertCreated();
        }
        $this->postJson('/api/mail/send', $this->mail())->assertStatus(429);
    }

    /** App cũ chỉ chặn mail.create ở giao diện; máy chủ giờ chặn: cần mail.create + là HR (RLS email_log: is_hr). */
    public function test_permissions_are_enforced_on_the_server(): void
    {
        Mail::fake();
        $mgr = $this->userWithPerms(['mail.view', 'mail.create'], 'manager');
        $this->actingAs($mgr)->postJson('/api/mail/gmail', $this->mail())->assertForbidden();
        $this->postJson('/api/mail/send', $this->mail())->assertForbidden();
        $this->getJson('/api/email-log')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('restricted', true);

        $hrViewOnly = $this->userWithPerms(['mail.view'], 'hr');
        $this->actingAs($hrViewOnly)->postJson('/api/mail/gmail', $this->mail())->assertForbidden();
        $this->postJson('/api/mail/send', $this->mail())->assertForbidden();

        $this->actingAs(User::factory()->create())->getJson('/api/email-log')->assertForbidden();
        Mail::assertNothingSent();
        $this->assertSame(0, EmailLog::count());
    }

    public function test_g8_guest_cannot_send(): void
    {
        $this->postJson('/api/mail/send', $this->mail())->assertUnauthorized();
        $this->postJson('/api/mail/gmail', $this->mail())->assertUnauthorized();
        $this->getJson('/api/mail/status')->assertUnauthorized();
    }

    public function test_email_log_is_latest_300_without_body(): void
    {
        for ($i = 0; $i < 305; $i++) {
            (new EmailLog)->forceFill(['to_email' => "x{$i}@gmail.com", 'subject' => "S{$i}", 'body' => 'B', 'channel' => 'gmail',
                'status' => 'opened_in_gmail', 'created_at' => now()->subMinutes(400 - $i)])->save();
        }
        $r = $this->actingAs($this->hr())->getJson('/api/email-log')->assertOk()->assertJsonCount(300, 'data');
        $this->assertSame('S304', $r->json('data.0.subject'));
        $this->assertArrayNotHasKey('body', $r->json('data.0'));
        $this->getJson('/api/email-log?channel=bo-cau')->assertStatus(422);
    }

    public function test_templates_crud(): void
    {
        $hr = $this->hr();
        $this->actingAs($hr);
        $id = $this->postJson('/api/email-templates', ['key' => ' Thử Việc KQ ', 'name' => 'Kết quả thử việc', 'subject' => "KQ {{ung_vien}}\n", 'body' => 'Chào {{ung_vien}}'])
            ->assertCreated()->assertJsonPath('data.key', 'thu_viec_kq')->assertJsonPath('data.subject', 'KQ {{ung_vien}}')
            ->assertJsonPath('data.system', false)->json('data.id');
        $this->postJson('/api/email-templates', ['key' => 'offer_letter', 'name' => 'X', 'subject' => 'X', 'body' => 'X'])
            ->assertStatus(422)->assertJsonValidationErrors(['key']);
        $this->postJson('/api/email-templates', ['key' => '', 'name' => '', 'subject' => '', 'body' => ''])
            ->assertStatus(422)->assertJsonValidationErrors(['key', 'name', 'subject', 'body']);

        $this->patchJson("/api/email-templates/{$id}", ['name' => 'KQ thử việc', 'key' => 'doi_ma'])->assertOk()
            ->assertJsonPath('data.name', 'KQ thử việc')->assertJsonPath('data.key', 'thu_viec_kq');
        $this->deleteJson("/api/email-templates/{$id}")->assertNoContent();

        $sys = EmailTemplate::byKey('offer_letter');
        $this->patchJson("/api/email-templates/{$sys->id}", ['body' => 'Mới {{luong}}'])->assertOk()->assertJsonPath('data.system', true);
        $this->deleteJson("/api/email-templates/{$sys->id}")->assertStatus(422);
        $this->assertTrue(AuditLog::where('action', 'email_templates.delete')->exists());
    }

    public function test_templates_write_permissions(): void
    {
        $t = EmailTemplate::byKey('rejection');
        $mgr = $this->userWithPerms(['mail.view', 'mail.create', 'mail.edit', 'mail.delete'], 'manager');
        $this->actingAs($mgr)->patchJson("/api/email-templates/{$t->id}", ['name' => 'X'])->assertForbidden();
        $this->postJson('/api/email-templates', ['key' => 'k', 'name' => 'X', 'subject' => 'X', 'body' => 'X'])->assertForbidden();

        $hrView = $this->userWithPerms(['mail.view'], 'hr');
        $this->actingAs($hrView)->patchJson("/api/email-templates/{$t->id}", ['name' => 'X'])->assertForbidden();
        $this->deleteJson("/api/email-templates/{$t->id}")->assertForbidden();
        $this->assertSame('Thư cảm ơn / từ chối', $t->fresh()->name);
    }
}

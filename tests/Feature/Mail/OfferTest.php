<?php

namespace Tests\Feature\Mail;

use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\EmailLog;
use App\Models\EmailTemplate;
use App\Models\JobOpening;
use App\Models\Offer;
use App\Models\User;
use App\Services\MailTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Offer letter — selftest nhóm G (G1–G5, G12) + phân quyền theo RLS cũ (is_hr AND has_perm('offers', …)). */
class OfferTest extends TestCase
{
    use RefreshDatabase;

    public const LETTER = "Kính gửi {{ung_vien}},\nVị trí {{vi_tri}}{{phong_ban_clause}}. Lương {{luong}} VNĐ, bắt đầu {{ngay_bat_dau}}.\n"
        ."Thử việc {{thu_viec}} tháng, hưởng {{luong_thu_viec}}%. Phụ cấp: {{phu_cap}}. Nơi làm việc: {{noi_lam_viec}}.\n"
        ."Giờ làm: {{thoi_gian_lam_viec}}. Quản lý: {{quan_ly}}. Phản hồi trước {{han_phan_hoi}}.\n{{nguoi_ky}} — {{chuc_vu_nguoi_ky}}, {{cong_ty}}";

    public static function seedTemplates(): void
    {
        EmailTemplate::updateOrCreate(['key' => 'offer_letter'], ['name' => 'Thư mời nhận việc', 'subject' => 'Thư mời nhận việc - {{vi_tri}}', 'body' => self::LETTER]);
        EmailTemplate::updateOrCreate(['key' => 'interview_invite'], ['name' => 'Thư mời phỏng vấn', 'subject' => 'Thư mời phỏng vấn vị trí {{vi_tri}} - {{cong_ty}}',
            'body' => "Chào {{ung_vien}},\nMời bạn phỏng vấn vị trí {{vi_tri}}{{phong_ban_clause}} lúc {{thoi_gian_phong_van}}.\n{{nguoi_ky}}"]);
        EmailTemplate::updateOrCreate(['key' => 'rejection'], ['name' => 'Thư cảm ơn / từ chối', 'subject' => 'Kết quả ứng tuyển vị trí {{vi_tri}} - {{cong_ty}}',
            'body' => 'Cảm ơn {{ung_vien}} đã ứng tuyển.']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::seedTemplates();
    }

    private function hr(): User
    {
        return User::factory()->role('hr')->create();
    }

    private function full(array $a = []): array
    {
        return $a + [
            'candidate_name' => 'Trần Thị B', 'candidate_email' => 'b@gmail.com', 'position_title' => 'Kế toán',
            'department' => 'Tài chính', 'salary_gross' => 20000000, 'allowance' => 'Gửi xe 200.000đ', 'start_date' => '2026-11-04',
            'probation_months' => 2, 'probation_salary_pct' => 85, 'work_location' => 'TP. Hồ Chí Minh',
            'work_time' => 'Thứ 2 - Thứ 6, 8h30 - 17h30', 'manager_name' => 'Nguyễn Văn C', 'signer_name' => 'Lê Văn D',
            'signer_title' => 'Giám đốc', 'expires_on' => '2026-10-28',
        ];
    }

    public function test_g1_templates_and_vars_are_listed_for_everyone(): void
    {
        $this->actingAs(User::factory()->create()) // staff: RLS cũ email_templates_read = true
            ->getJson('/api/email-templates')->assertOk()
            ->assertJsonCount(EmailTemplate::count(), 'data')
            ->assertJsonPath('vars', MailTemplates::VARS);
        $letter = EmailTemplate::byKey('offer_letter');
        $this->assertStringContainsString('{{luong}}', $letter->body);
        $this->assertStringContainsString('{{ngay_bat_dau}}', $letter->body);
    }

    public function test_g2_render_fills_vars_and_reports_missing(): void
    {
        $r = MailTemplates::render('Chào {{ ung_vien }}, vị trí {{vi_tri}} {{vi_tri}}, lương {{luong}}, số {{zero}}, {{la_lam}}',
            ['ung_vien' => 'An', 'vi_tri' => '', 'luong' => null, 'zero' => 0]);
        $this->assertSame('Chào An, vị trí … …, lương …, số 0, …', $r['out']);
        $this->assertSame(['vi_tri', 'luong', 'la_lam'], $r['missing']);
    }

    public function test_g3_offer_from_candidate_defaults_to_draft_2_months_85_pct(): void
    {
        $job = JobOpening::create(['title' => 'Kế toán', 'department' => 'Tài chính']);
        $cand = Candidate::create(['full_name' => 'Trần Thị B', 'email' => 'b@gmail.com', 'job_id' => $job->id]);
        $res = $this->actingAs($this->hr())->postJson('/api/offers', [
            'candidate_id' => $cand->id, 'job_id' => $job->id, 'candidate_name' => 'Trần Thị B', 'position_title' => 'Kế toán',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.candidate_id', $cand->id);
        $offer = Offer::find($res->json('data.id'));
        $this->assertSame('draft', $offer->status);
        $this->assertEquals(2, $offer->probation_months); // mặc định của DB
        $this->assertSame(85, $offer->probation_salary_pct);
        $this->assertTrue(AuditLog::where('action', 'offers.create')->where('subject_id', $offer->id)->exists());
    }

    public function test_g4_letter_has_everything_and_no_placeholder(): void
    {
        $res = $this->actingAs($this->hr())->postJson('/api/offers', $this->full())->assertCreated();
        $text = $res->json('letter.text');
        $this->assertStringNotContainsString('{{', $text);
        $this->assertStringNotContainsString('…', $text);
        $this->assertStringContainsString('Trần Thị B', $text);
        $this->assertStringContainsString('20.000.000', $text);
        $this->assertStringContainsString('Kế toán, phòng Tài chính', $text);
        $this->assertStringContainsString('bắt đầu 04/11/2026', $text);
        $this->assertStringContainsString('Thử việc 2 tháng, hưởng 85%', $text);
        $this->assertStringContainsString('HeliDirect', $text);
        $this->assertSame([], $res->json('letter.missing'));
        $this->assertSame([], $res->json('letter.defaulted'));
        $this->assertSame('Thư mời nhận việc - Kế toán', $res->json('letter.subject'));
    }

    public function test_letter_warns_about_missing_and_defaulted_values(): void
    {
        $hr = $this->hr();
        $id = $this->actingAs($hr)->postJson('/api/offers', ['candidate_name' => 'An', 'position_title' => 'BI'])->json('data.id');
        $this->patchJson("/api/offers/{$id}", ['probation_months' => '', 'probation_salary_pct' => null])->assertOk();
        $res = $this->getJson("/api/offers/{$id}")->assertOk();
        $this->assertContains('luong', $res->json('letter.missing'));
        $this->assertContains('ngay_bat_dau', $res->json('letter.missing'));
        // Để trống thử việc: thư vẫn ghi 2 tháng / 85% nhưng phải nói ra.
        $this->assertStringContainsString('Thử việc 2 tháng, hưởng 85%', $res->json('letter.text'));
        $this->assertCount(2, $res->json('letter.defaulted'));
        $this->assertSame('theo chính sách công ty', MailTemplates::offerVars(Offer::find($id))['phu_cap']);
    }

    public function test_g5_invalid_status_and_required_fields_rejected(): void
    {
        $this->actingAs($this->hr())->postJson('/api/offers', ['candidate_name' => '', 'position_title' => '', 'status' => 'bay_mau',
            'salary_gross' => 'hai chục', 'probation_salary_pct' => 150, 'start_date' => '04/11/2026', 'candidate_email' => 'khong-phai-email'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['candidate_name', 'position_title', 'status', 'salary_gross', 'probation_salary_pct', 'start_date', 'candidate_email']);
    }

    public function test_status_flow_is_manual_after_sent(): void
    {
        $hr = $this->hr();
        $id = $this->actingAs($hr)->postJson('/api/offers', $this->full())->json('data.id');
        foreach (['sent', 'accepted', 'declined', 'expired', 'draft'] as $s) {
            $this->patchJson("/api/offers/{$id}", ['status' => $s])->assertOk()->assertJsonPath('data.status', $s);
        }
        $this->assertSame(5, AuditLog::where('action', 'offers.status')->count());
    }

    public function test_candidate_and_job_links_are_not_editable(): void
    {
        $cand = Candidate::create(['full_name' => 'A']);
        $other = Candidate::create(['full_name' => 'B']);
        $hr = $this->hr();
        $id = $this->actingAs($hr)->postJson('/api/offers', $this->full(['candidate_id' => $cand->id]))->json('data.id');
        $this->patchJson("/api/offers/{$id}", ['candidate_id' => $other->id, 'note' => 'x'])->assertOk()
            ->assertJsonPath('data.candidate_id', $cand->id);
    }

    public function test_g12_deleting_candidate_keeps_offer(): void
    {
        $cand = Candidate::create(['full_name' => 'Trần Thị B']);
        $offer = Offer::create($this->full(['candidate_id' => $cand->id]));
        $this->actingAs($this->hr())->deleteJson("/api/candidates/{$cand->id}")->assertNoContent();
        $this->assertDatabaseHas('offers', ['id' => $offer->id, 'candidate_id' => null]);
    }

    public function test_delete_offer_keeps_email_log_and_is_audited(): void
    {
        $offer = Offer::create($this->full());
        $log = EmailLog::create(['offer_id' => $offer->id, 'to_email' => 'b@gmail.com', 'subject' => 'S', 'body' => 'B', 'channel' => 'gmail', 'status' => 'opened_in_gmail']);
        $this->actingAs($this->hr())->deleteJson("/api/offers/{$offer->id}")->assertNoContent();
        $this->assertDatabaseMissing('offers', ['id' => $offer->id]);
        $this->assertDatabaseHas('email_log', ['id' => $log->id, 'offer_id' => null]);
        $this->assertTrue(AuditLog::where('action', 'offers.delete')->where('subject_id', $offer->id)->exists());
    }

    public function test_show_lists_emails_of_the_offer(): void
    {
        $offer = Offer::create($this->full());
        EmailLog::create(['offer_id' => $offer->id, 'to_email' => 'b@gmail.com', 'subject' => 'S', 'body' => 'B', 'channel' => 'gmail', 'status' => 'opened_in_gmail']);
        EmailLog::create(['to_email' => 'x@gmail.com', 'subject' => 'S', 'body' => 'B', 'channel' => 'gmail', 'status' => 'opened_in_gmail']);
        $this->actingAs($this->hr())->getJson("/api/offers/{$offer->id}")->assertOk()
            ->assertJsonCount(1, 'emails')->assertJsonPath('emails.0.to_email', 'b@gmail.com');
    }

    /** RLS cũ: chỉ HR đọc/ghi offer, và còn phải có quyền offers.* tương ứng. */
    public function test_permission_matrix(): void
    {
        $offer = Offer::create($this->full());

        // Quản lý có offers.* trong ma trận nhưng không phải HR: danh sách rỗng, không ghi được.
        $mgr = $this->userWithPerms(['offers.view', 'offers.create', 'offers.edit', 'offers.delete'], 'manager');
        $this->actingAs($mgr)->getJson('/api/offers')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('restricted', true);
        $this->getJson("/api/offers/{$offer->id}")->assertForbidden();
        $this->postJson('/api/offers', $this->full())->assertForbidden();
        $this->patchJson("/api/offers/{$offer->id}", ['note' => 'x'])->assertForbidden();
        $this->deleteJson("/api/offers/{$offer->id}")->assertForbidden();

        // HR chỉ được xem: không tạo / sửa / xoá.
        $hrView = $this->userWithPerms(['offers.view'], 'hr');
        $this->actingAs($hrView)->getJson('/api/offers')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/offers', $this->full())->assertForbidden();
        $this->patchJson("/api/offers/{$offer->id}", ['note' => 'x'])->assertForbidden();
        $this->deleteJson("/api/offers/{$offer->id}")->assertForbidden();

        // HR không có offers.view: không đọc được.
        $hrNo = $this->userWithPerms(['mail.view'], 'hr');
        $this->actingAs($hrNo)->getJson('/api/offers')->assertForbidden();

        // Nhân viên mặc định.
        $this->actingAs(User::factory()->create())->getJson('/api/offers')->assertForbidden();
    }

    public function test_guest_is_rejected(): void
    {
        $this->getJson('/api/offers')->assertUnauthorized();
        $this->getJson('/api/email-templates')->assertUnauthorized();
    }
}

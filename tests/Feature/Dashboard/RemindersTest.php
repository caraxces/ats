<?php

namespace Tests\Feature\Dashboard;

use App\Models\Contract;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Offer;
use App\Models\OnboardingItem;
use App\Models\ProbationReview;
use App\Models\Reminder;
use App\Services\Reminders;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Quy tắc của hàm refresh_notifications() bên Supabase, kể cả các mốc ngày biên. */
class RemindersTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->today = CarbonImmutable::parse('2026-10-21', 'Asia/Ho_Chi_Minh');
        $this->travelTo($this->today->setTime(9, 0));
    }

    private function refresh(): int
    {
        return app(Reminders::class)->refresh($this->today);
    }

    private function emp(array $a = []): Employee
    {
        return Employee::create($a + ['full_name' => 'Nguyễn Văn A', 'status' => 'active']);
    }

    private function open(string $kind)
    {
        return Reminder::where('kind', $kind)->where('status', 'open');
    }

    public function test_contract_expiring_within_30_days_inclusive(): void
    {
        $e = $this->emp();
        $in = Contract::create(['employee_id' => $e->id, 'contract_no' => 'HD-01', 'status' => 'active', 'end_date' => '2026-11-20']); // +30
        Contract::create(['employee_id' => $e->id, 'status' => 'active', 'end_date' => '2026-11-21']);   // +31: chưa
        Contract::create(['employee_id' => $e->id, 'status' => 'active', 'end_date' => '2026-10-20']);   // đã qua: không
        Contract::create(['employee_id' => $e->id, 'status' => 'draft', 'end_date' => '2026-10-25']);    // không hiệu lực
        $today = Contract::create(['employee_id' => $e->id, 'status' => 'active', 'end_date' => '2026-10-21']); // hôm nay: có

        $this->assertSame(2, $this->refresh());
        $r = $this->open('contract_expiring')->where('ref_id', $in->id)->sole();
        $this->assertSame('Hợp đồng sắp hết hạn: Nguyễn Văn A', $r->title);
        $this->assertSame('Hợp đồng HD-01 hết hạn ngày 20/11/2026', $r->body);
        $this->assertSame('2026-11-20', $r->due_date->format('Y-m-d'));
        $this->assertSame('Hợp đồng (chưa có số) hết hạn ngày 21/10/2026', $this->open('contract_expiring')->where('ref_id', $today->id)->sole()->body);

        // Chấm dứt hợp đồng → tự đóng (selftest K của app cũ).
        $in->update(['status' => 'terminated']);
        $this->refresh();
        $this->assertSame('done', Reminder::where('ref_id', $in->id)->sole()->status);
    }

    public function test_probation_due_from_day_45_without_review(): void
    {
        $due = $this->emp(['full_name' => 'Trần B', 'status' => 'probation', 'start_date' => '2026-09-06']); // đúng ngày thứ 45
        $this->emp(['status' => 'probation', 'start_date' => '2026-09-07']);                                 // ngày 44: chưa
        $reviewed = $this->emp(['status' => 'probation', 'start_date' => '2026-08-01']);
        ProbationReview::create(['employee_id' => $reviewed->id, 'review_date' => '2026-10-01', 'result' => 'pass']);
        $this->emp(['status' => 'active', 'start_date' => '2026-01-01']);                                    // đã chính thức

        $this->refresh();
        $r = $this->open('probation_due')->sole();
        $this->assertSame($due->id, $r->ref_id);
        $this->assertSame('Đến hạn đánh giá thử việc: Trần B', $r->title);
        $this->assertSame('Vào làm 06/09/2026, cần đánh giá trước 05/11/2026', $r->body);
        $this->assertSame('2026-10-31', $r->due_date->format('Y-m-d')); // +55

        ProbationReview::create(['employee_id' => $due->id, 'review_date' => '2026-10-21', 'result' => 'pass']);
        $this->refresh();
        $this->assertSame(0, $this->open('probation_due')->count());
    }

    public function test_onboarding_overdue_offer_window_and_leave_older_than_two_days(): void
    {
        $e = $this->emp(['full_name' => 'Lê C']);
        $late = OnboardingItem::create(['employee_id' => $e->id, 'title' => 'Cấp laptop', 'owner_role' => 'IT', 'due_date' => '2026-10-20']);
        OnboardingItem::create(['employee_id' => $e->id, 'title' => 'Hôm nay', 'due_date' => '2026-10-21']); // chưa quá hạn
        OnboardingItem::create(['employee_id' => $e->id, 'title' => 'Xong rồi', 'due_date' => '2026-10-01', 'done' => true]);

        Offer::create(['candidate_name' => 'Phạm D', 'position_title' => 'Kế toán', 'status' => 'sent', 'expires_on' => '2026-10-18']); // -3
        Offer::create(['candidate_name' => 'X', 'position_title' => 'Y', 'status' => 'sent', 'expires_on' => '2026-10-25']);           // +4: chưa
        Offer::create(['candidate_name' => 'X', 'position_title' => 'Y', 'status' => 'draft', 'expires_on' => '2026-10-21']);

        LeaveType::firstOrCreate(['key' => 'annual'], ['label' => 'Phép năm']);
        $old = LeaveRequest::create(['employee_id' => $e->id, 'type_key' => 'annual', 'start_date' => '2026-10-27', 'end_date' => '2026-10-28', 'status' => 'pending']);
        $old->forceFill(['created_at' => now()->subDays(3)])->save();
        LeaveRequest::create(['employee_id' => $e->id, 'type_key' => 'annual', 'start_date' => '2026-11-01', 'end_date' => '2026-11-01', 'status' => 'pending']); // mới gửi

        $this->assertSame(3, $this->refresh());
        $this->assertSame('Cấp laptop (phụ trách: IT)', $this->open('onboarding_overdue')->sole()->body);
        $this->assertSame('Vị trí Kế toán, hạn phản hồi 18/10/2026', $this->open('offer_expiring')->sole()->body);
        $this->assertSame('Nghỉ từ 27/10/2026 đến 28/10/2026', $this->open('leave_pending')->sole()->body);

        $late->update(['done' => true]);
        $old->update(['status' => 'approved']);
        $this->refresh();
        $this->assertSame(0, $this->open('onboarding_overdue')->count());
        $this->assertSame(0, $this->open('leave_pending')->count());
    }

    public function test_rerun_does_not_duplicate_and_manual_done_stays_done(): void
    {
        $e = $this->emp();
        Contract::create(['employee_id' => $e->id, 'status' => 'active', 'end_date' => '2026-11-01']);
        $this->refresh();
        $this->refresh();
        $this->assertSame(1, Reminder::count());

        Reminder::query()->update(['status' => 'done']); // HR bấm "Đã xử lý"
        $this->assertSame(0, $this->refresh());
        $this->assertSame(1, Reminder::count());
    }

    public function test_scheduled_command_runs_at_8am_vietnam(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command, 'hr:refresh-reminders'));
        $this->assertSame('0 8 * * *', $event->expression);
        $this->assertSame('Asia/Ho_Chi_Minh', $event->timezone);
        $this->artisan('hr:refresh-reminders')->assertSuccessful();
    }
}

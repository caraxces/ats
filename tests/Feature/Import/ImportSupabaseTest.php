<?php

namespace Tests\Feature\Import;

use App\Models\Candidate;
use App\Models\CandidateEvent;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** hr:import-supabase với một snapshot nhỏ dựng sẵn (cùng định dạng hr:supabase-export ghi ra). */
class ImportSupabaseTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private const ADMIN_OLD_ID = '7eefbe85-ca8f-44d0-b5e6-8357acbfde67';

    private const HR_OLD_ID = 'ab232c1c-23d5-413b-ac31-97b45f9be940';

    private const JOB = '738932d3-dec9-4610-af27-3a7cb102ea79';

    private const CAND = '9b54e384-0e1c-45bf-9484-294588b6a4b1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/hr-snapshot-'.uniqid();
        $t = fn (string $name, array $rows) => File::put("{$this->dir}/tables/{$name}.json", json_encode($rows));
        File::ensureDirectoryExists("{$this->dir}/tables");
        File::put("{$this->dir}/manifest.json", '{}');
        File::put("{$this->dir}/storage_objects.json", json_encode([['bucket_id' => 'cvs', 'name' => self::CAND.'/cv.pdf']]));

        $t('roles', [['key' => 'manager', 'label' => 'Quản lý', 'base' => 'manager', 'sort' => 30, 'is_system' => true, 'created_at' => '2026-10-13T07:00:00+00:00']]);
        $t('role_perms', [
            ['role_key' => 'manager', 'module' => 'candidates', 'action' => 'delete', 'allowed' => true],
            ['role_key' => 'manager', 'module' => 'khong_co', 'action' => 'view', 'allowed' => true], // module lạ: bỏ qua
        ]);
        $t('stages', [['key' => 'technical', 'label' => 'Technical Interview', 'sort_order' => 4]]);
        $t('employees', [
            ['id' => 'e1e1e1e1-0000-0000-0000-000000000002', 'full_name' => 'Cấp dưới', 'manager_id' => 'e1e1e1e1-0000-0000-0000-000000000001', 'status' => 'probation', 'department' => 'MKT'],
            ['id' => 'e1e1e1e1-0000-0000-0000-000000000001', 'full_name' => 'NGUYỄN  NHẬT HUY'],
            ['id' => 'e1e1e1e1-0000-0000-0000-000000000003', 'full_name' => 'Quản lý đã xoá', 'manager_id' => 'ffffffff-0000-0000-0000-000000000009'],
        ]);
        $t('leave_types', [['key' => 'annual', 'label' => 'Phép năm', 'paid' => true, 'default_days' => 12, 'sort_order' => 1]]);
        $t('email_templates', [['id' => 'aaaa0000-0000-0000-0000-000000000001', 'key' => 'offer_letter', 'name' => 'Thư mời nhận việc',
            'subject' => 'Thư mời {{ten_ung_vien}}', 'body' => "Chào {{ten_ung_vien}},\n…", 'updated_at' => '2026-10-13T01:00:00+00:00']]);
        $t('onboarding_templates', [['id' => 'bbbb0000-0000-0000-0000-000000000001', 'name' => 'Chuẩn', 'department' => null, 'created_at' => '2026-10-13T01:00:00+00:00']]);
        $t('onboarding_template_items', [
            ['id' => 'cccc0000-0000-0000-0000-000000000001', 'template_id' => 'bbbb0000-0000-0000-0000-000000000001', 'title' => 'Cấp laptop', 'owner_role' => 'IT', 'day_offset' => 0, 'sort_order' => 1],
            ['id' => 'cccc0000-0000-0000-0000-000000000002', 'template_id' => 'ffff0000-0000-0000-0000-000000000009', 'title' => 'Mẫu đã xoá', 'owner_role' => null, 'day_offset' => 0, 'sort_order' => 2],
        ]);
        $t('employee_private', [['employee_id' => 'e1e1e1e1-0000-0000-0000-000000000001', 'dob' => '1990-05-01', 'gender' => 'Nam',
            'id_number' => '079090000001', 'id_issued_on' => null, 'id_issued_by' => null, 'tax_code' => null, 'social_insurance_no' => null,
            'bank_name' => null, 'bank_account' => '0011223344', 'permanent_address' => null, 'current_address' => null,
            'emergency_contact' => null, 'dependents' => 1, 'updated_at' => '2026-10-13T01:00:00+00:00']]);
        $t('profiles', [
            ['id' => self::ADMIN_OLD_ID, 'email' => 'Truc.Mai@helidirect.com', 'full_name' => null, 'role' => 'admin', 'employee_id' => null, 'created_at' => '2026-10-14T01:00:00+00:00', 'updated_at' => null],
            ['id' => self::HR_OLD_ID, 'email' => 'hr.old@helidirect.com', 'full_name' => null, 'role' => 'hr', 'employee_id' => 'e1e1e1e1-0000-0000-0000-000000000001', 'created_at' => '2026-10-13T01:00:00+00:00', 'updated_at' => null],
        ]);
        $t('auth_users', [['id' => self::HR_OLD_ID, 'email' => 'hr.old@helidirect.com', 'last_sign_in_at' => '2026-10-13T08:59:11+00:00']]);
        $t('jobs', [['id' => self::JOB, 'title' => 'Business Intelligence', 'department' => 'IS', 'headcount' => 1, 'location' => null,
            'employment_type' => 'Full-time', 'hiring_manager' => null, 'salary_range' => null, 'target_date' => null, 'is_open' => true,
            'jd_summary' => null, 'jd_responsibilities' => null, 'jd_requirements' => null, 'jd_benefits' => null, 'created_at' => '2026-10-13T02:00:00+00:00']]);
        $cand = fn (string $id, ?string $job, string $stage) => [
            'id' => $id, 'job_id' => $job, 'full_name' => 'Nguyen Trong Hoang', 'email' => 'a@gmail.com', 'phone' => '0393069675',
            'current_title' => 'Senior Data Analyst', 'current_company' => null, 'years_experience' => 5, 'skills' => ['sql', 'power bi'],
            'stage' => $stage, 'status' => 'rejected', 'source' => null, 'cv_path' => "{$id}/cv.pdf", 'cv_filename' => 'cv.pdf',
            'cv_text' => 'CV', 'created_at' => '2026-10-13T08:38:50+00:00', 'updated_at' => '2026-10-13T10:00:00+00:00',
            'stage_changed_at' => '2026-10-13T08:38:50+00:00',
        ];
        $t('candidates', [
            $cand(self::CAND, self::JOB, 'technical'),
            $cand('9b54e384-0e1c-45bf-9484-000000000002', 'ffffffff-0000-0000-0000-000000000000', 'vong_la'), // vị trí đã xoá, vòng lạ
        ]);
        $t('candidate_events', [
            ['id' => 59, 'candidate_id' => self::CAND, 'type' => 'created', 'body' => null, 'from_stage' => null, 'to_stage' => 'new', 'created_by' => self::ADMIN_OLD_ID, 'created_at' => '2026-10-13T08:38:50+00:00'],
            ['id' => 60, 'candidate_id' => self::CAND, 'type' => 'stage_change', 'body' => null, 'from_stage' => 'new', 'to_stage' => 'technical', 'created_by' => self::HR_OLD_ID, 'created_at' => '2026-10-13T09:00:00+00:00'],
            ['id' => 61, 'candidate_id' => 'aaaaaaaa-0000-0000-0000-000000000000', 'type' => 'created', 'body' => null, 'from_stage' => null, 'to_stage' => 'new', 'created_by' => null, 'created_at' => '2026-10-13T09:00:00+00:00'],
        ]);
        File::ensureDirectoryExists("{$this->dir}/files/cvs/".self::CAND);
        File::put("{$this->dir}/files/cvs/".self::CAND.'/cv.pdf', 'PDF-BYTES');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        File::deleteDirectory(storage_path('app/private/cvs/'.self::CAND));
        parent::tearDown();
    }

    public function test_imports_snapshot_faithfully(): void
    {
        // Admin đã tạo ở hệ thống mới trước khi nhập: giữ nguyên tài khoản, mật khẩu, id.
        $admin = User::factory()->create(['email' => 'truc.mai@helidirect.com', 'role_key' => 'admin']);

        $this->artisan('hr:import-supabase', ['dir' => $this->dir])->assertSuccessful();

        $admin->refresh();
        $this->assertSame('active', $admin->status);
        $this->assertTrue(\Hash::check('password-123', $admin->password));

        $huy = User::find(self::HR_OLD_ID);
        $this->assertSame('invited', $huy->status);
        $this->assertNull($huy->password);
        $this->assertSame('NGUYỄN NHẬT HUY', $huy->name);            // lấy từ hồ sơ nhân sự, gộp khoảng trắng
        $this->assertSame('2026-10-13 15:59:11', $huy->last_login_at->format('Y-m-d H:i:s')); // UTC → giờ VN

        $this->assertTrue(User::factory()->role('manager')->create()->hasPerm('candidates', 'delete'));

        $c = Candidate::find(self::CAND);
        $this->assertSame('technical', $c->stage);
        $this->assertSame(['sql', 'power bi'], $c->skills);
        $this->assertSame(self::JOB, $c->job_id);
        $this->assertSame('2026-10-13 15:38:50', $c->created_at->format('Y-m-d H:i:s'));
        $orphan = Candidate::find('9b54e384-0e1c-45bf-9484-000000000002');
        $this->assertNull($orphan->job_id);
        $this->assertSame('new', $orphan->stage);

        // Lịch sử: đúng số dòng gốc (không sinh thêm sự kiện "created"), người tạo map sang id mới.
        $events = CandidateEvent::where('candidate_id', self::CAND)->orderBy('created_at')->get();
        $this->assertCount(2, $events);
        $this->assertSame($admin->id, $events[0]->created_by);
        $this->assertSame(self::HR_OLD_ID, $events[1]->created_by);
        $this->assertSame(0, CandidateEvent::where('candidate_id', $orphan->id)->count());

        // Nhân sự: quản lý gắn ở lượt 2 dù cấp dưới đứng trước trong file; quản lý không còn → bỏ liên kết.
        $this->assertSame('e1e1e1e1-0000-0000-0000-000000000001', Employee::find('e1e1e1e1-0000-0000-0000-000000000002')->manager_id);
        $this->assertNull(Employee::find('e1e1e1e1-0000-0000-0000-000000000003')->manager_id);
        $this->assertSame('probation', Employee::find('e1e1e1e1-0000-0000-0000-000000000002')->status);
        $this->assertSame('Phép năm', LeaveType::find('annual')->label);
        $this->assertSame('Thư mời {{ten_ung_vien}}', \DB::table('email_templates')->where('key', 'offer_letter')->value('subject'));
        $this->assertSame(1, \DB::table('onboarding_template_items')->count()); // việc của mẫu không còn → bỏ
        $this->assertSame('079090000001', \DB::table('employee_private')->value('id_number')); // giữ số 0 đầu

        $this->assertSame('PDF-BYTES', file_get_contents(storage_path('app/private/cvs/'.self::CAND.'/cv.pdf')));
    }

    public function test_rerun_is_idempotent_and_dry_run_writes_nothing(): void
    {
        $this->artisan('hr:import-supabase', ['dir' => $this->dir, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, Candidate::count());
        $this->assertSame(0, User::count());

        $this->artisan('hr:import-supabase', ['dir' => $this->dir])->assertSuccessful();
        $this->artisan('hr:import-supabase', ['dir' => $this->dir])->assertSuccessful();
        $this->assertSame(2, Candidate::count());
        $this->assertSame(2, CandidateEvent::count());
        $this->assertSame(2, User::count());
    }

    public function test_missing_snapshot_fails(): void
    {
        $this->artisan('hr:import-supabase', ['dir' => '/khong/ton/tai'])->assertFailed();
    }
}

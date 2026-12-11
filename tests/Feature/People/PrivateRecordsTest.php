<?php

namespace Tests\Feature\People;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\EmployeePrivate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** "Hồ sơ & giấy tờ" — selftest nhóm J. */
class PrivateRecordsTest extends TestCase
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

    public function test_j1_save_private_record_and_reading_is_audited(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $this->actingAs($this->hr());
        $this->getJson("/api/employees/{$e->id}/private")->assertOk()->assertJsonPath('data', null)->assertJsonPath('documents', []);
        $this->assertTrue(AuditLog::where('action', 'employees.private_view')->where('subject_id', $e->id)->exists());

        $this->putJson("/api/employees/{$e->id}/private", [
            'tax_code' => '0812345678', 'dependents' => 2, 'gender' => 'Nữ', 'dob' => '1995-03-04', 'id_number' => ' 079095000123 ',
        ])->assertOk()
            ->assertJsonPath('data.tax_code', '0812345678')
            ->assertJsonPath('data.dependents', 2)
            ->assertJsonPath('data.dob', '1995-03-04')
            ->assertJsonPath('data.id_number', '079095000123');
        $log = AuditLog::where('action', 'employees.private_update')->latest('created_at')->first();
        $this->assertContains('tax_code', $log->meta['fields']);
        $this->assertStringNotContainsString('0812345678', json_encode($log->meta)); // không ghi giá trị nhạy cảm

        // Lưu lại: cập nhật đúng một dòng; để trống số người phụ thuộc → 0.
        $this->putJson("/api/employees/{$e->id}/private", ['tax_code' => '0812345678', 'dependents' => null, 'bank_name' => 'VCB'])
            ->assertOk()->assertJsonPath('data.dependents', 0)->assertJsonPath('data.bank_name', 'VCB');
        $this->assertSame(1, EmployeePrivate::where('employee_id', $e->id)->count());

        $this->putJson("/api/employees/{$e->id}/private", ['gender' => 'X'])->assertStatus(422)->assertJsonValidationErrors('gender');
        $this->putJson("/api/employees/{$e->id}/private", ['dependents' => 'hai'])->assertStatus(422)->assertJsonValidationErrors('dependents');
    }

    public function test_directory_fields_save_read_and_validation(): void
    {
        $e = Employee::create(['full_name' => 'B']);
        $this->actingAs($this->hr());

        $payload = [
            'personal_email' => ' nhan.viec@gmail.com ',
            'marital_status' => 'Có gia đình',
            'bank_branch' => 'VCB Chi nhánh Q.1',
            'health_insurance_place' => 'BV Đa khoa TP.HCM',
        ];
        $this->putJson("/api/employees/{$e->id}/private", $payload)->assertOk()
            ->assertJsonPath('data.personal_email', 'nhan.viec@gmail.com')
            ->assertJsonPath('data.marital_status', 'Có gia đình')
            ->assertJsonPath('data.bank_branch', 'VCB Chi nhánh Q.1')
            ->assertJsonPath('data.health_insurance_place', 'BV Đa khoa TP.HCM');

        $this->getJson("/api/employees/{$e->id}/private")->assertOk()
            ->assertJsonPath('data.personal_email', 'nhan.viec@gmail.com')
            ->assertJsonPath('data.marital_status', 'Có gia đình')
            ->assertJsonPath('data.bank_branch', 'VCB Chi nhánh Q.1')
            ->assertJsonPath('data.health_insurance_place', 'BV Đa khoa TP.HCM');

        $this->putJson("/api/employees/{$e->id}/private", ['personal_email' => ''])->assertOk()
            ->assertJsonPath('data.personal_email', null);

        $this->putJson("/api/employees/{$e->id}/private", ['personal_email' => 'not-an-email'])->assertStatus(422)
            ->assertJsonValidationErrors('personal_email');
        $this->putJson("/api/employees/{$e->id}/private", ['marital_status' => 'Độc'])->assertStatus(422)
            ->assertJsonValidationErrors('marital_status');

        $staff = User::factory()->role('staff')->create();
        $mgr = $this->userWithPerms(['employees.view', 'employees.edit'], 'manager');
        foreach ([$staff, $mgr] as $u) {
            $this->actingAs($u);
            $this->getJson("/api/employees/{$e->id}/private")->assertForbidden();
        }
    }

    public function test_private_is_hr_only(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        EmployeePrivate::create(['employee_id' => $e->id, 'tax_code' => '1']);
        $doc = EmployeeDocument::create(['employee_id' => $e->id, 'doc_type' => 'cccd', 'file_path' => "{$e->id}/1-a.pdf", 'file_name' => 'a.pdf', 'uploaded_at' => now()]);
        Storage::disk('local')->put("hr-docs/{$e->id}/1-a.pdf", 'x');

        // Chính nhân sự đó (staff) hay quản lý có đủ quyền ma trận cũng không xem được.
        $self = User::factory()->role('staff')->create(['employee_id' => $e->id]);
        $mgr = $this->userWithPerms(['employees.view', 'employees.create', 'employees.edit', 'employees.delete'], 'manager');
        foreach ([$self, $mgr] as $u) {
            $this->actingAs($u);
            $this->getJson("/api/employees/{$e->id}/private")->assertForbidden();
            $this->putJson("/api/employees/{$e->id}/private", ['tax_code' => '2'])->assertForbidden();
            $this->getJson("/api/employee-documents/{$doc->id}/file")->assertForbidden();
            $this->deleteJson("/api/employee-documents/{$doc->id}")->assertForbidden();
            $this->post("/api/employees/{$e->id}/documents", ['doc_type' => 'khac', 'file' => UploadedFile::fake()->create('x.pdf', 1)], ['Accept' => 'application/json'])
                ->assertForbidden();
        }
        $this->assertSame('1', EmployeePrivate::find($e->id)->tax_code);
        $this->assertNotNull(EmployeeDocument::find($doc->id));
    }

    public function test_first_save_needs_create_later_saves_need_edit(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $editOnly = $this->userWithPerms(['employees.view', 'employees.edit'], 'hr');
        $this->actingAs($editOnly)->putJson("/api/employees/{$e->id}/private", ['tax_code' => '1'])->assertForbidden();
        EmployeePrivate::create(['employee_id' => $e->id]);
        $this->putJson("/api/employees/{$e->id}/private", ['tax_code' => '1'])->assertOk();

        $createOnly = $this->userWithPerms(['employees.view', 'employees.create'], 'hr');
        $this->actingAs($createOnly)->putJson("/api/employees/{$e->id}/private", ['tax_code' => '2'])->assertForbidden();
    }

    public function test_j2_j3_upload_view_delete_document(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $this->actingAs($this->hr());
        $res = $this->post("/api/employees/{$e->id}/documents", [
            'doc_type' => 'cccd', 'expires_on' => '2031-01-01',
            'file' => UploadedFile::fake()->createWithContent('../CCCD mặt trước (scan).pdf', '%PDF-1.4 cccd'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $doc = EmployeeDocument::findOrFail($res->json('data.id'));
        $this->assertSame('CCCD mặt trước (scan).pdf', $doc->file_name);
        $this->assertMatchesRegularExpression('#^'.$e->id.'/\d{13}-CCCD_mặt_trước_scan\.pdf$#u', $doc->file_path);
        $this->assertSame('2031-01-01', $res->json('data.expires_on'));
        $this->assertArrayNotHasKey('file_path', $res->json('data')); // đường dẫn kho không lộ ra ngoài
        Storage::disk('local')->assertExists('hr-docs/'.$doc->file_path);
        $this->assertCount(1, $res->json('documents'));

        // J3: không có đường dẫn công khai — chỉ tải qua API có kiểm quyền, dạng attachment.
        $file = $this->get("/api/employee-documents/{$doc->id}/file")->assertOk();
        $this->assertStringContainsString('attachment', $file->headers->get('Content-Disposition'));
        $this->assertSame('%PDF-1.4 cccd', $file->streamedContent());
        $this->assertTrue(AuditLog::where('action', 'employees.document_view')->exists());
        $this->assertNotSame(200, $this->get('/storage/hr-docs/'.$doc->file_path)->status());

        $this->getJson("/api/employees/{$e->id}/private")->assertOk()->assertJsonPath('documents.0.doc_type', 'cccd');

        $this->deleteJson("/api/employee-documents/{$doc->id}")->assertOk()->assertJsonPath('documents', []);
        Storage::disk('local')->assertMissing('hr-docs/'.$doc->file_path);
        $this->assertNull(EmployeeDocument::find($doc->id));
        $this->assertTrue(AuditLog::where('action', 'employees.document_delete')->exists());
    }

    public function test_document_validation_and_path_guard(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $other = Employee::create(['full_name' => 'B']);
        $this->actingAs($this->hr());
        $this->post("/api/employees/{$e->id}/documents", ['doc_type' => 'cccd', 'file' => UploadedFile::fake()->create('big.pdf', 15 * 1024 + 1)], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.file.0', 'File quá 15MB.');
        $this->post("/api/employees/{$e->id}/documents", ['doc_type' => 'passport', 'file' => UploadedFile::fake()->create('a.jpg', 1)], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('doc_type');
        $this->post("/api/employees/{$e->id}/documents", ['doc_type' => 'khac', 'file' => UploadedFile::fake()->create('scan.jpg', 15 * 1024)], ['Accept' => 'application/json'])
            ->assertCreated();

        // Bản ghi trỏ ra ngoài thư mục của nhân sự (dữ liệu hỏng) → không phát file.
        Storage::disk('local')->put("hr-docs/{$other->id}/secret.pdf", 'x');
        $bad = EmployeeDocument::create(['employee_id' => $e->id, 'doc_type' => 'khac', 'file_path' => "{$e->id}/../{$other->id}/secret.pdf", 'file_name' => 's.pdf', 'uploaded_at' => now()]);
        $this->getJson("/api/employee-documents/{$bad->id}/file")->assertNotFound();
        $bad2 = EmployeeDocument::create(['employee_id' => $e->id, 'doc_type' => 'khac', 'file_path' => "{$other->id}/secret.pdf", 'file_name' => 's.pdf', 'uploaded_at' => now()]);
        $this->getJson("/api/employee-documents/{$bad2->id}/file")->assertNotFound();
    }

    public function test_upload_needs_create_delete_needs_delete(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $doc = EmployeeDocument::create(['employee_id' => $e->id, 'doc_type' => 'khac', 'file_path' => "{$e->id}/1-a.pdf", 'file_name' => 'a.pdf', 'uploaded_at' => now()]);
        $u = $this->userWithPerms(['employees.view', 'employees.edit'], 'hr');
        $this->actingAs($u)->post("/api/employees/{$e->id}/documents", ['doc_type' => 'khac', 'file' => UploadedFile::fake()->create('a.pdf', 1)], ['Accept' => 'application/json'])
            ->assertForbidden();
        $this->deleteJson("/api/employee-documents/{$doc->id}")->assertForbidden();
    }
}

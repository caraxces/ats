<?php

namespace Tests\Feature\People;

use App\Models\AuditLog;
use App\Models\Contract;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use ZipArchive;

/** File đính kèm hợp đồng lao động — magic bytes, quyền, xoá kèm bản ghi. */
class ContractFileTest extends TestCase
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

    private function upload(string $contractId, string $name, string $bytes): TestResponse
    {
        return $this->post("/api/contracts/{$contractId}/file", [
            'file' => UploadedFile::fake()->createWithContent($name, $bytes),
        ], ['Accept' => 'application/json']);
    }

    public function test_hr_uploads_pdf_and_gets_inline_with_audit(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $c = Contract::create(['employee_id' => $e->id, 'contract_no' => 'HD-1']);
        $body = "%PDF-1.4\nhop dong\n";
        $this->actingAs($this->hr());
        $this->upload($c->id, 'HĐ scan.pdf', $body)
            ->assertOk()
            ->assertJsonPath('data.has_file', true)
            ->assertJsonPath('data.file_name', 'HĐ scan.pdf');
        $path = $c->fresh()->file_path;
        $this->assertMatchesRegularExpression('#^'.$e->id.'/contracts/\d{13}-HĐ_scan\.pdf$#u', $path);
        Storage::disk('local')->assertExists('hr-docs/'.$path);
        $this->assertArrayNotHasKey('file_path', $this->getJson("/api/contracts/{$c->id}")->json('data'));

        $res = $this->get("/api/contracts/{$c->id}/file")->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        $disp = (string) $res->headers->get('Content-Disposition');
        $this->assertMatchesRegularExpression('/^inline\b/i', $disp);
        $this->assertStringContainsString(rawurlencode('HĐ scan.pdf'), $disp);
        $this->assertSame($body, $res->streamedContent());
        $this->assertTrue(AuditLog::where('action', 'contracts.file_uploaded')->where('subject_id', $c->id)->exists());
    }

    public function test_replace_removes_old_file_on_disk(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $c = Contract::create(['employee_id' => $e->id]);
        $this->actingAs($this->hr());
        $this->upload($c->id, 'cu.pdf', "%PDF-1.4\ncu\n")->assertOk();
        $old = $c->fresh()->file_path;
        Storage::disk('local')->assertExists('hr-docs/'.$old);

        $this->upload($c->id, 'moi.pdf', "%PDF-1.4\nmoi\n")->assertOk();
        Storage::disk('local')->assertMissing('hr-docs/'.$old);
        $this->assertNotSame($old, $c->fresh()->file_path);
    }

    public function test_rejects_fake_pdf_extension(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $c = Contract::create(['employee_id' => $e->id]);
        $this->actingAs($this->hr());
        $this->upload($c->id, 'fake.pdf', "not a pdf\n")
            ->assertStatus(422)
            ->assertJsonPath('errors.file.0', 'Nội dung file không khớp đuôi .pdf, .docx, .jpg, .jpeg hoặc .png.');
        $this->assertFalse($c->fresh()->has_file);
    }

    public function test_staff_reads_own_contract_file_not_others(): void
    {
        $me = Employee::create(['full_name' => 'Tôi']);
        $other = Employee::create(['full_name' => 'Khác']);
        $mine = Contract::create(['employee_id' => $me->id]);
        $theirs = Contract::create(['employee_id' => $other->id]);
        $pdf = "%PDF-1.4\nsecret\n";
        $this->actingAs($this->hr());
        $this->upload($mine->id, 'cua-toi.pdf', $pdf)->assertOk();
        $this->upload($theirs->id, 'cua-ho.pdf', $pdf)->assertOk();

        $staff = User::factory()->role('staff')->create(['employee_id' => $me->id]);
        $this->actingAs($staff);
        $this->get("/api/contracts/{$mine->id}/file")->assertOk();
        $this->get("/api/contracts/{$theirs->id}/file")->assertNotFound();
    }

    public function test_non_hr_cannot_upload_or_delete_file(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $c = Contract::create(['employee_id' => $e->id]);
        $this->actingAs($this->hr());
        $this->upload($c->id, 'x.pdf', "%PDF-1.4\nx\n")->assertOk();

        $mgr = $this->userWithPerms(['contracts.view', 'contracts.edit'], 'manager');
        $this->actingAs($mgr);
        $this->upload($c->id, 'y.pdf', "%PDF-1.4\ny\n")->assertForbidden();
        $this->deleteJson("/api/contracts/{$c->id}/file")->assertForbidden();

        $staff = User::factory()->role('staff')->create(['employee_id' => $e->id]);
        $this->actingAs($staff);
        $this->post("/api/contracts/{$c->id}/file", ['file' => UploadedFile::fake()->createWithContent('z.pdf', "%PDF-1.4\nz\n")], ['Accept' => 'application/json'])
            ->assertForbidden();
    }

    public function test_delete_contract_keeps_record_and_file(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $c = Contract::create(['employee_id' => $e->id]);
        $this->actingAs($this->hr());
        $this->upload($c->id, 'hd.pdf', "%PDF-1.4\nhd\n")->assertOk();
        $path = $c->fresh()->file_path;
        Storage::disk('local')->assertExists('hr-docs/'.$path);

        $this->deleteJson("/api/contracts/{$c->id}")->assertNoContent();
        Storage::disk('local')->assertExists('hr-docs/'.$path);
        $this->assertNull(Contract::find($c->id));
        $this->get("/api/contracts/{$c->id}/file")->assertOk();   // file của hợp đồng lưu trữ vẫn mở được
    }

    public function test_remove_file_endpoint_and_docx_attachment(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $c = Contract::create(['employee_id' => $e->id]);
        $this->actingAs($this->hr());
        $docx = $this->docxBytes('HĐ');
        $this->upload($c->id, 'hd.docx', $docx)->assertOk();
        $res = $this->get("/api/contracts/{$c->id}/file")->assertOk();
        $disp = (string) $res->headers->get('Content-Disposition');
        $this->assertMatchesRegularExpression('/^attachment\b/i', $disp);
        $this->assertStringNotContainsString('inline', strtolower($disp));

        $this->deleteJson("/api/contracts/{$c->id}/file")->assertOk()->assertJsonPath('data.has_file', false);
        $this->get("/api/contracts/{$c->id}/file")->assertNotFound();
        $this->assertTrue(AuditLog::where('action', 'contracts.file_removed')->where('subject_id', $c->id)->exists());
    }

    private function docxBytes(string $text): string
    {
        $zip = new ZipArchive;
        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        $zip->open($tmp, ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>'
            .htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8')
            .'</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        $bytes = file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }
}

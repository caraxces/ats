<?php

namespace Tests\Feature\Recruiting;

use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\User;
use App\Services\CvFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\TestCase;
use ZipArchive;

/** Tải lên / xem / xoá file CV: magic bytes, tên an toàn, inline, quyền, audit. */
class CandidateCvUploadTest extends TestCase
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

    private function upload(string $id, string $name, string $bytes): TestResponse
    {
        return $this->post("/api/candidates/{$id}/cv", [
            'file' => UploadedFile::fake()->createWithContent($name, $bytes),
        ], ['Accept' => 'application/json']);
    }

    public function test_accepts_pdf_docx_and_txt_and_serves_them_inline(): void
    {
        $hr = $this->hr();
        $this->actingAs($hr);

        $pdfBody = "%PDF-1.4\n% Nguyễn\n";
        $pdf = Candidate::create(['full_name' => 'PDF']);
        $this->upload($pdf->id, 'CV Nguyễn Văn A.pdf', $pdfBody)
            ->assertCreated()
            ->assertJsonPath('data.cv_filename', 'CV_Nguyễn_Văn_A.pdf')
            ->assertJsonPath('data.cv_path', $pdf->id.'/CV_Nguyễn_Văn_A.pdf');
        $this->assertServed($pdf->id, 'application/pdf', 'CV_Nguyễn_Văn_A.pdf', $pdfBody);
        Storage::disk('local')->assertExists('cvs/'.$pdf->id.'/CV_Nguyễn_Văn_A.pdf');

        $log = AuditLog::where('action', 'candidates.cv_upload')->where('subject_id', $pdf->id)->first();
        $this->assertNotNull($log);
        $this->assertSame($hr->id, $log->user_id);
        $this->assertSame('candidate', $log->subject_type);
        $this->assertSame('CV_Nguyễn_Văn_A.pdf', $log->meta['file']);

        $docxBody = $this->docxBytes('Kinh nghiệm');
        $docx = Candidate::create(['full_name' => 'DOCX']);
        $this->upload($docx->id, 'ho-so.docx', $docxBody)
            ->assertCreated()
            ->assertJsonPath('data.cv_filename', 'ho-so.docx');
        $this->assertServed(
            $docx->id,
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'ho-so.docx',
            $docxBody,
        );

        $txtBody = "Họ và tên: Trần Thị B\nVị trí: Kế toán\n";
        $txt = Candidate::create(['full_name' => 'TXT']);
        $this->upload($txt->id, 'CV (nháp).txt', $txtBody)
            ->assertCreated()
            ->assertJsonPath('data.cv_filename', 'CV_nháp.txt');
        $this->assertServed($txt->id, 'text/plain; charset=UTF-8', 'CV_nháp.txt', $txtBody);
    }

    public function test_rejects_renamed_exe_png_and_zip_that_is_not_a_docx(): void
    {
        $c = Candidate::create(['full_name' => 'A']);
        $this->actingAs($this->hr());
        $good = "%PDF-1.4\nkeep\n";
        $this->upload($c->id, 'giu.pdf', $good)->assertCreated();

        $png = "\x89PNG\r\n\x1a\n".str_repeat("\0", 32);
        $exe = "MZ\x90\x00".str_repeat("\0", 32);
        foreach ([
            'cv.pdf' => $exe,
            'anh.pdf' => $png,
            'anh.docx' => $png,
            'khong-phai.docx' => $this->zipBytes('readme.txt', 'not a cv'),
            'virus.txt' => $exe,
            'anh.txt' => $png,
            'giu.pdf' => $exe,
        ] as $name => $bytes) {
            $this->upload($c->id, $name, $bytes)
                ->assertStatus(422)
                ->assertJsonPath('errors.file.0', 'Nội dung file không khớp đuôi .pdf, .docx hoặc .txt.');
        }

        $this->assertSame(['cvs/'.$c->id.'/giu.pdf'], Storage::disk('local')->allFiles('cvs/'.$c->id));
        $this->assertSame($good, $this->get("/api/candidates/{$c->id}/cv")->assertOk()->streamedContent());
        $this->assertSame(1, AuditLog::where('action', 'candidates.cv_upload')->where('subject_id', $c->id)->count());
    }

    public function test_rejects_cv_over_15mb(): void
    {
        $c = Candidate::create(['full_name' => 'A']);
        $this->actingAs($this->hr());
        $good = "%PDF-1.4\nkeep\n";
        $this->upload($c->id, 'giu.pdf', $good)->assertCreated();
        $this->post("/api/candidates/{$c->id}/cv", [
            'file' => UploadedFile::fake()->create('lon.pdf', CvFiles::MAX_KB + 1),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('errors.file.0', 'File CV tối đa 15 MB.');
        $this->assertSame(['cvs/'.$c->id.'/giu.pdf'], Storage::disk('local')->allFiles('cvs/'.$c->id));
        $this->assertSame($good, $this->get("/api/candidates/{$c->id}/cv")->assertOk()->streamedContent());
    }

    public function test_sanitized_names_cannot_leave_the_candidate_folder(): void
    {
        $this->actingAs($this->hr());
        $pdf = "%PDF-1.4\n%ok\n";

        $escape = Candidate::create(['full_name' => 'A']);
        $this->upload($escape->id, '..\\..\\..\\etc\\passwd.pdf', $pdf)
            ->assertCreated()
            ->assertJsonPath('data.cv_filename', 'passwd.pdf')
            ->assertJsonPath('data.cv_path', $escape->id.'/passwd.pdf');

        $dots = Candidate::create(['full_name' => 'B']);
        $this->upload($dots->id, 'a..b.pdf', $pdf)
            ->assertCreated()
            ->assertJsonPath('data.cv_filename', 'a_b.pdf');
        $this->get("/api/candidates/{$dots->id}/cv")->assertOk();
        Storage::disk('local')->assertMissing('cvs/'.$dots->id.'/a..b.pdf');

        $odd = Candidate::create(['full_name' => 'C']);
        $this->upload($odd->id, 'a<>:"|?*.pdf', $pdf)
            ->assertCreated()
            ->assertJsonPath('data.cv_filename', 'a.pdf');

        foreach (Storage::disk('local')->allFiles() as $path) {
            $this->assertMatchesRegularExpression('#^cvs/[^/]+/[^/]+$#', $path);
            $this->assertStringNotContainsString('..', $path);
        }
    }

    public function test_replacing_cv_deletes_the_previous_file(): void
    {
        $c = Candidate::create(['full_name' => 'A']);
        $this->actingAs($this->hr());
        $this->upload($c->id, 'cu.pdf', "%PDF-1.4\nold\n")->assertCreated();
        $docx = $this->docxBytes('moi');
        $this->upload($c->id, 'moi.docx', $docx)->assertCreated();

        $this->assertSame(['cvs/'.$c->id.'/moi.docx'], Storage::disk('local')->allFiles('cvs/'.$c->id));
        Storage::disk('local')->assertMissing('cvs/'.$c->id.'/cu.pdf');
        $this->assertServed(
            $c->id,
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'moi.docx',
            $docx,
        );

        $this->deleteJson("/api/candidates/{$c->id}/cv")->assertOk()->assertJsonPath('data.cv_path', null);
        $this->assertSame([], Storage::disk('local')->allFiles('cvs/'.$c->id));
        $this->getJson("/api/candidates/{$c->id}/cv")->assertNotFound();
        $this->assertTrue(AuditLog::where('action', 'candidates.cv_delete')->where('subject_id', $c->id)->exists());
    }

    public function test_case_only_rename_keeps_the_new_file(): void
    {
        $c = Candidate::create(['full_name' => 'A']);
        $this->actingAs($this->hr());
        $this->upload($c->id, 'Foo.pdf', "%PDF-1.4\nOLD\n")->assertCreated();
        $this->upload($c->id, 'foo.pdf', "%PDF-1.4\nNEW\n")
            ->assertCreated()
            ->assertJsonPath('data.cv_filename', 'foo.pdf');

        $this->assertSame("%PDF-1.4\nNEW\n", $this->get("/api/candidates/{$c->id}/cv")->assertOk()->streamedContent());
        $paths = Storage::disk('local')->allFiles('cvs/'.$c->id);
        $this->assertCount(1, $paths);
        $this->assertSame("%PDF-1.4\nNEW\n", Storage::disk('local')->get($paths[0]));
    }

    public function test_failed_write_does_not_drop_the_current_cv(): void
    {
        $c = Candidate::create(['full_name' => 'A']);
        $this->actingAs($this->hr());
        $good = "%PDF-1.4\nkeep\n";
        $this->upload($c->id, 'giu.pdf', $good)->assertCreated();

        $fake = Storage::disk('local');
        $mock = Mockery::mock($fake)->makePartial();
        $mock->shouldReceive('putFileAs')->once()->andReturn(false);
        Storage::set('local', $mock);

        $this->upload($c->id, 'moi.pdf', "%PDF-1.4\nnew\n")
            ->assertStatus(422)
            ->assertJsonPath('errors.file.0', 'Không lưu được file CV.');

        Storage::set('local', $fake);
        $this->assertSame($c->id.'/giu.pdf', $c->fresh()->cv_path);
        $this->assertSame($good, $this->get("/api/candidates/{$c->id}/cv")->assertOk()->streamedContent());
        $this->assertSame(1, AuditLog::where('action', 'candidates.cv_upload')->where('subject_id', $c->id)->count());
    }

    public function test_staff_without_view_is_forbidden_and_view_without_edit_cannot_upload(): void
    {
        $c = Candidate::create(['full_name' => 'A']);
        $this->actingAs($this->hr());
        $this->upload($c->id, 'cv.pdf', "%PDF-1.4\nsecret\n")->assertCreated();

        $this->actingAs(User::factory()->create());
        $this->getJson("/api/candidates/{$c->id}/cv")->assertForbidden()->assertJsonPath('code', 'forbidden');
        $this->upload($c->id, 'khac.pdf', "%PDF-1.4\nkhac\n")->assertForbidden();
        $this->deleteJson("/api/candidates/{$c->id}/cv")->assertForbidden();

        $this->actingAs($this->userWithPerms(['candidates.view']));
        $res = $this->get("/api/candidates/{$c->id}/cv")->assertOk();
        $this->assertMatchesRegularExpression('/^inline\b/i', (string) $res->headers->get('Content-Disposition'));
        $this->upload($c->id, 'khac.pdf', "%PDF-1.4\nkhac\n")->assertForbidden();
        $this->deleteJson("/api/candidates/{$c->id}/cv")->assertForbidden();

        $this->assertSame(['cvs/'.$c->id.'/cv.pdf'], Storage::disk('local')->allFiles('cvs/'.$c->id));
    }

    private function assertServed(string $id, string $type, string $filename, string $body): void
    {
        $res = $this->get("/api/candidates/{$id}/cv")->assertOk();
        $disp = (string) $res->headers->get('Content-Disposition');
        $this->assertMatchesRegularExpression('/^inline\b/i', $disp);
        $this->assertStringNotContainsString('attachment', $disp);
        $this->assertSame($type, $res->headers->get('Content-Type'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        if (preg_match('/[^\x20-\x7e]/', $filename)) {
            $this->assertStringContainsString(rawurlencode($filename), $disp);
        } else {
            $this->assertStringContainsString($filename, $disp);
        }
        $this->assertSame($body, $res->streamedContent());
    }

    private function docxBytes(string $text): string
    {
        return $this->zipBytes(
            'word/document.xml',
            '<?xml version="1.0" encoding="UTF-8"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>'
            .htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8')
            .'</w:t></w:r></w:p></w:body></w:document>',
        );
    }

    private function zipBytes(string $entry, string $contents): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'cvzip');
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString($entry, $contents);
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        unlink($tmp);

        return $bytes;
    }

    public function test_utf16_text_cv_with_bom_is_accepted(): void
    {
        Storage::fake('local');
        $c = Candidate::create(['full_name' => 'Ứng Viên UTF16']);
        $body = "\xFF\xFE".mb_convert_encoding("Nguyễn Văn A\nData Analyst\nemail: a@example.com", 'UTF-16LE', 'UTF-8');
        $file = UploadedFile::fake()->createWithContent('cv-unicode.txt', $body);
        $this->actingAs(User::factory()->role('hr')->create())
            ->post("/api/candidates/{$c->id}/cv", ['file' => $file], ['Accept' => 'application/json'])->assertCreated();
    }
}

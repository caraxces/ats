<?php

namespace Tests\Feature\Recruiting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** POST /api/candidates/parse-cv-file: server rút chữ từ file CV (pdf/docx/txt) rồi parse như parse-cv. */
class CvParseFileTest extends TestCase
{
    use RefreshDatabase;

    /** TXT hợp lệ (tiếng Việt UTF-8, > 30 ký tự) — dùng chung cho test quyền/throttle. */
    private const TXT_CV = "NGUYỄN VĂN AN\r\nChuyên viên phân tích dữ liệu tại công ty ABC\r\nan.nguyen@example.com\r\n0912345678\r\n";

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.anthropic.key' => null]);
        Storage::fake('local');
        $this->actingAs(User::factory()->role('hr')->create());
    }

    private function postFile(UploadedFile $file)
    {
        return $this->post('/api/candidates/parse-cv-file', ['file' => $file], ['Accept' => 'application/json']);
    }

    /* ======================= Fixture helpers ======================= */

    /** Nối các object PDF và sinh xref/trailer đúng byte offset (entry 0 là free entry). */
    private function buildPdf(array $objects): string
    {
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= "$num 0 obj\n$body\nendobj\n";
        }
        $startxref = strlen($pdf);
        $size = count($objects) + 1;
        $pdf .= "xref\n0 $size\n0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }

        return $pdf."trailer\n<< /Size $size /Root 1 0 R >>\nstartxref\n$startxref\n%%EOF\n";
    }

    /** PDF thật tối giản chứa các dòng chữ (ASCII-only) — mỗi dòng một Tj + T*. */
    private function minimalPdf(array $lines): string
    {
        $esc = fn (string $s) => str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
        $content = 'BT /F1 14 Tf 72 720 Td 18 TL';
        foreach ($lines as $i => $line) {
            $content .= ($i === 0 ? ' ' : ' T* ').'('.$esc($line).') Tj';
        }
        $content .= ' ET';

        return $this->buildPdf([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>',
            4 => '<< /Length '.strlen($content)." >>\nstream\n".$content."\nendstream",
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ]);
    }

    /** PDF một trang không /Contents, không /Resources: smalot rút ra chuỗi rỗng → no_text. */
    private function blankPdf(): string
    {
        return $this->buildPdf([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>',
        ]);
    }

    /** DOCX thật (zip): [Content_Types].xml là entry đầu tiên để finfo nhận đúng wordprocessingml. */
    private function makeDocx(array $bodyParagraphs, array $headerParagraphs = []): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        $zip = new \ZipArchive;
        $zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

        $p = fn (string $s) => '<w:p><w:r><w:t>'.htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8').'</w:t></w:r></w:p>';

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            .'</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            .'</Relationships>');
        if ($headerParagraphs !== []) {
            $zip->addFromString('word/header1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
                .implode('', array_map($p, $headerParagraphs)).'</w:hdr>');
        }
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            .implode('', array_map($p, $bodyParagraphs)).'</w:body></w:document>');
        $zip->close();

        $bytes = (string) file_get_contents($tmp);
        unlink($tmp);

        return $bytes;
    }

    /* ======================= Tests ======================= */

    public function test_pdf_with_text_parses_candidate(): void
    {
        // (a) PDF thật có chữ → 200; email/phone tách được qua engine rules; response đủ trường.
        $pdf = $this->minimalPdf([
            'AN NGUYEN',
            'Senior Data Analyst at FPT Software',
            'Email an.nguyen@example.com - Phone 0901234567',
            '5 years of experience with SQL and Python',
        ]);

        $r = $this->postFile(UploadedFile::fake()->createWithContent('cv.pdf', $pdf))
            ->assertOk()
            ->assertJsonPath('engine', 'rules')
            ->assertJsonStructure([
                'candidate' => ['full_name', 'email', 'phone', 'current_title', 'current_company', 'years_experience', 'source', 'skills'],
                'engine', 'not_a_cv', 'build', 'text', 'text_chars',
            ]);

        $c = $r->json('candidate');
        $this->assertSame('AN NGUYEN', $c['full_name']);
        $this->assertSame('an.nguyen@example.com', $c['email']);
        $this->assertSame('0901234567', $c['phone']);
        $this->assertGreaterThanOrEqual(30, $r->json('text_chars'));
        $this->assertStringContainsString('an.nguyen@example.com', $r->json('text'));
        // (i) Route không bị candidates/{candidate} nuốt: chỉ controller mới trả key text_chars.
        $this->assertArrayHasKey('text_chars', $r->json());
    }

    public function test_docx_with_text_reads_header_and_body(): void
    {
        // (b) Email nằm ở header1.xml — extractor phải gộp cả header lẫn body.
        $bytes = $this->makeDocx(
            ['TRAN THI BICH', 'Ke toan tong hop tai cong ty MISA', 'Dien thoai 0901234567', '3 nam kinh nghiem vung SQL va Excel'],
            ['bich.tran@example.com - lien he']
        );

        $r = $this->postFile(UploadedFile::fake()->createWithContent('cv.docx', $bytes))
            ->assertOk()
            ->assertJsonPath('engine', 'rules');

        $this->assertStringContainsString('bich.tran@example.com', $r->json('text'));
        $this->assertStringContainsString('TRAN THI BICH', $r->json('text'));
        $this->assertSame('bich.tran@example.com', $r->json('candidate.email'));
    }

    public function test_txt_with_text_returns_normalized_content(): void
    {
        // (c) Extractor chuẩn hoá \r\n → \n rồi trim; text_chars là tổng ký tự sau xử lý.
        $expected = trim(str_replace("\r\n", "\n", self::TXT_CV));

        $r = $this->postFile(UploadedFile::fake()->createWithContent('cv.txt', self::TXT_CV))
            ->assertOk()
            ->assertJsonPath('engine', 'rules');

        $this->assertSame($expected, $r->json('text'));
        $this->assertSame(mb_strlen($expected), $r->json('text_chars'));
    }

    public function test_blank_pdf_returns_no_text(): void
    {
        // (d) PDF không có /Contents → rút được 0 ký tự → no_text.
        $this->postFile(UploadedFile::fake()->createWithContent('blank.pdf', $this->blankPdf()))
            ->assertStatus(422)
            ->assertJsonPath('code', 'no_text');
    }

    public function test_renamed_and_broken_files_are_rejected(): void
    {
        // (e) Đuôi file ngoài danh sách: rule extensions (Laravel 13 so đuôi từ tên gốc client) bắt ngay.
        $this->postFile(UploadedFile::fake()->createWithContent('cv.exe', $this->minimalPdf(['AN NGUYEN', 'an.nguyen@example.com 0901234567 nam kinh nghiem SQL'])))
            ->assertStatus(422)
            ->assertJsonPath('errors.file.0', 'Chỉ nhận file CV dạng .pdf, .docx hoặc .txt.');

        // Văn bản thuần đổi đuôi .pdf: qua được validator (đuôi .pdf hợp lệ)
        // nhưng extractor thấy thiếu magic "%PDF-" → pdf_invalid.
        $this->postFile(UploadedFile::fake()->createWithContent('cv.pdf', 'day la van ban thuan khong phai pdf dau ca'))
            ->assertStatus(422)
            ->assertJsonPath('code', 'pdf_invalid');

        // Có magic %PDF- nhưng nội dung rác: qua validator, smalot ném lỗi → pdf_invalid.
        $this->postFile(UploadedFile::fake()->createWithContent('cv.pdf', '%PDF-1.4 rác không xref không object nào cả'))
            ->assertStatus(422)
            ->assertJsonPath('code', 'pdf_invalid');
    }

    public function test_file_over_15mb_is_rejected(): void
    {
        // (f) max:15360 (KB) — thông điệp tuỳ chỉnh của controller.
        $this->postFile(UploadedFile::fake()->create('cv.pdf', 15 * 1024 + 1))
            ->assertStatus(422)
            ->assertJsonPath('errors.file.0', 'File CV tối đa 15 MB.');
    }

    public function test_forbidden_without_candidates_create_permission(): void
    {
        // (g) Chỉ có candidates.view → middleware perm:candidates,create chặn 403.
        $this->actingAs($this->userWithPerms(['candidates.view']));
        $this->postFile(UploadedFile::fake()->createWithContent('cv.txt', self::TXT_CV))
            ->assertForbidden();
    }

    public function test_throttled_after_30_requests_per_minute(): void
    {
        // (h) Khoá throttle "parse-cv" (dùng chung với /api/candidates/parse-cv): 30 lần đầu 200, lần 31 → 429.
        for ($i = 0; $i < 30; $i++) {
            $this->postFile(UploadedFile::fake()->createWithContent('cv.txt', self::TXT_CV))->assertOk();
        }
        $this->postFile(UploadedFile::fake()->createWithContent('cv.txt', self::TXT_CV))->assertStatus(429);
    }

    public function test_temp_files_are_deleted_after_success_and_failure(): void
    {
        // (j) File tạm trong tmp/parse-cv phải bị xoá kể cả khi extract lỗi (finally).
        $this->postFile(UploadedFile::fake()->createWithContent('cv.txt', self::TXT_CV))->assertOk();
        $this->postFile(UploadedFile::fake()->createWithContent('blank.pdf', $this->blankPdf()))->assertStatus(422);

        $this->assertSame([], Storage::disk('local')->files('tmp/parse-cv'));
    }
}

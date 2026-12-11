<?php

namespace Tests\Feature\Recruiting;

use App\Services\CvParser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * TDD cho bộ quy tắc đọc CV mới: mã hoá manifest kỳ vọng của 29 fixture (tests/Fixtures/cv).
 * Gọi trực tiếp CvParser::rules() — không qua HTTP, không cần DB, không cần key AI.
 * Test mã hoá hành vi MONG MUỐN; rules hiện tại fail nhiều case là đúng (baseline TDD).
 */
class CvParserRulesTest extends TestCase
{
    /**
     * Manifest kỳ vọng — data provider duy nhất chứa toàn bộ 28 fixture CV (13 cũ + 15 mới, bỏ 11-jd).
     * years_experience: float = giá trị chính xác; [min, max] = khoảng chấp nhận; null = không xác định.
     *
     * @return array<string, array{0: string, 1: string, 2: array{full_name: ?string, email: ?string, phone: ?string, current_title: ?string, current_company: ?string, years_experience: float|array{0: float, 1: float}|null, source: ?string, skills: list<string>}}>
     */
    public static function cvProvider(): array
    {
        return [
            '01-topcv-ke-toan' => ['01-topcv-ke-toan.txt', 'TopCV-NguyenThiThuHang.pdf', [
                'full_name' => 'Nguyễn Thị Thu Hằng',
                'email' => 'hang.nguyen88@example.com',
                'phone' => '0912345678',
                'current_title' => 'Kế toán trưởng',
                'current_company' => 'Công ty TNHH Bảo An',
                'years_experience' => [8.4, 8.9],
                'source' => 'TopCV',
                'skills' => ['Excel', 'Word', 'MISA', 'Power BI'],
            ]],
            '02-topcv-pdf-dinh' => ['02-topcv-pdf-dinh.txt', 'topcv_tranquocdung.pdf', [
                'full_name' => 'Trần Quốc Dũng',
                'email' => 'dung.tran.sales@example.com',
                'phone' => '0909876543',
                'current_title' => 'Nhân viên bán hàng',
                'current_company' => 'Công ty ABC',
                'years_experience' => [7.0, 9.5],
                'source' => 'TopCV',
                'skills' => ['Excel', 'Tiếng Anh', 'SEO'],
            ]],
            '03-vietnamworks-marketing' => ['03-vietnamworks-marketing.txt', 'VietnamWorks-LePhuongThao.pdf', [
                'full_name' => 'Le Phuong Thao',
                'email' => 'thaole.mkt@example.com',
                'phone' => '0918222333',
                'current_title' => 'Senior Marketing Executive',
                'current_company' => 'Shopee',
                'years_experience' => [7.0, 9.0],
                'source' => 'VietnamWorks',
                'skills' => ['SEO', 'SEM', 'Google Ads', 'Facebook Ads', 'Content Marketing'],
            ]],
            '04-linkedin-backend' => ['04-linkedin-backend.txt', 'LinkedIn-MinhDucNguyen.pdf', [
                'full_name' => 'Minh Duc Nguyen',
                'email' => 'duc.nguyen.dev@example.com',
                'phone' => '0936555111',
                'current_title' => 'Backend Engineer',
                'current_company' => 'FPT Software',
                'years_experience' => [7.5, 9.5],
                'source' => 'LinkedIn',
                'skills' => ['SQL', 'Java', 'Docker', 'Kubernetes', 'AWS', 'Git'],
            ]],
            '05-canva-hai-cot' => ['05-canva-hai-cot.txt', 'cv-canva-2024.pdf', [
                'full_name' => 'NGUYEN THI MAI LINH',
                'email' => 'linh.mai@example.com',
                'phone' => '0909123456',
                'current_title' => 'Nhan vien kinh doanh',
                'current_company' => 'Cong ty TNHH Song Viet',
                'years_experience' => 3.0,
                'source' => null,
                'skills' => ['Excel', 'Power BI', 'Tiếng Anh'],
            ]],
            '06-itviec-frontend' => ['06-itviec-frontend.txt', 'ITviec-PhamTuanKiet-CV.pdf', [
                'full_name' => 'Pham Tuan Kiet',
                'email' => 'kiet.pham.dev@example.com',
                'phone' => '0977111222',
                'current_title' => 'Frontend Developer',
                'current_company' => 'KMS Technology',
                'years_experience' => [5.2, 7.0],
                'source' => 'ITviec',
                'skills' => ['JavaScript', 'TypeScript', 'React', 'Vue', 'HTML', 'CSS', 'Git'],
            ]],
            '07-careerviet-nhansu' => ['07-careerviet-nhansu.txt', 'CareerViet_DoHaiYen.pdf', [
                'full_name' => 'Đỗ Hải Yến',
                'email' => 'yen.do.hr@example.com',
                'phone' => '0938456789',
                'current_title' => 'Nhân viên nhân sự',
                'current_company' => 'Công ty CP Đầu tư Sài Gòn',
                'years_experience' => 5.0,
                'source' => 'CareerViet',
                'skills' => ['Excel', 'Word'],
            ]],
            '08-ho-va-ten-nhan' => ['08-ho-va-ten-nhan.txt', 'syll-lethi-myduyen.pdf', [
                'full_name' => 'Lê Thị Mỹ Duyên',
                'email' => 'myduyen.le@example.com',
                'phone' => '02439345678',
                'current_title' => 'Nhân viên kế toán',
                'current_company' => 'Công ty TNHH Minh Phát',
                'years_experience' => 3.0,
                'source' => null,
                'skills' => ['Excel', 'MISA', 'Kế toán'],
            ]],
            '09-full-name-tieng-anh' => ['09-full-name-tieng-anh.txt', 'resume-john-carter.pdf', [
                'full_name' => 'John Carter',
                'email' => 'john.carter.vn@example.com',
                'phone' => '0905678901',
                'current_title' => 'Sales Manager',
                'current_company' => 'CBRE Vietnam',
                'years_experience' => 7.0,
                'source' => null,
                'skills' => ['Salesforce', 'Excel'],
            ]],
            '10-ten-in-hoa-co-dau' => ['10-ten-in-hoa-co-dau.txt', 'cv-dangquocbao.pdf', [
                'full_name' => 'ĐẶNG QUỐC BẢO',
                'email' => 'bao.dang.analytics@example.com',
                'phone' => '0966234567',
                'current_title' => 'Chuyên viên phân tích dữ liệu',
                'current_company' => 'Ngân hàng ABC',
                'years_experience' => [5.7, 7.5],
                'source' => null,
                'skills' => ['SQL', 'Python', 'Power BI', 'Excel'],
            ]],
            '12-sinh-vien-moi-ra-truong' => ['12-sinh-vien-moi-ra-truong.txt', 'cv-vu-ngoc-anh.pdf', [
                'full_name' => 'Vũ Ngọc Anh',
                'email' => 'ngocanh.vu@example.com',
                'phone' => '0988765432',
                'current_title' => null,
                'current_company' => null,
                'years_experience' => null,
                'source' => null,
                'skills' => ['Excel', 'PowerPoint', 'Tiếng Anh'],
            ]],
            '13-nhieu-so-gay-nhieu' => ['13-nhieu-so-gay-nhieu.txt', 'cv-tran-van-hung.pdf', [
                'full_name' => 'Trần Văn Hùng',
                'email' => 'hung.tran.kt@example.com',
                'phone' => '0913246810',
                'current_title' => 'Kế toán viên',
                'current_company' => 'Công ty TNHH An Phú',
                'years_experience' => 6.0,
                'source' => null,
                'skills' => ['Kế toán', 'Excel', 'MISA'],
            ]],
            '14-kinh-nghiem-chong-lan' => ['14-kinh-nghiem-chong-lan.txt', 'sarah-nguyen-cv.pdf', [
                'full_name' => 'Sarah Nguyen',
                'email' => 'sarah.nguyen@example.com',
                'phone' => '0901234567',
                'current_title' => 'Senior Data Analyst',
                'current_company' => 'Kantar',
                'years_experience' => 5.5,
                'source' => null,
                'skills' => ['SQL', 'Tableau', 'Excel'],
            ]],
            '15-ten-4-chu-tach-dong' => ['15-ten-4-chu-tach-dong.txt', 'cv-nguyen-ngoc-vy-thao.pdf', [
                'full_name' => 'NGUYEN NGOC VY THAO',
                'email' => 'thao.nguyen@example.vn',
                'phone' => '0913456222',
                'current_title' => 'Chuyen vien phan tich du lieu',
                'current_company' => 'Cong ty TNHH So Lieu Viet',
                'years_experience' => [6.0, 7.5],
                'source' => null,
                'skills' => ['SQL', 'Power BI', 'Excel'],
            ]],
            '16-ten-ket-thuc-vien' => ['16-ten-ket-thuc-vien.txt', 'cv-vo-vuong-khanh-vien.pdf', [
                'full_name' => 'VÕ VƯƠNG KHÁNH VIÊN',
                'email' => 'vien.vo@example.com',
                'phone' => '0908111333',
                'current_title' => 'Chuyên viên nhân sự',
                'current_company' => 'Công ty CP Viễn Thông Xanh',
                'years_experience' => [5.3, 6.9],
                'source' => null,
                'skills' => ['Excel', 'Word'],
            ]],
            '17-ten-truoc-bigram-chuc-danh' => ['17-ten-truoc-bigram-chuc-danh.txt', 'cv-nguyen-thi-hoa.pdf', [
                'full_name' => 'Nguyen Thi Hoa',
                'email' => 'hoa.nguyen@example.vn',
                'phone' => '0945222111',
                'current_title' => 'Nhan vien kinh doanh',
                'current_company' => 'Cong ty TNHH Thuong Mai An Phat',
                'years_experience' => [3.9, 5.2],
                'source' => null,
                'skills' => ['Excel', 'Tiếng Anh'],
            ]],
            '18-linkedin-en' => ['18-linkedin-en.txt', 'linkedin-minhanhtran.pdf', [
                'full_name' => 'Minh Anh Tran',
                'email' => 'minhanh.tran@example.com',
                'phone' => '0909888777',
                'current_title' => 'Senior Data Analyst',
                'current_company' => 'Nielsen Vietnam',
                'years_experience' => [7.8, 9.9],
                'source' => 'LinkedIn',
                'skills' => ['SQL', 'Tableau'],
            ]],
            '19-linkedin-vi' => ['19-linkedin-vi.txt', 'linkedin-vominhduc.pdf', [
                'full_name' => 'VÕ MINH ĐỨC',
                'email' => 'duc.vo@example.vn',
                'phone' => '0914555666',
                'current_title' => 'Nhân viên phân tích dữ liệu',
                'current_company' => 'CÔNG TY TNHH Phân Tích Việt',
                'years_experience' => [5.2, 7.5],
                'source' => 'LinkedIn',
                'skills' => ['SQL', 'Power BI'],
            ]],
            '20-ten-cach-khoang' => ['20-ten-cach-khoang.txt', 'cv-nguyen-van-a.pdf', [
                'full_name' => 'NGUYỄN VĂN A',
                'email' => 'vana.nguyen@example.vn',
                'phone' => '0909222333',
                'current_title' => 'Chuyên viên kế toán',
                'current_company' => 'Công ty TNHH Kế Toán X',
                'years_experience' => [5.3, 6.9],
                'source' => null,
                'skills' => ['Excel', 'MISA', 'Kế toán'],
            ]],
            '21-ten-sau-nhan-ho-ten' => ['21-ten-sau-nhan-ho-ten.txt', 'cv-tran-minh-quan.pdf', [
                'full_name' => 'Trần Minh Quân',
                'email' => 'quan.tran@example.com',
                'phone' => '0918333444',
                'current_title' => 'Nhân viên kinh doanh',
                'current_company' => 'Công ty CP Bất Động Sản Xanh',
                'years_experience' => [4.2, 5.6],
                'source' => null,
                'skills' => ['Excel', 'Tiếng Anh'],
            ]],
            '22-ten-tu-ten-file' => ['22-ten-tu-ten-file.txt', 'CV_NguyenVanA_DataAnalyst.pdf', [
                'full_name' => 'Nguyen Van A',
                'email' => 'nguyenvana@example.com',
                'phone' => '0933555666',
                'current_title' => 'Data Analyst',
                'current_company' => 'Công ty TNHH DataHouse',
                'years_experience' => [3.6, 4.9],
                'source' => null,
                'skills' => ['SQL', 'Power BI', 'Excel'],
            ]],
            '23-headline-duoi-ten' => ['23-headline-duoi-ten.txt', 'cv-le-hoang-bach.pdf', [
                'full_name' => 'Lê Hoàng Bách',
                'email' => 'bach.le@example.vn',
                'phone' => '0905111222',
                'current_title' => 'Content Creator (Specialist)',
                'current_company' => null,
                'years_experience' => null,
                'source' => null,
                'skills' => ['Premiere', 'CapCut', 'Photoshop'],
            ]],
            '24-desired-position' => ['24-desired-position.txt', 'cv-ngo-thanh-truc.pdf', [
                'full_name' => 'Ngô Thanh Trúc',
                'email' => 'truc.ngo@example.com',
                'phone' => '0917222888',
                'current_title' => 'Senior Business Analyst',
                'current_company' => null,
                'years_experience' => null,
                'source' => null,
                'skills' => ['SQL', 'Excel', 'Jira'],
            ]],
            '25-work-experience-pipe' => ['25-work-experience-pipe.txt', 'cv-pham-gia-han.pdf', [
                'full_name' => 'Phạm Gia Hân',
                'email' => 'han.pham@example.vn',
                'phone' => '0944666777',
                'current_title' => 'Chuyên viên SEO',
                'current_company' => 'Công ty TNHH Blue Ocean',
                'years_experience' => [6.4, 7.9],
                'source' => null,
                'skills' => ['SEO', 'Google Ads', 'Excel'],
            ]],
            '26-experiences-paren' => ['26-experiences-paren.txt', 'cv-do-minh-tuan.pdf', [
                'full_name' => 'Đỗ Minh Tuấn',
                'email' => 'tuan.do@example.com',
                'phone' => '0902888999',
                'current_title' => 'Chuyên viên tài chính',
                'current_company' => 'Tập đoàn Sun Group',
                'years_experience' => [6.9, 8.4],
                'source' => null,
                'skills' => ['Excel', 'SAP'],
            ]],
            '27-qua-trinh-cong-tac' => ['27-qua-trinh-cong-tac.txt', 'cv-trinh-thu-ha.pdf', [
                'full_name' => 'Trịnh Thu Hà',
                'email' => 'ha.trinh@example.vn',
                'phone' => '0919888000',
                'current_title' => 'Chuyên viên phân tích',
                'current_company' => 'CÔNG TY CP CHỨNG KHOÁN RỒNG VIỆT',
                'years_experience' => [7.5, 9.0],
                'source' => null,
                'skills' => ['Excel', 'SQL'],
            ]],
            '28-employment-history' => ['28-employment-history.txt', 'cv-hoang-anh-tuan.pdf', [
                'full_name' => 'Hoàng Anh Tuấn',
                'email' => 'tuan.hoang@example.com',
                'phone' => '0906777888',
                'current_title' => 'Sales Team Lead',
                'current_company' => 'Viettel Store',
                'years_experience' => [4.0, 4.4],
                'source' => null,
                'skills' => ['Excel', 'Tiếng Anh'],
            ]],
            '29-professional-experience-now' => ['29-professional-experience-now.txt', 'cv-bui-thuy-dung.pdf', [
                'full_name' => 'Bùi Thùy Dung',
                'email' => 'dung.bui@example.vn',
                'phone' => '0935999000',
                'current_title' => 'Marketing Executive',
                'current_company' => 'VNG Corporation',
                'years_experience' => [6.5, 8.0],
                'source' => null,
                'skills' => ['Google Ads', 'TikTok Ads', 'SEO'],
            ]],
        ];
    }

    /** Mỗi (fixture, skill phải chứa) một dataset — sinh ra từ manifest để đếm lỗi theo skill. */
    public static function skillProvider(): iterable
    {
        foreach (self::cvProvider() as $key => [$fixture, $filename, $expected]) {
            foreach ($expected['skills'] as $skill) {
                yield "{$key} → {$skill}" => [$fixture, $filename, $skill];
            }
        }
    }

    /** Chạy rules() trên một fixture với tên file gốc theo manifest. */
    private function parseFixture(string $fixture, string $filename): array
    {
        $text = file_get_contents(base_path("tests/Fixtures/cv/{$fixture}"));
        $this->assertIsString($text, "Không đọc được fixture {$fixture}");

        return (new CvParser)->rules($text, $filename);
    }

    #[DataProvider('cvProvider')]
    public function test_full_name(string $fixture, string $filename, array $expected): void
    {
        $c = $this->parseFixture($fixture, $filename)['candidate'];
        $this->assertSame($expected['full_name'], $c['full_name']);
    }

    #[DataProvider('cvProvider')]
    public function test_email(string $fixture, string $filename, array $expected): void
    {
        $c = $this->parseFixture($fixture, $filename)['candidate'];
        $this->assertSame($expected['email'], $c['email']);
    }

    #[DataProvider('cvProvider')]
    public function test_phone(string $fixture, string $filename, array $expected): void
    {
        $c = $this->parseFixture($fixture, $filename)['candidate'];
        $this->assertSame($expected['phone'], $c['phone']);
    }

    #[DataProvider('cvProvider')]
    public function test_current_title(string $fixture, string $filename, array $expected): void
    {
        $c = $this->parseFixture($fixture, $filename)['candidate'];
        $this->assertSame($expected['current_title'], $c['current_title']);
    }

    #[DataProvider('cvProvider')]
    public function test_current_company(string $fixture, string $filename, array $expected): void
    {
        $c = $this->parseFixture($fixture, $filename)['candidate'];
        $this->assertSame($expected['current_company'], $c['current_company']);
    }

    #[DataProvider('cvProvider')]
    public function test_source(string $fixture, string $filename, array $expected): void
    {
        $c = $this->parseFixture($fixture, $filename)['candidate'];
        $this->assertSame($expected['source'], $c['source']);
    }

    #[DataProvider('cvProvider')]
    public function test_years_experience(string $fixture, string $filename, array $expected): void
    {
        $years = $this->parseFixture($fixture, $filename)['candidate']['years_experience'];
        $want = $expected['years_experience'];
        if ($want === null) {
            $this->assertNull($years);
        } elseif (is_array($want)) {
            // Khoảng chấp nhận cho số năm tính từ mốc ngày (phụ thuộc ngày chạy test).
            $this->assertIsNumeric($years);
            $this->assertGreaterThanOrEqual($want[0], (float) $years);
            $this->assertLessThanOrEqual($want[1], (float) $years);
        } else {
            $this->assertSame($want, $years);
        }
    }

    #[DataProvider('skillProvider')]
    public function test_skills_contains(string $fixture, string $filename, string $skill): void
    {
        $skills = $this->parseFixture($fixture, $filename)['candidate']['skills'];
        $this->assertContains($skill, $skills);
    }

    public function test_skills_not_contains(): void
    {
        // "Java" thật phải nhận (04) nhưng "JavaScript" không được sinh ra "Java" (06) và ngược lại.
        $this->assertNotContains('JavaScript',
            $this->parseFixture('04-linkedin-backend.txt', 'LinkedIn-MinhDucNguyen.pdf')['candidate']['skills']);
        $this->assertNotContains('Java',
            $this->parseFixture('06-itviec-frontend.txt', 'ITviec-PhamTuanKiet-CV.pdf')['candidate']['skills']);
        // JD không phải CV → skills rỗng.
        $this->assertSame([],
            $this->parseFixture('11-jd-tin-tuyen-dung.txt', 'jd-ke-toan.pdf')['candidate']['skills']);
    }

    public function test_not_a_cv(): void
    {
        // Fixture 11 là JD tiếng Việt → gắn cờ not_a_cv và xoá trắng mọi trường candidate.
        $r = $this->parseFixture('11-jd-tin-tuyen-dung.txt', 'jd-ke-toan.pdf');
        $this->assertTrue($r['not_a_cv']);
        foreach (['full_name', 'email', 'phone', 'current_title', 'current_company', 'years_experience', 'source'] as $k) {
            $this->assertNull($r['candidate'][$k], "candidate.{$k} phải null với JD");
        }
        $this->assertSame([], $r['candidate']['skills']);

        // CV thường thì không được gắn cờ not_a_cv.
        $this->assertFalse($this->parseFixture('01-topcv-ke-toan.txt', 'TopCV-NguyenThiThuHang.pdf')['not_a_cv']);
        $this->assertFalse($this->parseFixture('12-sinh-vien-moi-ra-truong.txt', 'cv-vu-ngoc-anh.pdf')['not_a_cv']);
    }

    /** Qua parse() (không phải rules() trực tiếp): parse() clean() trước rules() — regression guard
     * cho bug tên cách khoảng mất dấu hiệu ngăn từ (2+ space) trên production path. */
    public function test_parse_path_joins_spaced_letters_name(): void
    {
        config(['services.anthropic.key' => null]); // deterministic: ép engine rules, không gọi AI
        $text = file_get_contents(base_path('tests/Fixtures/cv/20-ten-cach-khoang.txt'));
        $this->assertIsString($text);
        $r = (new CvParser)->parse($text, 'cv-nguyen-van-a.pdf');
        $this->assertSame('rules', $r['engine']);
        $this->assertSame('NGUYỄN VĂN A', $r['candidate']['full_name']);
    }

    /** 500KB một dòng duy nhất (PDF dính liền) — rules() phải xử lý < 200ms. */
    public function test_rules_500kb_single_line_under_200ms(): void
    {
        // Spec gốc ghi 5200 lần nhưng chuỗi đơn vị chỉ 86 bytes → 447KB < 500KB (assertion size tự fail).
        // 6000 lần = 516.000 bytes > 500KiB, giữ nguyên intent của test.
        $text = str_repeat('CURRICULUM VITAE Nguyen Van A Nhan vien kinh doanh tai Cong ty TNHH ABC 01/2020 - nay ', 6000);
        $this->assertGreaterThan(500 * 1024, strlen($text));
        $t = microtime(true);
        (new CvParser)->rules($text, 'cv.pdf');
        $this->assertLessThan(0.2, microtime(true) - $t, 'rules() trên input 500KB một dòng phải < 200ms');
    }
}

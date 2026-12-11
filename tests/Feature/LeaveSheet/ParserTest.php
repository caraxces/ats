<?php

namespace Tests\Feature\LeaveSheet;

use App\Services\LeaveSheet\Parser;
use Tests\TestCase;

/** Bộ phân tích dòng Form: serial của API lẫn chuỗi CSV, mọi nhánh xếp loại. Dữ liệu GIẢ. */
class ParserTest extends TestCase
{
    use SheetFake;

    private function parse(array $o = []): array
    {
        return Parser::parseRow('Form Responses', self::formRow($o), Parser::columns(self::HEADER), 2);
    }

    /** Dòng như bản CSV xuất từ Sheet (giá trị đã định dạng). */
    private function parseCsv(array $o = []): array
    {
        $o += ['ts' => '10/20/2026 8:30:00', 'sd' => '11/2/2026', 'ed' => '11/2/2026', 'st' => '8:00:00 AM', 'et' => '5:00:00 PM',
            'total' => '1', 'paid' => '1', 'unpaid' => '0'];

        return $this->parse($o);
    }

    public function test_serial_and_formatted_values_give_same_result_and_key(): void
    {
        $a = $this->parse();
        $b = $this->parseCsv();
        foreach (['submitted_at', 'start_date', 'end_date', 'start_time', 'end_time', 'type_key', 'days', 'paid_days'] as $k) {
            $this->assertSame($a[$k], $b[$k], $k);
        }
        $this->assertSame('2026-10-20 08:30:00', $a['submitted_at']);
        $this->assertSame(['2026-11-02', '08:00', '17:00'], [$a['start_date'], $a['start_time'], $a['end_time']]);
        $this->assertSame($a['hash'], $b['hash']); // đổi nguồn API ↔ CSV không bị coi là "sửa đơn"
        $rows = [self::HEADER, self::formRow(), self::formRow(['ts' => '10/20/2026 8:30:00'])];
        $keys = Parser::keysFor('Form Responses', $rows);
        $this->assertNotSame($keys[2], $keys[3]); // trùng thời điểm + email → dòng sau có hậu tố
        $this->assertSame(Parser::sourceKey('Form Responses', Parser::dateTime('10/20/2026 8:30:00'), 'AN@example.com'), $keys[2]);
    }

    public function test_year_typo_is_corrected_and_flagged(): void
    {
        // Gửi 07/01/2026, ghi nhầm ngày nghỉ 07/01/2025 → sửa sang 2026.
        $p = $this->parseCsv(['ts' => '1/7/2026 8:14:43', 'sd' => '1/7/2025', 'ed' => '1/7/2025']);
        $this->assertSame(['2026-01-07', '2026-01-07'], [$p['start_date'], $p['end_date']]);
        $this->assertStringContainsString('đã sửa sang năm 2026', implode(' ', $p['warnings']));

        // Chỉ ngày bắt đầu nhầm năm, ngày kết thúc đúng → giữ ngày kết thúc.
        $p = $this->parseCsv(['ts' => '1/2/2026 9:00:00', 'sd' => '1/5/2025', 'ed' => '1/6/2026']);
        $this->assertSame(['2026-01-05', '2026-01-06'], [$p['start_date'], $p['end_date']]);

        // Đơn cũ thật (gửi 2025 cho ngày 2025) và đơn đăng ký trước vài tháng: không đụng.
        $p = $this->parseCsv(['ts' => '1/22/2025 11:26:00', 'sd' => '1/23/2025', 'ed' => '1/24/2025']);
        $this->assertSame(['2025-01-23', '2025-01-24'], [$p['start_date'], $p['end_date']]);
        $p = $this->parseCsv(['ts' => '10/20/2026 8:00:00', 'sd' => '2/10/2027', 'ed' => '2/12/2027']);
        $this->assertSame('2027-02-10', $p['start_date']);
        $this->assertStringNotContainsString('đã sửa', implode(' ', $p['warnings']));

        // Khoảng nghỉ dài bất thường chỉ cảnh báo.
        $p = $this->parseCsv(['ts' => '1/19/2025 23:42:41', 'sd' => '1/20/2025', 'ed' => '4/15/2025']);
        $this->assertStringContainsString('dài hơn 2 tháng', implode(' ', $p['warnings']));
    }

    public function test_value_helpers(): void
    {
        $this->assertSame('2026-01-02', Parser::date('1/2/2026'));
        $this->assertSame('2025-01-20', Parser::date('20/01/2025', $flip));
        $this->assertTrue($flip);
        $this->assertSame('2025-02-03', Parser::date('03/02/2025')); // gõ tay kiểu Việt Nam (Sheet giữ là chữ)
        $this->assertSame('2026-02-23', Parser::date('02/23/2026'));
        $this->assertSame('2026-01-02', Parser::date(46024));
        $this->assertNull(Parser::date('không rõ'));
        $this->assertSame('07:00', Parser::time('7:00:00 AM'));
        $this->assertSame('16:00', Parser::time('4:00:00 PM'));
        $this->assertSame('12:00', Parser::time('12:00:00 AM')); // chọn nhầm AM: là 12 giờ trưa
        $this->assertSame('12:00', Parser::time(0.0));
        $this->assertSame('12:00', Parser::time('12:00:00 PM'));
        $this->assertSame('13:30', Parser::time(0.5625));
        $this->assertSame('07:30', Parser::time('7h30'));
        $this->assertSame(2.0, Parser::num('02'));
        $this->assertSame(0.5, Parser::num('0,5'));
        $this->assertNull(Parser::num(''));
        $this->assertSame('VNM-HD-004', Parser::code("\tvnm-HD-004 "));
        $this->assertSame(['a@example.com', 'b@gmail.com', 'boss@example.com'],
            Parser::emails('A@example.com; b@gmali.com', 'Boss <boss@example.com>, a@example.com'));
        $this->assertSame('2026-10-20 08:30:00', Parser::fromSerial(self::serial('2026-10-20 08:30:00'))->format('Y-m-d H:i:s'));
        $this->assertSame('Y', Parser::colLetter(24));
        $this->assertSame('AB', Parser::colLetter(27));
        $this->assertSame("'It''s'!A1", Parser::a1("It's", 'A1'));
    }

    public function test_columns_found_by_header_and_status_columns(): void
    {
        $h = self::HEADER;
        $h[25] = 'Trạng thái duyệt (HR)';
        $c = Parser::columns($h);
        $this->assertSame([0, 2, 10, 11, 17, 23, 22, 25], [$c['timestamp'], $c['code'], $c['paid'], $c['unpaid'], $c['paid_kind'], $c['approver'], $c['approver_alt'], $c['st_status']]);
    }

    public function test_annual_leave_and_mixed_paid_unpaid(): void
    {
        $p = $this->parse(['total' => 1.5, 'paid' => 1, 'unpaid' => 0.5, 'ed' => '2026-11-03']);
        $this->assertSame(['annual', 1.5, 1.0, 0.5], [$p['type_key'], $p['days'], $p['paid_days'], $p['unpaid_days']]);
        $this->assertSame(['sep@example.com'], $p['approvers']);
        $this->assertSame('Việc riêng', $p['reason']);

        // Chỉ có ngày không lương → unpaid
        $p = $this->parse(['total' => 1, 'paid' => 0, 'unpaid' => 1, 'unpaid_reason' => 'Bận việc gia đình', 'detail' => '']);
        $this->assertSame(['unpaid', 1.0, null, 1.0, 'Bận việc gia đình'], [$p['type_key'], $p['days'], $p['paid_days'], $p['unpaid_days'], $p['reason']]);

        // Tổng khác hưởng lương + không lương → cảnh báo, days = Tổng
        $p = $this->parse(['total' => 0.5, 'paid' => 0.5, 'unpaid' => 0.5]);
        $this->assertSame(0.5, $p['days']);
        $this->assertStringContainsString('khác hưởng lương', implode('|', $p['warnings']));
    }

    public function test_every_type_mapping_branch(): void
    {
        $cases = [
            'women_benefit' => [['kind' => 'Quyền lợi phụ nữ: Kinh  nguyệt', 'total' => 0, 'paid' => 0, 'women' => '90 phút/ngày PM'], 0.0],
            'women_benefit ' => [['kind' => 'Không', 'total' => 0, 'paid' => 0, 'women' => '30 phút/ngày AM'], 0.0],
            'sick' => [['kind' => 'BHXH-Bệnh (Pi)', 'total' => 3, 'paid' => 3], 3.0],
            'comp_off' => [['kind' => 'Nghỉ bù (NB)', 'total' => 1, 'paid' => 1], 1.0],
            'business_trip' => [['kind' => 'Công tác', 'total' => 7, 'paid' => 0, 'trip' => 7], 7.0],
            'business_trip ' => [['kind' => 'Không', 'total' => 0, 'paid' => 0, 'trip' => '02', 'trip_reason' => 'Hội nghị (HN)'], 2.0],
            'bereavement' => [['kind' => 'Nghiỉ tang chế', 'total' => 3, 'paid' => 3], 3.0],
            'unpaid' => [['kind' => 'Không', 'total' => 0.5, 'paid' => 0, 'unpaid' => 0.5], 0.5],
            'wfh' => [['kind' => 'Không', 'total' => 0, 'paid' => 0, 'other' => 'Làm việc tại nhà', 'sd' => '2026-11-02', 'ed' => '2026-11-04'], 3.0],
            'overtime' => [['kind' => 'Không', 'total' => 0, 'paid' => 0, 'ot_kind' => 'Cuối tuần (x2)', 'ot_hours' => 4, 'ot_pay' => 'Trả tiền ngoài giờ'], 0.0],
            'overtime ' => [['kind' => 'Nghỉ bù (NB)', 'total' => 0, 'paid' => 0, 'other' => 'Làm thêm giờ', 'ot_hours' => '2.5'], 0.0],
        ];
        foreach ($cases as $type => [$o, $days]) {
            $p = $this->parse($o);
            $this->assertSame(trim($type), $p['type_key'], $type.' '.json_encode($p['warnings']));
            $this->assertSame($days, $p['days'], $type);
        }
        $ot = $this->parse($cases['overtime'][0]);
        $this->assertSame([4.0, 'Trả tiền ngoài giờ', 'Cuối tuần (x2)'], [$ot['ot_hours'], $ot['ot_pay'], $ot['ot_kind']]);
        $this->assertSame('90 phút/ngày PM', $this->parse($cases['women_benefit'][0])['women']);
        // "Loại làm thêm" = "Khác" một mình là chọn nhầm → vẫn là phép năm
        $this->assertSame('annual', $this->parse(['ot_kind' => 'Khác'])['type_key']);
    }

    public function test_zero_day_annual_is_computed_from_dates_and_unknown_is_flagged(): void
    {
        $p = $this->parse(['total' => 0, 'paid' => 0, 'sd' => '2026-11-02', 'ed' => '2026-11-03']);
        $this->assertSame(['annual', 2.0, 2.0], [$p['type_key'], $p['days'], $p['paid_days']]);
        $this->assertStringContainsString('tự tính', implode('|', $p['warnings']));
        $half = $this->parse(['total' => 0, 'paid' => 0, 'st' => '08:00', 'et' => '12:00']);
        $this->assertSame(0.5, $half['days']);

        $u = $this->parse(['kind' => 'Không', 'total' => 0, 'paid' => 0]);
        $this->assertSame(['unpaid', 0.0], [$u['type_key'], $u['days']]);
        $this->assertStringContainsString('Không rõ loại nghỉ', implode('|', $u['warnings']));
        $odd = $this->parse(['kind' => 'Nghỉ đi chơi']);
        $this->assertStringContainsString('lạ', implode('|', $odd['warnings']));
    }

    public function test_approver_emails_from_alt_column_and_errors(): void
    {
        $p = $this->parse(['approver' => '', 'col22' => 'Sep <sep@example.com>; pho@example.com']);
        $this->assertSame(['sep@example.com', 'pho@example.com'], $p['approvers']);
        $none = $this->parse(['approver' => '', 'col22' => '']);
        $this->assertSame([], $none['approvers']);
        $this->assertStringContainsString('chỉ HR duyệt', implode('|', $none['warnings']));

        $this->assertNotNull($this->parse(['ts' => ''])['error']);
        $this->assertNotNull($this->parse(['sd' => 'mai'])['error']);
        $e = $this->parse(['sd' => '2026-11-05', 'ed' => '2026-11-02']);
        $this->assertSame('2026-11-05', $e['end_date']);
    }

    public function test_sheet_status_values(): void
    {
        $this->assertSame('approved', Parser::sheetStatus('Đã duyệt'));
        $this->assertSame('rejected', Parser::sheetStatus('Từ chối'));
        $this->assertSame('pending', Parser::sheetStatus('Chờ duyệt'));
        $this->assertNull(Parser::sheetStatus(''));
    }
}

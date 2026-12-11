<?php

namespace Tests\Feature\LeaveSheet;

use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\Google\GoogleApi;
use App\Services\LeaveSheet\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Google\GoogleConnectTest;

/**
 * Google Sheet giả (Http::fake) + dữ liệu GIẢ theo đúng cấu trúc Form "Time Off Request" (tiêu đề thật, người giả).
 * $this->tabs[tab] = các dòng (dòng 0 = tiêu đề); ghi qua values:batchUpdate được áp vào $this->tabs, lưu ở $this->writes.
 */
trait SheetFake
{
    protected array $tabs = [];

    protected array $writes = [];

    protected array $reads = [];

    protected array $sent = [];

    protected ?string $failWrites = null;

    protected Employee $an;

    protected Employee $binh;

    protected Employee $sep;

    protected User $hrUser;

    protected User $sepUser;

    public const SHEET_ID = 'FAKE_sheet_id_1234567890abcdef';

    public const HEADER = [
        'Timestamp', 'Email Address', 'Mã số nhân viên', 'Họ và tên nhân viên', 'Bộ phận', 'Ngày bắt đầu (MM/DD/YY)',
        'Thời gian bắt đầu  (HH:MM)', 'Ngày kết thúc (MM/DD/YY)', 'Thời gian kết thúc (HH:MM)',
        'Tổng số ngày nghỉ (bao gồm nghỉ hưởng lương và nghỉ không hưởng lương)', 'Số ngày nghỉ hưởng lương',
        'Số ngày nghỉ không hưởng lương', 'Số ngày công tác', 'Thời gian nghỉ quyền lợi phụ nữ', 'Loại làm thêm giờ',
        'Số giờ đăng kí làm thêm', 'Hình thức trả ngoài giờ', 'Nghỉ phép năm', 'Lý do nghỉ không hưởng lương (Po)',
        'Lý do công tác (CT)', 'Lý do khác', 'Diễn giải lý do cụ thể hơn:', 'Column 22', 'Email của cấp quản lý trực tiếp duyệt',
        'Column 24', 'Column 1', 'Column 2', 'Column 3', 'Column 4', 'Column 5',
    ];

    protected function setUpSheet(): void
    {
        $this->travelTo(CarbonImmutable::create(2026, 10, 21, 9, 0, 0, 'Asia/Ho_Chi_Minh'));
        LeaveType::seedDefaults();
        $this->sep = Employee::create(['full_name' => 'Sếp Giả', 'employee_code' => 'VNM-HD-900', 'status' => 'active', 'email' => 'sep@example.com']);
        $this->an = Employee::create(['full_name' => 'An Giả', 'employee_code' => 'VNM-HD-901', 'status' => 'active', 'email' => 'an@example.com']);
        $this->binh = Employee::create(['full_name' => 'Bình Giả', 'employee_code' => 'VNM-HD-902', 'status' => 'active']);
        $this->hrUser = User::factory()->role('hr')->create(['email' => 'hr@example.com']);
        $this->sepUser = User::factory()->role('manager')->create(['email' => 'sep.account@example.com', 'employee_id' => $this->sep->id]);
        GoogleConnectTest::connect($this->hrUser, ['sheets', 'gmail']);
        Settings::put([
            'spreadsheet_id' => self::SHEET_ID, 'tab_current' => 'Form Responses', 'tab_history' => 'Form Responses 2025',
            'sync_user_id' => $this->hrUser->id, 'cutover_at' => '2026-10-15 00:00:00', 'enabled' => true, 'writeback' => true,
        ]);
        $this->tabs = ['Form Responses' => [self::HEADER], 'Form Responses 2025' => [array_slice(self::HEADER, 0, 25)]];
        $this->fakeGoogle();
    }

    /** Số serial của Sheets cho một thời điểm giờ Việt Nam. */
    public static function serial(string $local): float
    {
        $t = CarbonImmutable::parse($local, 'UTC'); // giờ đồng hồ, không theo múi giờ lịch sử
        $base = CarbonImmutable::create(1899, 12, 30, 0, 0, 0, 'UTC');

        return $base->diffInSeconds($t) / 86400;
    }

    /** Một dòng Form (giá trị thô như API trả: ngày giờ là serial). */
    public static function formRow(array $o = []): array
    {
        $o += [
            'ts' => '2026-10-20 08:30:00', 'email' => 'an@example.com', 'code' => 'VNM-HD-901', 'name' => 'An Giả', 'dept' => 'MKT',
            'sd' => '2026-11-02', 'st' => '08:00', 'ed' => '2026-11-02', 'et' => '17:00', 'total' => 1, 'paid' => 1, 'unpaid' => 0,
            'trip' => '', 'women' => '', 'ot_kind' => '', 'ot_hours' => '', 'ot_pay' => '', 'kind' => 'Nghỉ phép năm (Pa)',
            'unpaid_reason' => '', 'trip_reason' => '', 'other' => '', 'detail' => 'Việc riêng', 'col22' => '', 'approver' => 'sep@example.com',
        ];
        $d = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? (int) round(self::serial($v)) : $v;
        $t = fn ($v) => is_string($v) && preg_match('/^\d{2}:\d{2}$/', $v) ? self::serial('1899-12-30 '.$v) : $v;
        $ts = is_string($o['ts']) && preg_match('/^\d{4}-/', $o['ts']) ? self::serial($o['ts']) : $o['ts'];

        return [$ts, $o['email'], $o['code'], $o['name'], $o['dept'], $d($o['sd']), $t($o['st']), $d($o['ed']), $t($o['et']),
            $o['total'], $o['paid'], $o['unpaid'], $o['trip'], $o['women'], $o['ot_kind'], $o['ot_hours'], $o['ot_pay'], $o['kind'],
            $o['unpaid_reason'], $o['trip_reason'], $o['other'], $o['detail'], $o['col22'], $o['approver']];
    }

    protected function fakeGoogle(): void
    {
        Http::fake(function (Request $r) {
            $url = $r->url();
            if (str_starts_with($url, GoogleApi::GMAIL)) {
                $this->sent[] = $r->data();

                return Http::response(['id' => 'msg-'.count($this->sent)]);
            }
            if (str_contains($url, '/values:batchUpdate')) {
                if ($this->failWrites) {
                    return Http::response(['error' => ['message' => $this->failWrites]], 500);
                }
                foreach ($r->data()['data'] as $d) {
                    $this->writes[] = [$d['range'], $d['values'][0][0]];
                    [$tab, $cell] = $this->splitRange($d['range']);
                    preg_match('/^([A-Z]+)(\d+)$/', $cell, $m);
                    $col = 0;
                    foreach (str_split($m[1]) as $ch) {
                        $col = $col * 26 + (ord($ch) - 64);
                    }
                    $row = (int) $m[2] - 1;
                    $this->tabs[$tab][$row] ??= [];
                    $this->tabs[$tab][$row] += array_fill(0, $col, '');
                    $this->tabs[$tab][$row][$col - 1] = $d['values'][0][0];
                }

                return Http::response(['totalUpdatedCells' => count($r->data()['data'])]);
            }
            if (preg_match('#/values/([^?]+)#', $url, $m)) {
                $range = rawurldecode($m[1]);
                $this->reads[] = $range;
                [$tab, $cells] = $this->splitRange($range);
                if (! isset($this->tabs[$tab])) {
                    return Http::response(['error' => ['message' => 'Unable to parse range: '.$range]], 400);
                }
                $rows = array_values($this->tabs[$tab]);
                if ($cells === '1:1') {
                    $rows = array_slice($rows, 0, 1);
                } elseif ($cells === 'A:B') {
                    $rows = array_map(fn ($r) => array_slice($r, 0, 2), $rows);
                }

                return Http::response(['range' => $range, 'values' => $rows]);
            }
            if (str_starts_with($url, GoogleApi::SHEETS.'/'.self::SHEET_ID.'?')) {
                return Http::response(['properties' => ['title' => 'Time Off (giả)'], 'sheets' => array_map(fn ($t) => ['properties' => [
                    'title' => $t, 'sheetId' => crc32($t), 'gridProperties' => ['rowCount' => 1000, 'columnCount' => count($this->tabs[$t][0])],
                ]], array_keys($this->tabs))]);
            }

            return Http::response(['error' => ['message' => 'not found '.$url]], 404);
        });
    }

    private function splitRange(string $range): array
    {
        preg_match("/^'((?:[^']|'')+)'(?:!(.+))?$/", $range, $m);

        return [str_replace("''", "'", $m[1]), $m[2] ?? ''];
    }

    protected function addRow(array $o = [], string $tab = 'Form Responses'): int
    {
        $this->tabs[$tab][] = self::formRow($o);

        return count($this->tabs[$tab]); // số dòng trên Sheet
    }
}

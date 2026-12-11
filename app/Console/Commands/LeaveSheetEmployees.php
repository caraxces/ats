<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\LeaveSheetRow;
use App\Services\LeaveSheet\Parser;
use App\Support\Audit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Tạo hồ sơ cho người có trong bảng phép năm của Sheet ("Annual Leave <năm>") nhưng chưa có trong hồ sơ nhân sự
 * VÀ còn đơn nghỉ chưa khớp (chạy sau hr:sync-leave-sheet), để đơn nghỉ của họ không bị bỏ lại. Mặc định trạng thái "Đã nghỉ" (danh sách nhân sự HR đang dùng không có họ),
 * kèm ghi chú để HR kiểm tra. Email lấy từ đơn Form của chính mã đó (chỉ email công ty).
 *
 *   php artisan hr:leave-sheet-employees --csv="Annual Leave 2026.csv" --csv="Annual Leave 2025.csv" [--status=left] [--dry-run]
 *   (file mới nhất trước: cùng mã thì lấy thông tin ở file đầu)
 */
class LeaveSheetEmployees extends Command
{
    protected $signature = 'hr:leave-sheet-employees
        {--csv=* : File CSV tab "Annual Leave <năm>" (nhiều file, mới nhất trước)}
        {--status=left : Trạng thái cho hồ sơ tạo mới: left | active | probation}
        {--domain=helidirect.com : Chỉ lấy email thuộc tên miền này}
        {--dry-run : Chỉ liệt kê, không tạo}';

    protected $description = 'Tạo hồ sơ nhân sự còn thiếu từ bảng phép năm trên Google Sheet';

    public function handle(): int
    {
        $status = (string) $this->option('status');
        if (! in_array($status, Employee::STATUSES, true)) {
            $this->error('--status phải là: '.implode(', ', Employee::STATUSES));

            return self::FAILURE;
        }
        $have = Employee::query()->pluck('employee_code')->map(fn ($c) => Parser::code($c))->filter()->flip();
        $found = [];
        foreach ((array) $this->option('csv') as $file) {
            if (! is_readable($file)) {
                $this->error('Không đọc được file: '.$file);

                return self::FAILURE;
            }
            foreach ($this->people($file) as $code => $p) {
                if (! isset($have[$code]) && ! isset($found[$code])) {
                    $found[$code] = $p;
                }
            }
        }
        if (! $found) {
            $this->info('Không thiếu hồ sơ nào.');

            return self::SUCCESS;
        }

        // Chỉ tạo cho mã còn đơn chưa khớp (người chỉ có trong bảng phép, không có đơn nào thì để HR tự quyết).
        $domain = '@'.strtolower((string) $this->option('domain'));
        $emails = [];
        $needed = [];
        foreach (LeaveSheetRow::query()->where('match_status', 'unmatched')->get(['emp_code', 'emp_email']) as $r) {
            $code = Parser::code($r->emp_code);
            if ($code && isset($found[$code])) {
                $needed[$code] = true;
                $mail = strtolower((string) $r->emp_email);
                if (str_ends_with($mail, $domain)) {
                    $emails[$code][$mail] = ($emails[$code][$mail] ?? 0) + 1;
                }
            }
        }
        $skipped = array_diff_key($found, $needed);
        $found = array_intersect_key($found, $needed);
        if ($skipped) {
            $this->line('Bỏ qua (có trong bảng phép nhưng không có đơn nào chưa khớp): '
                .implode(', ', array_map(fn ($c, $p) => "{$c} {$p['full_name']}", array_keys($skipped), $skipped)));
        }
        if (! $found) {
            $this->info('Không có đơn nào cần tạo hồ sơ.');

            return self::SUCCESS;
        }
        $taken = Employee::query()->whereNotNull('email')->pluck('email')->map(fn ($e) => strtolower($e))->flip();
        foreach ($found as $code => &$p) {
            $counts = $emails[$code] ?? [];
            arsort($counts);
            $mail = array_key_first($counts);
            $p['email'] = $mail && ! isset($taken[$mail]) ? $mail : null;
        }
        unset($p);

        $this->table(['Mã', 'Họ tên', 'Phòng ban', 'Chức danh', 'Ngày vào làm', 'Email', 'Nguồn'], array_map(fn ($c, $p) => [
            $c, $p['full_name'], $p['department'], $p['title'], $p['start_date'], $p['email'] ?? '—', $p['source'],
        ], array_keys($found), $found));
        if ($this->option('dry-run')) {
            $this->info('[CHẠY THỬ] Sẽ tạo '.count($found).' hồ sơ, trạng thái "'.$status.'".');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($found, $status) {
            foreach ($found as $code => $p) {
                $e = Employee::create([
                    'full_name' => $p['full_name'], 'employee_code' => $code, 'department' => $p['department'],
                    'title' => $p['title'], 'business_unit' => $p['business_unit'], 'start_date' => $p['start_date'],
                    'email' => $p['email'], 'status' => $status,
                    'note' => 'Tạo từ Google Sheet nghỉ phép ('.$p['source'].') ngày '.now()->format('d/m/Y')
                        .': có đơn nghỉ / bảng phép nhưng chưa có hồ sơ. HR kiểm tra lại trạng thái và thông tin.',
                ]);
                Audit::log('employees.create_from_leave_sheet', $e, ['employee_code' => $code, 'source' => $p['source']]);
            }
        });
        $this->info('Đã tạo '.count($found).' hồ sơ. Chạy lại hr:sync-leave-sheet để nhập các đơn trước đây chưa khớp.');

        return self::SUCCESS;
    }

    /** @return array<string, array<string, ?string>> mã → thông tin, từ hàng tiêu đề "Employee Code" */
    private function people(string $file): array
    {
        $fh = fopen($file, 'r');
        $rows = [];
        while (($r = fgetcsv($fh, null, ',', '"', '')) !== false) {
            $rows[] = $r;
        }
        fclose($fh);
        $out = [];
        $cols = null;
        $tab = pathinfo($file, PATHINFO_FILENAME);
        foreach ($rows as $r) {
            $h = array_map(fn ($v) => Parser::norm($v), $r);
            if ($cols === null) {
                if (($i = array_search('employee code', $h, true)) !== false) {
                    $find = fn (string $re) => collect($h)->search(fn ($t) => $t !== '' && preg_match($re, $t));
                    $cols = ['code' => $i, 'name' => $find('/^employee name/'), 'dept' => $find('/^dept/'),
                        'title' => $find('/^tit+le/'), 'bu' => $find('/^category/'), 'joined' => $find('/^joined/')];
                }

                continue;
            }
            $code = Parser::code(Parser::cell($r, $cols['code']));
            $name = Parser::str(Parser::cell($r, $cols['name'] === false ? null : $cols['name']));
            if (! $code || ! preg_match('/^[A-Z]+-HD-\d{3}$/', $code) || ! $name) {
                continue;
            }
            $get = fn (string $k) => $cols[$k] === false ? null : Parser::str(Parser::cell($r, $cols[$k]));
            $out[$code] = [
                'full_name' => $name, 'department' => $get('dept'), 'title' => $get('title'), 'business_unit' => $get('bu'),
                'start_date' => $cols['joined'] === false ? null : Parser::date(Parser::cell($r, $cols['joined'])),
                'source' => $tab,
            ];
        }

        return $out;
    }
}

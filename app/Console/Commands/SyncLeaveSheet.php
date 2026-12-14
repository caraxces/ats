<?php

namespace App\Console\Commands;

use App\Models\LeaveType;
use App\Services\Google\GoogleException;
use App\Services\LeaveSheet\AnnualSummary;
use App\Services\LeaveSheet\BalanceImport;
use App\Services\LeaveSheet\CsvSheetSource;
use App\Services\LeaveSheet\LedgerImport;
use App\Services\LeaveSheet\Parser;
use App\Services\LeaveSheet\Settings;
use App\Services\LeaveSheet\Sync;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Đồng bộ đơn nghỉ từ Google Form / Sheet. Lịch đề xuất: mỗi 5 phút, withoutOverlapping.
 *
 *   php artisan hr:sync-leave-sheet                       # theo cấu hình (bỏ qua nếu đang tắt đồng bộ)
 *   php artisan hr:sync-leave-sheet --dry-run             # đọc Sheet, phân tích + khớp, không ghi gì
 *   php artisan hr:sync-leave-sheet --csv=file.csv --tab="Form Responses" [--cutover="2026-10-22 00:00"] [--dry-run]
 *                                                         # không cần Google: đọc file CSV xuất từ Sheet (nạp trước dữ liệu)
 *   php artisan hr:sync-leave-sheet --csv="Data AL2026.csv" --ledger=2026 [--dry-run]
 *                                                         # số ngày HR chốt cho từng đơn (sổ Data AL) — chạy SAU khi nạp đơn
 *   php artisan hr:sync-leave-sheet --csv="Annual Leave 2026.csv" --balances=2026 [--dry-run]
 *                                                         # hạn mức phép năm từ tab Annual Leave (bản CSV)
 *
 * Nạp từ CSV (không chạy thử) lưu luôn vào cấu hình: mốc chuyển đổi (nếu chưa có), tab lịch sử (tab khác tab đang nhận)
 * và --sheet (URL bảng tính) — để lần đồng bộ Google sau dùng đúng khoá nguồn, không nhân đôi đơn.
 */
class SyncLeaveSheet extends Command
{
    protected $signature = 'hr:sync-leave-sheet
        {--dry-run : Chỉ phân tích và báo thống kê, không ghi DB / Sheet}
        {--csv= : Đọc từ file CSV thay vì Google Sheet}
        {--tab=Form Responses : Tên tab tương ứng với file CSV}
        {--cutover= : Mốc chuyển đổi (Y-m-d H:i) cho chế độ CSV; mặc định theo cấu hình, không có thì bây giờ}
        {--balances= : Nhập hạn mức phép năm của năm này từ file CSV tab "Annual Leave <năm>"}
        {--ledger= : Đối chiếu số ngày HR chốt từ file CSV tab "Data AL<năm>"}
        {--sheet= : (chế độ CSV) URL Google Sheet để lưu vào cấu hình}
        {--force : Chạy cả khi đồng bộ đang tắt}
        {--details : In danh sách mã / email chưa khớp}';

    protected $description = 'Đồng bộ đơn nghỉ phép từ Google Form/Sheet (tạo / cập nhật đơn, ghi ngược trạng thái)';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        if ($this->option('balances')) {
            return $this->balances($dry);
        }
        if ($this->option('ledger')) {
            return $this->ledger($dry);
        }
        try {
            if ($csv = $this->option('csv')) {
                if (! is_readable($csv)) {
                    $this->error('Không đọc được file: '.$csv);

                    return self::FAILURE;
                }
                $tab = (string) $this->option('tab');
                $cfg = array_replace(Settings::DEFAULTS, rescue(fn () => Settings::get(), [], false), [
                    'tab_current' => $tab, 'tab_history' => null, 'writeback' => false,
                    'notify_managers' => false, 'notify_employee' => false,
                ]);
                if ($c = $this->option('cutover')) {
                    $cfg['cutover_at'] = CarbonImmutable::parse($c, 'Asia/Ho_Chi_Minh')->format('Y-m-d H:i:s');
                }
                $sync = new Sync(new CsvSheetSource($csv, $tab), $cfg, $dry);
            } else {
                $cfg = Settings::get();
                if (! $cfg['enabled'] && ! $this->option('force') && ! $dry) {
                    $this->line('Đồng bộ nghỉ phép đang tắt — bỏ qua.');

                    return self::SUCCESS;
                }
                $sync = Sync::fromSettings($dry);
            }
            $s = $sync->run();
            if (! $dry && ! $this->option('csv')) {
                // Lịch chạy 5 phút/lần: bảng tổng hợp phép năm chỉ thử đọc lại tối đa 1 lần/giờ (kể cả khi lần trước lỗi).
                $year = (int) now(Parser::TZ)->year;
                if (Cache::add('leave_annual_summary_try_'.$year, 1, 3600)) {
                    foreach (array_keys(AnnualSummary::KINDS) as $kind) {
                        try {
                            (new AnnualSummary)->refresh($year, kind: $kind);
                        } catch (\Throwable $e) {
                            Log::warning("Không đọc được bảng tổng hợp {$kind}: ".$e->getMessage());
                        }
                    }
                }
            }
        } catch (GoogleException|\RuntimeException $e) {
            if (! $dry && ! $this->option('csv')) {
                Sync::recordFailure($e->getMessage());
            }
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->report($s);
        if ($this->option('csv') && ! $dry && ! $s['tab_errors']) {
            $this->saveCsvConfig((string) $this->option('tab'), $s['cutover_at']);
        }

        return $s['tab_errors'] ? self::FAILURE : self::SUCCESS;
    }

    /** Sau khi nạp CSV: ghi các giá trị cấu hình còn trống để đồng bộ Google sau này khớp với dữ liệu đã nạp. */
    private function saveCsvConfig(string $tab, string $cutover): void
    {
        $cfg = Settings::get();
        $changes = [];
        if (! $cfg['cutover_at']) {
            $changes['cutover_at'] = $cutover;
        }
        if ($tab !== $cfg['tab_current'] && ! $cfg['tab_history']) {
            $changes['tab_history'] = $tab;
        }
        if (($url = $this->option('sheet')) && ($id = Settings::spreadsheetId($url))) {
            $changes['spreadsheet_id'] = $id;
            $changes['url'] = 'https://docs.google.com/spreadsheets/d/'.$id.'/edit';
        }
        if ($changes) {
            Settings::put($changes + $cfg);
            $this->info('Đã lưu cấu hình: '.implode(', ', array_map(fn ($k, $v) => "{$k} = {$v}", array_keys($changes), $changes)));
        }
    }

    private function ledger(bool $dry): int
    {
        $csv = (string) $this->option('csv');
        $year = (int) $this->option('ledger');
        if (! is_readable($csv) || $year < 2000 || $year > 2100) {
            $this->error('Cần --csv=<file CSV tab Data AL> và --ledger=<năm>.');

            return self::FAILURE;
        }
        try {
            $r = (new LedgerImport(new CsvSheetSource($csv, LedgerImport::tabName($year))))->run($year, $dry);
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info(($dry ? '[CHẠY THỬ — không ghi gì] ' : '').'Đối chiếu sổ '.$r['tab']);
        $this->table(['Chỉ số', 'Số'], [
            ['Dòng trong sổ', $r['rows']], ['Ghép được với đơn', $r['matched']], ['— HR đã chỉnh số ngày', $r['changed']],
            ['— Khớp Form', $r['same']], ['Không khớp nhân sự', $r['unmatched_employee']], ['Không tìm thấy đơn', $r['unmatched_request']],
            ['Sổ cập nhật tới đơn gửi lúc', $r['ledger_last'] ?? '—'],
            ['Đơn gửi sau mốc đó, chưa có trong sổ → chờ duyệt', $r['back_to_pending']],
            ['Đơn chờ duyệt có trong sổ → đã duyệt', $r['approved_from_ledger']],
            ['Đơn đã duyệt (trước mốc) không có trong sổ → HR không tính', $r['requests_not_in_ledger']],
        ]);
        foreach ($r['samples'] as $m) {
            $this->line('  · '.$m);
        }

        return self::SUCCESS;
    }

    private function balances(bool $dry): int
    {
        $csv = (string) $this->option('csv');
        $year = (int) $this->option('balances');
        if (! is_readable($csv) || $year < 2000 || $year > 2100) {
            $this->error('Cần --csv=<file CSV tab Annual Leave> và --balances=<năm>.');

            return self::FAILURE;
        }
        $tab = BalanceImport::tabName($year);
        $imp = new BalanceImport(new CsvSheetSource($csv, $tab));
        try {
            $r = $dry ? $imp->preview($year, $tab) : $imp->apply($year, $tab);
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info(($dry ? '[CHẠY THỬ — không ghi gì] ' : '')."Hạn mức phép năm {$year}: {$r['matched']} nhân sự khớp mã, {$r['unmatched']} không khớp, {$r['diff']} chênh lệch số đã nghỉ"
            .($dry ? '' : " — đã nhập {$r['imported']}"));
        $this->table(['Mã', 'Tên (Sheet)', 'Hồ sơ', 'Hạn mức', 'Đã nghỉ (Sheet)', 'Còn lại (Sheet)', 'Đã nghỉ (hệ thống)', 'Chênh lệch'],
            array_map(fn ($x) => [$x['employee_code'], $x['sheet_name'], $x['full_name'] ?? '— không khớp —', $x['total'], $x['sheet_taken'],
                $x['sheet_balance'], $x['system_used'], $x['taken_diff']], $r['rows']));

        return self::SUCCESS;
    }

    private function report(array $s): void
    {
        $this->info(($s['dry_run'] ? '[CHẠY THỬ — không ghi gì] ' : '').'Mốc chuyển đổi: '.$s['cutover_at']);
        foreach ($s['tab_errors'] as $tab => $err) {
            $this->error("Tab \"{$tab}\": {$err}");
        }
        $this->table(['Chỉ số', 'Số'], [
            ['Dòng đọc được', $s['rows']],
            [$s['dry_run'] ? 'Sẽ nhập mới' : 'Đơn mới', $s['new']],
            [$s['dry_run'] ? 'Đã có trong hệ thống' : 'Không đổi', $s['unchanged']],
            ['Cập nhật (sửa trên Form)', $s['updated']],
            ['Chưa khớp nhân sự', $s['unmatched']],
            ['Lỗi phân tích', $s['errors']],
            ['Dòng bị xoá khỏi Sheet', $s['removed']],
            ['Cảnh báo dữ liệu', $s['warnings']],
            ['Ghi ngược: thành công / lỗi', $s['writeback_ok'].' / '.$s['writeback_failed']],
        ]);
        $this->table(['Khớp nhân sự theo', 'Số'], collect($s['by_match'])->map(fn ($n, $k) => [
            ['code' => 'Mã nhân viên', 'email' => 'Email', 'fuzzy' => 'Mã gõ sai tiền tố (khớp theo số)', 'name' => 'Họ tên (mã sai / thiếu)', 'code_conflict' => 'Họ tên (mã của người khác)', 'alias' => 'HR gắn tay', 'none' => 'Không khớp'][$k] ?? $k, $n,
        ])->values()->all());
        $labels = LeaveType::pluck('label', 'key');
        $this->table(['Loại nghỉ', 'Số đơn'], collect($s['by_type'])->sortDesc()->map(fn ($n, $k) => [($labels[$k] ?? $k)." ({$k})", $n])->values()->all());
        $this->table(['Trạng thái', 'Số đơn'], collect($s['by_status'])->map(fn ($n, $k) => [$k, $n])->values()->all());
        if (! empty($s['error_samples'])) {
            $this->table(['Lỗi', 'Số dòng'], collect($s['error_samples'])->map(fn ($n, $k) => [$k, $n])->values()->all());
        }
        if ($this->option('details') && ! empty($s['unmatched_list'])) {
            $this->table(['Mã / email chưa khớp', 'Số dòng'], collect($s['unmatched_list'])->sortDesc()->map(fn ($n, $k) => [$k, $n])->values()->all());
        }
    }
}

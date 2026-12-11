<?php

namespace App\Services\LeaveSheet;

use App\Models\LeaveRequest;
use App\Models\LeaveSheetRow;
use App\Services\Google\GoogleApi;
use App\Support\Audit;
use Illuminate\Support\Str;

/**
 * Ghi kết quả duyệt ngược lên Sheet: các cột "Trạng thái duyệt (HR)", "Người duyệt", "Thời điểm duyệt", "Ghi chú duyệt".
 * Tìm cột theo tiêu đề; chưa có thì dùng các cột liền sau cột email quản lý có tiêu đề trống / "Column N" và không có
 * dữ liệu, ghi tiêu đề vào hàng 1. Tìm dòng bằng khoá nguồn (đọc lại cột A, B ngay trước khi ghi — dòng có thể đã dịch).
 * Lỗi không bao giờ làm hỏng việc duyệt: lưu vào leave_sheet_rows.writeback_error, lần đồng bộ sau thử lại.
 */
final class WriteBack
{
    /** Sau khi đơn từ Form được duyệt / từ chối / đổi trạng thái trong hệ thống. */
    public static function afterDecision(LeaveRequest $lr): void
    {
        if ($lr->source !== 'form') {
            return;
        }
        $cfg = Settings::get();
        if ($cfg['writeback']) {
            LeaveSheetRow::where('leave_request_id', $lr->id)->update(['writeback_pending' => true]);
            self::push($lr, $cfg);
        }
        if ($cfg['notify_employee'] && in_array($lr->status, ['approved', 'rejected'], true)) {
            Notifier::employee($lr, $cfg);
        }
    }

    /** Ghi ngay một đơn. true = đã ghi. */
    public static function push(LeaveRequest $lr, ?array $cfg = null, ?GoogleApi $api = null): bool
    {
        $stg = LeaveSheetRow::where('leave_request_id', $lr->id)->first();
        $cfg ??= Settings::get();
        if (! $stg || ! $cfg['writeback']) {
            return false;
        }
        try {
            $api ??= GoogleSheetSource::fromSettings($cfg)->api;
            $row = self::write($api, (string) $cfg['spreadsheet_id'], $stg->tab, $stg->source_key, $lr);
            $stg->forceFill(['writeback_pending' => false, 'writeback_error' => null, 'written_back_at' => now(), 'row_number' => $row])->save();
            Audit::log('leave_sheet.writeback', $lr, ['tab' => $stg->tab, 'row' => $row, 'status' => $lr->status]);

            return true;
        } catch (\Throwable $e) {
            $stg->forceFill(['writeback_pending' => true, 'writeback_error' => Str::limit($e->getMessage(), 500)])->save();

            return false;
        }
    }

    /** @return int số dòng đã ghi */
    public static function write(GoogleApi $api, string $id, string $tab, string $key, LeaveRequest $lr): int
    {
        $header = $api->getValues($id, Parser::a1($tab, '1:1'))[0] ?? [];
        [$cols, $newHeaders] = self::statusColumns($api, $id, $tab, $header);

        $keys = Parser::keysFor($tab, $api->getValues($id, Parser::a1($tab, 'A:B')));
        $row = array_search($key, $keys, true);
        if ($row === false) {
            throw new \RuntimeException('Không tìm thấy dòng của đơn trên Sheet (dòng đã bị xoá hoặc người gửi đã sửa đơn) — đồng bộ lại rồi thử.');
        }

        $values = [
            'status' => LeaveRequest::STATUSES[$lr->status] ?? $lr->status,
            'approver' => (string) $lr->approver_name,
            'decided_at' => $lr->decided_at ? $lr->decided_at->copy()->setTimezone(Parser::TZ)->format('Y-m-d H:i') : '',
            'note' => (string) $lr->decision_note,
        ];
        $data = [];
        foreach ($newHeaders as $field => $i) {
            $data[] = ['range' => Parser::a1($tab, Parser::colLetter($i).'1'), 'values' => [[Parser::STATUS_HEADERS[$field]]]];
        }
        foreach ($cols as $field => $i) {
            $data[] = ['range' => Parser::a1($tab, Parser::colLetter($i).$row), 'values' => [[self::safe($values[$field])]]];
        }
        $api->updateValues($id, $data);

        return (int) $row;
    }

    /**
     * Cột trạng thái: [trường => chỉ số] và các cột cần ghi tiêu đề mới.
     *
     * @return array{0: array<string, int>, 1: array<string, int>}
     */
    public static function statusColumns(GoogleApi $api, string $id, string $tab, array $header): array
    {
        $norm = array_map(fn ($v) => Parser::norm($v), $header);
        $cols = [];
        foreach (Parser::STATUS_HEADERS as $f => $title) {
            $i = array_search(Parser::norm($title), $norm, true);
            if ($i !== false) {
                $cols[$f] = $i;
            }
        }
        if (count($cols) === count(Parser::STATUS_HEADERS)) {
            return [$cols, []];
        }

        $plan = self::planColumns($header, $api->getValues($id, Parser::a1($tab)), self::gridCols($api, $id, $tab), $cols);
        if ($plan['missing']) {
            throw new \RuntimeException('Tab "'.$tab.'" không còn đủ cột trống sau cột email quản lý để ghi '
                .implode(', ', array_map(fn ($f) => '"'.Parser::STATUS_HEADERS[$f].'"', $plan['missing']))
                .' — thêm cột (hoặc tự đặt tiêu đề) rồi thử lại.');
        }

        return [$plan['cols'], $plan['new']];
    }

    /**
     * Chọn cột cho các tiêu đề còn thiếu (dùng cả khi "Kiểm tra kết nối"): cột sau cột email quản lý, tiêu đề trống hoặc
     * "Column N", không có dữ liệu ở dòng nào.
     *
     * @return array{cols: array<string, int>, new: array<string, int>, missing: list<string>}
     */
    public static function planColumns(array $header, array $rows, int $gridCols, array $found = []): array
    {
        $approver = Parser::columns($header)['approver'] ?? 23;
        $taken = array_flip($found);
        $cands = [];
        $width = max($gridCols, count($header));
        for ($i = $approver + 1; $i < $width; $i++) {
            if (isset($taken[$i]) || ! Parser::isBlankHeader($header[$i] ?? '')) {
                continue;
            }
            foreach (array_slice($rows, 1) as $r) {
                if (Parser::str($r[$i] ?? null) !== null) {
                    continue 2;
                }
            }
            $cands[] = $i;
        }
        $cols = $found;
        $new = [];
        $missing = [];
        foreach (array_keys(Parser::STATUS_HEADERS) as $f) {
            if (isset($cols[$f])) {
                continue;
            }
            if ($cands) {
                $cols[$f] = $new[$f] = array_shift($cands);
            } else {
                $missing[] = $f;
            }
        }

        return ['cols' => $cols, 'new' => $new, 'missing' => $missing];
    }

    public static function gridCols(GoogleApi $api, string $id, string $tab): int
    {
        foreach ($api->sheetTabs($id) as $t) {
            if ($t['title'] === $tab) {
                return (int) $t['cols'];
            }
        }

        throw new \RuntimeException('Không thấy tab "'.$tab.'" trong bảng tính.');
    }

    /** Ghi bằng USER_ENTERED: chuỗi bắt đầu bằng = + - @ sẽ thành công thức → thêm nháy đơn để giữ là chữ. */
    public static function safe(string $v): string
    {
        return preg_match('/^[=+\-@]/', $v) ? "'".$v : $v;
    }
}

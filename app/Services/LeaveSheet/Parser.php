<?php

namespace App\Services\LeaveSheet;

use App\Services\LeaveRules;
use Carbon\CarbonImmutable;

/**
 * Đọc một dòng của Sheet "Time Off Request (Responses)" thành đơn nghỉ.
 *
 * Nhận cả giá trị thô của API Sheets (UNFORMATTED_VALUE: ngày giờ là số serial kể từ 30/12/1899, phần lẻ là giờ)
 * lẫn chuỗi đã định dạng (CSV xuất từ Sheet: "12/30/2025 11:05:40", "1/2/2026", "7:00:00 AM").
 *
 * Quy tắc xếp loại (classify):
 *  1. Số ngày nghỉ = cột Tổng nếu > 0, không thì hưởng lương + không lương.
 *  2. Có ngày nghỉ:
 *     - "Loại nghỉ hưởng lương" là một loại cụ thể (Pa, Pi, NB, tang chế, quyền lợi phụ nữ, công tác) và có ngày hưởng
 *       lương (hoặc không ghi ngày không lương) → loại đó; phần không lương (nếu có) lưu ở unpaid_days;
 *     - không có loại hưởng lương ("Không"/trống) hoặc chỉ có ngày không lương → unpaid;
 *     - còn lại theo dấu hiệu: làm việc tại nhà → wfh; công tác → business_trip; làm thêm giờ → overtime;
 *       quyền lợi phụ nữ → women_benefit; không rõ → unpaid (kèm cảnh báo).
 *  3. Không có ngày nghỉ (0): làm thêm giờ → overtime (0 ngày, lưu giờ + hình thức trả); công tác → business_trip
 *     (số ngày = số ngày công tác, không có thì tính theo ngày); làm việc tại nhà → wfh (tính theo ngày);
 *     quyền lợi phụ nữ → women_benefit (0 ngày, lưu chuỗi thời gian); loại hưởng lương cụ thể (vd Pa ghi 0 ngày)
 *     → loại đó, số ngày tự tính từ ngày/giờ (cảnh báo); không rõ → unpaid 0 ngày (cảnh báo).
 *  "Làm thêm giờ" chỉ tính khi có số giờ, hình thức trả, hoặc Lý do khác = "Làm thêm giờ" (riêng ô "Loại làm thêm" = "Khác"
 *  thường là chọn nhầm nên bỏ qua).
 */
final class Parser
{
    public const TZ = 'Asia/Ho_Chi_Minh';

    /** Tiêu đề các cột trạng thái hệ thống ghi ngược vào Sheet. */
    public const STATUS_HEADERS = [
        'status' => 'Trạng thái duyệt (HR)',
        'approver' => 'Người duyệt',
        'decided_at' => 'Thời điểm duyệt',
        'note' => 'Ghi chú duyệt',
    ];

    public const PRE_CUTOVER_APPROVER = 'Đã duyệt qua email (trước khi dùng hệ thống)';

    /** trường => [chỉ số mặc định (0), biểu thức nhận tiêu đề đã chuẩn hoá]. Thứ tự quan trọng (cụ thể trước, chung sau). */
    private const FIELDS = [
        'timestamp' => [0, '/^(timestamp|dấu thời gian)/u'],
        'email' => [1, '/^(email address|địa chỉ email)/u'],
        'code' => [2, '/^mã (số )?nhân viên/u'],
        'name' => [3, '/^họ (và )?tên/u'],
        'department' => [4, '/^bộ phận/u'],
        'start_date' => [5, '/^ngày bắt đầu/u'],
        'start_time' => [6, '/^(thời gian|giờ) bắt đầu/u'],
        'end_date' => [7, '/^ngày kết thúc/u'],
        'end_time' => [8, '/^(thời gian|giờ) kết thúc/u'],
        'total' => [9, '/^tổng số ngày/u'],
        'unpaid' => [11, '/^số ngày nghỉ không hưởng lương/u'],
        'paid' => [10, '/^số ngày nghỉ hưởng lương/u'],
        'trip_days' => [12, '/^số ngày công tác/u'],
        'women' => [13, '/^thời gian nghỉ quyền lợi/u'],
        'ot_kind' => [14, '/^loại làm thêm/u'],
        'ot_hours' => [15, '/^số giờ/u'],
        'ot_pay' => [16, '/^hình thức trả/u'],
        'unpaid_reason' => [18, '/^lý do nghỉ không hưởng lương/u'],
        'trip_reason' => [19, '/^lý do công tác/u'],
        'other_reason' => [20, '/^lý do khác/u'],
        'detail' => [21, '/^diễn giải/u'],
        'paid_kind' => [17, '/^(nghỉ phép năm|loại nghỉ)/u'],
        'approver' => [23, '/^email.*(quản lý|duyệt)/u'],
    ];

    /** Loại có lương tính theo ngày — đơn ghi 0/0 ngày thì phần hưởng lương = số ngày. */
    private const PAID_DAY_TYPES = ['annual', 'sick', 'comp_off', 'bereavement', 'wedding', 'maternity'];

    /** Chuẩn hoá tiêu đề / chuỗi so khớp: NFC, chữ thường, gộp khoảng trắng. */
    public static function norm(mixed $s): string
    {
        $s = trim((string) $s);
        if (class_exists(\Normalizer::class)) {
            $s = \Normalizer::normalize($s, \Normalizer::FORM_C) ?: $s;
        }

        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($s)));
    }

    /**
     * Vị trí các cột theo tiêu đề hàng 1; không nhận ra thì dùng vị trí mặc định của Form.
     *
     * @return array<string, int>
     */
    public static function columns(array $header): array
    {
        $h = array_map(fn ($v) => self::norm($v), $header);
        $cols = [];
        $used = [];
        foreach (self::FIELDS as $field => [$default, $re]) {
            foreach ($h as $i => $title) {
                if (! isset($used[$i]) && $title !== '' && preg_match($re, $title)) {
                    $cols[$field] = $i;
                    $used[$i] = true;

                    continue 2;
                }
            }
            if (! isset($used[$default])) {
                $cols[$field] = $default;
                $used[$default] = true;
            }
        }
        // Vài dòng đầu ghi email quản lý ở cột liền trước (tiêu đề trống hoặc "Column N").
        $alt = ($cols['approver'] ?? 23) - 1;
        if ($alt >= 0 && ! isset($used[$alt]) && self::isBlankHeader($header[$alt] ?? '')) {
            $cols['approver_alt'] = $alt;
        }
        foreach (self::STATUS_HEADERS as $field => $title) {
            $i = array_search(self::norm($title), $h, true);
            if ($i !== false) {
                $cols['st_'.$field] = $i;
            }
        }

        return $cols;
    }

    /** Tiêu đề trống hoặc tên tự đặt của Google ("Column 22", "Cột 3"). */
    public static function isBlankHeader(mixed $title): bool
    {
        $t = self::norm($title);

        return $t === '' || (bool) preg_match('/^(column|cột) \d+$/u', $t);
    }

    // ---------------- giá trị ----------------

    public static function cell(array $row, ?int $i): mixed
    {
        if ($i === null || ! array_key_exists($i, $row)) {
            return null;
        }
        $v = $row[$i];

        return is_string($v) ? trim(str_replace("\u{00A0}", ' ', $v)) : $v;
    }

    public static function str(mixed $v): ?string
    {
        if ($v === null || is_bool($v)) {
            return null;
        }
        $s = trim(preg_replace('/\s+/u', ' ', (string) $v));

        return $s === '' ? null : $s;
    }

    /** Số serial của Sheets → thời điểm (giờ Việt Nam). */
    public static function fromSerial(float $serial): CarbonImmutable
    {
        $days = (int) floor($serial);
        $secs = (int) round(($serial - $days) * 86400);

        // Tính theo "giờ đồng hồ" ở UTC rồi gắn múi giờ VN: múi Asia/Ho_Chi_Minh năm 1899 là giờ địa phương +7:06:30.
        $wall = CarbonImmutable::create(1899, 12, 30, 0, 0, 0, 'UTC')->addDays($days)->addSeconds($secs);

        return CarbonImmutable::createFromFormat('Y-m-d H:i:s', $wall->format('Y-m-d H:i:s'), self::TZ);
    }

    /** Dấu thời gian của Form: serial, "M/D/YYYY H:i:s" (định dạng Sheet), hoặc ISO. */
    public static function dateTime(mixed $v): ?CarbonImmutable
    {
        if (is_int($v) || is_float($v)) {
            return $v > 0 ? self::fromSerial((float) $v) : null;
        }
        $s = self::str($v);
        if ($s === null) {
            return null;
        }
        if (is_numeric($s)) {
            return self::fromSerial((float) $s);
        }
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})(?:[ T]+(\d{1,2}):(\d{2})(?::(\d{2}))?\s*([AaPp][Mm])?)?$#', $s, $m)) {
            $h = (int) ($m[4] ?? 0);
            if (! empty($m[7])) {
                $pm = strtolower($m[7]) === 'pm';
                $h = $h % 12 + ($pm ? 12 : 0);
            }
            if (! checkdate((int) $m[1], (int) $m[2], (int) $m[3])) {
                return null;
            }

            return CarbonImmutable::create((int) $m[3], (int) $m[1], (int) $m[2], $h, (int) ($m[5] ?? 0), (int) ($m[6] ?? 0), self::TZ);
        }
        try {
            return CarbonImmutable::parse($s, self::TZ);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Ngày (Y-m-d). Serial, ISO, hoặc "a/b/YYYY": mặc định tháng/ngày (định dạng của Sheet); a > 12 hoặc có số 0
     * đứng đầu (người dùng gõ tay kiểu Việt Nam "03/02/2025", Sheet giữ là chữ) → ngày/tháng. $flip = đã đọc kiểu ngày/tháng.
     */
    public static function date(mixed $v, ?bool &$flip = null): ?string
    {
        $flip = false;
        if (is_int($v) || is_float($v)) {
            return $v > 0 ? self::fromSerial((float) $v)->format('Y-m-d') : null;
        }
        $s = self::str($v);
        if ($s === null) {
            return null;
        }
        if (is_numeric($s)) {
            return self::fromSerial((float) $s)->format('Y-m-d');
        }
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $s, $m)) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]) : null;
        }
        if (preg_match('#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{2}|\d{4})(?:\s.*)?$#', $s, $m)) {
            [$a, $b, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            $y = $y < 100 ? 2000 + $y : $y;
            $dm = $a > 12 || ($b <= 12 && (str_starts_with($m[1], '0') || str_starts_with($m[2], '0')) && strlen($m[1]) === 2 && strlen($m[2]) === 2)
                || ! str_contains($s, '/');
            if ($b > 12) {
                $dm = false;
            }
            [$mon, $day] = $dm ? [$b, $a] : [$a, $b];
            $flip = $dm;

            return checkdate($mon, $day, $y) ? sprintf('%04d-%02d-%02d', $y, $mon, $day) : null;
        }

        return null;
    }

    /** Giờ (H:i): serial (phần lẻ của ngày), "7:00:00 AM", "13:30", "7h30". */
    public static function time(mixed $v): ?string
    {
        // "12:00:00 AM" trên Form gần như luôn là 12 giờ trưa (không ai nghỉ từ nửa đêm) → 0 giờ đọc thành 12 giờ.
        if (is_int($v) || is_float($v) || (is_string($v) && is_numeric(trim($v)))) {
            $f = (float) $v;
            $secs = (int) round(($f - floor($f)) * 86400) % 86400;
            $h = intdiv($secs, 3600);

            return sprintf('%02d:%02d', $h === 0 ? 12 : $h, intdiv($secs % 3600, 60));
        }
        $s = self::str($v);
        if ($s === null || ! preg_match('/^(\d{1,2})\s*[:hH]\s*(\d{2})?(?::\d{2})?\s*([AaPp][Mm])?$/', $s, $m)) {
            return null;
        }
        $h = (int) $m[1];
        if (! empty($m[3])) {
            $h = $h % 12 + (strtolower($m[3]) === 'pm' ? 12 : 0);
        }

        return $h < 24 ? sprintf('%02d:%02d', $h === 0 ? 12 : $h, (int) ($m[2] ?? 0)) : null;
    }

    /** Số: "02" → 2, "0,5" → 0.5, "" → null. */
    public static function num(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        $s = self::str($v);
        if ($s === null) {
            return null;
        }
        if (! preg_match('/-?\d+(?:[.,]\d+)?/', $s, $m)) {
            return null;
        }

        return (float) str_replace(',', '.', $m[0]);
    }

    /** Mã nhân viên: bỏ mọi khoảng trắng / tab / ký tự vô hình, chữ hoa. */
    public static function code(mixed $v): ?string
    {
        $s = strtoupper((string) preg_replace('/[\s\x{00A0}\x{200B}-\x{200D}\x{FEFF}]+/u', '', (string) ($v ?? '')));

        return $s === '' ? null : $s;
    }

    /**
     * Danh sách email trong một hoặc nhiều ô: "a@x.com; b@y.com", "a, b", "Boss <avl@…>"; sửa lỗi gõ "gmali.com".
     *
     * @return list<string>
     */
    public static function emails(mixed ...$cells): array
    {
        $out = [];
        foreach ($cells as $c) {
            if (! is_string($c) || $c === '') {
                continue;
            }
            preg_match_all('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)+/', $c, $m);
            foreach ($m[0] as $e) {
                $e = strtolower(rtrim($e, '.'));
                $e = preg_replace('/@(gmali|gmial|gamil|gmai|gnail)\.com$/', '@gmail.com', $e);
                $e = preg_replace('/\.(con|cmo)$/', '.com', $e);
                $out[$e] = true;
            }
        }

        return array_keys($out);
    }

    public static function email(mixed $v): ?string
    {
        return self::emails(is_string($v) ? $v : '')[0] ?? null;
    }

    /** Khoá nguồn ổn định: hash(tab | thời điểm gửi | email người gửi). */
    public static function sourceKey(string $tab, ?CarbonImmutable $ts, ?string $email, ?int $rowNumber = null): string
    {
        $t = $ts ? $ts->format('Y-m-d H:i:s') : 'row:'.$rowNumber;

        return hash('sha256', $tab.'|'.$t.'|'.strtolower(trim((string) $email)));
    }

    /**
     * Khoá của mọi dòng dữ liệu (số dòng Sheet, bắt đầu 2 → khoá). Hai dòng trùng thời điểm + email thì dòng sau
     * thêm hậu tố "#2", "#3"… — Sync và WriteBack dùng chung hàm này nên luôn ra cùng khoá.
     *
     * @return array<int, string>
     */
    public static function keysFor(string $tab, array $rows, int $tsCol = 0, int $emailCol = 1): array
    {
        $keys = [];
        $seen = [];
        foreach ($rows as $i => $row) {
            if ($i === 0 || self::blankRow($row)) {
                continue;
            }
            $n = $i + 1;
            $k = self::sourceKey($tab, self::dateTime(self::cell($row, $tsCol)), self::email(self::cell($row, $emailCol)), $n);
            $seen[$k] = ($seen[$k] ?? 0) + 1;
            $keys[$n] = $seen[$k] > 1 ? hash('sha256', $k.'#'.$seen[$k]) : $k;
        }

        return $keys;
    }

    public static function blankRow(array $row): bool
    {
        foreach ($row as $v) {
            if (self::str($v) !== null) {
                return false;
            }
        }

        return true;
    }

    /** Loại nghỉ theo ô "Loại nghỉ hưởng lương". null = "Không"/trống; false = không nhận ra. */
    public static function paidKind(?string $s): string|null|false
    {
        $t = self::norm($s);
        if ($t === '' || $t === 'không' || $t === 'khong' || $t === 'none') {
            return null;
        }

        return match (true) {
            str_contains($t, '(pa)') || str_contains($t, 'phép năm') => 'annual',
            str_contains($t, 'phụ nữ') || str_contains($t, 'kinh nguyệt') => 'women_benefit',
            str_contains($t, '(pi)') || str_contains($t, 'bhxh') || str_contains($t, 'bệnh') || str_contains($t, 'ốm') => 'sick',
            str_contains($t, '(nb)') || str_contains($t, 'nghỉ bù') => 'comp_off',
            str_contains($t, 'công tác') => 'business_trip',
            str_contains($t, 'tang') => 'bereavement',
            str_contains($t, 'cưới') || str_contains($t, 'kết hôn') => 'wedding',
            str_contains($t, 'thai sản') => 'maternity',
            default => false,
        };
    }

    /** Trạng thái đã ghi trên Sheet (cột "Trạng thái duyệt (HR)"), nếu có. */
    public static function sheetStatus(?string $s): ?string
    {
        $t = self::norm($s);

        return match (true) {
            $t === '' => null,
            str_contains($t, 'từ chối') || str_contains($t, 'không duyệt') || str_contains($t, 'reject') => 'rejected',
            str_contains($t, 'huỷ') || str_contains($t, 'hủy') || str_contains($t, 'cancel') => 'cancelled',
            str_contains($t, 'chờ') || str_contains($t, 'pending') => 'pending',
            str_contains($t, 'duyệt') || str_contains($t, 'approve') => 'approved',
            default => null,
        };
    }

    /**
     * Gõ nhầm năm (hay gặp đầu năm: gửi 07/01/2026 nhưng ghi ngày nghỉ 07/01/2025): ngày nghỉ sớm hơn ngày gửi trên 300 ngày
     * và cộng 1 năm thì rơi vào khoảng [gửi − 60 ngày, gửi + 180 ngày] → sửa sang năm đúng, kèm cảnh báo cho HR.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private static function fixYearTypo(?CarbonImmutable $ts, ?string $start, ?string $end, array &$w): array
    {
        if (! $ts || ! $start) {
            return [$start, $end];
        }
        $sent = $ts->startOfDay();
        $s = CarbonImmutable::parse($start, self::TZ);
        $shifted = $s->addYear();
        if ($s->lt($sent->subDays(300)) && $shifted->gte($sent->subDays(60)) && $shifted->lte($sent->addDays(180))) {
            $e = $end ? CarbonImmutable::parse($end, self::TZ) : null;
            $newEnd = $e && $e->lt($shifted) ? $e->addYear() : $e; // ngày kết thúc gõ đúng năm thì giữ
            $w[] = 'Ngày nghỉ ghi năm '.$s->year.' nhưng gửi ngày '.$ts->format('d/m/Y').' — đã sửa sang năm '.$shifted->year.' (kiểm tra lại)';

            return [$shifted->format('Y-m-d'), $newEnd?->format('Y-m-d')];
        }
        if ($end && CarbonImmutable::parse($end, self::TZ)->diffInDays($s, true) > 62) {
            $w[] = 'Khoảng nghỉ dài hơn 2 tháng — kiểm tra lại ngày kết thúc';
        }

        return [$start, $end];
    }

    /**
     * Một dòng → mảng đã chuẩn hoá (chuỗi / số, lưu được JSON). 'error' khác null = không nhập được.
     *
     * @return array<string, mixed>
     */
    public static function parseRow(string $tab, array $row, array $cols, int $rowNumber): array
    {
        $c = fn (string $f) => self::cell($row, $cols[$f] ?? null);
        $w = [];
        $ts = self::dateTime($c('timestamp'));
        $email = self::email($c('email'));
        $startDate = self::date($c('start_date'), $flipS);
        $endDate = self::date($c('end_date'), $flipE);
        if ($flipS || $flipE) {
            $w[] = 'Ngày gõ tay kiểu ngày/tháng — đã đọc theo ngày/tháng/năm';
        }
        $p = [
            'tab' => $tab,
            'row_number' => $rowNumber,
            'submitted_at' => $ts?->format('Y-m-d H:i:s'),
            'email' => $email,
            'code' => self::code($c('code')),
            'name' => self::str($c('name')),
            'department' => self::str($c('department')),
            'start_date' => $startDate,
            'end_date' => $endDate,
            'start_time' => self::time($c('start_time')),
            'end_time' => self::time($c('end_time')),
            'total' => self::num($c('total')),
            'paid' => self::num($c('paid')),
            'unpaid' => self::num($c('unpaid')),
            'trip_days' => self::num($c('trip_days')),
            'women' => self::str($c('women')),
            'ot_kind' => self::str($c('ot_kind')),
            'ot_hours' => self::num($c('ot_hours')),
            'ot_pay' => self::str($c('ot_pay')),
            'paid_kind' => self::str($c('paid_kind')),
            'unpaid_reason' => self::str($c('unpaid_reason')),
            'trip_reason' => self::str($c('trip_reason')),
            'other_reason' => self::str($c('other_reason')),
            'detail' => self::str($c('detail')),
            'approvers' => [],
            'sheet_status' => self::sheetStatus(self::str($c('st_status'))),
            'sheet_approver' => self::str($c('st_approver')),
            'sheet_note' => self::str($c('st_note')),
            'error' => null,
        ];
        $approvers = self::emails((string) ($c('approver') ?? ''));
        if (! $approvers && isset($cols['approver_alt'])) {
            $approvers = self::emails((string) ($c('approver_alt') ?? ''));
        }
        $p['approvers'] = $approvers;
        if (! $approvers) {
            $w[] = 'Không có email quản lý duyệt — chỉ HR duyệt được';
        }

        if (! $ts) {
            $p['error'] = 'Không đọc được dấu thời gian (cột A)';
        } elseif (! $startDate) {
            $p['error'] = 'Không đọc được ngày bắt đầu';
        } elseif (! $p['code'] && ! $email) {
            $p['error'] = 'Thiếu cả mã nhân viên lẫn email';
        }
        if (! $p['error']) {
            [$startDate, $endDate] = self::fixYearTypo($ts, $startDate, $endDate, $w);
            $p['start_date'] = $startDate;
            $p['end_date'] = $endDate;
            if (! $endDate) {
                $p['end_date'] = $startDate;
                $w[] = 'Thiếu ngày kết thúc — dùng ngày bắt đầu';
            } elseif ($endDate < $startDate) {
                $p['end_date'] = $startDate;
                $w[] = 'Ngày kết thúc trước ngày bắt đầu — dùng ngày bắt đầu';
            }
            $p = self::classify($p, $w);
        } else {
            $p['warnings'] = $w;
        }
        $p['hash'] = self::hash($p);

        return $p;
    }

    /** Băm nội dung Form đã chuẩn hoá (không gồm cột trạng thái hệ thống ghi) — đổi = người gửi đã sửa đơn. */
    public static function hash(array $p): string
    {
        $keep = array_diff_key($p, array_flip(['row_number', 'sheet_status', 'sheet_approver', 'sheet_note', 'hash', 'warnings']));
        ksort($keep);

        return hash('sha256', json_encode($keep, JSON_UNESCAPED_UNICODE));
    }

    /** Xếp loại + số ngày (xem quy tắc ở đầu lớp). */
    public static function classify(array $p, array $w = []): array
    {
        $total = max(0.0, (float) ($p['total'] ?? 0));
        $paid = max(0.0, (float) ($p['paid'] ?? 0));
        $unpaid = max(0.0, (float) ($p['unpaid'] ?? 0));
        $trip = max(0.0, (float) ($p['trip_days'] ?? 0));
        $leave = $total > 0 ? $total : $paid + $unpaid;

        $kind = self::paidKind($p['paid_kind']);
        if ($kind === false) {
            $w[] = 'Loại nghỉ hưởng lương lạ: "'.$p['paid_kind'].'"';
            $kind = null;
        }
        $other = self::norm($p['other_reason']);
        $isOt = ((float) ($p['ot_hours'] ?? 0)) > 0 || $p['ot_pay'] !== null || str_contains($other, 'làm thêm');
        $isWfh = str_contains($other, 'làm việc tại nhà') || str_contains($other, 'wfh') || str_contains($other, 'từ xa');
        $isTrip = $trip > 0 || $p['trip_reason'] !== null || $kind === 'business_trip';
        $women = self::norm($p['women']);
        $isWomen = $kind === 'women_benefit' || ($women !== '' && ! str_contains($women, 'khong nghi') && ! str_contains($women, 'không nghỉ'));

        $fromDates = function () use ($p, &$w): float {
            $d = (float) LeaveRules::workDays($p['start_date'], $p['end_date']);
            if ($p['start_date'] === $p['end_date'] && $p['start_time'] && $p['end_time']) {
                $mins = self::minutes($p['end_time']) - self::minutes($p['start_time']);
                if ($mins > 0 && $mins <= 5 * 60) {
                    $d = 0.5;
                }
            }

            return $d;
        };

        if ($leave > 0) {
            $days = $leave;
            $type = match (true) {
                $kind !== null && ($paid > 0 || $unpaid <= 0) => $kind,
                $unpaid > 0 || $p['unpaid_reason'] !== null => 'unpaid',
                $isWfh => 'wfh',
                $isTrip => 'business_trip',
                $isOt => 'overtime',
                $isWomen => 'women_benefit',
                default => null,
            };
            if ($type === null) {
                $type = 'unpaid';
                $w[] = 'Không rõ loại nghỉ — tạm xếp Nghỉ không lương, HR kiểm tra';
            }
            if ($type === 'overtime' || $type === 'women_benefit') {
                $days = 0.0;
            }
        } else {
            [$type, $days] = match (true) {
                $isOt => ['overtime', 0.0],
                $isTrip => ['business_trip', $trip > 0 ? $trip : $fromDates()],
                $isWfh => ['wfh', $fromDates()],
                $isWomen => ['women_benefit', 0.0],
                $kind !== null => [$kind, null],
                default => ['unpaid', 0.0],
            };
            if ($days === null) {
                $days = $fromDates();
                $w[] = 'Form ghi 0 ngày — tự tính '.self::fmt($days).' ngày theo ngày/giờ nghỉ';
            }
            if ($type === 'unpaid' && $kind === null && ! $isOt && ! $isTrip && ! $isWfh && ! $isWomen) {
                $w[] = 'Không rõ loại nghỉ và số ngày — tạm xếp Nghỉ không lương 0 ngày, HR kiểm tra';
            }
        }

        $paidDays = $paid > 0 ? $paid : null;
        $unpaidDays = $unpaid > 0 ? $unpaid : null;
        if (in_array($type, self::PAID_DAY_TYPES, true) && $paidDays === null && $unpaidDays === null) {
            $paidDays = $days;
        }
        if ($type === 'unpaid' && $unpaidDays === null && $days > 0) {
            $unpaidDays = $days;
        }
        if ($total > 0 && ($paid + $unpaid) > 0 && abs($paid + $unpaid - $total) > 0.01) {
            $w[] = 'Tổng số ngày ('.self::fmt($total).') khác hưởng lương + không lương ('.self::fmt($paid + $unpaid).')';
        }

        $p['type_key'] = $type;
        $p['days'] = round(min($days, 999.9), 1);
        $p['paid_days'] = $paidDays;
        $p['unpaid_days'] = $unpaidDays;
        $p['reason'] = $p['detail'] ?? ($p['unpaid_reason'] ?? $p['trip_reason'] ?? $p['other_reason']);
        $p['warnings'] = array_values(array_unique($w));

        return $p;
    }

    private static function minutes(string $hm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hm));

        return $h * 60 + $m;
    }

    public static function fmt(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }

    /** Chỉ số cột (0) → chữ cột A1 (0 → A, 26 → AA). */
    public static function colLetter(int $i): string
    {
        $s = '';
        for ($n = $i + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $s = chr(65 + ($n - 1) % 26).$s;
        }

        return $s;
    }

    /** Tên tab trong vùng A1: 'Tab của tôi'!A1 (nháy đơn trong tên nhân đôi). */
    public static function a1(string $tab, string $range = ''): string
    {
        return "'".str_replace("'", "''", $tab)."'".($range !== '' ? '!'.$range : '');
    }
}

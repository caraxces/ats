<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\EmailTemplate;
use App\Models\Employee;
use App\Models\JobOpening;
use App\Models\Offer;
use App\Models\ProbationReview;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Điền biến vào mẫu thư — chuyển nguyên TPL_VARS / renderTpl / offerVars / offerDefaulted của app cũ
 * (index.html:1408-1439, 1628-1640). Kết quả là văn bản thuần (không HTML).
 */
final class MailTemplates
{
    public const VARS = [
        'cong_ty', 'ung_vien', 'vi_tri', 'phong_ban', 'phong_ban_clause', 'luong', 'phu_cap', 'ngay_bat_dau',
        'thu_viec', 'luong_thu_viec', 'noi_lam_viec', 'thoi_gian_lam_viec', 'quan_ly', 'nguoi_ky', 'chuc_vu_nguoi_ky',
        'han_phan_hoi', 'thoi_gian_phong_van', 'ket_qua_thu_viec',
        // Lịch hẹn (điền khi soạn thư từ một lịch hẹn; ngữ cảnh khác để trống).
        'tieu_de', 'ngay_hen', 'gio_hen', 'dia_diem', 'link_meet', 'nguoi_phong_van', 'ly_do_huy',
    ];

    /** Biến lịch hẹn — để trống ở mọi ngữ cảnh không phải lịch hẹn. */
    private const APPOINTMENT_BLANK = [
        'tieu_de' => '', 'ngay_hen' => '', 'gio_hen' => '', 'dia_diem' => '', 'link_meet' => '', 'nguoi_phong_van' => '', 'ly_do_huy' => '',
    ];

    private const WEEKDAYS = ['Chủ Nhật', 'Thứ Hai', 'Thứ Ba', 'Thứ Tư', 'Thứ Năm', 'Thứ Sáu', 'Thứ Bảy'];

    /**
     * Mẫu có sẵn cho thư của lịch hẹn, dùng khi bảng email_templates chưa có mẫu cùng mã
     * (HR tạo mẫu cùng mã ở Thư & Email → Mẫu thư để thay).
     */
    public const APPOINTMENT_TEMPLATES = [
        // Khác mã với mẫu interview_invite trong bảng (mẫu thật của HR có thể chưa dùng biến ngày giờ) để luôn chọn được.
        'appointment_interview' => ['Thư mời phỏng vấn', 'Thư mời phỏng vấn vị trí {{vi_tri}} - {{cong_ty}}',
            "Chào {{ung_vien}},\n\nCảm ơn bạn đã quan tâm tới vị trí {{vi_tri}} tại {{cong_ty}}. Chúng tôi mời bạn tham gia phỏng vấn:\n\n"
            ."- Thời gian: {{thoi_gian_phong_van}}\n- Địa điểm: {{dia_diem}}\n- Người phỏng vấn: {{nguoi_phong_van}}\n\n"
            ."Vui lòng xác nhận tham gia bằng cách trả lời thư này.\n\nTrân trọng,\n{{cong_ty}}"],
        'appointment_invite' => ['Thư mời lịch hẹn', '{{tieu_de}} - {{ngay_hen}}',
            "Chào {{ung_vien}},\n\n{{cong_ty}} trân trọng mời bạn tham gia: {{tieu_de}}.\n\n- Thời gian: {{thoi_gian_phong_van}}\n"
            ."- Địa điểm: {{dia_diem}}\n\nVui lòng trả lời thư này để xác nhận tham gia.\n\nTrân trọng,\n{{nguoi_ky}}"],
        'appointment_reschedule' => ['Thư báo đổi giờ', 'Thay đổi thời gian: {{tieu_de}}',
            "Chào {{ung_vien}},\n\nLịch hẹn \"{{tieu_de}}\" đã được chuyển sang thời gian mới:\n\n- Thời gian: {{thoi_gian_phong_van}}\n"
            ."- Địa điểm: {{dia_diem}}\n\nXin lỗi vì sự bất tiện này. Vui lòng trả lời thư này để xác nhận thời gian mới.\n\nTrân trọng,\n{{nguoi_ky}}"],
        'appointment_cancel' => ['Thư báo huỷ lịch', 'Huỷ lịch: {{tieu_de}} - {{ngay_hen}}',
            "Chào {{ung_vien}},\n\nRất tiếc, lịch hẹn \"{{tieu_de}}\" vào {{thoi_gian_phong_van}} đã được huỷ ({{ly_do_huy}}).\n\n"
            ."Chúng tôi sẽ liên hệ lại để sắp xếp thời gian phù hợp nếu cần.\n\nTrân trọng,\n{{nguoi_ky}}"],
    ];

    public const COMPANY = 'HeliDirect';

    public const TZ = 'Asia/Ho_Chi_Minh';

    public const WORK_TIME = 'Thứ 2 - Thứ 6, 8h30 - 17h30';

    /** Thư tự điền mặc định khi offer để trống — phải nói ra, nếu không thư sẽ mâu thuẫn với dữ liệu đã lưu. */
    private const OFFER_DEFAULTS = [
        'probation_months' => 'thời gian thử việc (mặc định 2 tháng)',
        'probation_salary_pct' => 'lương thử việc (mặc định 85%)',
    ];

    /**
     * {{ ten_bien }} → giá trị. Thiếu (null / '') → "…" và ghi vào missing (không trùng). Số 0 vẫn được in.
     *
     * @return array{out: string, missing: list<string>}
     */
    public static function render(?string $text, array $vars): array
    {
        $missing = [];
        $out = preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/i', function ($m) use ($vars, &$missing) {
            $v = $vars[$m[1]] ?? null;
            if ($v === null || $v === '') {
                $missing[] = $m[1];

                return '…';
            }

            return (string) $v;
        }, (string) $text);

        // Mẫu HR tự soạn hay để chỗ trống kiểu "[Tên Nhân Viên]" / "[Company Name]": điền như biến tương ứng.
        // Chỗ trống không nhận ra, hoặc chưa có dữ liệu, giữ nguyên để HR thấy mà sửa tay.
        $out = preg_replace_callback('/\[([^\[\]\n]{2,60})\]/u', function ($m) use ($vars, &$missing) {
            $key = self::BRACKET_ALIASES[self::fold($m[1])] ?? null;
            if ($key === null) {
                return $m[0];
            }
            $v = $vars[$key] ?? null;
            if ($v === null || $v === '') {
                $missing[] = $key;

                return $m[0];
            }

            return (string) $v;
        }, $out);

        return ['out' => $out, 'missing' => array_values(array_unique($missing))];
    }

    /** Chỗ trống "[...]" (đã bỏ dấu, chữ thường) → biến. */
    private const BRACKET_ALIASES = [
        'ten nhan vien' => 'ung_vien', 'ten ung vien' => 'ung_vien', 'ho ten' => 'ung_vien', 'ho va ten' => 'ung_vien',
        'employee name' => 'ung_vien', 'candidate name' => 'ung_vien', 'full name' => 'ung_vien', 'name' => 'ung_vien',
        'ten cong ty' => 'cong_ty', 'cong ty' => 'cong_ty', 'company name' => 'cong_ty', 'company' => 'cong_ty',
        'ten vi tri ung tuyen' => 'vi_tri', 'vi tri ung tuyen' => 'vi_tri', 'ten vi tri' => 'vi_tri', 'vi tri' => 'vi_tri',
        'chuc danh' => 'vi_tri', 'position name' => 'vi_tri', 'position' => 'vi_tri', 'job title' => 'vi_tri',
        'phong ban' => 'phong_ban', 'department' => 'phong_ban',
        'ngay bat dau' => 'ngay_bat_dau', 'start date' => 'ngay_bat_dau',
        'quan ly' => 'quan_ly', 'quan ly truc tiep' => 'quan_ly', 'manager' => 'quan_ly',
    ];

    /** Danh bạ lưu tên IN HOA ("HOÀNG THỊ HOA"): trong thư viết "Hoàng Thị Hoa". Tên gõ thường giữ nguyên. */
    public static function personName(?string $name): string
    {
        $name = trim((string) $name);

        return $name !== '' && $name === mb_strtoupper($name) && preg_match('/\p{Lu}/u', $name)
            ? mb_convert_case(mb_strtolower($name), MB_CASE_TITLE) : $name;
    }

    private static function fold(string $s): string
    {
        return Str::of(Str::ascii(mb_strtolower(trim($s))))->squish()->toString();
    }

    /** Biến của một offer. */
    public static function offerVars(Offer $o): array
    {
        return [
            'cong_ty' => self::COMPANY,
            'ung_vien' => self::personName($o->candidate_name),
            'vi_tri' => $o->position_title,
            'phong_ban' => $o->department,
            'phong_ban_clause' => $o->department ? ', phòng '.$o->department : '',
            'luong' => $o->salary_gross !== null ? self::money($o->salary_gross) : '',
            'phu_cap' => $o->allowance ?: 'theo chính sách công ty',
            'ngay_bat_dau' => self::date($o->start_date),
            'thu_viec' => self::num($o->probation_months ?? 2),
            'luong_thu_viec' => self::num($o->probation_salary_pct ?? 85),
            'noi_lam_viec' => $o->work_location,
            'thoi_gian_lam_viec' => $o->work_time ?: self::WORK_TIME,
            'quan_ly' => $o->manager_name,
            'nguoi_ky' => $o->signer_name,
            'chuc_vu_nguoi_ky' => $o->signer_title,
            'han_phan_hoi' => self::date($o->expires_on),
            'thoi_gian_phong_van' => '',
            'ket_qua_thu_viec' => '',
        ] + self::APPOINTMENT_BLANK;
    }

    /**
     * Biến khi soạn thư cho ứng viên / nhân sự (không có offer). $person: full_name, current_title / title, department.
     * Người ký = phần trước @ của email người soạn, như app cũ.
     */
    public static function contextVars(array $person, ?JobOpening $job, ?string $senderEmail): array
    {
        $dept = $job?->department ?: ($person['department'] ?? null);

        return [
            'cong_ty' => self::COMPANY,
            'ung_vien' => self::personName($person['full_name'] ?? $person['candidate_name'] ?? ''),
            'vi_tri' => $job?->title ?: ($person['current_title'] ?? null) ?: ($person['title'] ?? ''),
            'phong_ban' => $dept ?: '',
            'phong_ban_clause' => $dept ? ', phòng '.$dept : '',
            'noi_lam_viec' => $job?->location ?: '',
            'quan_ly' => $job?->hiring_manager ?: '',
            'nguoi_ky' => $senderEmail ? explode('@', $senderEmail)[0] : '',
            'chuc_vu_nguoi_ky' => '',
            'luong' => '',
            'ngay_bat_dau' => '',
            'thu_viec' => 2,
            'luong_thu_viec' => 85,
            'thoi_gian_lam_viec' => self::WORK_TIME,
            'phu_cap' => '',
            'han_phan_hoi' => '',
            'thoi_gian_phong_van' => '',
            'ket_qua_thu_viec' => '',
        ] + self::APPOINTMENT_BLANK;
    }

    public static function employeeVars(Employee $e, ?string $senderEmail): array
    {
        $vars = self::contextVars(['full_name' => $e->full_name, 'title' => $e->title, 'department' => $e->department], null, $senderEmail);

        $manager = $e->relationLoaded('manager')
            ? ($e->manager?->full_name ?? '')
            : ($e->manager_id ? (Employee::whereKey($e->manager_id)->value('full_name') ?? '') : '');

        $review = ProbationReview::where('employee_id', $e->id)
            ->orderByDesc('review_date')
            ->orderByDesc('created_at')
            ->first();

        $ketQuaThuViec = $review
            ? (ProbationReview::RESULTS[$review->result] ?? ($review->result ?: ''))
            : '';

        return array_merge($vars, [
            'vi_tri' => (string) ($e->title ?? ''),
            'ngay_bat_dau' => self::date($e->start_date),
            'quan_ly' => (string) $manager,
            'noi_lam_viec' => (string) ($e->location ?? ''),
            'ket_qua_thu_viec' => (string) $ketQuaThuViec,
        ]);
    }

    /**
     * Biến khi soạn thư từ một lịch hẹn: thông tin ứng viên / nhân sự / vị trí + thời gian, địa điểm, Meet, người phỏng vấn.
     * {{thoi_gian_phong_van}} = "09:00 – 10:00, Thứ Năm 22/10/2026"; {{noi_lam_viec}} = địa điểm hẹn (mẫu phỏng vấn cũ dùng biến này).
     */
    public static function appointmentVars(Appointment $a, ?string $senderEmail): array
    {
        $cand = $a->candidate;
        $emp = $a->employee;
        $person = $cand ? ['full_name' => $cand->full_name, 'current_title' => $cand->current_title]
            : ($emp ? ['full_name' => $emp->full_name, 'title' => $emp->title, 'department' => $emp->department] : []);
        $job = $a->job ?? $cand?->job;
        $vars = self::contextVars($person, $job, $senderEmail);

        $place = self::appointmentPlace($a);
        $who = array_map(fn ($x) => ($x['name'] ?? '') ?: $x['email'], $a->interviewers());
        $s = $a->starts_at->copy()->setTimezone(self::TZ);
        $e = $a->ends_at->copy()->setTimezone(self::TZ);

        return array_merge($vars, [
            'ung_vien' => self::personName($person['full_name'] ?? '') ?: 'anh/chị',
            'tieu_de' => $a->title,
            'thoi_gian_phong_van' => self::appointmentWhen($s, $e),
            'ngay_hen' => self::weekday($s).' '.$s->format('d/m/Y'),
            'gio_hen' => $s->format('H:i').' – '.$e->format('H:i'),
            'dia_diem' => $place,
            'link_meet' => (string) $a->meet_url,
            'nguoi_phong_van' => implode(', ', $who),
            'noi_lam_viec' => $place ?: ($vars['noi_lam_viec'] ?? ''),
            'ly_do_huy' => trim((string) $a->cancel_reason) ?: 'do thay đổi kế hoạch',
        ]);
    }

    /** "09:00 – 10:00, Thứ Năm 22/10/2026" (khác ngày: "… – 08:00 23/10/2026"). */
    public static function appointmentWhen(CarbonInterface $start, CarbonInterface $end): string
    {
        $s = $start->copy()->setTimezone(self::TZ);
        $e = $end->copy()->setTimezone(self::TZ);
        $endTxt = $e->isSameDay($s) ? $e->format('H:i') : $e->format('H:i d/m/Y');

        return $s->format('H:i').' – '.$endTxt.', '.self::weekday($s).' '.$s->format('d/m/Y');
    }

    /** Địa điểm: phòng họp / địa chỉ, kèm link Google Meet nếu họp trực tuyến. */
    public static function appointmentPlace(Appointment $a): string
    {
        $loc = trim((string) $a->location);
        if (! $a->online) {
            return $loc;
        }
        $meet = $a->meet_url ? 'Google Meet: '.$a->meet_url : 'trực tuyến (link Google Meet gửi kèm lời mời lịch)';

        return $loc !== '' ? $loc.' / '.$meet : 'Trực tuyến qua '.$meet;
    }

    public static function weekday(CarbonInterface $d): string
    {
        return self::WEEKDAYS[(int) $d->copy()->setTimezone(self::TZ)->dayOfWeek];
    }

    /**
     * Mẫu thư cho lịch hẹn: mẫu trong bảng email_templates nếu có, không thì mẫu có sẵn.
     *
     * @return array{subject: string, body: string, found: bool, builtin: bool}|null
     */
    public static function appointmentTemplate(string $key): ?array
    {
        if ($tpl = EmailTemplate::byKey($key)) {
            return ['subject' => (string) $tpl->subject, 'body' => (string) $tpl->body, 'found' => true, 'builtin' => false];
        }
        if ($key === 'interview_invite') {
            $key = 'appointment_interview'; // bảng chưa có mẫu phỏng vấn → dùng mẫu có sẵn
        }
        if ($b = self::APPOINTMENT_TEMPLATES[$key] ?? null) {
            return ['subject' => $b[1], 'body' => $b[2], 'found' => true, 'builtin' => true];
        }

        return null;
    }

    /** Mẫu có dùng biến ngày / giờ hẹn không (mẫu viết cứng giờ thì thư mời sẽ sai giờ). */
    public static function hasTimeVars(string $text): bool
    {
        return (bool) preg_match('/\{\{\s*(thoi_gian_phong_van|ngay_hen|gio_hen)\s*\}\}/', $text);
    }

    /** @return list<string> các giá trị thư đang tự điền vì offer để trống. */
    public static function offerDefaulted(Offer $o): array
    {
        $out = [];
        foreach (self::OFFER_DEFAULTS as $k => $label) {
            $v = $o->getAttribute($k);
            if ($v === null || $v === '') {
                $out[] = $label;
            }
        }

        return $out;
    }

    /**
     * Thư mời nhận việc của offer, dựng từ mẫu `offer_letter`.
     *
     * @return array{text: string, subject: string, missing: list<string>, defaulted: list<string>, template: bool}
     */
    public static function offerLetter(Offer $o): array
    {
        $tpl = EmailTemplate::byKey('offer_letter');
        $vars = self::offerVars($o);
        $body = self::render($tpl?->body, $vars);

        return [
            'text' => $body['out'],
            'subject' => self::render($tpl?->subject, $vars)['out'],
            'missing' => $body['missing'],
            'defaulted' => self::offerDefaulted($o),
            'template' => $tpl !== null,
        ];
    }

    /** 20000000 → "20.000.000" (như toLocaleString('vi-VN')). */
    public static function money(int|float|string $n): string
    {
        return number_format((float) $n, 0, ',', '.');
    }

    /** Ngày dd/mm/yyyy (d() của app cũ; cùng cách viết với nhắc việc trên Tổng quan). */
    public static function date(CarbonInterface|string|null $d): string
    {
        if ($d === null || $d === '') {
            return '';
        }

        return ($d instanceof CarbonInterface ? $d : Carbon::parse($d))->format('d/m/Y');
    }

    /** Số như JS String(n) của app cũ: 2.0 → "2", 1.5 → "1.5". */
    private static function num(int|float|string $n): string
    {
        $f = (float) $n;

        return floor($f) == $f ? (string) (int) $f : (string) $f;
    }
}

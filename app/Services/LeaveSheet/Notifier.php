<?php

namespace App\Services\LeaveSheet;

use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Services\Google\GoogleApi;
use App\Support\Audit;
use Illuminate\Support\Str;

/**
 * Thư báo (MẶC ĐỊNH TẮT): quản lý khi có đơn mới từ Form chờ duyệt, nhân viên khi có kết quả.
 * Gửi bằng Gmail của tài khoản đồng bộ. Lỗi chỉ được ghi lại (trả về chuỗi lỗi), không làm hỏng đồng bộ / duyệt.
 */
final class Notifier
{
    public static function managers(LeaveRequest $lr, ?array $cfg = null): ?string
    {
        $to = array_values(array_filter((array) $lr->approver_emails));
        if (! $to) {
            return null;
        }
        $lr->loadMissing('employee:id,full_name,employee_code');
        $name = $lr->employee?->full_name ?? 'nhân sự';

        return self::send($cfg ?? Settings::get(), implode(', ', $to), 'Đơn nghỉ phép chờ duyệt: '.$name,
            "Chào anh/chị,\n\n{$name} vừa gửi đơn nghỉ qua Google Form, đang chờ anh/chị duyệt.\n\n".self::summary($lr)
            ."\n\nDuyệt hoặc từ chối trong hệ thống HR: ".url('/leave')."\n\n(Thư tự động từ hệ thống HR Helidirect.)",
            $lr, 'manager');
    }

    public static function employee(LeaveRequest $lr, ?array $cfg = null): ?string
    {
        $lr->loadMissing('employee:id,full_name,email');
        $to = $lr->submitter_email ?: Parser::email($lr->employee?->email);
        if (! $to) {
            return null;
        }
        $ok = $lr->status === 'approved';

        return self::send($cfg ?? Settings::get(), $to, 'Đơn nghỉ phép của bạn '.($ok ? 'đã được duyệt' : 'bị từ chối'),
            'Chào '.($lr->employee?->full_name ?? 'bạn').",\n\nĐơn nghỉ phép của bạn ".($ok ? 'đã được duyệt' : 'bị từ chối')
            .($lr->approver_name ? ' bởi '.$lr->approver_name : '').".\n\n".self::summary($lr)
            .($lr->decision_note ? "\nGhi chú: ".$lr->decision_note : '')."\n\n(Thư tự động từ hệ thống HR Helidirect.)",
            $lr, 'employee');
    }

    private static function summary(LeaveRequest $lr): string
    {
        $d = fn ($x, $t) => $x ? $x->format('d/m/Y').($t ? ' '.$t : '') : '';
        $lines = [
            'Loại: '.(LeaveType::find($lr->type_key)?->label ?? $lr->type_key),
            'Thời gian: '.$d($lr->start_date, $lr->start_time).' – '.$d($lr->end_date, $lr->end_time),
            'Số ngày: '.Parser::fmt((float) $lr->days),
        ];
        if ($lr->ot_hours) {
            $lines[] = 'Làm thêm: '.Parser::fmt((float) $lr->ot_hours).' giờ'.($lr->ot_pay ? ' ('.$lr->ot_pay.')' : '');
        }
        if ($lr->reason) {
            $lines[] = 'Lý do: '.$lr->reason;
        }

        return implode("\n", $lines);
    }

    private static function send(array $cfg, string $to, string $subject, string $body, LeaveRequest $lr, string $kind): ?string
    {
        try {
            $u = Settings::syncUser($cfg);
            if (! $u) {
                return 'Chưa chọn tài khoản đồng bộ để gửi thư';
            }
            GoogleApi::for($u, 'gmail')->sendMail($to, $subject, $body);
            Audit::log('leave_sheet.mail', $lr, ['kind' => $kind, 'to' => $to], auth()->id() ?? $u->id);

            return null;
        } catch (\Throwable $e) {
            return Str::limit($e->getMessage(), 300);
        }
    }
}

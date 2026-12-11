<?php

namespace App\Services;

use App\Http\Requests\MailComposeRequest;
use App\Models\User;
use App\Services\Google\GoogleApi;
use App\Services\Google\GoogleException;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Gửi thư từ máy chủ qua một trong hai kênh:
 *  - gmail_api: Gmail của chính người đang dùng (đã kết nối Google + cấp quyền gửi thư) — khuyến nghị, thư nằm trong
 *    hộp "Đã gửi" của họ và người nhận trả lời thẳng cho họ;
 *  - smtp: máy chủ thư của công ty (Laravel Mail), chỉ HR.
 * Kênh thứ ba "Mở Gmail soạn sẵn" chạy ở trình duyệt (máy chủ chỉ ghi lịch sử).
 */
final class MailSender
{
    /** Máy chủ thư (SMTP) dùng được. Trên production, mailer "log"/"array" = chưa cấu hình. */
    public static function smtpReady(): bool
    {
        return (! self::smtpTestMode() || ! app()->isProduction()) && filled(config('mail.from.address'));
    }

    /** Mailer log/array: thư chỉ ghi log, không tới người nhận. */
    public static function smtpTestMode(): bool
    {
        return in_array((string) config('mail.default'), ['log', 'array'], true);
    }

    /**
     * Các kênh người dùng dùng được + kênh ưu tiên (gmail_api > smtp > compose).
     *
     * @return array{gmail: bool, gmail_email: ?string, smtp: bool, smtp_from: ?string, test_mode: bool, preferred: string}
     */
    public static function channels(User $u): array
    {
        $gmail = GoogleApi::connected($u, 'gmail');
        $smtp = $u->isHr() && self::smtpReady();

        return [
            'gmail' => $gmail,
            'gmail_email' => $gmail ? GoogleApi::for($u, 'gmail')->account->google_email : null,
            'smtp' => $smtp,
            'smtp_from' => config('mail.from.address'),
            'test_mode' => self::smtpTestMode(),
            'preferred' => $gmail ? 'gmail_api' : ($smtp ? 'smtp' : 'compose'),
        ];
    }

    /**
     * Gửi một thư văn bản thuần. $to / $cc có thể là nhiều địa chỉ ("a@x.com, b@y.com").
     * $attachments: [['filename' => ..., 'mime' => ..., 'content' => bytes]]. Không ném lỗi gửi — trả về error.
     *
     * @return array{channel: string, error: ?string, id: ?string}
     */
    public static function send(User $u, string $channel, string $to, ?string $cc, string $subject, string $body, array $attachments = []): array
    {
        try {
            if ($channel === 'gmail_api') {
                $id = GoogleApi::for($u, 'gmail')->sendMail($to, $subject, $body, $cc ?: null, $attachments);

                return ['channel' => $channel, 'error' => null, 'id' => $id];
            }
            // Mail::raw = text/plain: nội dung người dùng gõ không bao giờ thành HTML.
            Mail::raw($body, function (Message $m) use ($to, $cc, $subject, $u, $attachments) {
                $m->to(MailComposeRequest::splitAddresses($to))->subject($subject);
                $ccs = MailComposeRequest::splitAddresses($cc);
                if ($ccs) {
                    $m->cc($ccs);
                }
                // Người nhận trả lời thẳng cho người soạn.
                $m->replyTo($u->email, $u->name);
                foreach ($attachments as $a) {
                    $m->attachData($a['content'], $a['filename'], ['mime' => $a['mime']]);
                }
            });

            return ['channel' => $channel, 'error' => null, 'id' => null];
        } catch (GoogleException $e) {
            return ['channel' => $channel, 'error' => $e->getMessage(), 'id' => null];
        } catch (\Throwable $e) {
            report($e);

            return ['channel' => $channel, 'error' => Str::limit(trim($e->getMessage()) ?: class_basename($e), 500, '…'), 'id' => null];
        }
    }
}

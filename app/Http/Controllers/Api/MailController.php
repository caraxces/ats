<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\MailComposeRequest;
use App\Models\EmailLog;
use App\Models\EmailTemplate;
use App\Models\Employee;
use App\Models\JobOpening;
use App\Models\Offer;
use App\Services\Google\GoogleApi;
use App\Services\MailSender;
use App\Services\MailTemplates;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Soạn & gửi email — chuyển từ composeEmail/probeResend của app cũ (index.html:1620-1721) và edge function send-email.
 * Các kênh: (1) mở Gmail soạn sẵn (trình duyệt mở, máy chủ chỉ ghi lịch sử), (2) máy chủ gửi qua Gmail API của chính
 * người dùng (đã kết nối Google), (3) máy chủ gửi qua SMTP (Laravel Mail, thay Resend). App cũ chỉ chặn ở giao diện (guard mail.create); ở đây máy chủ kiểm: mail.create + HR (RLS email_log: is_hr).
 */
class MailController extends Controller
{
    /**
     * Kênh gửi từ máy chủ có sẵn sàng không (probe của send-email cũ) + kênh sẽ dùng:
     * gmail_api (Gmail của chính người dùng, khi đã kết nối Google + cấp quyền gửi thư) ưu tiên hơn smtp.
     */
    public function status(Request $request): JsonResponse
    {
        $ch = MailSender::channels($request->user());
        $channel = $ch['gmail'] ? 'gmail_api' : (MailSender::smtpReady() ? 'smtp' : 'compose');

        return response()->json([
            // Trên production, mailer "log"/"array" = chưa cấu hình SMTP → ẩn nút "Gửi ngay" như app cũ khi chưa có Resend,
            // trừ khi người dùng gửi được qua Gmail của họ.
            'configured' => $ch['gmail'] || MailSender::smtpReady(),
            'from' => $channel === 'gmail_api' ? $ch['gmail_email'] : config('mail.from.address'),
            'test_mode' => $channel === 'smtp' && MailSender::smtpTestMode(),
            'channel' => $channel,
            'gmail' => $ch['gmail'],
            'gmail_email' => $ch['gmail_email'],
            'smtp' => MailSender::smtpReady(),
            'smtp_from' => config('mail.from.address'),
        ]);
    }

    /**
     * Dựng tiêu đề / nội dung từ mẫu cho một ngữ cảnh: offer, ứng viên (giá trị đang hiện trên form, kể cả chưa lưu)
     * hoặc nhân sự. Trả kèm danh sách biến còn thiếu và giá trị offer đang tự điền mặc định.
     */
    public function draft(Request $request): JsonResponse
    {
        $d = $request->validate([
            'template_key' => ['nullable', 'string', 'max:64'],
            'offer_id' => ['nullable', 'uuid', Rule::exists('offers', 'id')],
            'employee_id' => ['nullable', 'uuid', Rule::exists('employees', 'id')],
            'candidate' => ['nullable', 'array'],
            'candidate.full_name' => ['nullable', 'string', 'max:255'],
            'candidate.email' => ['nullable', 'string', 'max:255'],
            'candidate.current_title' => ['nullable', 'string', 'max:255'],
            'candidate.job_id' => ['nullable', 'uuid'],
        ], [], ['template_key' => 'mẫu thư', 'offer_id' => 'offer', 'employee_id' => 'nhân sự']);
        $user = $request->user();

        $offer = null;
        $defaulted = [];
        if ($d['offer_id'] ?? null) {
            abort_unless($user->isHr() && $user->hasPerm('offers', 'view'), 403, 'Chỉ HR / Quản trị soạn thư từ offer.');
            $offer = Offer::find($d['offer_id']);
            $vars = MailTemplates::offerVars($offer);
            $defaulted = MailTemplates::offerDefaulted($offer);
            $to = $offer->candidate_email;
        } elseif ($d['employee_id'] ?? null) {
            abort_unless($user->hasPerm('employees', 'view'), 403, 'Không có quyền xem thông tin nhân sự.');
            $emp = Employee::find($d['employee_id']);
            $vars = MailTemplates::employeeVars($emp, $user->email);
            $to = $emp->email;
        } else {
            $c = $d['candidate'] ?? [];
            $job = ($c['job_id'] ?? null) ? JobOpening::find($c['job_id']) : null;
            $vars = MailTemplates::contextVars($c, $job, $user->email);
            $to = $c['email'] ?? null;
        }

        // Mặc định như app cũ: thư mời phỏng vấn cho ứng viên, offer letter cho trường hợp còn lại.
        $key = $d['template_key'] ?? (($d['candidate'] ?? null) && ! $offer ? 'interview_invite' : 'offer_letter');
        $tpl = EmailTemplate::byKey($key);
        $body = MailTemplates::render($tpl?->body ?? '', $vars);

        return response()->json([
            'template_key' => $key,
            'template_found' => $tpl !== null,
            'to' => $to ?? '',
            'subject' => MailTemplates::render($tpl?->subject ?? '', $vars)['out'],
            'body' => $body['out'],
            'missing' => $body['missing'],
            'defaulted' => $defaulted,
        ]);
    }

    /** Đã mở Gmail soạn sẵn: ghi lịch sử (opened_in_gmail) và chuyển offer Nháp → Đã gửi. */
    public function gmail(MailComposeRequest $request): JsonResponse
    {
        $this->hrOnly($request);
        $log = DB::transaction(function () use ($request) {
            $log = EmailLog::create($this->logRow($request, 'gmail', 'opened_in_gmail'));
            $this->markOffer($log);

            return $log;
        });
        Audit::log('mail.gmail', $log, ['to' => $log->to_email, 'offer_id' => $log->offer_id, 'template_key' => $log->template_key]);

        return response()->json(['data' => $log->fresh()], 201);
    }

    /**
     * Máy chủ gửi thư (văn bản thuần). Kênh: Gmail của người dùng nếu đã kết nối (gmail_api), không thì SMTP;
     * via=smtp|gmail_api để chọn hẳn một kênh. Luôn ghi lịch sử, kể cả khi lỗi (như app cũ).
     */
    public function send(MailComposeRequest $request): JsonResponse
    {
        $this->hrOnly($request);
        $user = $request->user();
        $via = $request->validate(['via' => ['nullable', Rule::in(['auto', 'gmail_api', 'smtp'])]], [], ['via' => 'kênh gửi'])['via'] ?? 'auto';
        $gmail = GoogleApi::connected($user, 'gmail');
        if ($via === 'gmail_api' && ! $gmail) {
            return response()->json(['message' => 'Chưa kết nối Gmail. Vào Tài khoản → Kết nối Google (quyền gửi thư).', 'code' => 'gmail_not_connected'], 422);
        }
        $channel = $via === 'auto' ? ($gmail ? 'gmail_api' : 'smtp') : $via;
        $v = $request->validated();
        $res = MailSender::send($user, $channel, $v['to'], $v['cc'] ?? null, $v['subject'], $v['body']);
        $error = $res['error'];

        $log = DB::transaction(function () use ($request, $error, $channel) {
            $log = EmailLog::create($this->logRow($request, $channel, $error ? 'failed' : 'sent', $error));
            if (! $error) {
                $this->markOffer($log);
            }

            return $log;
        });
        Audit::log('mail.send', $log, ['to' => $log->to_email, 'offer_id' => $log->offer_id, 'status' => $log->status, 'channel' => $channel]);

        if ($error) {
            return response()->json(['message' => 'Gửi lỗi: '.$error, 'code' => 'send_failed', 'data' => $log->fresh()], 502);
        }

        return response()->json(['data' => $log->fresh()], 201);
    }

    private function logRow(MailComposeRequest $request, string $channel, string $status, ?string $error = null): array
    {
        $v = $request->validated();
        $offer = ($v['offer_id'] ?? null) ? Offer::find($v['offer_id']) : null;

        return [
            'candidate_id' => ($v['candidate_id'] ?? null) ?: $offer?->candidate_id,
            'employee_id' => $v['employee_id'] ?? null,
            'offer_id' => $offer?->id,
            'template_key' => $v['template_key'] ?? null,
            'to_email' => $v['to'],
            'cc_email' => ($v['cc'] ?? null) ?: null,
            'subject' => $v['subject'],
            'body' => (string) ($v['body'] ?? ''),
            'channel' => $channel,
            'status' => $status,
            'error' => $error,
            'created_by' => $request->user()->id,
        ];
    }

    private function markOffer(EmailLog $log): void
    {
        if ($log->offer_id) {
            Offer::whereKey($log->offer_id)->lockForUpdate()->first()?->markSent();
        }
    }

    private function hrOnly(Request $request): void
    {
        abort_unless($request->user()->isHr(), 403, 'Chỉ HR / Quản trị gửi được email từ hệ thống.');
    }
}

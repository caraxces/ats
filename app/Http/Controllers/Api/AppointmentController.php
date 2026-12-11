<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AppointmentRequest;
use App\Http\Requests\MailComposeRequest;
use App\Models\Appointment;
use App\Models\Candidate;
use App\Models\EmailLog;
use App\Models\EmailTemplate;
use App\Models\User;
use App\Services\Appointments;
use App\Services\Google\GoogleApi;
use App\Services\MailSender;
use App\Services\MailTemplates;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Lịch hẹn: đặt lịch phỏng vấn / họp, đồng bộ Google Calendar của người tổ chức, giờ bận, thư mời / báo đổi giờ / báo huỷ.
 * Phạm vi xem & quyền sửa: App\Services\Appointments (scopeVisible, canManage).
 */
class AppointmentController extends Controller
{
    private const WITH = ['candidate:id,full_name,email,job_id,stage', 'job:id,title,department,location', 'employee:id,full_name,email,title',
        'organizer:id,name,email'];

    public function index(Request $request): JsonResponse
    {
        $d = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
            'mine' => ['nullable', 'boolean'], 'kind' => ['nullable', Rule::in(array_keys(Appointment::KINDS))],
            'status' => ['nullable', Rule::in(array_keys(Appointment::STATUSES))],
            'candidate_id' => ['nullable', 'uuid'], 'upcoming' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ], [], ['from' => 'từ ngày', 'to' => 'đến ngày', 'kind' => 'loại lịch', 'status' => 'trạng thái']);
        $u = $request->user();

        $q = Appointments::scopeVisible(Appointment::query(), $u)->with(self::WITH)
            ->when($request->boolean('mine'), fn ($q) => Appointments::scopeMine($q, $u))
            ->when($d['kind'] ?? null, fn ($q, $k) => $q->where('kind', $k))
            ->when($d['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($d['candidate_id'] ?? null, fn ($q, $c) => $q->where('candidate_id', $c))
            ->when($d['from'] ?? null, fn ($q, $f) => $q->where('ends_at', '>', Appointments::parseLocal($f)))
            ->when($d['to'] ?? null, fn ($q, $t) => $q->where('starts_at', '<', Appointments::parseLocal($t)));
        if ($request->boolean('upcoming')) {
            $q->where('status', 'scheduled')->where('ends_at', '>', now());
        }
        $rows = $q->orderBy('starts_at')->limit($d['limit'] ?? 300)->get();

        return response()->json(['data' => $rows->map(fn ($a) => $this->present($a, $u))->values()]);
    }

    public function show(Request $request, Appointment $appointment): JsonResponse
    {
        $u = $request->user();
        $this->viewable($u, $appointment);
        $notice = $request->boolean('refresh') ? Appointments::refreshAttendees($appointment, $u) : null;
        $appointment->load(self::WITH);

        return response()->json(['data' => $this->present($appointment, $u), 'notice' => $notice]);
    }

    public function store(AppointmentRequest $request): JsonResponse
    {
        $u = $request->user();
        $a = new Appointment($this->fill($request));
        $a->organizer_user_id = $u->id;
        $a->created_by = $u->id;
        $this->defaults($a);
        $a->save();

        $sync = Appointments::sync($a, $u);
        $a->load(self::WITH);
        Appointments::history($a, 'Đặt lịch: '.Appointments::summary($a));
        Audit::log('appointments.create', $a, ['kind' => $a->kind, 'title' => $a->title, 'starts_at' => Appointments::iso($a->starts_at),
            'attendees' => Appointment::emailsOf($a->attendees ?? []), 'google' => $sync['google']]);

        return response()->json($this->result($a, $u, $sync), 201);
    }

    public function update(AppointmentRequest $request, Appointment $appointment): JsonResponse
    {
        $u = $request->user();
        $a = $appointment;
        $this->manageable($u, $a);
        abort_if($a->status !== 'scheduled', 422, 'Lịch hẹn đã '.mb_strtolower(Appointment::STATUSES[$a->status] ?? $a->status).' — không sửa được nữa.');
        abort_unless(Appointments::kindPerm($u, $a->kind), 403, 'Bạn không có quyền sửa loại lịch này.');

        $before = ['starts_at' => $a->starts_at->copy(), 'ends_at' => $a->ends_at->copy()];
        $a->fill($this->fill($request));
        $this->defaults($a);
        $moved = ! $a->starts_at->equalTo($before['starts_at']) || ! $a->ends_at->equalTo($before['ends_at']);
        if ($moved) {
            $a->sequence = $a->sequence + 1;
        }
        if (! $a->online) {
            $a->meet_url = null;
        }
        if (! $a->isDirty()) {
            $a->load(self::WITH);

            return response()->json($this->result($a, $u, ['google' => $a->calendar_synced ? 'synced' : 'system_only', 'warning' => null]));
        }
        $changed = array_keys($a->getDirty());
        $a->save();

        $sync = Appointments::sync($a, $u);
        $a->load(self::WITH);
        if ($moved) {
            Appointments::history($a, 'Đổi giờ: '.MailTemplates::appointmentWhen($before['starts_at'], $before['ends_at'])
                .' → '.MailTemplates::appointmentWhen($a->starts_at, $a->ends_at).' ("'.$a->title.'")');
        }
        Audit::log('appointments.update', $a, ['changed' => array_values(array_diff($changed, ['attendee_emails', 'sequence'])),
            'moved' => $moved, 'google' => $sync['google']]);

        return response()->json($this->result($a, $u, $sync) + ['moved' => $moved]);
    }

    public function cancel(Request $request, Appointment $appointment): JsonResponse
    {
        $u = $request->user();
        $a = $appointment;
        $this->manageable($u, $a);
        $d = $request->validate(['reason' => ['nullable', 'string', 'max:1000'], 'send_updates' => ['sometimes', 'boolean']],
            [], ['reason' => 'lý do', 'send_updates' => 'báo huỷ cho khách']);
        abort_if($a->status === 'cancelled', 422, 'Lịch hẹn đã được huỷ trước đó.');
        abort_if(in_array($a->status, ['done', 'no_show'], true), 422, 'Lịch hẹn đã có kết quả — không huỷ được.');

        $a->forceFill([
            'status' => 'cancelled', 'cancel_reason' => trim((string) ($d['reason'] ?? '')) ?: null, 'cancelled_at' => now(),
            'send_updates' => $request->has('send_updates') ? $request->boolean('send_updates') : $a->send_updates,
        ])->save();
        $sync = Appointments::sync($a, $u);
        $a->load(self::WITH);
        Appointments::history($a, 'Huỷ lịch: '.Appointments::summary($a).($a->cancel_reason ? ' · Lý do: '.$a->cancel_reason : ''));
        Audit::log('appointments.cancel', $a, ['reason' => $a->cancel_reason, 'google' => $sync['google']]);

        return response()->json($this->result($a, $u, $sync));
    }

    public function complete(Request $request, Appointment $appointment): JsonResponse
    {
        $u = $request->user();
        $a = $appointment;
        $this->manageable($u, $a);
        $d = $request->validate([
            'status' => ['required', Rule::in(['done', 'no_show'])],
            'result_note' => ['nullable', 'string', 'max:10000'],
        ], ['status.in' => 'Chọn "Đã diễn ra" hoặc "Không đến".'], ['status' => 'kết quả', 'result_note' => 'ghi chú kết quả']);
        abort_if($a->status === 'cancelled', 422, 'Lịch hẹn đã huỷ.');
        abort_if($a->starts_at->isFuture(), 422, 'Lịch hẹn chưa diễn ra — chưa ghi kết quả được.');

        $a->forceFill(['status' => $d['status'], 'result_note' => trim((string) ($d['result_note'] ?? '')) ?: null])->save();
        $a->load(self::WITH);
        Appointments::history($a, ($a->kind === 'interview' ? 'Kết quả phỏng vấn' : 'Kết quả lịch hẹn').' "'.$a->title.'": '
            .Appointment::STATUSES[$a->status].($a->result_note ? "\n".$a->result_note : ''));
        Audit::log('appointments.complete', $a, ['status' => $a->status]);

        return response()->json(['data' => $this->present($a, $u)]);
    }

    /** "Thử đồng bộ lại": chỉ người tổ chức (dùng Google của chính họ). */
    public function sync(Request $request, Appointment $appointment): JsonResponse
    {
        $u = $request->user();
        $a = $appointment;
        $this->manageable($u, $a);
        abort_unless($a->organizer_user_id === $u->id, 403, 'Chỉ người tổ chức ('.($a->organizer?->name ?? '?').') đồng bộ được lịch Google của họ.');
        abort_unless(GoogleApi::connected($u, 'calendar'), 422, 'Bạn chưa kết nối Google (quyền Lịch). Bấm Kết nối Google rồi thử lại.');
        abort_if(in_array($a->status, ['done', 'no_show'], true), 422, 'Lịch hẹn đã có kết quả — không cần đồng bộ.');
        abort_if($a->status === 'cancelled' && ! $a->google_event_id, 422, 'Lịch đã huỷ và không còn trên Google.');

        $sync = Appointments::sync($a, $u);
        $a->load(self::WITH);
        Audit::log('appointments.sync', $a, ['google' => $sync['google']]);

        return response()->json($this->result($a, $u, $sync));
    }

    /** File .ics để thêm vào lịch (Outlook, Apple, Google…). */
    public function ics(Request $request, Appointment $appointment): Response
    {
        $this->viewable($request->user(), $appointment);
        $appointment->load('organizer:id,name,email');

        return response(Appointments::ics($appointment), 200, [
            'Content-Type' => 'text/calendar; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.Appointments::icsFilename($appointment).'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** Giờ bận 07:00–19:00 của một ngày cho danh sách email (Google freeBusy nếu có quyền + lịch trong hệ thống). */
    public function freeBusy(Request $request): JsonResponse
    {
        $u = $request->user();
        abort_unless(Appointments::canCreateAny($u), 403, 'Vai trò của bạn không đặt được lịch hẹn.');
        $d = $request->validate([
            'emails' => ['required', 'array', 'min:1', 'max:'.Appointment::MAX_ATTENDEES],
            'emails.*' => ['required', 'string', 'max:254', 'regex:'.MailComposeRequest::EMAIL_RE],
            'date' => ['required', 'date_format:Y-m-d'],
            'exclude_id' => ['nullable', 'uuid'],
        ], ['emails.*.regex' => 'Email chưa hợp lệ: :input'], ['emails' => 'danh sách email', 'date' => 'ngày']);

        return response()->json(Appointments::freeBusy($u, $d['emails'], $d['date'], $d['exclude_id'] ?? null) + [
            'google' => ['freebusy' => GoogleApi::connected($u, 'freebusy')],
        ]);
    }

    /** Dựng thư mời / báo đổi giờ / báo huỷ từ mẫu, kèm các kênh gửi người dùng dùng được. */
    public function mailDraft(Request $request, Appointment $appointment): JsonResponse
    {
        $u = $request->user();
        $a = $appointment->load(self::WITH);
        $this->manageable($u, $a);
        $d = $request->validate([
            'purpose' => ['nullable', Rule::in(['invite', 'reschedule', 'cancel'])],
            'template_key' => ['nullable', 'string', 'max:64'],
        ], [], ['purpose' => 'loại thư', 'template_key' => 'mẫu thư']);
        $purpose = $d['purpose'] ?? ($a->status === 'cancelled' ? 'cancel' : 'invite');
        $key = $d['template_key'] ?? match ($purpose) {
            'reschedule' => 'appointment_reschedule',
            'cancel' => 'appointment_cancel',
            default => $a->kind === 'interview' ? 'interview_invite' : 'appointment_invite',
            // interview_invite: mẫu của HR trong bảng; chưa có thì MailTemplates dùng mẫu có sẵn appointment_interview
        };
        $tpl = MailTemplates::appointmentTemplate($key);
        $vars = MailTemplates::appointmentVars($a, $u->email);
        $body = MailTemplates::render($tpl['body'] ?? '', $vars);
        $subject = MailTemplates::render($tpl['subject'] ?? '', $vars);
        $warnings = [];
        if (! $tpl) {
            $warnings[] = 'Không tìm thấy mẫu thư này.';
        } elseif (! MailTemplates::hasTimeVars($tpl['subject'].$tpl['body'])) {
            $warnings[] = 'Mẫu thư này không dùng biến ngày giờ hẹn ({{thoi_gian_phong_van}}, {{ngay_hen}}, {{gio_hen}}) — nội dung có thể đang ghi giờ khác. '
                .'Sửa nội dung trước khi gửi, hoặc chọn mẫu "(mẫu có sẵn)".';
        }

        $db = EmailTemplate::orderBy('name')->get(['key', 'name'])->map(fn ($t) => ['key' => $t->key, 'name' => $t->name]);
        $builtins = collect(MailTemplates::APPOINTMENT_TEMPLATES)
            ->reject(fn ($_, $k) => $db->contains('key', $k))
            ->map(fn ($t, $k) => ['key' => $k, 'name' => $t[0].' (mẫu có sẵn)'])->values();

        return response()->json([
            'purpose' => $purpose,
            'template_key' => $key,
            'template_found' => $tpl !== null,
            'templates' => $db->concat($builtins)->values(),
            'to' => $this->defaultTo($a, $u),
            'subject' => $subject['out'],
            'body' => $body['out'],
            'missing' => array_values(array_unique([...$subject['missing'], ...$body['missing']])),
            'warnings' => $warnings,
            'channels' => MailSender::channels($u),
            'ics_filename' => Appointments::icsFilename($a),
        ]);
    }

    /**
     * Gửi thư của lịch hẹn. via: auto (Gmail của người dùng → SMTP), gmail_api, smtp (chỉ HR), compose (đã mở Gmail
     * soạn sẵn ở trình duyệt — chỉ ghi lịch sử). Kèm file .ics nếu attach_ics.
     */
    public function mailSend(Request $request, Appointment $appointment): JsonResponse
    {
        $u = $request->user();
        $a = $appointment->load(self::WITH);
        $this->manageable($u, $a);
        $d = $this->validateMail($request);
        $via = $d['via'] ?? 'auto';
        $ch = MailSender::channels($u);
        $channel = match ($via) {
            'auto' => $ch['gmail'] ? 'gmail_api' : ($ch['smtp'] ? 'smtp' : null),
            default => $via,
        };
        if ($channel === null) {
            return response()->json(['message' => 'Chưa có kênh gửi từ máy chủ: kết nối Gmail (Tài khoản → Kết nối Google) hoặc dùng "Mở Gmail soạn sẵn".',
                'code' => 'no_channel'], 422);
        }
        if ($channel === 'gmail_api' && ! $ch['gmail']) {
            return response()->json(['message' => 'Chưa kết nối Gmail. Bấm Kết nối Google (quyền gửi thư).', 'code' => 'gmail_not_connected'], 422);
        }
        if ($channel === 'smtp') {
            abort_unless($u->isHr(), 403, 'Chỉ HR gửi được qua máy chủ thư của công ty. Kết nối Gmail để gửi từ hộp thư của bạn.');
            abort_unless(MailSender::smtpReady(), 422, 'Máy chủ thư (SMTP) chưa được cấu hình.');
        }

        $purpose = $d['purpose'] ?? 'invite';
        $error = null;
        if ($channel !== 'compose') {
            $attachments = ($d['attach_ics'] ?? true) ? [[
                'filename' => Appointments::icsFilename($a),
                'mime' => 'text/calendar; charset=UTF-8; method='.($purpose === 'cancel' ? 'CANCEL' : 'PUBLISH'),
                'content' => Appointments::ics($a, $purpose === 'cancel' ? 'CANCEL' : 'PUBLISH'),
            ]] : [];
            $error = MailSender::send($u, $channel, $d['to'], $d['cc'] ?? null, $d['subject'], $d['body'], $attachments)['error'];
        }

        $log = DB::transaction(function () use ($a, $d, $u, $channel, $error) {
            $log = (new EmailLog)->forceFill([
                'candidate_id' => $a->candidate_id, 'employee_id' => $a->employee_id, 'appointment_id' => $a->id,
                'template_key' => $d['template_key'] ?? null, 'to_email' => $d['to'], 'cc_email' => ($d['cc'] ?? null) ?: null,
                'subject' => $d['subject'], 'body' => $d['body'],
                'channel' => $channel === 'compose' ? 'gmail' : $channel,
                'status' => $channel === 'compose' ? 'opened_in_gmail' : ($error ? 'failed' : 'sent'),
                'error' => $error, 'created_by' => $u->id,
            ]);
            $log->save();

            return $log;
        });
        $label = ['invite' => 'thư mời', 'reschedule' => 'thư báo đổi giờ', 'cancel' => 'thư báo huỷ'][$purpose];
        $viaLabel = ['gmail_api' => 'Gmail', 'smtp' => 'máy chủ thư', 'compose' => 'Gmail soạn sẵn'][$channel];
        if (! $error) {
            Appointments::history($a, ($channel === 'compose' ? 'Mở Gmail soạn ' : 'Gửi ').$label.' tới '.$d['to'].' ('.$viaLabel.') — "'.$a->title.'"');
        }
        Audit::log('appointments.mail', $a, ['to' => $d['to'], 'purpose' => $purpose, 'channel' => $log->channel, 'status' => $log->status]);

        if ($error) {
            return response()->json(['message' => 'Gửi lỗi: '.$error, 'code' => 'send_failed', 'data' => $log->fresh()], 502);
        }

        return response()->json(['data' => $log->fresh(), 'channel' => $channel], 201);
    }

    // ---------------- nội bộ ----------------

    private function validateMail(Request $request): array
    {
        $clean = fn ($s) => is_string($s) ? (trim(preg_replace('/[\r\n]+/', ' ', $s)) ?: null) : $s;
        $request->merge([
            'to' => $clean($request->input('to')), 'cc' => $clean($request->input('cc')), 'subject' => $clean($request->input('subject')),
            'body' => is_string($request->input('body')) ? str_replace("\r\n", "\n", $request->input('body')) : $request->input('body'),
        ]);
        $addresses = function (string $label) {
            return function ($attr, $value, $fail) use ($label) {
                $list = MailComposeRequest::splitAddresses($value);
                if (count($list) > Appointment::MAX_ATTENDEES) {
                    $fail("{$label}: tối đa ".Appointment::MAX_ATTENDEES.' địa chỉ.');
                }
                foreach ($list as $x) {
                    if (! preg_match(MailComposeRequest::EMAIL_RE, $x) || ! filter_var($x, FILTER_VALIDATE_EMAIL)) {
                        $fail("{$label} có địa chỉ chưa hợp lệ: {$x}");

                        return;
                    }
                }
            };
        };
        $compose = $request->input('via') === 'compose';

        return $request->validate([
            'to' => ['required', 'string', 'max:2000', $addresses('Người nhận')],
            'cc' => ['nullable', 'string', 'max:2000', $addresses('CC')],
            'subject' => ['required', 'string', 'max:500'],
            'body' => $compose ? ['nullable', 'string', 'max:50000'] : ['required', 'string', 'min:'.MailComposeRequest::MIN_BODY, 'max:50000'],
            'template_key' => ['nullable', 'string', 'max:64'],
            'via' => ['nullable', Rule::in(['auto', 'gmail_api', 'smtp', 'compose'])],
            'attach_ics' => ['sometimes', 'boolean'],
            'purpose' => ['nullable', Rule::in(['invite', 'reschedule', 'cancel'])],
        ], [
            'to.required' => 'Email người nhận chưa hợp lệ.', 'subject.required' => 'Chưa có tiêu đề.',
            'body.required' => 'Nội dung thư đang trống.', 'body.min' => 'Nội dung thư quá ngắn (tối thiểu '.MailComposeRequest::MIN_BODY.' ký tự).',
        ], ['to' => 'người nhận', 'cc' => 'CC', 'subject' => 'tiêu đề', 'body' => 'nội dung', 'via' => 'kênh gửi']);
    }

    /** Giá trị đã kiểm từ form → thuộc tính. Ứng viên của lịch phỏng vấn tự được thêm làm khách (nếu có email). */
    private function fill(AppointmentRequest $request): array
    {
        $v = $request->validated();
        $out = [
            'kind' => $v['kind'],
            'title' => $v['title'] ?? null,
            'candidate_id' => $v['candidate_id'] ?? null,
            'job_id' => $v['job_id'] ?? null,
            'employee_id' => $v['employee_id'] ?? null,
            'starts_at' => Appointments::parseLocal($v['starts_at']),
            'ends_at' => Appointments::parseLocal($v['ends_at']),
            'location' => $v['location'] ?? null,
            'online' => (bool) ($v['online'] ?? false),
            'description' => $v['description'] ?? null,
            'attendees' => array_values($v['attendees'] ?? []),
        ];
        if ($request->has('send_updates')) {
            $out['send_updates'] = (bool) $v['send_updates'];
        }

        return $out;
    }

    /** Tiêu đề / vị trí mặc định của lịch phỏng vấn; giữ trạng thái phản hồi cũ của khách khi sửa. */
    private function defaults(Appointment $a): void
    {
        $cand = $a->candidate_id ? Candidate::with('job:id,title')->find($a->candidate_id) : null;
        if ($cand && ! $a->job_id && $cand->job_id) {
            $a->job_id = $cand->job_id;
        }
        if (! $a->title) {
            $a->title = 'Phỏng vấn '.($cand?->full_name ?? 'ứng viên').($cand?->job?->title ? ' – '.$cand->job->title : '');
        }
        $att = $a->attendees ?? [];
        if ($a->kind === 'interview' && $cand?->email && ! in_array(strtolower($cand->email), Appointment::emailsOf($att), true)) {
            array_unshift($att, ['email' => strtolower(trim($cand->email)), 'name' => $cand->full_name, 'role' => 'candidate']);
        }
        $old = collect((array) ($a->getOriginal('attendees') ?? []))->keyBy(fn ($x) => strtolower($x['email'] ?? ''));
        $a->attendees = array_map(function ($x) use ($old) {
            $x['role'] ??= 'guest';
            $prev = $old->get(strtolower($x['email']));
            if ($prev && ! empty($prev['response_status'])) {
                $x['response_status'] = $prev['response_status'];
            }

            return array_filter($x, fn ($v) => $v !== null);
        }, $att);
    }

    private function defaultTo(Appointment $a, User $u): string
    {
        if ($a->kind === 'interview') {
            return (string) ($a->candidate?->email ?? collect($a->attendees ?? [])->firstWhere('role', 'candidate')['email'] ?? '');
        }
        $own = Appointments::ownEmails($u);

        return implode(', ', array_values(array_diff(Appointment::emailsOf($a->attendees ?? []), $own)));
    }

    private function result(Appointment $a, User $u, array $sync): array
    {
        $emails = $a->participantEmails();

        return [
            'data' => $this->present($a, $u),
            'google' => $sync['google'],
            'warning' => $sync['warning'],
            'conflicts' => $a->status === 'scheduled'
                ? Appointments::conflicts($u, $a->starts_at, $a->ends_at, $emails, $a->candidate_id, $a->id) : [],
        ];
    }

    private function present(Appointment $a, User $u): array
    {
        $isOrganizer = $a->organizer_user_id === $u->id;

        return [
            'id' => $a->id,
            'kind' => $a->kind,
            'kind_label' => $a->kindLabel(),
            'title' => $a->title,
            'candidate' => $a->candidate ? $a->candidate->only(['id', 'full_name', 'email', 'stage']) : null,
            'job' => $a->job ? $a->job->only(['id', 'title', 'department']) : null,
            'employee' => $a->employee ? $a->employee->only(['id', 'full_name', 'email', 'title']) : null,
            'starts_at' => Appointments::iso($a->starts_at),
            'ends_at' => Appointments::iso($a->ends_at),
            'when' => MailTemplates::appointmentWhen($a->starts_at, $a->ends_at),
            'location' => $a->location,
            'online' => $a->online,
            'meet_url' => $a->meet_url,
            'attendees' => $a->attendees ?? [],
            'description' => $a->description,
            'organizer' => $a->organizer ? $a->organizer->only(['id', 'name', 'email']) : null,
            'is_organizer' => $isOrganizer,
            'google_event' => (bool) $a->google_event_id,
            'google_html_link' => $a->google_html_link,
            'calendar_synced' => $a->calendar_synced,
            'sync_error' => $a->sync_error,
            'send_updates' => $a->send_updates,
            'status' => $a->status,
            'status_label' => Appointment::STATUSES[$a->status] ?? $a->status,
            'result_note' => $a->result_note,
            'cancel_reason' => $a->cancel_reason,
            'attendees_refreshed_at' => $a->attendees_refreshed_at ? Appointments::iso($a->attendees_refreshed_at) : null,
            'created_at' => $a->created_at ? Appointments::iso($a->created_at) : null,
            'can_manage' => Appointments::canManage($u, $a),
            'can_sync' => $isOrganizer && $a->status === 'scheduled',
            'gcal_template_url' => Appointments::templateUrl($a),
        ];
    }

    private function viewable(User $u, Appointment $a): void
    {
        abort_unless(Appointments::canView($u, $a), 403, 'Bạn không xem được lịch hẹn này.');
    }

    private function manageable(User $u, Appointment $a): void
    {
        $this->viewable($u, $a);
        abort_unless(Appointments::canManage($u, $a), 403, 'Chỉ người tổ chức hoặc HR (có quyền với loại lịch này) mới sửa được lịch hẹn.');
    }
}

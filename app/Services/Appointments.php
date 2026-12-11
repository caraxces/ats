<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\CandidateEvent;
use App\Models\Employee;
use App\Models\GoogleAccount;
use App\Models\User;
use App\Services\Google\GoogleApi;
use App\Services\Google\GoogleException;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Nghiệp vụ Lịch hẹn: phạm vi xem / quyền sửa, đồng bộ Google Calendar của người tổ chức, kiểm trùng giờ,
 * giờ bận (freeBusy + lịch trong hệ thống), file .ics và link "Thêm vào Google Calendar".
 *
 * Nguyên tắc đồng bộ: chỉ dùng token Google của CHÍNH người đang thao tác. Người khác (HR) sửa / huỷ lịch do
 * người khác tổ chức thì hệ thống vẫn lưu, nhưng không đụng vào lịch Google của người tổ chức — đánh dấu
 * "chưa đồng bộ" để người tổ chức bấm "Thử đồng bộ lại" (họ chỉ cấp quyền cho ứng dụng thay mặt chính họ).
 */
final class Appointments
{
    public const TZ = 'Asia/Ho_Chi_Minh';

    /** Khung giờ của dải giờ bận / lịch tuần. */
    public const DAY_FROM = '07:00';

    public const DAY_TO = '19:00';

    public const REMINDER_MINUTES = 30;

    // ---------------- quyền & phạm vi ----------------

    /** Tạo / sửa lịch loại này: phỏng vấn cần candidates.edit, loại khác cần mail.create. */
    public static function kindPerm(User $u, string $kind): bool
    {
        return $kind === 'interview' ? $u->hasPerm('candidates', 'edit') : $u->hasPerm('mail', 'create');
    }

    /** Có thể tạo ít nhất một loại lịch. */
    public static function canCreateAny(User $u): bool
    {
        return $u->hasPerm('candidates', 'edit') || $u->hasPerm('mail', 'create');
    }

    /** Sửa / huỷ / ghi kết quả / gửi thư: người tổ chức hoặc HR, và có quyền theo loại lịch. */
    public static function canManage(User $u, Appointment $a): bool
    {
        return ($u->isHr() || $a->organizer_user_id === $u->id) && self::kindPerm($u, $a->kind);
    }

    /** Email của chính người dùng: email đăng nhập + email hồ sơ nhân sự đã gắn. @return list<string> */
    public static function ownEmails(User $u): array
    {
        $emails = [strtolower($u->email)];
        if ($u->employee_id && ($e = Employee::whereKey($u->employee_id)->value('email'))) {
            $emails[] = strtolower(trim($e));
        }

        return array_values(array_unique(array_filter($emails)));
    }

    /**
     * Lịch người dùng xem được. HR: tất cả. Người khác: lịch mình tổ chức, lịch mình là khách,
     * và lịch gắn ứng viên nếu được xem ứng viên (candidates.view — xem được mọi ứng viên, như màn hình Tuyển dụng).
     */
    public static function scopeVisible(Builder $q, User $u): Builder
    {
        if ($u->isHr()) {
            return $q;
        }
        $emails = self::ownEmails($u);
        $seesCandidates = $u->hasPerm('candidates', 'view');

        return $q->where(function (Builder $w) use ($u, $emails, $seesCandidates) {
            $w->where('organizer_user_id', $u->id);
            foreach ($emails as $e) {
                $w->orWhere(fn (Builder $g) => $g->withGuest($e));
            }
            if ($seesCandidates) {
                $w->orWhereNotNull('candidate_id');
            }
        });
    }

    /** "Của tôi": mình tổ chức hoặc là khách. */
    public static function scopeMine(Builder $q, User $u): Builder
    {
        $emails = self::ownEmails($u);

        return $q->where(function (Builder $w) use ($u, $emails) {
            $w->where('organizer_user_id', $u->id);
            foreach ($emails as $e) {
                $w->orWhere(fn (Builder $g) => $g->withGuest($e));
            }
        });
    }

    public static function canView(User $u, Appointment $a): bool
    {
        return self::scopeVisible(Appointment::whereKey($a->id), $u)->exists();
    }

    // ---------------- Google Calendar ----------------

    /** Sự kiện Google từ lịch hẹn (giờ VN, có timeZone; nhắc trước 30 phút). */
    public static function googleEvent(Appointment $a): array
    {
        return [
            'summary' => $a->title,
            'description' => (string) ($a->description ?? ''),
            'location' => (string) ($a->location ?? ''),
            'start' => ['dateTime' => self::iso($a->starts_at), 'timeZone' => self::TZ],
            'end' => ['dateTime' => self::iso($a->ends_at), 'timeZone' => self::TZ],
            'attendees' => array_map(fn ($x) => array_filter([
                'email' => $x['email'], 'displayName' => $x['name'] ?? null,
            ], fn ($v) => $v !== null && $v !== ''), $a->attendees ?? []),
            'reminders' => ['useDefault' => false, 'overrides' => [['method' => 'popup', 'minutes' => self::REMINDER_MINUTES]]],
        ];
    }

    /**
     * Đẩy trạng thái hiện tại của lịch lên Google Calendar của người tổ chức (tạo / cập nhật / xoá khi đã huỷ).
     * Không ném lỗi: lỗi Google → lưu calendar_synced=false + sync_error, trả cảnh báo cho người dùng.
     *
     * @return array{google: string, warning: ?string} google: synced | failed | not_connected | not_organizer | system_only
     */
    public static function sync(Appointment $a, User $actor): array
    {
        $isOrganizer = $a->organizer_user_id === $actor->id;
        if (! $isOrganizer) {
            if (! $a->google_event_id) {
                return ['google' => 'system_only', 'warning' => null];
            }
            $who = $a->organizer?->name ?: 'người tổ chức';
            $msg = "Đã lưu trong hệ thống, nhưng lịch Google của {$who} chưa được cập nhật (chỉ người tổ chức cập nhật được lịch Google của họ). "
                .'Người tổ chức mở lịch hẹn và bấm "Thử đồng bộ lại".';
            $a->forceFill(['calendar_synced' => false, 'sync_error' => $msg])->save();

            return ['google' => 'not_organizer', 'warning' => $msg];
        }

        if (! GoogleApi::connected($actor, 'calendar')) {
            if (! $a->google_event_id) {
                $a->forceFill(['calendar_synced' => false, 'sync_error' => null])->save();

                return ['google' => 'not_connected', 'warning' => null];
            }
            $msg = 'Bạn chưa kết nối Google (hoặc chưa cấp quyền Lịch) nên lịch Google chưa được cập nhật. Kết nối Google rồi bấm "Thử đồng bộ lại".';
            $a->forceFill(['calendar_synced' => false, 'sync_error' => $msg])->save();

            return ['google' => 'failed', 'warning' => $msg];
        }

        $send = $a->send_updates ? 'all' : 'none';
        try {
            $api = GoogleApi::for($actor, 'calendar');
            if (in_array($a->status, ['cancelled'], true)) {
                if ($a->google_event_id) {
                    $api->deleteEvent($a->google_event_id, $send);
                }
                $a->forceFill(['google_event_id' => null, 'google_html_link' => null, 'calendar_synced' => true, 'sync_error' => null])->save();

                return ['google' => 'synced', 'warning' => null];
            }
            $meet = $a->online && ! $a->meet_url;
            // Bỏ họp trực tuyến → gỡ luôn link Meet trên Google (cập nhật thường không gỡ).
            $patch = self::googleEvent($a) + ($a->online ? [] : ['conferenceData' => null]);
            $ev = $a->google_event_id
                ? $api->updateEvent($a->google_event_id, $patch, $meet, $send)
                : $api->createEvent(self::googleEvent($a), $meet, $send);
            self::absorbEvent($a, $ev);
            $a->forceFill(['calendar_synced' => true, 'sync_error' => null])->save();

            return ['google' => 'synced', 'warning' => null];
        } catch (GoogleException $e) {
            $msg = 'Đã lưu trong hệ thống nhưng chưa đồng bộ được Google Calendar: '.$e->getMessage();
        } catch (\Throwable $e) {
            report($e);
            $msg = 'Đã lưu trong hệ thống nhưng chưa đồng bộ được Google Calendar: không kết nối được Google ('.Str::limit($e->getMessage(), 160).').';
        }
        $a->forceFill(['calendar_synced' => false, 'sync_error' => $msg])->save();

        return ['google' => 'failed', 'warning' => $msg];
    }

    /** Ghi id / link / Meet / trạng thái phản hồi từ sự kiện Google vào lịch hẹn (chưa save). */
    public static function absorbEvent(Appointment $a, array $ev): void
    {
        $a->google_event_id = $ev['id'] ?? $a->google_event_id;
        $a->google_ical_uid = $ev['iCalUID'] ?? $a->google_ical_uid;
        $a->google_html_link = $ev['htmlLink'] ?? $a->google_html_link;
        $meet = $ev['hangoutLink'] ?? collect($ev['conferenceData']['entryPoints'] ?? [])->firstWhere('entryPointType', 'video')['uri'] ?? null;
        if ($meet) {
            $a->meet_url = $meet;
        }
        $status = [];
        foreach ($ev['attendees'] ?? [] as $g) {
            if (isset($g['email'])) {
                $status[strtolower($g['email'])] = $g['responseStatus'] ?? null;
            }
        }
        if ($status) {
            $a->attendees = array_map(function ($x) use ($status) {
                $s = $status[strtolower($x['email'])] ?? null;

                return $s ? ['response_status' => $s] + $x : $x;
            }, $a->attendees ?? []);
            $a->attendees_refreshed_at = now();
        }
    }

    /**
     * Làm mới trạng thái phản hồi của khách từ Google (chỉ khi người xem là người tổ chức, tối đa 2 phút/lần).
     * GoogleApi chưa có hàm đọc một sự kiện nên gọi thẳng GET events/{id} bằng token của người tổ chức.
     */
    public static function refreshAttendees(Appointment $a, User $viewer): ?string
    {
        if ($a->organizer_user_id !== $viewer->id || ! $a->google_event_id || $a->status === 'cancelled') {
            return null;
        }
        if ($a->attendees_refreshed_at && $a->attendees_refreshed_at->gt(now()->subMinutes(2))) {
            return null;
        }
        $acc = GoogleAccount::find($viewer->id);
        if (! $acc?->can('calendar')) {
            return null;
        }
        try {
            $ev = (new GoogleApi($acc))->getEvent($a->google_event_id);
            if ($ev === null) {
                return 'Sự kiện không còn trên Google Calendar (có thể đã bị xoá ở Google).';
            }
            self::absorbEvent($a, $ev);
            $a->attendees_refreshed_at = now();
            $a->save();
        } catch (\Throwable $e) {
            report($e);
        }

        return null;
    }

    // ---------------- trùng giờ & giờ bận ----------------

    /**
     * Lịch khác (đang hiệu lực) bị chồng giờ có chung người tham gia (khách / người tổ chức) hoặc chung ứng viên.
     *
     * @param  list<string>  $emails
     * @return list<array{id: string, title: string, starts_at: string, ends_at: string, who: list<string>}>
     */
    public static function conflicts(User $viewer, CarbonInterface $from, CarbonInterface $to, array $emails, ?string $candidateId, ?string $excludeId = null): array
    {
        $emails = array_values(array_unique(array_map('strtolower', array_filter($emails))));
        $rows = Appointment::with('organizer:id,name,email', 'candidate:id,full_name')
            ->where('status', 'scheduled')->overlapping($from, $to)
            ->when($excludeId, fn ($q) => $q->whereKeyNot($excludeId))
            ->orderBy('starts_at')->limit(200)->get();
        $out = [];
        foreach ($rows as $o) {
            $shared = array_values(array_intersect($emails, $o->participantEmails()));
            $sameCandidate = $candidateId && $o->candidate_id === $candidateId;
            if (! $shared && ! $sameCandidate) {
                continue;
            }
            $visible = self::canView($viewer, $o);
            $out[] = [
                'id' => $visible ? $o->id : null,
                'title' => $visible ? $o->title : 'Một lịch hẹn khác',
                'starts_at' => self::iso($o->starts_at),
                'ends_at' => self::iso($o->ends_at),
                'who' => $sameCandidate && $o->candidate ? [...$shared, 'ứng viên '.$o->candidate->full_name] : $shared,
            ];
        }

        return $out;
    }

    /**
     * Giờ bận của từng email trong khung 07:00–19:00 của một ngày: Google freeBusy (nếu người dùng đã cấp quyền
     * freebusy) + lịch hẹn trong hệ thống.
     *
     * @param  list<string>  $emails
     */
    public static function freeBusy(User $u, array $emails, string $date, ?string $excludeId = null): array
    {
        $from = Carbon::parse($date.' '.self::DAY_FROM, self::TZ);
        $to = Carbon::parse($date.' '.self::DAY_TO, self::TZ);
        $emails = array_values(array_unique(array_map(fn ($e) => strtolower(trim($e)), $emails)));
        $people = [];
        foreach ($emails as $e) {
            $people[$e] = ['email' => $e, 'busy' => [], 'error' => null];
        }

        $source = 'system';
        $googleError = null;
        if (GoogleApi::connected($u, 'freebusy')) {
            try {
                $res = GoogleApi::for($u, 'freebusy')->freeBusy($emails, self::iso($from), self::iso($to));
                $source = 'google';
                foreach ($res as $email => $c) {
                    $k = strtolower($email);
                    if (! isset($people[$k])) {
                        continue;
                    }
                    if ($c['error']) {
                        $people[$k]['error'] = $c['error'] === 'notFound'
                            ? 'Không xem được lịch Google (ngoài công ty hoặc chưa chia sẻ).' : 'Không xem được lịch Google ('.$c['error'].').';
                    }
                    foreach ($c['busy'] as $b) {
                        $people[$k]['busy'][] = ['start' => self::iso(Carbon::parse($b['start'])), 'end' => self::iso(Carbon::parse($b['end'])), 'source' => 'google'];
                    }
                }
            } catch (GoogleException $e) {
                $googleError = $e->getMessage();
            } catch (\Throwable $e) {
                report($e);
                $googleError = 'Không lấy được giờ bận từ Google.';
            }
        }

        $rows = Appointment::with('organizer:id,email')->where('status', 'scheduled')->overlapping($from, $to)
            ->when($excludeId, fn ($q) => $q->whereKeyNot($excludeId))->get();
        foreach ($rows as $o) {
            $visible = self::canView($u, $o);
            foreach (array_intersect(array_keys($people), $o->participantEmails()) as $e) {
                $people[$e]['busy'][] = [
                    'start' => self::iso($o->starts_at->max($from)), 'end' => self::iso($o->ends_at->min($to)),
                    'source' => 'system', 'title' => $visible ? $o->title : null, 'id' => $visible ? $o->id : null,
                ];
            }
        }
        foreach ($people as &$p) {
            usort($p['busy'], fn ($x, $y) => strcmp($x['start'], $y['start']));
        }

        return [
            'date' => $date, 'from' => self::iso($from), 'to' => self::iso($to),
            'source' => $source, 'google_error' => $googleError, 'people' => array_values($people),
        ];
    }

    // ---------------- lịch sử ứng viên ----------------

    public static function history(Appointment $a, string $text): void
    {
        if ($a->candidate_id) {
            CandidateEvent::create(['candidate_id' => $a->candidate_id, 'type' => 'appointment', 'body' => $text]);
        }
    }

    /** "Phỏng vấn · 09:00 – 10:00, Thứ Năm 22/10/2026 · Người phỏng vấn: A, B" */
    public static function summary(Appointment $a): string
    {
        $who = array_map(fn ($x) => ($x['name'] ?? '') ?: $x['email'], $a->interviewers());
        $label = $a->kind === 'interview' ? 'Người phỏng vấn' : 'Khách';

        $head = str_starts_with(mb_strtolower($a->title), mb_strtolower($a->kindLabel())) ? '"'.$a->title.'"' : $a->kindLabel().' "'.$a->title.'"';

        return $head.' · '.MailTemplates::appointmentWhen($a->starts_at, $a->ends_at)
            .($who ? ' · '.$label.': '.implode(', ', $who) : '');
    }

    // ---------------- .ics & link Google Calendar ----------------

    /** File iCalendar (RFC 5545). PUBLISH = "thêm vào lịch"; CANCEL = báo huỷ. UID trùng sự kiện Google nếu đã đồng bộ. */
    public static function ics(Appointment $a, string $method = 'PUBLISH'): string
    {
        $utc = fn (CarbonInterface $d) => $d->copy()->setTimezone('UTC')->format('Ymd\THis\Z');
        $cancel = $method === 'CANCEL' || $a->status === 'cancelled';
        $desc = trim(($a->description ?? '').($a->meet_url ? "\n\nGoogle Meet: ".$a->meet_url : ''));
        $lines = [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Helidirect//HR//VI', 'CALSCALE:GREGORIAN', 'METHOD:'.($cancel ? 'CANCEL' : 'PUBLISH'),
            'BEGIN:VEVENT',
            'UID:'.self::icsText($a->google_ical_uid ?: $a->id.'@hr.helidirect.com'),
            'DTSTAMP:'.$utc(now()),
            'DTSTART:'.$utc($a->starts_at),
            'DTEND:'.$utc($a->ends_at),
            'SEQUENCE:'.((int) $a->sequence + ($cancel ? 1 : 0)),
            'STATUS:'.($cancel ? 'CANCELLED' : 'CONFIRMED'),
            'SUMMARY:'.self::icsText($a->title),
        ];
        if ($desc !== '') {
            $lines[] = 'DESCRIPTION:'.self::icsText($desc);
        }
        $loc = trim(implode(' · ', array_filter([$a->location, $a->meet_url])));
        if ($loc !== '') {
            $lines[] = 'LOCATION:'.self::icsText($loc);
        }
        if ($a->meet_url) {
            $lines[] = 'URL:'.self::icsText($a->meet_url);
        }
        if ($o = $a->organizer) {
            $lines[] = 'ORGANIZER;CN='.self::icsParam($o->name ?: $o->email).':mailto:'.$o->email;
        }
        foreach ($a->attendees ?? [] as $x) {
            $lines[] = 'ATTENDEE;CN='.self::icsParam(($x['name'] ?? '') ?: $x['email']).';ROLE=REQ-PARTICIPANT:mailto:'.$x['email'];
        }
        if (! $cancel) {
            array_push($lines, 'BEGIN:VALARM', 'ACTION:DISPLAY', 'DESCRIPTION:'.self::icsText($a->title), 'TRIGGER:-PT'.self::REMINDER_MINUTES.'M', 'END:VALARM');
        }
        array_push($lines, 'END:VEVENT', 'END:VCALENDAR');

        return implode("\r\n", array_map([self::class, 'fold'], $lines))."\r\n";
    }

    public static function icsFilename(Appointment $a): string
    {
        $slug = Str::slug(Str::ascii($a->title)) ?: 'lich-hen';

        return Str::limit($slug, 60, '').'-'.$a->starts_at->copy()->setTimezone(self::TZ)->format('Ymd-Hi').'.ics';
    }

    /** Link mở Google Calendar với sự kiện điền sẵn (khi người tạo chưa kết nối Google). */
    public static function templateUrl(Appointment $a): string
    {
        $utc = fn (CarbonInterface $d) => $d->copy()->setTimezone('UTC')->format('Ymd\THis\Z');
        $q = array_filter([
            'action' => 'TEMPLATE',
            'text' => $a->title,
            'dates' => $utc($a->starts_at).'/'.$utc($a->ends_at),
            'details' => trim(($a->description ?? '').($a->meet_url ? "\n\nGoogle Meet: ".$a->meet_url : '')),
            'location' => $a->location,
            'add' => implode(',', Appointment::emailsOf($a->attendees ?? [])),
            'ctz' => self::TZ,
        ], fn ($v) => $v !== null && $v !== '');

        return 'https://calendar.google.com/calendar/render?'.http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    }

    // ---------------- tiện ích ----------------

    /** ISO 8601 theo giờ VN: 2026-10-22T09:00:00+07:00 */
    public static function iso(CarbonInterface $d): string
    {
        return $d->copy()->setTimezone(self::TZ)->toIso8601String();
    }

    /** Giờ người dùng nhập ("2026-10-22T09:00", hiểu là giờ VN; chuỗi có múi giờ thì theo múi giờ đó) → giờ ứng dụng. */
    public static function parseLocal(string $s): Carbon
    {
        return Carbon::parse($s, self::TZ)->setTimezone(config('app.timezone'));
    }

    private static function icsText(string $s): string
    {
        return str_replace(['\\', ';', ',', "\r\n", "\n", "\r"], ['\\\\', '\\;', '\\,', '\\n', '\\n', ''], $s);
    }

    private static function icsParam(string $s): string
    {
        return '"'.str_replace(['"', "\r", "\n"], ["'", '', ' '], $s).'"';
    }

    /** Gấp dòng dài quá 75 byte (không cắt giữa ký tự UTF-8). */
    private static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $out = [];
        $cur = '';
        foreach (mb_str_split($line) as $ch) {
            if (strlen($cur) + strlen($ch) > ($out ? 74 : 75)) {
                $out[] = $cur;
                $cur = '';
            }
            $cur .= $ch;
        }
        $out[] = $cur;

        return implode("\r\n ", $out);
    }
}

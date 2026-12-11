<?php

namespace App\Services\Google;

use App\Models\GoogleAccount;
use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Gọi Google Calendar, Gmail, Sheets bằng token của một người dùng. Dùng REST trực tiếp (Http client của Laravel,
 * nên test chỉ cần Http::fake) thay cho thư viện google/apiclient rất nặng.
 */
final class GoogleApi
{
    public const CAL = 'https://www.googleapis.com/calendar/v3';

    public const GMAIL = 'https://gmail.googleapis.com/gmail/v1';

    public const SHEETS = 'https://sheets.googleapis.com/v4/spreadsheets';

    public function __construct(public readonly GoogleAccount $account) {}

    /** Người dùng đã kết nối và có quyền cho tính năng này; không thì ném GoogleException kèm hướng dẫn. */
    public static function for(User|GoogleAccount $who, string $feature): self
    {
        $acc = $who instanceof GoogleAccount ? $who : GoogleAccount::find($who->id);
        if (! $acc) {
            throw new GoogleException('Chưa kết nối Google. Vào Tài khoản → Kết nối Google.', needsReconnect: true);
        }
        if (! $acc->can($feature)) {
            throw new GoogleException('Tài khoản Google chưa cấp quyền "'.(GoogleOAuth::LABELS[$feature] ?? $feature).'". Bấm Kết nối Google để cấp thêm.', needsReconnect: true);
        }

        return new self($acc);
    }

    public static function connected(User $u, string $feature): bool
    {
        return (bool) GoogleAccount::find($u->id)?->can($feature);
    }

    // ---------------- Calendar ----------------

    /** Tạo sự kiện trên lịch chính. $meet = tạo link Google Meet. sendUpdates=all → Google gửi lời mời cho khách. */
    public function createEvent(array $event, bool $meet = false, string $sendUpdates = 'all', string $calendar = 'primary'): array
    {
        if ($meet) {
            $event['conferenceData'] = ['createRequest' => [
                'requestId' => (string) Str::uuid(), 'conferenceSolutionKey' => ['type' => 'hangoutsMeet'],
            ]];
        }

        return $this->send('post', self::CAL.'/calendars/'.rawurlencode($calendar).'/events?'.http_build_query([
            'sendUpdates' => $sendUpdates, 'conferenceDataVersion' => $meet ? 1 : 0,
        ]), $event)->json();
    }

    public function updateEvent(string $eventId, array $patch, bool $meet = false, string $sendUpdates = 'all', string $calendar = 'primary'): array
    {
        if ($meet && ! isset($patch['conferenceData'])) {
            $patch['conferenceData'] = ['createRequest' => [
                'requestId' => (string) Str::uuid(), 'conferenceSolutionKey' => ['type' => 'hangoutsMeet'],
            ]];
        }

        // conferenceData = null trong $patch → gỡ link Meet (cần conferenceDataVersion=1).
        return $this->send('patch', self::CAL.'/calendars/'.rawurlencode($calendar).'/events/'.rawurlencode($eventId).'?'.http_build_query([
            'sendUpdates' => $sendUpdates, 'conferenceDataVersion' => $meet || array_key_exists('conferenceData', $patch) ? 1 : 0,
        ]), $patch)->json();
    }

    /** Đọc một sự kiện (vd trạng thái phản hồi của khách); null nếu đã bị xoá phía Google. */
    public function getEvent(string $eventId, string $calendar = 'primary'): ?array
    {
        $res = $this->send('get', self::CAL.'/calendars/'.rawurlencode($calendar).'/events/'.rawurlencode($eventId), null, [404, 410]);

        return $res->successful() ? (array) $res->json() : null;
    }

    /** Huỷ sự kiện; đã bị xoá phía Google (404/410) thì coi như xong. */
    public function deleteEvent(string $eventId, string $sendUpdates = 'all', string $calendar = 'primary'): void
    {
        $this->send('delete', self::CAL.'/calendars/'.rawurlencode($calendar).'/events/'.rawurlencode($eventId).'?'.http_build_query([
            'sendUpdates' => $sendUpdates,
        ]), null, [404, 410]);
    }

    /**
     * Giờ bận của từng email trong khoảng thời gian (chỉ xem được lịch trong công ty hoặc lịch được chia sẻ).
     *
     * @param  list<string>  $emails
     * @return array<string, array{busy: list<array{start: string, end: string}>, error: ?string}>
     */
    public function freeBusy(array $emails, string $fromIso, string $toIso, string $tz = 'Asia/Ho_Chi_Minh'): array
    {
        $res = $this->send('post', self::CAL.'/freeBusy', [
            'timeMin' => $fromIso, 'timeMax' => $toIso, 'timeZone' => $tz,
            'items' => array_map(fn ($e) => ['id' => $e], array_values($emails)),
        ])->json('calendars', []);
        $out = [];
        foreach ($res as $email => $c) {
            $out[$email] = ['busy' => $c['busy'] ?? [], 'error' => isset($c['errors']) ? ($c['errors'][0]['reason'] ?? 'error') : null];
        }

        return $out;
    }

    // ---------------- Gmail ----------------

    /**
     * Gửi thư từ Gmail của người dùng. $attachments: [['filename' => ..., 'mime' => ..., 'content' => bytes]].
     *
     * @return string id thư Gmail
     */
    public function sendMail(string $to, string $subject, string $body, ?string $cc = null, array $attachments = [], bool $html = false): string
    {
        $raw = self::mime($this->account->google_email, $to, $subject, $body, $cc, $attachments, $html);

        return (string) $this->send('post', self::GMAIL.'/users/me/messages/send', [
            'raw' => rtrim(strtr(base64_encode($raw), '+/', '-_'), '='),
        ])->json('id');
    }

    /** Thư MIME UTF-8 (tiêu đề tiếng Việt mã hoá RFC 2047). */
    public static function mime(string $from, string $to, string $subject, string $body, ?string $cc, array $attachments, bool $html): string
    {
        $enc = fn (string $s) => '=?UTF-8?B?'.base64_encode($s).'?=';
        $clean = fn (?string $s) => trim(str_replace(["\r", "\n"], ' ', (string) $s)); // chặn chèn header
        $headers = ['From: '.$clean($from), 'To: '.$clean($to)];
        if ($clean($cc) !== '') {
            $headers[] = 'Cc: '.$clean($cc);
        }
        $headers[] = 'Subject: '.$enc($clean($subject));
        $headers[] = 'MIME-Version: 1.0';
        $type = $html ? 'text/html' : 'text/plain';
        $part = "Content-Type: {$type}; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            .chunk_split(base64_encode($body));
        if (! $attachments) {
            return implode("\r\n", $headers)."\r\n".$part;
        }
        $b = 'hd_'.bin2hex(random_bytes(12));
        $msg = implode("\r\n", $headers)."\r\nContent-Type: multipart/mixed; boundary=\"{$b}\"\r\n\r\n--{$b}\r\n".$part;
        foreach ($attachments as $a) {
            $name = $enc($clean($a['filename']));
            $msg .= "--{$b}\r\nContent-Type: {$a['mime']}; name=\"{$name}\"\r\nContent-Disposition: attachment; filename=\"{$name}\"\r\n"
                ."Content-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($a['content']));
        }

        return $msg."--{$b}--";
    }

    // ---------------- Sheets ----------------

    /** Tên các tab của bảng tính. @return list<array{title: string, sheetId: int, rows: int, cols: int}> */
    public function sheetTabs(string $spreadsheetId): array
    {
        $json = $this->send('get', self::SHEETS.'/'.rawurlencode($spreadsheetId).'?fields='.rawurlencode('properties.title,sheets.properties'))->json();

        return array_map(fn ($s) => [
            'title' => $s['properties']['title'], 'sheetId' => $s['properties']['sheetId'],
            'rows' => $s['properties']['gridProperties']['rowCount'] ?? 0, 'cols' => $s['properties']['gridProperties']['columnCount'] ?? 0,
        ], $json['sheets'] ?? []);
    }

    /**
     * Đọc một vùng. Mặc định giá trị thô: ngày giờ là số serial (ngày kể từ 30/12/1899), không phụ thuộc định dạng hiển thị.
     *
     * @return list<list<mixed>>
     */
    public function getValues(string $spreadsheetId, string $range, string $render = 'UNFORMATTED_VALUE'): array
    {
        return $this->send('get', self::SHEETS.'/'.rawurlencode($spreadsheetId).'/values/'.rawurlencode($range).'?'.http_build_query([
            'valueRenderOption' => $render, 'dateTimeRenderOption' => 'SERIAL_NUMBER', 'majorDimension' => 'ROWS',
        ]))->json('values', []);
    }

    /** Ghi nhiều vùng một lượt. $data = [['range' => "'Tab'!Y5:AB5", 'values' => [[...]]], ...] */
    public function updateValues(string $spreadsheetId, array $data): void
    {
        if (! $data) {
            return;
        }
        $this->send('post', self::SHEETS.'/'.rawurlencode($spreadsheetId).'/values:batchUpdate', [
            'valueInputOption' => 'USER_ENTERED', 'data' => $data,
        ]);
    }

    // ---------------- chung ----------------

    private function http(): PendingRequest
    {
        return Http::withToken(GoogleOAuth::accessToken($this->account))->acceptJson()->timeout(30);
    }

    private function send(string $method, string $url, ?array $body = null, array $okStatuses = []): Response
    {
        $res = $body === null ? $this->http()->{$method}($url) : $this->http()->{$method}($url, $body);
        if ($res->successful() || in_array($res->status(), $okStatuses, true)) {
            $this->account->forceFill(['last_used_at' => now()])->save();

            return $res;
        }
        $msg = (string) ($res->json('error.message') ?? $res->json('error_description') ?? $res->body());
        if ($res->status() === 401) {
            throw new GoogleException('Phiên Google hết hạn — kết nối lại.', needsReconnect: true, status: 401);
        }
        if ($res->status() === 403 && str_contains($msg, 'insufficient')) {
            throw new GoogleException('Tài khoản Google chưa cấp đủ quyền — bấm Kết nối Google để cấp thêm.', needsReconnect: true, status: 403);
        }

        throw new GoogleException('Google báo lỗi ('.$res->status().'): '.Str::limit($msg, 300), status: $res->status());
    }
}

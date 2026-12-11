<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lịch hẹn (phỏng vấn, họp, onboarding, đánh giá thử việc…). Có thể đồng bộ sang Google Calendar của người tổ chức
 * (google_event_id). Giờ lưu theo múi giờ ứng dụng Asia/Ho_Chi_Minh.
 */
class Appointment extends Model
{
    use HasUuids;

    public const KINDS = [
        'interview' => 'Phỏng vấn', 'meeting' => 'Họp', 'onboarding' => 'Onboarding',
        'probation' => 'Đánh giá thử việc', 'other' => 'Khác',
    ];

    public const STATUSES = ['scheduled' => 'Đã đặt', 'done' => 'Đã diễn ra', 'cancelled' => 'Đã huỷ', 'no_show' => 'Không đến'];

    public const ROLES = ['candidate' => 'Ứng viên', 'interviewer' => 'Người phỏng vấn', 'guest' => 'Khách'];

    public const MAX_ATTENDEES = 50;

    protected $fillable = [
        'kind', 'title', 'candidate_id', 'job_id', 'employee_id', 'starts_at', 'ends_at', 'location', 'online', 'meet_url',
        'attendees', 'description', 'organizer_user_id', 'google_event_id', 'google_ical_uid', 'google_html_link',
        'calendar_synced', 'sync_error', 'send_updates', 'sequence', 'status', 'result_note', 'cancel_reason', 'cancelled_at',
        'attendees_refreshed_at', 'created_by',
    ];

    protected $attributes = ['kind' => 'interview', 'status' => 'scheduled', 'online' => false, 'calendar_synced' => false,
        'send_updates' => true, 'sequence' => 0];

    protected $hidden = ['attendee_emails'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'online' => 'boolean',
            'attendees' => 'array',
            'calendar_synced' => 'boolean',
            'send_updates' => 'boolean',
            'sequence' => 'integer',
            'cancelled_at' => 'datetime',
            'attendees_refreshed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Appointment $a) {
            $emails = self::emailsOf($a->attendees ?? []);
            $a->attendee_emails = $emails ? ','.implode(',', $emails).',' : null;
        });
    }

    /** @return list<string> email (chữ thường, không trùng) của danh sách khách. */
    public static function emailsOf(array $attendees): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($x) => strtolower(trim((string) ($x['email'] ?? ''))), $attendees))));
    }

    /** Email của mọi người tham gia: khách + người tổ chức. */
    public function participantEmails(): array
    {
        $out = self::emailsOf($this->attendees ?? []);
        if ($e = $this->organizer?->email) {
            $out[] = strtolower($e);
        }

        return array_values(array_unique($out));
    }

    /** Lịch có người này là khách (attendee_emails chứa email). */
    public function scopeWithGuest(Builder $q, string $email): Builder
    {
        // ESCAPE '!' chạy giống nhau trên SQLite và MariaDB ("_" rất hay gặp trong email).
        $e = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], strtolower(trim($email)));

        return $q->whereRaw("attendee_emails LIKE ? ESCAPE '!'", ['%,'.$e.',%']);
    }

    /** Hai khoảng giờ chồng nhau: [starts, ends) ∩ [from, to) ≠ ∅. */
    public function scopeOverlapping(Builder $q, $from, $to): Builder
    {
        return $q->where('starts_at', '<', $to)->where('ends_at', '>', $from);
    }

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class);
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(JobOpening::class, 'job_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'organizer_user_id');
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }

    /** Người phỏng vấn (hoặc mọi khách không phải ứng viên với loại lịch khác). */
    public function interviewers(): array
    {
        return array_values(array_filter($this->attendees ?? [], fn ($x) => ($x['role'] ?? 'guest') !== 'candidate'));
    }
}

<?php

namespace Tests\Feature\Schedule;

use App\Models\Appointment;
use App\Models\Candidate;
use App\Models\JobOpening;
use App\Models\User;
use App\Services\Google\GoogleApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Google\GoogleConnectTest;
use Tests\Feature\Mail\OfferTest;
use Tests\TestCase;

/** Nền chung cho test Lịch hẹn: "hôm nay" cố định 21/10/2026 10:00 giờ VN; mọi Google qua Http::fake. */
abstract class ScheduleTestCase extends TestCase
{
    use RefreshDatabase;

    public const EVENTS = GoogleApi::CAL.'/calendars/primary/events*';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-21 10:00', 'Asia/Ho_Chi_Minh'));
        OfferTest::seedTemplates();
        Http::preventStrayRequests();
    }

    protected function hr(string $email = 'hr.ann@helidirect.com'): User
    {
        return User::factory()->role('hr')->create(['email' => $email, 'name' => 'Ann HR']);
    }

    protected function connect(User $u, array $features = ['calendar', 'freebusy', 'gmail']): void
    {
        GoogleConnectTest::connect($u, $features);
    }

    protected function candidate(array $a = []): Candidate
    {
        $job = JobOpening::create(['title' => 'Kế toán tổng hợp', 'department' => 'Tài chính', 'location' => 'Văn phòng HCM']);

        return Candidate::create($a + ['full_name' => 'Trần Thị B', 'email' => 'tran.b@gmail.com', 'job_id' => $job->id]);
    }

    protected function payload(array $a = []): array
    {
        return $a + [
            'kind' => 'interview',
            'starts_at' => '2026-10-22T09:00',
            'ends_at' => '2026-10-22T10:00',
            'location' => 'Phòng họp tầng 3',
            'online' => false,
            'attendees' => [['email' => 'Interviewer.One@helidirect.com', 'name' => 'Người PV Một', 'role' => 'interviewer']],
            'description' => 'Vòng chuyên môn',
        ];
    }

    /** Sự kiện Google giả. */
    protected static function event(array $a = []): array
    {
        return $a + [
            'id' => 'ev1', 'iCalUID' => 'ev1@google.com', 'htmlLink' => 'https://www.google.com/calendar/event?eid=ev1',
            'attendees' => [['email' => 'tran.b@gmail.com', 'responseStatus' => 'needsAction'],
                ['email' => 'interviewer.one@helidirect.com', 'responseStatus' => 'accepted']],
        ];
    }

    protected function make(User $organizer, array $a = []): Appointment
    {
        return Appointment::create($a + [
            'kind' => 'meeting', 'title' => 'Họp thử', 'starts_at' => '2026-10-22 09:00:00', 'ends_at' => '2026-10-22 10:00:00',
            'organizer_user_id' => $organizer->id, 'created_by' => $organizer->id, 'attendees' => [],
        ])->fresh();
    }
}

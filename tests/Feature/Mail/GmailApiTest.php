<?php

namespace Tests\Feature\Mail;

use App\Models\EmailLog;
use App\Models\Offer;
use App\Models\User;
use App\Services\Google\GoogleApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Google\GoogleConnectTest;
use Tests\TestCase;

/** Mọi thư gửi từ máy chủ (offer, từ chối…) ưu tiên Gmail của chính người dùng khi đã kết nối Google. */
class GmailApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        OfferTest::seedTemplates();
        Http::preventStrayRequests();
    }

    private function hr(): User
    {
        return User::factory()->role('hr')->create(['email' => 'ann.nguyen@helidirect.com', 'name' => 'Ann Nguyen']);
    }

    private function mail(array $a = []): array
    {
        return $a + ['to' => 'b@gmail.com', 'subject' => 'Thư mời nhận việc - Kế toán',
            'body' => "Kính gửi Trần Thị B,\nCông ty trân trọng mời bạn nhận việc.", 'template_key' => 'offer_letter'];
    }

    public function test_status_reports_channel(): void
    {
        $hr = $this->hr();
        $this->actingAs($hr)->getJson('/api/mail/status')->assertOk()->assertJsonPath('channel', 'smtp')->assertJsonPath('gmail', false);
        GoogleConnectTest::connect($hr, ['gmail']);
        $this->getJson('/api/mail/status')->assertOk()
            ->assertJsonPath('channel', 'gmail_api')->assertJsonPath('gmail', true)->assertJsonPath('configured', true)
            ->assertJsonPath('from', 'ann.nguyen@helidirect.com')->assertJsonPath('test_mode', false);
    }

    public function test_send_prefers_gmail_api_and_marks_offer(): void
    {
        Event::fake([MessageSent::class]);
        $hr = $this->hr();
        GoogleConnectTest::connect($hr, ['gmail']);
        Http::fake([GoogleApi::GMAIL.'/users/me/messages/send' => Http::response(['id' => 'm-9'])]);
        $o = Offer::create(['candidate_name' => 'Trần Thị B', 'candidate_email' => 'b@gmail.com', 'position_title' => 'Kế toán']);

        $this->actingAs($hr)->postJson('/api/mail/send', $this->mail(['offer_id' => $o->id, 'subject' => "Thư mời\r\nBcc: x@evil.com"]))
            ->assertCreated()->assertJsonPath('data.channel', 'gmail_api')->assertJsonPath('data.status', 'sent');
        Http::assertSent(function (Request $r) {
            $raw = base64_decode(strtr($r->data()['raw'], '-_', '+/'));

            return $r->hasHeader('Authorization', 'Bearer at-1')
                && str_contains($raw, 'Subject: =?UTF-8?B?'.base64_encode('Thư mời Bcc: x@evil.com').'?=')
                && ! str_contains($raw, "\r\nBcc:");
        });
        Event::assertNotDispatched(MessageSent::class);
        $this->assertSame('sent', $o->fresh()->status);

        // chọn hẳn SMTP vẫn được
        $this->postJson('/api/mail/send', $this->mail(['via' => 'smtp']))->assertCreated()->assertJsonPath('data.channel', 'smtp');
        Event::assertDispatched(MessageSent::class);
        $this->assertSame(['gmail_api', 'smtp'], EmailLog::orderBy('created_at')->orderBy('channel')->pluck('channel')->all());
        $this->getJson('/api/email-log?channel=gmail_api')->assertOk();
    }

    public function test_gmail_failure_is_logged_and_not_silently_resent_by_smtp(): void
    {
        Event::fake([MessageSent::class]);
        $hr = $this->hr();
        GoogleConnectTest::connect($hr, ['gmail']);
        Http::fake([GoogleApi::GMAIL.'/*' => Http::response(['error' => ['message' => 'Invalid To header']], 400)]);
        $this->actingAs($hr)->postJson('/api/mail/send', $this->mail())->assertStatus(502)
            ->assertJsonPath('code', 'send_failed')->assertJsonPath('data.channel', 'gmail_api');
        Event::assertNotDispatched(MessageSent::class);
        $this->assertStringContainsString('Invalid To header', EmailLog::sole()->error);
    }

    public function test_gmail_api_requested_without_connection(): void
    {
        $this->actingAs($this->hr())->postJson('/api/mail/send', $this->mail(['via' => 'gmail_api']))
            ->assertStatus(422)->assertJsonPath('code', 'gmail_not_connected');
        $this->postJson('/api/mail/send', $this->mail(['via' => 'pigeon']))->assertStatus(422)->assertJsonValidationErrors(['via']);
        $this->assertSame(0, EmailLog::count());
    }
}

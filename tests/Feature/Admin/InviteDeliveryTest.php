<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Notifications\InviteUser;
use App\Services\Google\GoogleApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Google\GoogleConnectTest;
use Tests\TestCase;

/** Thư mời: không báo "đã gửi" khi chưa có máy chủ thư; gửi qua Gmail của HR; link mời để tự gửi. */
class InviteDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private function invited(): User
    {
        return User::factory()->create(['email' => 'moi@helidirect.com', 'name' => 'Người Mới', 'status' => 'invited', 'password' => null]);
    }

    public function test_production_with_log_mailer_does_not_claim_the_invite_was_sent(): void
    {
        Notification::fake();
        config(['mail.default' => 'log', 'mail.log_counts_as_sent' => false]); // như production chưa có máy chủ thư
        $hr = User::factory()->role('hr')->create();

        $this->actingAs($hr)->postJson('/api/users', ['name' => 'Lan', 'email' => 'lan@helidirect.com', 'role_key' => 'staff'])
            ->assertCreated()->assertJsonPath('invite_sent', false)
            ->assertJsonPath('invite_message', fn ($m) => str_contains($m, 'Sao chép link mời'));
        Notification::assertNothingSent();
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.invite_failed']);

        $u = $this->invited();
        $this->postJson("/api/users/{$u->id}/resend-invite")->assertStatus(422)->assertJsonPath('invite_sent', false);
    }

    public function test_invite_goes_out_from_the_hr_gmail_when_connected(): void
    {
        Notification::fake();
        config(['mail.default' => 'log', 'mail.log_counts_as_sent' => false]); // như production chưa có máy chủ thư
        $hr = User::factory()->role('hr')->create(['email' => 'hr@helidirect.com']);
        GoogleConnectTest::connect($hr, ['gmail']);
        Http::fake([GoogleApi::GMAIL.'/users/me/messages/send' => Http::response(['id' => 'm1'])]);
        $u = $this->invited();

        $this->actingAs($hr)->postJson("/api/users/{$u->id}/resend-invite")->assertOk()
            ->assertJsonPath('invite_sent', true)->assertJsonPath('invite_via', 'gmail_api');
        Notification::assertNothingSent();
        Http::assertSent(function ($r) {
            $raw = base64_decode(strtr($r['raw'], '-_', '+/'));
            $body = base64_decode(preg_replace('/^.*?\r\n\r\n/s', '', $raw));

            return str_contains($raw, 'To: moi@helidirect.com') && str_contains($body, '/accept-invite?token=');
        });
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.invite_sent']);
    }

    public function test_invite_link_works_once_and_only_for_managers_of_invited_accounts(): void
    {
        $hr = User::factory()->role('hr')->create();
        $u = $this->invited();

        $url = $this->actingAs($hr)->postJson("/api/users/{$u->id}/invite-link")->assertOk()
            ->assertJsonPath('expires_hours', InviteUser::hours())->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('moi@helidirect.com', $q['email']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.invite_link', 'subject_id' => $u->id]);

        auth()->guard('web')->logout();
        $this->postJson('/accept-invite', ['email' => $q['email'], 'token' => $q['token'],
            'password' => 'Mat-khau-moi-2026!', 'password_confirmation' => 'Mat-khau-moi-2026!'])->assertSuccessful();
        $this->assertSame('active', $u->fresh()->status);

        $this->actingAs($hr)->postJson("/api/users/{$u->id}/invite-link")->assertStatus(422); // đã kích hoạt
        $staff = User::factory()->create();
        $this->actingAs($staff)->postJson("/api/users/{$this->invited2()->id}/invite-link")->assertForbidden();
    }

    private function invited2(): User
    {
        return User::factory()->create(['email' => 'moi2@helidirect.com', 'status' => 'invited', 'password' => null]);
    }
}

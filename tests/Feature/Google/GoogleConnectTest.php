<?php

namespace Tests\Feature\Google;

use App\Models\GoogleAccount;
use App\Models\User;
use App\Services\Google\GoogleApi;
use App\Services\Google\GoogleException;
use App\Services\Google\GoogleOAuth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GoogleConnectTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google' => [
            'client_id' => 'cid.apps.googleusercontent.com', 'client_secret' => 'secret',
            'redirect' => 'https://hr.test/google/callback', 'allowed_domains' => 'helidirect.com',
        ]]);
    }

    public static function idToken(array $claims): string
    {
        $b = fn ($a) => rtrim(strtr(base64_encode(json_encode($a)), '+/', '-_'), '=');

        return $b(['alg' => 'RS256']).'.'.$b($claims + ['aud' => 'cid.apps.googleusercontent.com', 'email_verified' => true]).'.sig';
    }

    public static function connect(User $u, array $features = ['calendar', 'freebusy', 'gmail']): GoogleAccount
    {
        return GoogleAccount::create([
            'user_id' => $u->id, 'google_email' => $u->email, 'access_token' => 'at-1', 'refresh_token' => 'rt-1',
            'expires_at' => now()->addHour(),
            'scopes' => implode(' ', ['openid', 'email', ...array_map(fn ($f) => GoogleOAuth::FEATURES[$f], $features)]),
        ]);
    }

    private function startFlow(User $u, string $q = 'features=calendar,gmail&return=/pipeline'): string
    {
        $res = $this->actingAs($u)->get("/google/connect?{$q}")->assertRedirect();
        $url = $res->headers->get('Location');
        $this->assertStringStartsWith(GoogleOAuth::AUTH_URL, $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $p);

        return $p['state'];
    }

    public function test_connect_redirects_with_only_requested_scopes_and_company_domain(): void
    {
        $u = User::factory()->role('hr')->create(['email' => 'hr@helidirect.com']);
        $res = $this->actingAs($u)->get('/google/connect?features=calendar,gmail,hack&return=/pipeline')->assertRedirect();
        parse_str(parse_url($res->headers->get('Location'), PHP_URL_QUERY), $p);
        $this->assertSame('openid email '.GoogleOAuth::FEATURES['calendar'].' '.GoogleOAuth::FEATURES['gmail'], $p['scope']);
        $this->assertSame('helidirect.com', $p['hd']);
        $this->assertSame('offline', $p['access_type']);
        $this->assertSame('hr@helidirect.com', $p['login_hint']);
        $this->assertSame('https://hr.test/google/callback', $p['redirect_uri']);
    }

    public function test_guest_cannot_start_and_not_configured_is_reported(): void
    {
        $this->get('/google/connect')->assertRedirect('/login');
        config(['services.google.client_id' => null]);
        $this->actingAs(User::factory()->create())->get('/google/connect?return=/account')
            ->assertRedirect('/account?google=not_configured');
    }

    public function test_callback_stores_encrypted_tokens_and_returns_to_page(): void
    {
        $u = User::factory()->role('hr')->create(['email' => 'hr@helidirect.com']);
        $state = $this->startFlow($u);
        Http::fake([GoogleOAuth::TOKEN_URL => Http::response([
            'access_token' => 'ya29.secret', 'refresh_token' => '1//refresh', 'expires_in' => 3599,
            'scope' => 'openid email '.GoogleOAuth::FEATURES['calendar'],
            'id_token' => self::idToken(['email' => 'HR@helidirect.com']),
        ])]);

        $this->get("/google/callback?state={$state}&code=abc")->assertRedirect('/pipeline?google=connected');

        $acc = GoogleAccount::findOrFail($u->id);
        $this->assertSame('hr@helidirect.com', $acc->google_email);
        $this->assertSame('1//refresh', $acc->refresh_token);
        $this->assertTrue($acc->can('calendar'));
        $this->assertFalse($acc->can('sheets'));
        $raw = DB::table('google_accounts')->where('user_id', $u->id)->first();
        $this->assertStringNotContainsString('ya29.secret', $raw->access_token); // mã hoá trong DB
        $this->assertStringNotContainsString('1//refresh', $raw->refresh_token);
        $this->assertDatabaseHas('audit_logs', ['action' => 'google.connected', 'user_id' => $u->id]);

        $json = $this->getJson('/api/google')->assertOk()->assertJsonPath('data.connected', true)
            ->assertJsonPath('data.google_email', 'hr@helidirect.com')->getContent();
        $this->assertStringNotContainsString('ya29', $json);
        $this->assertStringNotContainsString('refresh', $json);
    }

    public function test_callback_rejects_bad_state_other_domain_and_wrong_audience(): void
    {
        $u = User::factory()->create();
        $this->actingAs($u)->get('/google/callback?state=nope&code=x')->assertRedirect();
        $this->assertDatabaseCount('google_accounts', 0);

        $state = $this->startFlow($u);
        Http::fake([GoogleOAuth::TOKEN_URL => Http::response([
            'access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 3600, 'scope' => 'email',
            'id_token' => self::idToken(['email' => 'someone@gmail.com']),
        ])]);
        $loc = $this->get("/google/callback?state={$state}&code=abc")->headers->get('Location');
        $this->assertStringContainsString('google=error', $loc);
        $this->assertStringContainsString(rawurlencode('helidirect.com'), $loc);

        $state = $this->startFlow($u);
        Http::fake([GoogleOAuth::TOKEN_URL => Http::response([
            'access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 3600, 'scope' => 'email',
            'id_token' => self::idToken(['email' => 'x@helidirect.com', 'aud' => 'other-app']),
        ])]);
        $this->assertStringContainsString('google=error', $this->get("/google/callback?state={$state}&code=abc")->headers->get('Location'));
        $this->assertDatabaseCount('google_accounts', 0);

        // State chỉ dùng được một lần.
        $this->get("/google/callback?state={$state}&code=abc")->assertRedirect();
        $this->assertDatabaseCount('google_accounts', 0);
    }

    public function test_return_path_cannot_leave_the_site(): void
    {
        $u = User::factory()->create();
        foreach (['//evil.com', 'https://evil.com', '/\\evil.com'] as $bad) {
            $this->actingAs($u)->get('/google/connect?return='.urlencode($bad));
            $this->assertSame('/account', session('google_oauth.return'));
        }
    }

    public function test_access_token_is_refreshed_and_revoked_grant_is_reported(): void
    {
        $u = User::factory()->create();
        $acc = self::connect($u);
        $acc->forceFill(['expires_at' => now()->subMinute()])->save();
        Http::fake([GoogleOAuth::TOKEN_URL => Http::sequence()
            ->push(['access_token' => 'at-2', 'expires_in' => 3600])
            ->push(['error' => 'invalid_grant'], 400)]);

        $this->assertSame('at-2', GoogleOAuth::accessToken($acc->fresh()));
        GoogleAccount::whereKey($u->id)->update(['expires_at' => now()->subMinute()]);
        try {
            GoogleOAuth::accessToken($acc->fresh());
            $this->fail('phải lỗi');
        } catch (GoogleException $e) {
            $this->assertTrue($e->needsReconnect);
        }
        $this->assertStringContainsString('kết nối lại', $acc->fresh()->last_error);
    }

    public function test_status_error_after_revocation_and_disconnect_revokes(): void
    {
        $u = User::factory()->create();
        self::connect($u)->forceFill(['last_error' => 'cần kết nối lại'])->save();
        $this->actingAs($u)->getJson('/api/google')->assertOk()->assertJsonPath('data.error', 'cần kết nối lại');

        Http::fake([GoogleOAuth::REVOKE_URL => Http::response([], 200)]);
        $this->deleteJson('/api/google')->assertOk()->assertJsonPath('data.connected', false);
        $this->assertDatabaseCount('google_accounts', 0);
        Http::assertSent(fn ($r) => $r->url() === GoogleOAuth::REVOKE_URL && $r['token'] === 'rt-1');
    }

    public function test_api_requires_feature_scope(): void
    {
        $u = User::factory()->create();
        try {
            GoogleApi::for($u, 'calendar');
            $this->fail('phải lỗi');
        } catch (GoogleException $e) {
            $this->assertStringContainsString('Chưa kết nối Google', $e->getMessage());
        }
        self::connect($u, ['calendar']);
        $this->assertInstanceOf(GoogleApi::class, GoogleApi::for($u, 'calendar'));
        $this->expectException(GoogleException::class);
        GoogleApi::for($u, 'sheets');
    }

    public function test_gmail_mime_encodes_vietnamese_and_blocks_header_injection(): void
    {
        $raw = GoogleApi::mime('hr@helidirect.com', "b@gmail.com\r\nBcc: x@evil.com", 'Thư mời phỏng vấn', 'Chào bạn', null,
            [['filename' => 'lich.ics', 'mime' => 'text/calendar', 'content' => 'BEGIN:VCALENDAR']], false);
        $this->assertStringContainsString('Subject: =?UTF-8?B?'.base64_encode('Thư mời phỏng vấn').'?=', $raw);
        $this->assertDoesNotMatchRegularExpression('/^Bcc:/m', $raw);
        $this->assertStringContainsString('multipart/mixed', $raw);
        $this->assertStringContainsString(base64_encode('BEGIN:VCALENDAR'), $raw);
    }

    public function test_calendar_event_with_meet_and_send_mail(): void
    {
        $u = User::factory()->create(['email' => 'hr@helidirect.com']);
        self::connect($u);
        Http::fake([
            GoogleApi::CAL.'/calendars/primary/events*' => Http::response(['id' => 'ev1', 'hangoutLink' => 'https://meet.google.com/abc']),
            GoogleApi::GMAIL.'/users/me/messages/send' => Http::response(['id' => 'm1']),
        ]);
        $api = GoogleApi::for($u, 'calendar');
        $ev = $api->createEvent(['summary' => 'PV', 'start' => [], 'end' => []], meet: true);
        $this->assertSame('ev1', $ev['id']);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'conferenceDataVersion=1') && str_contains($r->url(), 'sendUpdates=all')
            && $r['conferenceData']['createRequest']['conferenceSolutionKey']['type'] === 'hangoutsMeet'
            && $r->hasHeader('Authorization', 'Bearer at-1'));

        $this->assertSame('m1', GoogleApi::for($u, 'gmail')->sendMail('b@gmail.com', 'Xin chào', 'Nội dung'));
    }

    public function test_google_error_message_is_surfaced(): void
    {
        $u = User::factory()->create();
        self::connect($u);
        Http::fake([GoogleApi::CAL.'/*' => Http::response(['error' => ['message' => 'Invalid attendee email.']], 400)]);
        $this->expectExceptionMessage('Invalid attendee email.');
        GoogleApi::for($u, 'calendar')->createEvent(['summary' => 'x']);
    }
}

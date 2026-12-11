<?php

namespace Tests\Feature\Admin;

use Anthropic\Client;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\AiSettings;
use App\Services\Backups;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Phân quyền → Tích hợp: Anthropic API key nhập trên giao diện cho AI đọc CV. */
class AiSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'sk-ant-api03-ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-wxyz';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.anthropic.key' => null, 'services.anthropic.cv_model' => null]);
    }

    private function hr(): User
    {
        return User::factory()->role('hr')->create();
    }

    public function test_key_is_verified_encrypted_never_returned_and_audited(): void
    {
        Http::fake(['api.anthropic.com/v1/models*' => Http::response(['data' => [['id' => 'claude-opus-5-5']]])]);
        $this->actingAs($this->hr())->getJson('/api/settings/ai')->assertOk()
            ->assertJsonPath('data.configured', false)->assertJsonPath('data.model', 'claude-opus-5-5');

        $json = $this->putJson('/api/settings/ai', ['api_key' => ' '.self::KEY.' ', 'model' => 'claude-sonnet-5-5'])->assertOk()
            ->assertJsonPath('data.configured', true)->assertJsonPath('data.source', 'ui')
            ->assertJsonPath('data.key_hint', 'wxyz')->assertJsonPath('data.model', 'claude-sonnet-5-5')->getContent();
        $this->assertStringNotContainsString(self::KEY, $json);
        Http::assertSent(fn ($r) => $r->hasHeader('x-api-key', self::KEY) && str_contains($r->url(), '/v1/models'));

        $raw = DB::table('app_settings')->where('key', 'ai')->value('value');
        $this->assertStringNotContainsString('ABCDEFGHIJ', $raw); // mã hoá trong DB
        $this->assertSame(self::KEY, AiSettings::key());
        $this->assertSame('claude-sonnet-5-5', AiSettings::model());
        $this->assertStringNotContainsString(self::KEY, $this->getJson('/api/settings/ai')->getContent());
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.ai_key_saved']);
        $this->assertStringNotContainsString(self::KEY, (string) DB::table('audit_logs')->where('action', 'settings.ai_key_saved')->value('meta'));

        // Đổi model, giữ key.
        $this->putJson('/api/settings/ai', ['model' => 'claude-haiku-5-5'])->assertOk()->assertJsonPath('data.key_hint', 'wxyz');
        $this->assertSame(self::KEY, AiSettings::key());

        $this->deleteJson('/api/settings/ai')->assertOk()->assertJsonPath('data.configured', false);
        $this->assertNull(AiSettings::key());
        $this->assertSame('claude-haiku-5-5', AiSettings::model());
    }

    public function test_rejected_or_malformed_key_is_not_saved(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['message' => 'invalid x-api-key']], 401)]);
        $this->actingAs($this->hr())->putJson('/api/settings/ai', ['api_key' => self::KEY, 'model' => 'claude-opus-5-5'])
            ->assertStatus(422)->assertJsonValidationErrors('api_key');
        $this->putJson('/api/settings/ai', ['api_key' => 'abc123', 'model' => 'claude-opus-5-5'])->assertStatus(422)->assertJsonValidationErrors('api_key');
        $this->putJson('/api/settings/ai', ['model' => 'gpt-4'])->assertStatus(422)->assertJsonValidationErrors('model');
        $this->assertNull(AppSetting::find('ai')?->value['key_enc'] ?? null);
    }

    public function test_permissions(): void
    {
        $viewer = $this->userWithPerms(['settings.view']);
        $this->actingAs($viewer)->getJson('/api/settings/ai')->assertOk();
        $this->putJson('/api/settings/ai', ['api_key' => self::KEY, 'model' => 'claude-opus-5-5'])->assertForbidden();
        $this->deleteJson('/api/settings/ai')->assertForbidden();
        $this->actingAs(User::factory()->create())->getJson('/api/settings/ai')->assertForbidden();
    }

    public function test_ui_key_overrides_env_and_parse_cv_uses_ai_with_chosen_model(): void
    {
        config(['services.anthropic.key' => 'sk-ant-from-env-0000000000000000000000']);
        $this->assertSame('env', AiSettings::source());
        Http::fake(['api.anthropic.com/*' => Http::response(['data' => []])]);
        $hr = $this->hr();
        $this->actingAs($hr)->putJson('/api/settings/ai', ['api_key' => self::KEY, 'model' => 'claude-haiku-5-5'])->assertOk();
        $this->assertSame(self::KEY, AiSettings::key());

        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5', 'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
            'content' => [['type' => 'text', 'text' => json_encode(['is_cv' => true, 'full_name' => 'Lê Văn B', 'email' => 'b@example.com', 'phone' => null,
                'current_title' => 'Kế toán', 'current_company' => 'Công ty X', 'years_experience' => 3, 'source' => null, 'skills' => ['MISA']])]],
        ]))]));
        $stack->push(Middleware::history($history));
        $this->app->bind(Client::class, fn () => new Client(apiKey: AiSettings::key(), requestOptions: ['maxRetries' => 0, 'transporter' => new Guzzle(['handler' => $stack])]));

        $this->postJson('/api/candidates/parse-cv', ['text' => "Lê Văn B\nKế toán tại Công ty X\nb@example.com\n3 năm kinh nghiệm MISA"])
            ->assertOk()->assertJsonPath('engine', 'ai')->assertJsonPath('candidate.full_name', 'Lê Văn B');
        $this->assertSame(self::KEY, $history[0]['request']->getHeaderLine('x-api-key'));
        $this->assertSame('claude-haiku-5-5', json_decode((string) $history[0]['request']->getBody(), true)['model']);
    }

    public function test_key_is_never_in_backups(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['data' => []])]);
        $this->actingAs($this->hr())->putJson('/api/settings/ai', ['api_key' => self::KEY, 'model' => 'claude-opus-5-5'])->assertOk();
        AppSetting::write('leave_sheet', ['enabled' => false]);
        app(Backups::class)->make();
        $data = (string) DB::table('backups')->value('data');
        $this->assertStringNotContainsString('"ai"', $data);
        $this->assertStringNotContainsString('key_enc', $data);
        $this->assertStringContainsString('leave_sheet', $data); // các cấu hình khác vẫn được sao lưu
    }
}

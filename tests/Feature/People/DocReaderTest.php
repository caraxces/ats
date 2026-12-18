<?php

namespace Tests\Feature\People;

use Anthropic\Client;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\User;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class DocReaderTest extends TestCase
{
    use RefreshDatabase;

    private array $history = [];

    private function fakeClaude(array $json): void
    {
        $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'stop_reason' => 'end_turn',
            'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
            'content' => [['type' => 'text', 'text' => json_encode($json, JSON_UNESCAPED_UNICODE)]],
        ]))]));
        $stack->push(Middleware::history($this->history));
        $this->app->bind(Client::class, fn () => new Client(apiKey: 'sk-test', requestOptions: ['maxRetries' => 0, 'transporter' => new Guzzle(['handler' => $stack])]));
    }

    private function hr(): User
    {
        return User::factory()->role('hr')->create();
    }

    public function test_reads_id_card_and_suggests_fields_without_saving(): void
    {
        config(['services.anthropic.key' => 'sk-test']);
        $this->fakeClaude(['doc_type' => 'cccd', 'year' => null, 'expires_on' => '2040-05-01', 'person_name' => 'Nguyễn Văn A',
            'fields' => ['dob' => '1995-05-01', 'gender' => 'Nữ', 'id_number' => '079195000123', 'id_issued_on' => '31/12/2021',
                'id_issued_by' => 'Cục Cảnh sát QLHC về TTXH', 'permanent_address' => 'Quận 1, TP.HCM', 'current_address' => null,
                'tax_code' => null, 'social_insurance_no' => null, 'health_insurance_place' => null, 'bank_name' => null,
                'bank_branch' => null, 'bank_account' => null]]);
        $e = Employee::create(['full_name' => 'Nguyễn Văn A']);

        $this->actingAs($this->hr())
            ->post("/api/employees/{$e->id}/documents/read", ['file' => UploadedFile::fake()->createWithContent('scan.pdf', "%PDF-1.4\nx\n")], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.doc_type', 'cccd')
            ->assertJsonPath('data.expires_on', '2040-05-01')
            ->assertJsonPath('data.fields.id_number', '079195000123')
            ->assertJsonPath('data.fields.gender', 'Nữ')
            ->assertJsonMissingPath('data.fields.id_issued_on')   // ngày sai dạng thì bỏ
            ->assertJsonMissingPath('data.fields.tax_code');

        $sent = json_decode((string) $this->history[0]['request']->getBody(), true);
        $this->assertSame('document', $sent['messages'][0]['content'][0]['type']);
        $this->assertSame(0, EmployeeDocument::count());
    }

    public function test_needs_ai_key_and_supported_file_and_hr(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $pdf = fn () => UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\nx\n");
        $this->actingAs($this->hr())
            ->post("/api/employees/{$e->id}/documents/read", ['file' => $pdf()], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('file');

        config(['services.anthropic.key' => 'sk-test']);
        $this->post("/api/employees/{$e->id}/documents/read", ['file' => UploadedFile::fake()->createWithContent('a.xlsx', 'x')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('file');

        $this->actingAs(User::factory()->role('staff')->create())
            ->post("/api/employees/{$e->id}/documents/read", ['file' => $pdf()], ['Accept' => 'application/json'])
            ->assertForbidden();
    }
}

<?php

namespace Tests\Feature\People;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\User;
use App\Services\EmployeePhotos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Ảnh đại diện nhân sự: magic bytes, quyền HR, photo_url, xoá khi xoá nhân sự. */
class EmployeePhotoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function hr(): User
    {
        return User::factory()->role('hr')->create();
    }

    private function pngBytes(): string
    {
        if (function_exists('imagecreatetruecolor')) {
            $im = imagecreatetruecolor(2, 2);
            ob_start();
            imagepng($im);
            imagedestroy($im);

            return (string) ob_get_clean();
        }

        return "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0)
            .pack('N', crc32('IHDR'.pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0)))
            .pack('N', 0).'IEND'.pack('N', crc32('IEND'));
    }

    private function jpegBytes(): string
    {
        if (function_exists('imagecreatetruecolor')) {
            $im = imagecreatetruecolor(2, 2);
            ob_start();
            imagejpeg($im);
            imagedestroy($im);

            return (string) ob_get_clean();
        }

        return "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9";
    }

    private function upload(string $id, string $name, string $bytes): TestResponse
    {
        return $this->post("/api/employees/{$id}/photo", [
            'photo' => UploadedFile::fake()->createWithContent($name, $bytes),
        ], ['Accept' => 'application/json']);
    }

    public function test_hr_uploads_png_and_jpeg_and_get_serves_content_type(): void
    {
        $hr = $this->hr();
        $this->actingAs($hr);

        $e = Employee::create(['full_name' => 'Ảnh PNG']);
        $png = $this->pngBytes();
        $this->upload($e->id, 'av.png', $png)
            ->assertCreated()
            ->assertJsonPath('data.photo_url', fn ($v) => is_string($v) && str_contains($v, "/api/employees/{$e->id}/photo?v="))
            ->assertJsonMissingPath('data.photo_path');

        $e->refresh();
        $this->assertNotNull($e->photo_path);
        Storage::disk('local')->assertExists(EmployeePhotos::ROOT.'/'.$e->photo_path);

        $res = $this->get($e->photo_url);
        $res->assertOk();
        $this->assertStringStartsWith('image/', (string) $res->headers->get('Content-Type'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('private', (string) $res->headers->get('Cache-Control'));

        $log = AuditLog::where('action', 'employees.photo_updated')->where('subject_id', $e->id)->first();
        $this->assertNotNull($log);
        $this->assertSame($hr->id, $log->user_id);

        $e2 = Employee::create(['full_name' => 'Ảnh JPEG']);
        $this->upload($e2->id, 'av.jpg', $this->jpegBytes())->assertCreated();
        $ct = (string) $this->get($e2->fresh()->photo_url)->assertOk()->headers->get('Content-Type');
        $this->assertTrue(str_starts_with($ct, 'image/jpeg') || str_starts_with($ct, 'image/png'));
    }

    public function test_rejects_txt_renamed_as_png(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $this->actingAs($this->hr());
        $this->upload($e->id, 'fake.png', "not an image\n")
            ->assertStatus(422)
            ->assertJsonPath('errors.photo.0', 'Nội dung file không khớp đuôi .jpg, .jpeg, .png hoặc .webp.');
        $this->assertNull($e->fresh()->photo_path);
    }

    public function test_non_hr_with_edit_perm_gets_403_on_post_and_delete(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $mgr = $this->userWithPerms(['employees.view', 'employees.edit'], 'manager');
        $this->actingAs($mgr);
        $this->upload($e->id, 'a.png', $this->pngBytes())->assertForbidden()->assertJsonPath('code', 'forbidden');
        $e->forceFill(['photo_path' => $e->id.'/1.png'])->save();
        Storage::disk('local')->put(EmployeePhotos::ROOT.'/'.$e->photo_path, $this->pngBytes());
        $this->deleteJson("/api/employees/{$e->id}/photo")->assertForbidden();
    }

    public function test_viewer_with_employees_view_can_get_photo(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $png = $this->pngBytes();
        $this->actingAs($this->hr());
        $this->upload($e->id, 'a.png', $png)->assertCreated();
        $viewer = $this->userWithPerms(['employees.view'], 'staff');
        $this->actingAs($viewer)->get($e->fresh()->photo_url)->assertOk();
    }

    public function test_delete_employee_purges_photo_files(): void
    {
        $e = Employee::create(['full_name' => 'X']);
        $this->actingAs($this->hr());
        $this->upload($e->id, 'a.png', $this->pngBytes())->assertCreated();
        $path = $e->fresh()->photo_path;
        Storage::disk('local')->assertExists(EmployeePhotos::ROOT.'/'.$path);

        $this->deleteJson("/api/employees/{$e->id}")->assertNoContent();
        Storage::disk('local')->assertMissing(EmployeePhotos::ROOT.'/'.$e->id);
    }

    public function test_index_includes_photo_url_when_set_and_null_otherwise(): void
    {
        $with = Employee::create(['full_name' => 'Có ảnh']);
        $without = Employee::create(['full_name' => 'Không ảnh']);
        $this->actingAs($this->hr());
        $this->upload($with->id, 'a.png', $this->pngBytes())->assertCreated();

        $res = $this->getJson('/api/employees')->assertOk();
        $rows = collect($res->json('data'))->keyBy('id');
        $this->assertNotNull($rows[$with->id]['photo_url']);
        $this->assertArrayNotHasKey('photo_path', $rows[$with->id]);
        $this->assertNull($rows[$without->id]['photo_url']);
    }

    public function test_hr_can_remove_photo(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $this->actingAs($this->hr());
        $this->upload($e->id, 'a.png', $this->pngBytes())->assertCreated();
        $this->deleteJson("/api/employees/{$e->id}/photo")->assertOk()->assertJsonPath('data.photo_url', null);
        $this->assertTrue(AuditLog::where('action', 'employees.photo_removed')->where('subject_id', $e->id)->exists());
        $this->get("/api/employees/{$e->id}/photo")->assertNotFound();
    }
}

<?php

namespace App\Services;

use App\Models\Employee;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Ảnh đại diện trên đĩa `local` (storage/app/private/employee-photos/{id}/…).
 * photo_path trên bản ghi: "{employee_id}/{epoch_ms}.{ext}".
 */
final class EmployeePhotos
{
    public const DISK = 'local';

    public const ROOT = 'employee-photos';

    public const MAX_KB = 5 * 1024;

    /** Khớp accept ở giao diện và rule extensions. */
    public const EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    public static function contentType(string $filename): string
    {
        return match (mb_strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'application/octet-stream',
        };
    }

    /** Dấu thời gian trong tên file (epoch ms) — dùng cache-bust URL. */
    public static function versionFromPath(?string $relative): ?string
    {
        if ($relative === null || $relative === '') {
            return null;
        }
        $base = basename(str_replace('\\', '/', $relative));
        if (preg_match('/^(\d+)\.[a-z0-9]+$/i', $base, $m)) {
            return $m[1];
        }

        return null;
    }

    public function store(Employee $employee, UploadedFile $file): void
    {
        $this->assertAcceptable($file);
        $ext = mb_strtolower($file->getClientOriginalExtension());
        if ($ext === 'jpeg') {
            $ext = 'jpg';
        }
        $bytes = file_get_contents($file->getRealPath());
        if (! is_string($bytes)) {
            throw ValidationException::withMessages(['photo' => 'Không đọc được file ảnh.']);
        }
        [$bytes, $ext] = $this->normalizeImage($bytes, $ext);

        $ms = (int) floor(microtime(true) * 1000);
        $name = "{$ms}.{$ext}";
        $relative = $employee->getKey().'/'.$name;
        $diskPath = self::ROOT.'/'.$relative;
        $disk = Storage::disk(self::DISK);
        $old = $this->diskPath($employee);
        if ($disk->put($diskPath, $bytes) === false) {
            throw ValidationException::withMessages(['photo' => 'Không lưu được ảnh đại diện.']);
        }
        if ($old && $old !== $diskPath && $disk->exists($old)) {
            $disk->delete($old);
        }
        $employee->forceFill(['photo_path' => $relative])->save();
    }

    public function delete(Employee $employee): void
    {
        if ($p = $this->diskPath($employee)) {
            Storage::disk(self::DISK)->delete($p);
        }
        $employee->forceFill(['photo_path' => null])->save();
    }

    public function purge(string $employeeId): void
    {
        if ($employeeId === '' || ! preg_match('/^[0-9a-f-]{36}$/i', $employeeId)) {
            return;
        }
        Storage::disk(self::DISK)->deleteDirectory(self::ROOT.'/'.$employeeId);
    }

    /** Đường dẫn trên đĩa, hoặc null nếu không có / không hợp lệ. */
    public function diskPath(Employee $employee): ?string
    {
        $p = str_replace('\\', '/', (string) $employee->photo_path);
        if ($p === '' || str_contains($p, '..') || str_contains($p, "\0") || ! str_starts_with($p, $employee->getKey().'/')) {
            return null;
        }

        return self::ROOT.'/'.$p;
    }

    /** @return array{0: string, 1: string} bytes + ext (jpg|webp|png) */
    private function normalizeImage(string $bytes, string $ext): array
    {
        if (! function_exists('imagecreatefromstring')) {
            return [$bytes, $ext === 'jpeg' ? 'jpg' : $ext];
        }
        $img = @imagecreatefromstring($bytes);
        if ($img === false) {
            throw ValidationException::withMessages(['photo' => 'File ảnh không hợp lệ hoặc bị hỏng.']);
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $max = 512;
        if ($w > $max || $h > $max) {
            $scale = $max / max($w, $h);
            $nw = max(1, (int) round($w * $scale));
            $nh = max(1, (int) round($h * $scale));
            $resized = imagescale($img, $nw, $nh);
            if ($resized !== false) {
                imagedestroy($img);
                $img = $resized;
            }
        }
        ob_start();
        if ($ext === 'webp' && function_exists('imagewebp')) {
            imagewebp($img, null, 85);
            $outExt = 'webp';
        } else {
            // JPEG không có kênh trong suốt: đặt lên nền trắng (PNG nền trong suốt không bị đen).
            $bg = imagecreatetruecolor(imagesx($img), imagesy($img));
            imagefill($bg, 0, 0, imagecolorallocate($bg, 255, 255, 255));
            imagecopy($bg, $img, 0, 0, 0, 0, imagesx($img), imagesy($img));
            imagedestroy($img);
            $img = $bg;
            imagejpeg($img, null, 85);
            $outExt = 'jpg';
        }
        imagedestroy($img);
        $out = ob_get_clean();

        return [is_string($out) ? $out : $bytes, $outExt];
    }

    private function assertAcceptable(UploadedFile $file): void
    {
        if ($this->acceptable($file)) {
            return;
        }

        throw ValidationException::withMessages([
            'photo' => 'Nội dung file không khớp đuôi .jpg, .jpeg, .png hoặc .webp.',
        ]);
    }

    private function acceptable(UploadedFile $file): bool
    {
        $ext = mb_strtolower($file->getClientOriginalExtension());
        if ($ext === 'jpeg') {
            $ext = 'jpg';
        }
        $path = $file->getRealPath();
        if (! in_array($ext, ['jpg', 'png', 'webp'], true) || ! is_string($path) || ! is_readable($path)) {
            return false;
        }
        $head = file_get_contents($path, false, null, 0, 12);
        if (! is_string($head)) {
            return false;
        }

        return match ($ext) {
            'jpg' => str_starts_with($head, "\xFF\xD8\xFF"),
            'png' => str_starts_with($head, "\x89PNG\r\n\x1a\n"),
            'webp' => str_starts_with($head, 'RIFF') && strlen($head) >= 12 && substr($head, 8, 4) === 'WEBP',
            default => false,
        };
    }
}

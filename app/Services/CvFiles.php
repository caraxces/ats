<?php

namespace App\Services;

use App\Models\Candidate;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/**
 * File CV trên đĩa `local` (storage/app/private), không bao giờ có URL công khai.
 * cv_path giữ định dạng của kho `cvs` bên Supabase: "{candidate_id}/{tên file}"; trên đĩa nằm ở "cvs/{cv_path}".
 */
final class CvFiles
{
    public const DISK = 'local';

    public const MAX_KB = 15 * 1024;

    /** Đúng danh sách của ô chọn file ở app cũ (accept=".pdf,.docx,.txt"). */
    public const EXTENSIONS = ['pdf', 'docx', 'txt'];

    /** Tên file an toàn: bỏ thư mục, ký tự lạ → "_", giữ chữ có dấu, giới hạn độ dài. */
    public static function safeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $ext = mb_strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $ext = preg_replace('/[^a-z0-9]+/', '', $ext) ?? '';
        $stem = (string) pathinfo($name, PATHINFO_FILENAME);
        $stem = preg_replace('/[^\p{L}\p{N}._\- ]+/u', '_', $stem) ?? '';
        // "a..b" không được còn "..": diskPath từ chối mọi đường dẫn chứa chuỗi đó.
        $stem = preg_replace('/\.{2,}/', '_', $stem) ?? '';
        $stem = trim(preg_replace('/[\s_]+/u', '_', $stem) ?? '', '._-');
        $stem = Str::limit($stem, 120, '') ?: 'cv';
        $out = $ext !== '' ? "{$stem}.{$ext}" : $stem;

        return str_contains($out, '..') ? ($ext !== '' ? "cv.{$ext}" : 'cv') : $out;
    }

    public static function contentType(string $filename): string
    {
        return match (mb_strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'txt' => 'text/plain; charset=UTF-8',
            default => 'application/octet-stream',
        };
    }

    /** Lưu (thay) CV của ứng viên. Trả tên file đã lưu. */
    public function store(Candidate $c, UploadedFile $file): string
    {
        $this->assertAcceptable($file);
        $name = self::safeName($file->getClientOriginalName());
        $disk = Storage::disk(self::DISK);
        $old = $this->diskPath($c);
        $path = $c->id.'/'.$name;
        $stored = $disk->putFileAs($c->cvFolder(), $file, $name);
        if ($stored === false) {
            throw ValidationException::withMessages([
                'file' => 'Không lưu được file CV.',
            ]);
        }
        // Khác đúng từng ký tự thì xoá file cũ. Chỉ khác hoa/thường: trên đĩa không phân biệt
        // chữ hoa đó là cùng một file — xoá sẽ mất bản vừa ghi.
        if ($old && $this->isDistinctFile($disk, $c->cvFolder(), $old, 'cvs/'.$path)) {
            $disk->delete($old);
        }
        $c->forceFill(['cv_path' => $path, 'cv_filename' => $name])->save();

        return $name;
    }

    /** True khi $old là một file khác $new (kể cả hai tên chỉ khác hoa/thường trên đĩa phân biệt chữ hoa). */
    private function isDistinctFile(Filesystem $disk, string $folder, string $old, string $new): bool
    {
        if ($old === $new) {
            return false;
        }
        if (strcasecmp($old, $new) !== 0) {
            return true;
        }

        $names = $disk->files($folder);

        return in_array($old, $names, true) && in_array($new, $names, true);
    }

    public function delete(Candidate $c): void
    {
        if ($p = $this->diskPath($c)) {
            Storage::disk(self::DISK)->delete($p);
        }
        $c->forceFill(['cv_path' => null, 'cv_filename' => null])->save();
    }

    /** Xoá cả thư mục của ứng viên (app cũ: purgeFiles sau khi xoá bản ghi). */
    public function purge(string $candidateId): void
    {
        Storage::disk(self::DISK)->deleteDirectory('cvs/'.$candidateId);
    }

    /** Đường dẫn trên đĩa, hoặc null nếu không có / không hợp lệ (chặn "../"). */
    public function diskPath(Candidate $c): ?string
    {
        $p = str_replace('\\', '/', (string) $c->cv_path);
        if ($p === '' || str_contains($p, '..') || str_contains($p, "\0") || ! str_starts_with($p, $c->id.'/')) {
            return null;
        }

        return 'cvs/'.$p;
    }

    /** Đuôi khai báo phải khớp magic bytes: %PDF-, docx là zip có word/document.xml, txt không phải file nhị phân. */
    private function assertAcceptable(UploadedFile $file): void
    {
        if ($this->acceptable($file)) {
            return;
        }

        throw ValidationException::withMessages([
            'file' => 'Nội dung file không khớp đuôi .pdf, .docx hoặc .txt.',
        ]);
    }

    private function acceptable(UploadedFile $file): bool
    {
        $ext = mb_strtolower($file->getClientOriginalExtension());
        $path = $file->getRealPath();
        if (! in_array($ext, self::EXTENSIONS, true) || ! is_string($path) || ! is_readable($path)) {
            return false;
        }
        $head = file_get_contents($path, false, null, 0, 8);

        return match ($ext) {
            'pdf' => is_string($head) && str_starts_with($head, '%PDF-'),
            'docx' => $this->isDocx($path, is_string($head) ? $head : ''),
            'txt' => $this->isTxt($path, is_string($head) ? $head : ''),
            default => false,
        };
    }

    private function isDocx(string $path, string $head): bool
    {
        if (! str_starts_with($head, "PK\x03\x04") && ! str_starts_with($head, "PK\x05\x06") && ! str_starts_with($head, "PK\x07\x08")) {
            return false;
        }
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return false;
        }
        $ok = $zip->locateName('word/document.xml') !== false;
        $zip->close();

        return $ok;
    }

    private function isTxt(string $path, string $head): bool
    {
        foreach (["\x89PNG", 'MZ', '%PDF-', "PK\x03\x04", "PK\x05\x06", "PK\x07\x08", "\xFF\xD8\xFF", 'GIF87a', 'GIF89a'] as $sig) {
            if (str_starts_with($head, $sig)) {
                return false;
            }
        }
        // UTF-16 có BOM (Notepad Windows "Unicode") hợp lệ dù chứa byte 0.
        if (str_starts_with($head, "\xFF\xFE") || str_starts_with($head, "\xFE\xFF")) {
            return true;
        }
        $sample = file_get_contents($path, false, null, 0, 8192);

        return is_string($sample) && ! str_contains($sample, "\0");
    }
}

<?php

namespace App\Services;

use App\Models\Contract;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\HrPost;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/**
 * File giấy tờ nhân sự trên đĩa `local` (storage/app/private/hr-docs), không bao giờ có URL công khai.
 * Đường dẫn như app cũ: "{employee_id}/{epoch_ms}-{tên đã làm sạch}" (index.html:2063) — tên kèm mốc thời gian
 * nên tải hai file trùng tên không ghi đè nhau.
 */
final class HrDocFiles
{
    public const DISK = 'local';

    public const ROOT = 'hr-docs';

    /** App cũ: "File quá 15MB" (index.html:2062). Loại file nào cũng nhận. */
    public const MAX_KB = 15 * 1024;

    /** File hợp đồng lao động — đuôi và magic bytes (khác giấy tờ: không nhận mọi loại). */
    public const CONTRACT_EXTENSIONS = ['pdf', 'docx', 'jpg', 'jpeg', 'png'];

    /** Tên an toàn: bỏ thư mục, ký tự lạ → "_", giữ chữ có dấu, giới hạn độ dài. */
    public static function safeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $ext = mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', pathinfo($name, PATHINFO_EXTENSION)));
        $stem = pathinfo($name, PATHINFO_FILENAME);
        $stem = preg_replace('/[^\p{L}\p{N}._\- ]+/u', '_', $stem);
        $stem = trim(preg_replace('/[\s_]+/u', '_', $stem), '._-');
        $stem = Str::limit($stem, 120, '') ?: 'file';

        return $ext !== '' ? "{$stem}.".Str::limit($ext, 10, '') : $stem;
    }

    /** Lưu file, trả file_path (tương đối trong kho hr-docs). */
    public function store(Employee $e, UploadedFile $file): string
    {
        $name = ((int) floor(microtime(true) * 1000)).'-'.self::safeName($file->getClientOriginalName());
        Storage::disk(self::DISK)->putFileAs(self::ROOT.'/'.$e->getKey(), $file, $name);

        return $e->getKey().'/'.$name;
    }

    /** Đường dẫn trên đĩa, hoặc null nếu không hợp lệ (chặn "../", phải nằm trong thư mục của nhân sự). */
    public function diskPath(EmployeeDocument $d): ?string
    {
        $p = (string) $d->file_path;
        if ($p === '' || str_contains($p, '..') || str_contains($p, '\\') || ! str_starts_with($p, $d->employee_id.'/')) {
            return null;
        }

        return self::ROOT.'/'.$p;
    }

    /** Xoá file của một giấy tờ. Trả false nếu còn sót file (để báo người dùng). */
    public function delete(EmployeeDocument $d): bool
    {
        $p = $this->diskPath($d);
        if (! $p) {
            return true;
        }
        $disk = Storage::disk(self::DISK);

        return ! $disk->exists($p) || $disk->delete($p);
    }

    /** Xoá cả thư mục của nhân sự (app cũ: purgeFiles('employees', id) sau khi xoá bản ghi). */
    public function purge(string $employeeId): void
    {
        if ($employeeId !== '' && ! str_contains($employeeId, '/') && ! str_contains($employeeId, '.')) {
            Storage::disk(self::DISK)->deleteDirectory(self::ROOT.'/'.$employeeId);
        }
    }

    /** MIME theo tên file hợp đồng (pdf, ảnh inline; docx attachment). */
    public static function contractContentType(string $filename): string
    {
        return match (mb_strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            default => 'application/octet-stream',
        };
    }

    /** docx luôn tải về; pdf/ảnh xem inline trong tab. */
    public static function contractInline(string $filename): bool
    {
        return mb_strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'docx';
    }

    /** Content-Disposition an toàn, hỗ trợ tên UTF-8 (filename*). */
    public static function contentDisposition(string $name, bool $inline): string
    {
        $ascii = preg_replace('/[^\x20-\x7e]/', '_', str_replace(['/', '\\', '%', '"'], '_', $name)) ?: 'file';
        $kind = $inline ? 'inline' : 'attachment';

        return "{$kind}; filename=\"{$ascii}\"; filename*=UTF-8''".rawurlencode($name);
    }

    /** Lưu bản scan/PDF hợp đồng; trả file_path tương đối trong hr-docs. */
    public function storeContract(Employee $e, UploadedFile $file): string
    {
        $this->assertContractAcceptable($file);
        $name = ((int) floor(microtime(true) * 1000)).'-'.self::safeName($file->getClientOriginalName());
        Storage::disk(self::DISK)->putFileAs(self::ROOT.'/'.$e->getKey().'/contracts', $file, $name);

        return $e->getKey().'/contracts/'.$name;
    }

    /** Đường dẫn file hợp đồng trên đĩa, hoặc null nếu không hợp lệ. */
    public function diskPathContract(Contract $c): ?string
    {
        $p = (string) $c->file_path;
        $prefix = $c->employee_id.'/contracts/';
        if ($p === '' || str_contains($p, '..') || str_contains($p, '\\') || ! str_starts_with($p, $prefix)) {
            return null;
        }

        return self::ROOT.'/'.$p;
    }

    /** Xoá một file hợp đồng theo file_path đã lưu. */
    public function deleteContractPath(string $employeeId, ?string $filePath): bool
    {
        if ($filePath === null || $filePath === '') {
            return true;
        }
        $prefix = $employeeId.'/contracts/';
        if (str_contains($filePath, '..') || ! str_starts_with($filePath, $prefix)) {
            return true;
        }
        $p = self::ROOT.'/'.$filePath;
        $disk = Storage::disk(self::DISK);

        return ! $disk->exists($p) || $disk->delete($p);
    }

    /** Lưu file đính kèm chính sách/thông báo; trả file_path tương đối trong hr-docs. */
    public function storePost(string $postId, UploadedFile $file): string
    {
        $this->assertContractAcceptable($file);
        $name = ((int) floor(microtime(true) * 1000)).'-'.self::safeName($file->getClientOriginalName());
        Storage::disk(self::DISK)->putFileAs(self::ROOT.'/posts/'.$postId, $file, $name);

        return 'posts/'.$postId.'/'.$name;
    }

    /** Đường dẫn file post trên đĩa, hoặc null nếu không hợp lệ. */
    public function diskPathPost(HrPost $post): ?string
    {
        $p = (string) $post->file_path;
        $prefix = 'posts/'.$post->id.'/';
        if ($p === '' || str_contains($p, '..') || str_contains($p, '\\') || ! str_starts_with($p, $prefix)) {
            return null;
        }

        return self::ROOT.'/'.$p;
    }

    /** Xoá một file post theo file_path đã lưu. */
    public function deletePostPath(string $postId, ?string $filePath): bool
    {
        if ($filePath === null || $filePath === '') {
            return true;
        }
        $prefix = 'posts/'.$postId.'/';
        if (str_contains($filePath, '..') || ! str_starts_with($filePath, $prefix)) {
            return true;
        }
        $p = self::ROOT.'/'.$filePath;
        $disk = Storage::disk(self::DISK);

        return ! $disk->exists($p) || $disk->delete($p);
    }

    /** Kiểm đuôi + magic bytes trước khi lưu hợp đồng. */
    public function assertContractAcceptable(UploadedFile $file): void
    {
        if ($this->contractAcceptable($file)) {
            return;
        }

        throw ValidationException::withMessages([
            'file' => 'Nội dung file không khớp đuôi .pdf, .docx, .jpg, .jpeg hoặc .png.',
        ]);
    }

    private function contractAcceptable(UploadedFile $file): bool
    {
        $ext = mb_strtolower($file->getClientOriginalExtension());
        $path = $file->getRealPath();
        if (! in_array($ext, self::CONTRACT_EXTENSIONS, true) || ! is_string($path) || ! is_readable($path)) {
            return false;
        }
        $head = file_get_contents($path, false, null, 0, 8);

        return match ($ext) {
            'pdf' => is_string($head) && str_starts_with($head, '%PDF-'),
            'docx' => $this->isDocx($path, is_string($head) ? $head : ''),
            'jpg', 'jpeg' => is_string($head) && str_starts_with($head, "\xFF\xD8\xFF"),
            'png' => is_string($head) && str_starts_with($head, "\x89PNG\r\n\x1a\n"),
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
}

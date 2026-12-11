<?php

namespace App\Services\LeaveSheet;

/** Một file CSV = một tab (bản "Tải xuống → CSV" của Sheet, giá trị đã định dạng). */
final class CsvSheetSource implements SheetSource
{
    public function __construct(private readonly string $path, private readonly string $tab) {}

    public function values(string $tab): array
    {
        if ($tab !== $this->tab) {
            return [];
        }
        $fh = @fopen($this->path, 'r');
        if (! $fh) {
            throw new \RuntimeException('Không mở được file CSV: '.$this->path);
        }
        $rows = [];
        while (($r = fgetcsv($fh, null, ',', '"', '')) !== false) {
            if ($rows === [] && isset($r[0])) {
                $r[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $r[0]); // BOM
            }
            $rows[] = array_map(fn ($v) => $v ?? '', $r);
        }
        fclose($fh);

        return $rows;
    }

    public function writable(): bool
    {
        return false;
    }
}

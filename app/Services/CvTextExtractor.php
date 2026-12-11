<?php

namespace App\Services;

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;

/**
 * Rút chữ từ file CV phía server: PDF qua smalot/pdfparser, DOCX qua ZipArchive, TXT theo BOM.
 * Dùng khi trình duyệt không đọc được (pdf.js worker bị chặn nosniff).
 * Mã lỗi theo hợp đồng với cvtext.js: pdf_password | no_text | unsupported | pdf_invalid.
 */
final class CvTextExtractor
{
    /** PDF: chỉ đọc tối đa 8 trang đầu. */
    public const MAX_PAGES = 8;

    /** Chữ sau trim < số này → 'no_text' (theo hợp đồng với cvtext.js phía trình duyệt). */
    public const MIN_CHARS = 30;

    /** Tổng dung lượng giải nén các part XML của DOCX — chống zip bomb. */
    public const DOCX_MAX_UNZIPPED = 20 * 1024 * 1024;

    /** Trả văn bản thuần (UTF-8, xuống dòng \n, đã trim). Ném CvTextException khi lỗi. */
    public function extract(string $path, string $filename): string
    {
        $ext = mb_strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $text = match ($ext) {
            'pdf' => $this->pdf($path),
            'docx' => $this->docx($path),
            'txt' => $this->txt($path),
            default => throw new CvTextException('unsupported', 'Chỉ nhận file CV dạng .pdf, .docx hoặc .txt.'),
        };

        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if (mb_strlen($text) < self::MIN_CHARS) {
            throw new CvTextException('no_text', 'Không đọc được nội dung chữ trong file (CV dạng scan/ảnh?).');
        }

        return $text;
    }

    /* ======================= PDF (smalot/pdfparser) ======================= */

    private function pdf(string $path): string
    {
        // Magic bytes: 5 bytes đầu phải là "%PDF-".
        $head = file_get_contents($path, false, null, 0, 5);
        if ($head !== '%PDF-') {
            throw new CvTextException('pdf_invalid', 'File PDF bị hỏng hoặc không đúng định dạng.');
        }

        try {
            $config = new Config;
            $config->setRetainImageContent(false); // tiết kiệm bộ nhớ
            $config->setDecodeMemoryLimit(100 * 1024 * 1024); // chống stream phình quá lớn
            // Tham số đầu của Parser là $cfg (array cho RawDataParser), Config truyền ở tham số hai —
            // truyền Config vào tham số đầu ném TypeError (smalot 2.13) khiến mọi PDF bị pdf_invalid.
            $document = (new Parser([], $config))->parseFile($path);
            $out = [];
            foreach (array_slice($document->getPages(), 0, self::MAX_PAGES) as $page) {
                $out[] = $page->getText();
            }

            return implode("\n", $out);
        } catch (\Throwable $e) {
            if (preg_match('/secur|encrypt|password/i', $e->getMessage())) {
                throw new CvTextException('pdf_password', 'File PDF có mật khẩu, không đọc được.');
            }
            throw new CvTextException('pdf_invalid', 'File PDF bị hỏng hoặc không đúng định dạng.');
        }
    }

    /* ======================= DOCX (ZipArchive) ======================= */

    private function docx(string $path): string
    {
        $bad = fn (string $msg = 'File DOCX bị hỏng hoặc không đúng định dạng.') => new CvTextException('pdf_invalid', $msg);

        $head = file_get_contents($path, false, null, 0, 2);
        if ($head !== 'PK') {
            throw $bad();
        }

        $zip = new \ZipArchive;
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            throw $bad();
        }

        try {
            // Các part cần đọc: document.xml bắt buộc; header/footer để lấy tên, email (thường nằm ở header CV).
            $headers = $footers = [];
            $hasDoc = false;
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if ($name === 'word/document.xml') {
                    $hasDoc = true;
                } elseif (preg_match('#^word/header\d*\.xml$#', $name)) {
                    $headers[] = $name;
                } elseif (preg_match('#^word/footer\d*\.xml$#', $name)) {
                    $footers[] = $name;
                } else {
                    continue;
                }
                $size = $zip->statIndex($i)['size'] ?? 0;
                $total += $size;
                if ($total > self::DOCX_MAX_UNZIPPED) {
                    throw $bad('File DOCX giải nén quá lớn (nghi zip bomb).');
                }
            }
            if (! $hasDoc) {
                throw $bad();
            }
            sort($headers);
            sort($footers);

            $out = [];
            foreach (array_merge($headers, ['word/document.xml'], $footers) as $name) {
                $out[] = $this->docxXmlToText($this->zipReadLimited($zip, $name));
            }

            return implode("\n", $out);
        } finally {
            $zip->close();
        }
    }

    /** Đọc một part zip qua stream với giới hạn byte THỰC — zip khai size sai cũng không inflate quá DOCX_MAX_UNZIPPED. */
    private function zipReadLimited(\ZipArchive $zip, string $name): string
    {
        $stream = $zip->getStream($name);
        if ($stream === false) {
            throw new CvTextException('pdf_invalid', 'File DOCX bị hỏng hoặc không đúng định dạng.');
        }
        try {
            $data = '';
            while (! feof($stream)) {
                $chunk = fread($stream, 1 << 20); // 1 MB mỗi lần
                if ($chunk === false) {
                    throw new CvTextException('pdf_invalid', 'File DOCX bị hỏng hoặc không đúng định dạng.');
                }
                $data .= $chunk;
                if (strlen($data) > self::DOCX_MAX_UNZIPPED) {
                    throw new CvTextException('pdf_invalid', 'File DOCX giải nén quá lớn (nghi zip bomb).');
                }
            }

            return $data;
        } finally {
            fclose($stream);
        }
    }

    /** XML của Word → text: tab → cách, br/p → xuống dòng, bỏ mọi tag, giải mã entity sau cùng. */
    private function docxXmlToText(string $xml): string
    {
        $t = preg_replace('#<\w+:tab\b[^>]*/?>#', ' ', $xml) ?? $xml;
        $t = preg_replace('#<\w+:br\b[^>]*/?>#', "\n", $t) ?? $t;
        $t = preg_replace('#</\w+:p>#', "\n", $t) ?? $t;
        $t = preg_replace('#<[^>]+>#', '', $t) ?? $t;

        return html_entity_decode($t, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /* ======================= TXT ======================= */

    private function txt(string $path): string
    {
        $raw = (string) file_get_contents($path);
        $bom2 = substr($raw, 0, 2);
        if ($bom2 === "\xFF\xFE") {
            return mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
        }
        if ($bom2 === "\xFE\xFF") {
            return mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
        }
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3); // bỏ BOM UTF-8
        }
        if (str_contains($raw, "\x00") || ! mb_check_encoding($raw, 'UTF-8')) {
            throw new CvTextException('pdf_invalid', 'File TXT không phải văn bản thuần (UTF-8/UTF-16).');
        }

        return $raw;
    }
}

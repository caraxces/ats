<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CvFiles;
use App\Services\CvParser;
use App\Services\CvTextException;
use App\Services\CvTextExtractor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** Server rút chữ từ file CV khi trình duyệt không đọc được (pdf.js worker lỗi nosniff trên production), rồi tách thông tin như parse-cv. */
class CandidateCvParseFileController extends Controller
{
    public function __invoke(Request $request, CvTextExtractor $extractor, CvParser $parser): JsonResponse
    {
        // Dùng extensions: thay mimes: vì finfo nhận diện .docx không ổn định;
        // kiểm tra nội dung thật (magic bytes) nằm trong CvTextExtractor.
        $request->validate(
            ['file' => ['required', 'file', 'max:'.CvFiles::MAX_KB, 'extensions:'.implode(',', CvFiles::EXTENSIONS)]],
            [
                'file.max' => 'File CV tối đa 15 MB.',
                'file.extensions' => 'Chỉ nhận file CV dạng .pdf, .docx hoặc .txt.',
                'file.uploaded' => 'Tải file lên không thành công (file quá 15 MB?).',
            ],
            ['file' => 'file CV'],
        );

        // Chỉ lưu tạm để rút chữ; file thật được lưu vĩnh viễn ở bước tạo ứng viên sau.
        $stored = $request->file('file')->store('tmp/parse-cv', 'local');
        $path = Storage::disk('local')->path($stored);
        try {
            $text = $extractor->extract($path, $request->file('file')->getClientOriginalName());
        } catch (CvTextException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->getCode()], 422);
        } finally {
            // File tạm phải xoá kể cả khi rút chữ lỗi.
            Storage::disk('local')->delete($stored);
        }

        // Cắt tối đa 20.000 ký tự trước khi parse; text_chars giữ tổng ký tự rút được
        // TRƯỚC khi cắt để UI biết nội dung đã bị cắt bớt.
        $textChars = mb_strlen($text);
        $text = mb_substr($text, 0, 20000);
        $result = $parser->parse($text, $request->file('file')->getClientOriginalName());

        return response()->json($result + ['text' => $text, 'text_chars' => $textChars]);
    }
}

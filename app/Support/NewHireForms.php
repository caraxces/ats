<?php

namespace App\Support;

/**
 * Bộ Onboarding & Training (HD-HR-ONB-2026-11, v1.0): bài kiểm tra ngày 10 / ngày 30, báo cáo học tập 30 ngày,
 * góp ý chương trình. Đáp án chỉ trả cho người chấm (HR, quản lý trực tiếp), không bao giờ cho chính nhân viên.
 *
 * Loại mục: (mặc định) câu hỏi có đáp án, chấm đúng/sai · 'custom' câu LM1 tự đặt theo vai trò ·
 * 'text' trả lời tự do · 'scale' điểm 1–5 kèm góp ý · 'comment' chỉ góp ý.
 */
final class NewHireForms
{
    public const TEST1 = 'HRD-09-F.01-V1-Test 1';

    public const TEST2 = 'HRD-09-F.02-V1-Test 2';

    public const REPORT = 'HRD-09-F.03-Report';

    public const FEEDBACK = 'HRD-09-F.04-V1-Feedback';

    /** Bài kiểm tra chung (15 câu) và đáp án cho người chấm — slide 19–20. */
    private const QUESTIONS = [
        1 => ['Store, Channel và BU khác nhau thế nào? Amazon thuộc chiều nào? directrc.com thuộc chiều nào?',
            'Store = web sở hữu; Channel = marketplace; BU = Ngành hàng. Amazon = Channel. directrc.com = Store'],
        2 => ['Viết công thức CM3. BU Manager chịu trách nhiệm đến mức lợi nhuận nào?',
            'CM3 = GM − promo − handling − marketing. Đến Contribution Margin'],
        3 => ['Store Ops muốn giảm giá trực tiếp 7% cho 1 SKU không tồn lâu. Ai duyệt?', 'Cần COO (vượt 5%)'],
        4 => ['Giảm giá trực tiếp 12% trên hàng không tồn lâu: được làm không?', 'Không — hard stop >10% trên hàng không tồn lâu'],
        5 => ['GM tối thiểu khi mua SKU mới (thử)? SKU bổ sung?',
            'SKU thử: ưu tiên 40%+, tối thiểu 38%. SKU bổ sung: mục tiêu 35%+, tối thiểu 32%'],
        6 => ['Yêu cầu liên phòng ban thường: xác nhận trong bao lâu? Phản hồi nội dung trong bao lâu?',
            'Xác nhận trong 4 giờ làm việc; phản hồi trong 1 ngày làm việc'],
        7 => ['Bạn không làm kịp vì thiếu input. Phải làm gì?', 'Trả lời ngay người gửi là thiếu input gì; không im lặng'],
        8 => ['Launch sản phẩm mới cần báo trước tối thiểu bao nhiêu ngày? Setup promo?',
            'Launch ≥5 ngày làm việc. Promo ≥2 ngày làm việc'],
        9 => ['Kể 6 điều kiện bắt buộc trước khi một sản phẩm được go-live.',
            'Title, thuộc tính chính, category mapping, giá-cost, tồn kho sẵn sàng, 1 ảnh chính (+ compatibility)'],
        10 => ['Cover phụ tùng ưu tiên còn 18 ngày. Ai escalate, trong bao lâu?',
            'Supply + BU, escalate trong 2 giờ từ lúc phát hiện; ngưỡng đỏ phụ tùng <21 ngày'],
        11 => ['Blended paid ACOS mục tiêu là bao nhiêu? Khi nào bắt buộc dừng?',
            '≤12%, vàng 12–15%, >15% dừng trừ ngoại lệ launch-test'],
        12 => ['Khác biệt giữa RTF, BNF, PNP, kit (Heli/Jet) và RTR, roller, kit (Car)?',
            'RTF đủ bộ; BNF cần radio để bind; PNP thiếu radio + receiver; kit tự lắp. RTR chạy ngay; roller chưa đủ điện tử; kit tự lắp'],
        13 => ['Khách hỏi "pin này có dùng được cho xe của tôi không?" mà listing không ghi rõ. Trả lời thế nào?',
            'Không đoán. Hỏi model / connector, kiểm với Product, hẹn thời gian phản hồi; báo Product sửa listing'],
        14 => ['Weekly Catch-up: mỗi phòng báo cáo 5 mục nào, giới hạn mỗi mục?',
            'Kết quả (3 chỉ số), ưu tiên (2–3), blocker (2), cần hỗ trợ (2), ghi nhận (1)'],
        15 => ['Vì sao phụ tùng quan trọng với lợi nhuận HD? Nêu 3 yếu tố của listing phụ tùng tốt.',
            'Tạo mua lặp lại, niềm tin, LTV. Compatibility chính xác, part number / version rõ, ảnh tốt, cross-sell'],
    ];

    /** Danh sách biểu mẫu, đủ đáp án. Dùng forViewer() khi trả ra giao diện. */
    public static function all(): array
    {
        $q = fn (array $nos) => array_map(fn ($n) => ['no' => $n, 'q' => self::QUESTIONS[$n][0], 'key' => self::QUESTIONS[$n][1]], $nos);

        return [
            self::TEST1 => [
                'code' => self::TEST1, 'kind' => 'test', 'title' => 'F.01 · Bài kiểm tra lần 1 (ngày 10)',
                'hint' => 'Ngày 10: câu 1–11 và 14 của bài kiểm tra chung.',
                'items' => $q([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 14]),
            ],
            self::TEST2 => [
                'code' => self::TEST2, 'kind' => 'test', 'title' => 'F.02 · Bài kiểm tra lần 2 (ngày 30)',
                'hint' => 'Ngày 30: đủ 15 câu, LM1 thêm 5 câu theo vai trò.',
                'items' => [...$q(range(1, 15)), ...array_map(
                    fn ($i) => ['no' => 15 + $i, 'type' => 'custom', 'q' => ''], range(1, 5))],
            ],
            self::REPORT => [
                'code' => self::REPORT, 'kind' => 'report', 'title' => 'F.03 · Báo cáo học tập 30 ngày',
                'hint' => 'Tối đa 1 trang, trình bày 15 phút với LM1. Mỗi mục 2–3 gạch đầu dòng.',
                'items' => array_map(fn ($t) => ['type' => 'text', 'q' => $t], [
                    'Tôi đã học được gì', 'Chỗ ma sát / nghẽn tôi thấy', 'Điểm doanh nghiệp đang dễ tổn thương',
                    'Nên cải thiện gì trước, vì sao', 'Tôi cần hỗ trợ gì trong 60 ngày tới',
                ]),
            ],
            self::FEEDBACK => [
                'code' => self::FEEDBACK, 'kind' => 'feedback', 'title' => 'F.04 · Góp ý chương trình (ngày 30 và cuối thử việc)',
                'hint' => 'Điểm 1–5 (5 = rất đồng ý) và góp ý cho từng câu.',
                'items' => [
                    ...array_map(fn ($t) => ['type' => 'scale', 'q' => $t], [
                        'Tôi có đủ công cụ ngay ngày 1', 'Tôi hiểu rõ mục tiêu 30 / 60 và KPI',
                        'Module training dễ hiểu, áp dụng được', 'Buddy và LM1 hỗ trợ kịp thời',
                    ]),
                    ['type' => 'comment', 'q' => 'Điều nên bỏ / thêm vào chương trình'],
                ],
            ],
        ];
    }

    public static function get(string $code): ?array
    {
        return self::all()[$code] ?? null;
    }

    /** Bỏ đáp án khi người xem không phải người chấm. */
    public static function forViewer(bool $grader): array
    {
        return array_values(array_map(function ($f) use ($grader) {
            if (! $grader) {
                $f['items'] = array_map(fn ($i) => array_diff_key($i, ['key' => 1]), $f['items']);
            }

            return $f;
        }, self::all()));
    }

    /**
     * Điểm: bài kiểm tra = % câu đúng trên tổng số câu; góp ý = trung bình điểm 1–5; báo cáo = null.
     */
    public static function score(array $form, array $answers, array $grades): ?float
    {
        if ($form['kind'] === 'test') {
            // Bài đã chấm: câu không đánh dấu Đúng coi như chưa đạt — tính trên toàn bộ câu của bài.
            return $grades ? round(100 * count(array_filter($grades, fn ($g) => $g === true)) / count($form['items']), 1) : null;
        }
        if ($form['kind'] === 'feedback') {
            $s = array_filter(array_map(fn ($a) => $a['s'] ?? null, $answers), fn ($v) => is_int($v));

            return $s ? round(array_sum($s) / count($s), 1) : null;
        }

        return null;
    }
}

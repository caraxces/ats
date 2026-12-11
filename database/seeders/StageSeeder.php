<?php

namespace Database\Seeders;

use App\Models\Stage;
use Illuminate\Database\Seeder;

/**
 * 7 vòng tuyển dụng, đúng bảng `stages` của Supabase (đối chiếu ngày 2026-10-21).
 * Chạy lại được: chỉ thêm vòng còn thiếu, không ghi đè nhãn/thứ tự đã có.
 */
class StageSeeder extends Seeder
{
    public const STAGES = [
        ['key' => 'new', 'label' => 'New', 'sort_order' => 1],
        ['key' => 'screening', 'label' => 'Screening', 'sort_order' => 2],
        ['key' => 'phone', 'label' => 'Phone Interview', 'sort_order' => 3],
        ['key' => 'technical', 'label' => 'Technical Interview', 'sort_order' => 4],
        ['key' => 'final', 'label' => 'Final Interview', 'sort_order' => 5],
        ['key' => 'offer', 'label' => 'Offer', 'sort_order' => 6],
        ['key' => 'hired', 'label' => 'Hired', 'sort_order' => 7],
    ];

    public function run(): void
    {
        foreach (self::STAGES as $s) {
            Stage::firstOrCreate(['key' => $s['key']], $s);
        }
    }
}

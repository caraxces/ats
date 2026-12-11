<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Mẫu thư mặc định cho bản cài mới. Mẫu thật của công ty được chuyển từ Supabase (hr:import-supabase);
 * seeder chỉ thêm mẫu còn thiếu theo `key`, không bao giờ ghi đè mẫu đã có.
 * Biến dùng được: xem App\Services\MailTemplates::VARS.
 */
class EmailTemplateSeeder extends Seeder
{
    private const TEMPLATES = [
        'offer_letter' => ['Thư mời nhận việc (Offer Letter)', '{{cong_ty}} - Thư mời nhận việc - {{vi_tri}}',
            "Kính gửi {{ung_vien}},\n\n{{cong_ty}} trân trọng mời bạn nhận vị trí {{vi_tri}}{{phong_ban_clause}} với các điều khoản sau:\n\n"
            ."- Ngày bắt đầu: {{ngay_bat_dau}}\n- Lương gross: {{luong}} VNĐ/tháng\n- Phụ cấp: {{phu_cap}}\n"
            ."- Thời gian thử việc: {{thu_viec}} tháng, hưởng {{luong_thu_viec}}% lương\n- Nơi làm việc: {{noi_lam_viec}}\n"
            ."- Thời gian làm việc: {{thoi_gian_lam_viec}}\n- Quản lý trực tiếp: {{quan_ly}}\n\n"
            ."Vui lòng phản hồi trước ngày {{han_phan_hoi}}.\n\nTrân trọng,\n{{nguoi_ky}}\n{{chuc_vu_nguoi_ky}}"],
        'interview_invite' => ['Thư mời phỏng vấn', 'Thư mời phỏng vấn vị trí {{vi_tri}} - {{cong_ty}}',
            "Chào {{ung_vien}},\n\nCảm ơn bạn đã quan tâm tới vị trí {{vi_tri}} tại {{cong_ty}}. Chúng tôi mời bạn tham gia phỏng vấn:\n\n"
            ."- Thời gian: {{thoi_gian_phong_van}}\n- Địa điểm: {{noi_lam_viec}}\n\nVui lòng xác nhận tham gia bằng cách trả lời thư này.\n\nTrân trọng,\n{{cong_ty}}"],
        'rejection' => ['Thư cảm ơn / từ chối ứng viên', 'Kết quả ứng tuyển vị trí {{vi_tri}} - {{cong_ty}}',
            "Chào {{ung_vien}},\n\nCảm ơn bạn đã dành thời gian ứng tuyển vị trí {{vi_tri}} tại {{cong_ty}}. Sau khi cân nhắc, "
            ."chúng tôi rất tiếc chưa thể tiếp tục với hồ sơ của bạn lần này. Chúng tôi sẽ lưu hồ sơ và liên hệ khi có cơ hội phù hợp.\n\nTrân trọng,\n{{cong_ty}}"],
        'probation_result' => ['Thông báo kết quả thử việc', 'Kết quả đánh giá thử việc - {{ung_vien}}',
            "Chào {{ung_vien}},\n\n{{cong_ty}} xin thông báo kết quả thử việc của bạn ở vị trí {{vi_tri}}: {{ket_qua_thu_viec}}.\n\n"
            ."Phòng Nhân sự sẽ liên hệ để hoàn tất các thủ tục tiếp theo.\n\nTrân trọng,\n{{nguoi_ky}}"],
    ];

    public function run(): void
    {
        foreach (self::TEMPLATES as $key => [$name, $subject, $body]) {
            if (DB::table('email_templates')->where('key', $key)->exists()) {
                continue;
            }
            DB::table('email_templates')->insert([
                'id' => (string) Str::uuid7(), 'key' => $key, 'name' => $name, 'subject' => $subject, 'body' => $body,
                'updated_at' => now(),
            ]);
        }
    }
}

# Chuyển dữ liệu từ Supabase sang hr.helidirect.io

Hai bước, vì server Hostinger không có driver Postgres:

1. **Xuất** (máy local có `pdo_pgsql`): `php artisan hr:supabase-export` đọc Supabase ở chế độ **chỉ đọc**,
   ghi snapshot JSON vào `storage/app/private/imports/supabase-YYYYMMDD-HHMMSS/`.
2. **Nhập** (local hoặc server): `php artisan hr:import-supabase <thư mục snapshot>`.

Snapshot chứa dữ liệu cá nhân: không commit (đã nằm trong `storage/app/*`), xoá khỏi server ngay sau khi nhập.

## Cấu hình ở máy chạy bước xuất (`.env`, không bao giờ điền trên server)

```
SUPABASE_DB_HOST=aws-1-ap-south-1.pooler.supabase.com   # pooler IPv4, vùng Mumbai
SUPABASE_DB_PORT=5432
SUPABASE_DB_USERNAME=postgres.<project-ref>
SUPABASE_DB_PASSWORD=<mật khẩu database>
SUPABASE_URL=https://<project-ref>.supabase.co
SUPABASE_SERVICE_KEY=<service_role key>   # chỉ cần để tải file CV / hồ sơ (Settings → API, hoặc lấy qua Management API)
```

## Quy trình

```bash
php artisan hr:supabase-export                                   # thêm --no-files để bỏ qua tải file
SNAP=storage/app/private/imports/supabase-…                       # thư mục vừa in ra

php artisan hr:import-supabase $SNAP --dry-run                   # kiểm tra trên local
php artisan hr:import-supabase $SNAP

# Server: đẩy snapshot vào thư mục riêng (ngoài web root), nhập, rồi xoá
rsync -az -e "ssh -i ~/.ssh/hr_helidirect_deploy -p <cổng>" $SNAP <user@host>:domains/hr.helidirect.io/app/storage/app/private/imports/
ssh … "cd ~/domains/hr.helidirect.io/app && php artisan hr:import-supabase storage/app/private/imports/<tên> && rm -rf storage/app/private/imports/<tên>"
```

## Lệnh nhập làm gì

- Chạy lại bao nhiêu lần cũng được: upsert theo id gốc, lịch sử ứng viên không bị nhân đôi.
- Giữ nguyên id của Supabase, nên đường dẫn file CV (`cvs/{id ứng viên}/…`) và các liên kết không đổi.
- Người dùng (`profiles`) vào trạng thái **đã mời**, chưa có mật khẩu. Tài khoản đã có sẵn cùng email
  (vd tạo bằng `hr:create-admin`) được giữ nguyên mật khẩu và id; lịch sử do người đó tạo được nối sang id mới.
- Mốc thời gian đổi từ UTC sang giờ Việt Nam.
- Nhập: vai trò, ma trận quyền, vòng tuyển, người dùng, nhân sự (kèm quản lý trực tiếp), vị trí, ứng viên, lịch sử,
  hợp đồng, offer, loại nghỉ / đơn nghỉ / hạn mức phép, onboarding, đánh giá thử việc, nhắc việc, hồ sơ riêng,
  giấy tờ nhân sự, mẫu email, nhật ký email, mẫu onboarding, file CV và giấy tờ (bucket `cvs`, `hr-docs`).
  Bản sao lưu cũ của Supabase không chuyển: hệ thống mới tự sao lưu lại từ đầu.
- Mẫu email ghép theo `key`: bản cài mới có sẵn mẫu mặc định (`EmailTemplateSeeder`), mẫu thật từ Supabase thay vào.
- **Ghi đè** bản ghi cùng id trong hệ thống mới bằng dữ liệu Supabase. Sau khi mọi người chuyển sang dùng hệ thống mới,
  đừng chạy lại lệnh nhập nữa.

## Các lần đã chạy (2026-10-21)

| Mục | Số dòng |
|---|---|
| Vai trò / ma trận quyền | 4 / 288 |
| Vòng tuyển | 7 |
| Người dùng | 5 (đã mời; `truc.mai@helidirect.com` đã kích hoạt) |
| Nhân sự (33 đang làm, 2 đã nghỉ) | 35 |
| Loại nghỉ phép | 7 |
| Vị trí / ứng viên / lịch sử | 2 / 28 / 83 |
| Hợp đồng, offer, đơn nghỉ, onboarding, thử việc, nhắc việc, hồ sơ riêng, giấy tờ | 0 (Supabase chưa có dữ liệu) |
| Mẫu email / nhật ký email | 4 / 1 |
| Mẫu onboarding / việc trong mẫu | 1 / 12 |
| File CV | 28 / 28 (26 ứng viên có CV + 2 bản CV cũ đã bị thay), 18 MB |

## Nạp dữ liệu nghỉ phép từ Google Sheet (Form "Time Off Request")

Dùng khi chưa kết nối Google, hoặc để nạp trước rồi mới bật đồng bộ tự động. Mỗi tab tải về dạng CSV
(*Tệp → Tải xuống → CSV*, từng tab). File có thông tin cá nhân: để trong `storage/app/private/imports/`, không commit
(`/*.csv` đã nằm trong `.gitignore`), xoá khỏi server sau khi nạp.

| Bước | Lệnh | Ghi chú |
|---|---|---|
| 1 | `php artisan hr:sync-leave-sheet --csv="Form Responses.csv" --tab="Form Responses" --cutover="<thời điểm>" --sheet="<URL Sheet>"` | Đơn đang nhận. Gửi trước mốc = đã duyệt qua email. Lưu luôn URL + mốc vào cấu hình |
| 2 | `… --csv="Form Responses 2025.csv" --tab="Form Responses 2025"` | Tab lịch sử (lưu làm tab lịch sử của cấu hình) |
| 3 | `php artisan hr:leave-sheet-employees --csv="Annual Leave 2026.csv" --csv="Annual Leave 2025.csv"` | Tạo hồ sơ (trạng thái "Đã nghỉ") cho mã có đơn nhưng chưa có hồ sơ |
| 4 | chạy lại bước 1 và 2 | Nhập các đơn trước đó chưa khớp nhân sự |
| 5 | `php artisan hr:sync-leave-sheet --csv="Data AL2026.csv" --ledger=2026` | Sổ HR: số ngày HR chốt cho từng đơn; đơn gửi sau mốc cuối của sổ → chờ duyệt, mốc chuyển đổi lùi về đó |
| 6 | `php artisan hr:sync-leave-sheet --csv="Annual Leave 2026.csv" --balances=2026` | Hạn mức = TOTAL.2026 + phép năm trước đã dùng (TOTAL.AL − TAKEN.AL) |

Mọi lệnh có `--dry-run`. Chạy lại không nhân đôi: khoá của đơn là `tab | thời điểm gửi | email`, giống hệt khi đồng bộ
bằng Google sau này.

Quy tắc khi đọc:
- **Khớp nhân sự**, theo thứ tự:
  1. mã nhân viên;
  2. email;
  3. mã gõ sai tiền tố (VMM-HD-054);
  4. họ tên, khi mã thiếu hoặc sai (VNM-HD-01, gõ tên vào ô mã);
  5. họ tên khớp duy nhất một người khác chủ mã (gõ nhầm mã của đồng nghiệp).
- **Sửa năm gõ nhầm**: gửi 07/01/2026 nhưng ghi ngày nghỉ 07/01/2025 → đổi thành 2026, kèm cảnh báo cho HR.
- **"12:00 AM"** đọc là 12 giờ trưa.
- **Số đã nghỉ** = `hr_paid_days` (sổ HR) → `paid_days` (Form) → `days`. Đồng bộ Form không ghi đè số của HR.

Lần nạp ngày 2026-10-23: xem báo cáo trong lịch sử làm việc. Sổ HR cập nhật tới đơn gửi 13/10/2026 08:14, nên mốc chuyển
đổi là 2026-10-13 08:14:02.

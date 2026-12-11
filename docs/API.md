# Helidirect HR — danh sách API

Base URL: local `http://127.0.0.1:8010` · production `https://hr.helidirect.io`

Postman: import `docs/postman/Helidirect-HR.postman_collection.json` và một environment
(`Local.postman_environment.json` hoặc `Production.postman_environment.json`). Collection sinh từ
`scripts/postman/build.py`: thêm API mới thì sửa file đó rồi chạy `python3 scripts/postman/build.py`.

## Cách xác thực

API dùng **phiên cookie + CSRF**, không có token Bearer (giao diện web và API cùng domain).

1. `GET /login`: server trả cookie phiên và cookie `XSRF-TOKEN`.
2. Mọi request ghi (POST/PUT/PATCH/DELETE) gửi header `X-XSRF-TOKEN` = giá trị cookie `XSRF-TOKEN` (đã URL-decode).
   Collection Postman tự làm việc này.
3. Luôn gửi `Accept: application/json` để lỗi trả về dạng JSON.
4. `POST /login`. Nếu tài khoản đã bật 2FA (tuỳ chọn), `/login` trả `{"two_factor": true}`: gọi tiếp `POST /two-factor-challenge` với mã 6 số.

| Mã | Ý nghĩa |
|---|---|
| 401 | Chưa đăng nhập, phiên hết hạn, hoặc tài khoản vừa bị khoá (`code: account_inactive`) |
| 403 | Vai trò không có quyền (`code: forbidden`) |
| 419 | Token CSRF cũ. Gọi lại `GET /login` |
| 422 | Dữ liệu không hợp lệ: `{"message": "...", "errors": {"field": ["..."]}}` |
| 429 | Gọi quá nhanh (đăng nhập, quên mật khẩu, đọc CV) |

Quyền ghi theo dạng `module.hành_động`. Admin luôn đủ quyền. Ma trận quyền xem và sửa ở `GET/PUT /api/roles…`.

## Đăng nhập & tài khoản (không có tiền tố /api)

| Method | Đường dẫn | Body | Ghi chú |
|---|---|---|---|
| GET | `/login` | | Lấy cookie phiên + CSRF |
| POST | `/login` | `email, password, remember?` | Sai 5 lần / 15 phút (email + IP) thì bị chặn |
| POST | `/two-factor-challenge` | `code` hoặc `recovery_code` | Sau khi `/login` trả `two_factor: true` |
| POST | `/logout` | | |
| POST | `/forgot-password` | `email` | Luôn trả cùng một thông báo |
| POST | `/reset-password` | `token, email, password, password_confirmation` | Token trong thư, hạn 60 phút |
| POST | `/accept-invite` | `token, email, password, password_confirmation` | Token trong thư mời, hạn 72 giờ |
| PUT | `/user/password` | `current_password, password, password_confirmation` | Đăng xuất các thiết bị khác |
| POST | `/user/confirm-password` | `password` | Cần trước các route 2FA |
| GET | `/user/confirmed-password-status` | | |
| POST | `/user/two-factor-authentication` | | Bật 2FA (tạo secret) |
| GET | `/user/two-factor-qr-code` | | `{svg, url}` |
| GET | `/user/two-factor-secret-key` | | `{secretKey}` |
| POST | `/user/confirmed-two-factor-authentication` | `code` | Xác nhận để 2FA có hiệu lực |
| GET / POST | `/user/two-factor-recovery-codes` | | Xem / tạo lại mã khôi phục |
| DELETE | `/user/two-factor-authentication` | | Tắt 2FA |

Mật khẩu: tối thiểu 10 ký tự, không nằm trong danh sách mật khẩu đã bị lộ.

## Hệ thống — quyền `settings`

| Method | Đường dẫn | Quyền | Body / query |
|---|---|---|---|
| GET | `/api/me` | đăng nhập | User (kèm `two_factor`: đã bật 2FA chưa), vai trò, ma trận quyền đầy đủ |
| GET | `/api/users` | settings.view | `?q=&status=invited\|active\|locked` |
| POST | `/api/users` | settings.create | `name, email, role_key`: mời người dùng (gửi thư) |
| PATCH | `/api/users/{id}` | settings.edit | `name?, role_key?` |
| POST | `/api/users/{id}/lock` | settings.edit | Huỷ mọi phiên của người đó |
| POST | `/api/users/{id}/unlock` | settings.edit | |
| POST | `/api/users/{id}/resend-invite` | settings.create | Chỉ tài khoản chưa kích hoạt |
| POST | `/api/users/{id}/reset-two-factor` | settings.edit + admin | Khi người dùng mất điện thoại |
| GET | `/api/roles` | settings.view | Vai trò + ma trận quyền |
| POST | `/api/roles` | settings.create | `key, label, base (admin\|hr\|manager\|staff)` |
| PATCH | `/api/roles/{key}` | settings.edit | `label?, sort?, base?` |
| DELETE | `/api/roles/{key}` | settings.delete | Không xoá vai trò hệ thống / đang có người dùng |
| PUT | `/api/roles/{key}/perms` | settings.edit | `{perms: {module: {action: bool}}}` |
| GET | `/api/audit-logs` | settings.view | `?action=auth.&user_id=&from=&to=&page=` (50 dòng/trang) |

Rào chắn: không tự khoá hay tự đổi vai trò của mình; không khoá hay hạ quyền admin cuối cùng; chỉ admin được gán hoặc sửa vai trò admin;
người không phải admin không sửa được ma trận quyền của chính vai trò mình đang giữ.

## Tổng quan & nhắc việc

| Method | Đường dẫn | Quyền | Ghi chú |
|---|---|---|---|
| GET | `/api/dashboard` | đăng nhập | `tiles`, `panels`, `reminders` (20 việc đầu), `reminders_open`, `can`. Mỗi ô chỉ có khi được xem module tương ứng |
| POST | `/api/reminders/refresh` | admin/hr/manager + reports.view | "Quét nhắc việc ngay"; 10 lần/phút |
| POST | `/api/reminders/{id}/done` | HR + reports.view | "Đã xử lý" |

Ô số liệu: `employees_working`, `employees_probation` (employees.view) · `jobs_open` (jobs.view) ·
`candidates_active`, `time_to_hire_days` (candidates.view) · `offers_sent` (offers.view) ·
`contracts_expiring` (chỉ HR + contracts.view) · `leave_pending` (leave.view; HR thấy tất cả, người khác thấy đơn của mình + cấp dưới trực tiếp).

Nhắc việc tự quét 8:00 sáng mỗi ngày (giờ Việt Nam) bằng `php artisan hr:refresh-reminders`; cùng quy tắc với hàm
`refresh_notifications` của Supabase: hợp đồng hết hạn trong 30 ngày · thử việc từ ngày thứ 45 chưa đánh giá ·
onboarding quá hạn · offer có hạn trong ±3 ngày · đơn nghỉ chờ duyệt quá 2 ngày. Việc đã xử lý xong tự đóng.

## Vị trí & JD — quyền `jobs`

| Method | Đường dẫn | Quyền | Ghi chú |
|---|---|---|---|
| GET | `/api/jobs` | jobs.view | Có `candidates_count`, `hired_count` nếu có candidates.view |
| POST | `/api/jobs` | jobs.create | `title*` + department, headcount, location, employment_type (Full-time\|Part-time\|Thực tập\|Thời vụ), hiring_manager, salary_range, target_date (yyyy-mm-dd), is_open, jd_summary, jd_responsibilities, jd_requirements, jd_benefits |
| GET | `/api/jobs/{id}` | jobs.view | |
| PATCH | `/api/jobs/{id}` | jobs.edit | Gửi trường nào sửa trường đó |
| DELETE | `/api/jobs/{id}` | jobs.delete | Ứng viên giữ nguyên, `job_id` → null |

## Tuyển dụng — quyền `candidates`

| Method | Đường dẫn | Quyền | Ghi chú |
|---|---|---|---|
| GET | `/api/stages` | candidates.view | Các vòng tuyển theo thứ tự |
| GET | `/api/candidates` | candidates.view | `?job_id=` |
| POST | `/api/candidates` | candidates.create | `full_name*` + email, phone, current_title, current_company, years_experience, source, job_id, stage, skills[] |
| GET | `/api/candidates/{id}` | candidates.view | Kèm lịch sử (events) |
| PATCH | `/api/candidates/{id}` | candidates.edit | |
| PATCH | `/api/candidates/{id}/stage` | candidates.edit | `stage`: tự ghi lịch sử chuyển vòng |
| PATCH | `/api/candidates/{id}/status` | candidates.edit | `status`: active \| rejected \| withdrawn |
| POST | `/api/candidates/{id}/notes` | candidates.comment | `body` |
| POST | `/api/candidates/{id}/pool` | candidates.edit | "Giữ hồ sơ" vào pool dự phòng (hoặc sửa): `tags[]` (vị trí / nhóm phù hợp), `note`, `review_on` (yyyy-mm-dd). Không đổi vòng / trạng thái |
| DELETE | `/api/candidates/{id}/pool` | candidates.edit | Bỏ khỏi pool, `reason?` |
| DELETE | `/api/candidates/{id}` | candidates.delete | Xoá luôn file CV |
| POST | `/api/candidates/{id}/cv` | candidates.edit (hoặc create với hồ sơ mình vừa tạo) | multipart `file`: .pdf/.docx/.txt, ≤ 15 MB |
| GET | `/api/candidates/{id}/cv` | candidates.view | Tải file (attachment) |
| DELETE | `/api/candidates/{id}/cv` | candidates.edit | |
| POST | `/api/candidates/parse-cv` | candidates.create | `text, filename?` → `{candidate, engine: ai\|rules, not_a_cv}`; 30 lần/phút |
| POST | `/api/candidates/parse-cv-file` | candidates.create | multipart `file`: .pdf/.docx/.txt ≤ 15 MB — server rút chữ rồi parse; trả thêm `text` (≤ 20.000 ký tự), `text_chars`; chung nhịp 30/phút với parse-cv |

## Excel — `entity` = `jobs` \| `candidates` \| `employees` \| `contracts` \| `leave` \| `onboarding` \| `probation`

| Method | Đường dẫn | Quyền | Ghi chú |
|---|---|---|---|
| GET | `/api/excel/{entity}/template` | {module}.view | Tiêu đề cột, dòng mẫu, hướng dẫn |
| GET | `/api/excel/{entity}/export` | {module}.view | `{filename, sheet, headers, rows}` |
| POST | `/api/excel/{entity}/preview` | create + edit | `{headers: [], rows: [[{v, s}]]}` → số dòng hợp lệ, lỗi theo số dòng trong file, số dòng trùng |
| POST | `/api/excel/{entity}/import` | create + edit | Cùng body. Có lỗi → 422, không ghi dòng nào. Trùng khoá → cập nhật |

`v` = giá trị gốc của ô, `s` = chuỗi hiển thị (giữ số 0 đầu của số điện thoại, mã nhân viên).

## Hồ sơ nhân sự & hợp đồng — quyền `employees`, `contracts`

| Method | Đường dẫn | Quyền | Ghi chú |
|---|---|---|---|
| GET | `/api/employee-options` | xem bất kỳ module liên quan | Danh sách rút gọn (id, tên, chức danh) cho ô chọn nhân sự / quản lý |
| GET | `/api/employees` | employees.view | |
| POST | `/api/employees` | employees.create | `full_name*` + employee_code, title, level, department, business_unit, email, phone, manager_id, start_date, employment_type, status, location, note |
| GET | `/api/employees/{id}` | employees.view | |
| PATCH | `/api/employees/{id}` | employees.edit | |
| DELETE | `/api/employees/{id}` | employees.delete | |
| GET | `/api/employees/{id}/private` | employees.view | Hồ sơ riêng + giấy tờ. Chỉ HR hoặc chính người đó |
| PUT | `/api/employees/{id}/private` | employees.edit | dob, gender, id_number, id_issued_on, id_issued_by, tax_code, social_insurance_no, dependents, bank_name, bank_account, permanent_address, current_address, emergency_contact |
| POST | `/api/employees/{id}/documents` | employees.create | multipart `file` + doc_type, note, expires_on |
| GET | `/api/employee-documents/{id}/file` | employees.view | Xem / tải giấy tờ |
| DELETE | `/api/employee-documents/{id}` | employees.delete | |
| GET | `/api/contracts` | đã đăng nhập | HR có contracts.view thấy tất cả; người khác chỉ thấy hợp đồng của mình. `?employee_id=` |
| POST | `/api/contracts` | contracts.create (chỉ HR) | `employee_id*` + contract_no, type, status, signed_date, start_date, end_date, base_salary, note |
| GET / PATCH / DELETE | `/api/contracts/{id}` | xem như trên / contracts.edit / contracts.delete | Sửa, xoá: chỉ HR |

## Nhân sự mới — onboarding & thử việc

| Method | Đường dẫn | Quyền | Ghi chú |
|---|---|---|---|
| GET | `/api/newhire` | employees.view + (onboarding.view hoặc probation.view) | Nhân sự đang thử việc kèm tiến độ onboarding và đánh giá |
| GET | `/api/employees/{id}/onboarding` | onboarding.view | Checklist của một người |
| POST | `/api/employees/{id}/onboarding` | onboarding.create | Thêm một việc |
| POST | `/api/employees/{id}/onboarding/apply` | onboarding.create | `template_id*`, `start_date?`: áp mẫu, hạn = ngày vào làm + day_offset |
| DELETE | `/api/employees/{id}/onboarding` | onboarding.delete | Xoá cả checklist |
| PATCH / DELETE | `/api/onboarding-items/{id}` | onboarding.edit / delete | `done`, title, owner_role, due_date |
| GET | `/api/onboarding-templates` | onboarding.view | |
| POST / PATCH / DELETE | `/api/onboarding-templates/{id}` | onboarding.create / edit / delete | `name*`, department, items[] {title*, owner_role, day_offset, sort_order} |
| GET | `/api/probation-reviews` | probation.view | `?employee_id=` |
| POST | `/api/probation-reviews` | probation.create | `employee_id*` + review_date, reviewer, result, scores {tiêu chí: 1–5}, strengths, improvements, note |
| PATCH / DELETE | `/api/probation-reviews/{id}` | probation.edit / delete | |
| POST | `/api/employees/{id}/probation/confirm` | probation.approve | Xác nhận đạt → chuyển "Chính thức" |

## Nghỉ phép — quyền `leave`

| Method | Đường dẫn | Quyền | Ghi chú |
|---|---|---|---|
| GET | `/api/leave-types` | đã đăng nhập | |
| POST / PATCH / DELETE | `/api/leave-types/{key}` | leave.create / edit / delete | `label*`, paid, default_days, sort_order |
| GET | `/api/leave-requests` | leave.view | HR thấy tất cả; người khác thấy đơn của mình + cấp dưới trực tiếp |
| POST | `/api/leave-requests` | leave.create | `type_key*`, `start_date*`, `end_date*`, days (bỏ trống = tự tính ngày làm việc), reason |
| PATCH / DELETE | `/api/leave-requests/{id}` | leave.edit / delete | Nhân viên chỉ sửa đơn của mình khi còn chờ duyệt |
| POST | `/api/leave-requests/{id}/decide` | leave.approve | `status`: approved \| rejected, `note?` |
| GET | `/api/leave-balances` | leave.view | `?year=&type_key=` |
| PUT | `/api/leave-balances` | leave.edit (chỉ HR) | `?year=&type_key=`, body `rows[] {employee_id*, days_total}` |

## Thư & Email, offer — quyền `mail`, `offers`

| Method | Đường dẫn | Quyền | Ghi chú |
|---|---|---|---|
| GET | `/api/email-templates` | đã đăng nhập | Kèm `vars` (danh sách biến `{{...}}`) |
| POST / PATCH / DELETE | `/api/email-templates/{id}` | mail.create / edit / delete | `name*`, `subject*`, `body*` |
| GET | `/api/offers` | offers.view | |
| POST | `/api/offers` | offers.create | `candidate_name*`, `position_title*` + candidate_email, salary_gross, start_date, probation_months, probation_salary_pct, expires_on, status, note |
| GET / PATCH / DELETE | `/api/offers/{id}` | offers.view / edit / delete | |
| GET | `/api/mail/status` | mail.view hoặc mail.create | SMTP đã cấu hình chưa |
| POST | `/api/mail/draft` | mail.view hoặc mail.create | Điền biến vào mẫu → `{subject, body}` |
| POST | `/api/mail/send` | mail.create | Gửi qua SMTP công ty: `to*`, `subject*`, body, cc, template_key, candidate_id, employee_id, offer_id; 10 lần/phút |
| POST | `/api/mail/gmail` | mail.create | Ghi nhật ký khi soạn qua Gmail; 30 lần/phút |
| GET | `/api/email-log`, `/api/email-log/{id}` | mail.view | |

## Sao lưu — quyền `backups`

| Method | Đường dẫn | Quyền | Ghi chú |
|---|---|---|---|
| GET | `/api/backups` | backups.view | 31 ô theo ngày trong tháng |
| POST | `/api/backups` | backups.create | Sao lưu ngay vào ô hôm nay; 6 lần/phút |
| GET | `/api/backups/{slot}/download` | backups.view | File JSON |

Tự sao lưu 2:10 sáng mỗi ngày (`php artisan hr:backup`). Bản sao lưu không chứa mật khẩu và mã 2FA.

## Kết nối Google (mỗi người dùng) — xem [GOOGLE.md](GOOGLE.md)

| Method | Đường dẫn | Ghi chú |
|---|---|---|
| GET | `/google/connect?features=calendar,freebusy,gmail,sheets&return=/schedule` | Trang web (không phải API): chuyển sang Google, xong quay về `return?google=connected\|error` |
| GET | `/api/google` | `{configured, connected, google_email, features[{key,label,granted}], error}`; không bao giờ trả token |
| DELETE | `/api/google` | Ngắt kết nối, thu hồi quyền phía Google |

## Lịch hẹn — phỏng vấn cần `candidates.edit`, loại khác cần `mail.create`

| Method | Đường dẫn | Ghi chú |
|---|---|---|
| GET | `/api/appointments` | `?from&to&mine=1&kind&status&candidate_id&upcoming=1&limit`. HR thấy tất cả; người khác thấy lịch mình tổ chức / được mời / của ứng viên mình xem được |
| POST | `/api/appointments` | `kind` (interview\|meeting\|onboarding\|probation\|other), `candidate_id` (bắt buộc khi phỏng vấn), title, starts_at, ends_at, location, online (Meet), attendees[{email,name,role}], description, send_updates. Đã kết nối Google → tạo sự kiện trên lịch của người tạo. Trả cảnh báo trùng giờ |
| POST | `/api/appointments/free-busy` | `{emails[], date, exclude_id?}` → giờ bận 7:00–19:00 (Google + lịch trong hệ thống) |
| GET | `/api/appointments/{id}` | `?refresh=1`: lấy lại phản hồi của khách từ Google (người tổ chức) |
| GET | `/api/appointments/{id}/ics` | File lịch .ics |
| PATCH | `/api/appointments/{id}` | Đổi giờ / sửa; cập nhật Google Calendar của người tổ chức |
| POST | `/api/appointments/{id}/cancel` | `reason`, `send_updates` |
| POST | `/api/appointments/{id}/complete` | `status`: done \| no_show, `result_note` |
| POST | `/api/appointments/{id}/sync` | Thử đồng bộ lại Google (chỉ người tổ chức) |
| POST | `/api/appointments/{id}/mail/draft` | `template_key` → thư điền sẵn ngày giờ, địa điểm, link Meet |
| POST | `/api/appointments/{id}/mail/send` | `to, cc, subject, body, attach_ics, via` (auto\|gmail_api\|smtp\|compose); 10 lần/phút |

`/api/mail/send` cũng tự gửi qua Gmail của người dùng khi đã kết nối (`via=auto`); `/api/mail/status` trả `channel`.

## Đồng bộ nghỉ phép từ Google Form — chỉ HR

| Method | Đường dẫn | Quyền | Ghi chú |
|---|---|---|---|
| GET / PUT | `/api/leave-sheet` | leave.view / leave.edit | Cấu hình: URL Sheet, tab đang nhận, tab lịch sử, tài khoản đồng bộ, mốc chuyển đổi, ghi ngược, thư báo, bật/tắt; kèm kết quả lần đồng bộ gần nhất |
| POST | `/api/leave-sheet/test` | leave.edit | Kiểm tra kết nối: tab, số dòng, cột email quản lý, cột trạng thái sẽ ghi |
| POST | `/api/leave-sheet/sync` | leave.edit | Đồng bộ ngay; 6 lần/phút (tự chạy mỗi 5 phút: `hr:sync-leave-sheet`) |
| GET | `/api/leave-sheet/rows` | leave.view | `?status=attention\|writeback\|ignored\|removed\|imported\|all` |
| POST | `/api/leave-sheet/rows/{id}/assign` | leave.edit | Gắn nhân sự cho dòng chưa khớp (`employee_id`, `remember`) |
| POST | `/api/leave-sheet/rows/{id}/ignore`, `/restore`, `/writeback` | leave.edit | Bỏ qua / khôi phục / ghi lại kết quả lên Sheet |
| POST | `/api/leave-sheet/balances` | leave.edit | `{year, tab?, apply}`: đối chiếu / nhập hạn mức từ tab Annual Leave |

Đơn từ Form: người duyệt là email ở cột "Email của cấp quản lý trực tiếp duyệt" (cùng quyền `leave.approve`), duyệt qua
`POST /api/leave-requests/{id}/decide` như đơn tạo trong app; kết quả được ghi ngược vào Sheet.

## Khác

| Method | Đường dẫn | Ghi chú |
|---|---|---|
| GET | `/up` | Health check, không cần đăng nhập |

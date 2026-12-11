# Kết nối Google (Calendar, Gmail, Sheets)

Mỗi người dùng tự bấm **Tài khoản → Kết nối Google** và đồng ý trên trang của Google. Sau đó hệ thống:

- tạo lịch hẹn trên Google Calendar của chính người đó, có link Meet, và Google tự gửi lời mời cho người được mời;
- xem giờ bận / rảnh của người được mời trong công ty;
- gửi thư (thư mời phỏng vấn, offer…) từ Gmail của người đó, nên không cần SMTP App Password;
- (chỉ tài khoản HR dùng để đồng bộ) đọc và ghi Google Sheet đơn nghỉ phép.

Mỗi người chỉ cấp quyền cho đúng tính năng mình dùng. Token được mã hoá trong cơ sở dữ liệu và không bao giờ trả ra
trình duyệt. Bấm **Ngắt kết nối** thì hệ thống thu hồi quyền phía Google.

## Tạo OAuth client (làm một lần, khoảng 10 phút)

Đăng nhập bằng một tài khoản `@helidirect.com` tại https://console.cloud.google.com.

1. **Tạo project**: chọn project ở thanh trên → *New project* → tên `Helidirect HR` → *Create*.
2. **Bật API**: *APIs & Services → Library*, bật lần lượt **Google Calendar API**, **Gmail API**, **Google Sheets API**.
3. **Màn hình đồng ý**: *Google Auth Platform* (hoặc *OAuth consent screen*) → *Get started*:
   - App name `Helidirect HR`, User support email: email của bạn;
   - **Audience: Internal** (chỉ tài khoản helidirect.com dùng được, không cần Google duyệt app);
   - Contact email → *Create*.
4. **Quyền (Data access)** → *Add or remove scopes*, thêm:
   `openid`, `.../auth/userinfo.email`, `.../auth/calendar.events`, `.../auth/calendar.freebusy`,
   `.../auth/gmail.send`, `.../auth/spreadsheets` → *Save*.
5. **Branding → Authorized domains**: thêm `helidirect.io`.
6. **Clients → Create client**:
   - Application type **Web application**, tên `HR web`;
   - **Authorized redirect URIs**:
     - `https://hr.helidirect.io/google/callback`
     - `http://127.0.0.1:8010/google/callback` (để chạy thử ở máy local)
   - *Create* → sao chép **Client ID** và **Client secret**.
7. Đưa 2 giá trị này vào `.env` trên server (không commit vào repo):
   ```
   GOOGLE_CLIENT_ID=xxxxxxxx.apps.googleusercontent.com
   GOOGLE_CLIENT_SECRET=xxxxxxxx
   GOOGLE_ALLOWED_DOMAINS=helidirect.com
   ```
   rồi chạy `php artisan optimize`.

Nếu admin Google Workspace đã chặn ứng dụng bên thứ ba (*Admin console → Security → Access and data control → API controls*),
đánh dấu client này là **Trusted**. App loại Internal của chính công ty thường đã được cho phép sẵn.

## Kiểm tra

1. Vào **Tài khoản → Kết nối Google** → chọn tài khoản công ty → *Allow*.
2. Màn hình quay về trang Tài khoản, báo "Đã kết nối Google" và liệt kê các quyền đã cấp.
3. Lỗi `redirect_uri_mismatch`: địa chỉ ở bước 6 phải khớp từng ký tự (https, không có dấu `/` ở cuối).
4. Lỗi "Chỉ kết nối được tài khoản Google của công ty": bạn đã chọn tài khoản Gmail cá nhân.

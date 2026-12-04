# VGT Internal Link Manager

Plugin WordPress quản lý toàn bộ internal link của vietgotravels.com: quét, kiểm tra trạng thái (200 / 3xx / 4xx / 5xx), thay link, gỡ link, sửa link dị dạng. Mọi thay đổi đều được ghi nhật ký và **hoàn tác được**.

## Cài đặt

1. Tải file `vgt-link-manager.zip` (trong repo này).
2. WP Admin → **Plugins → Add New → Upload Plugin** → chọn file zip → **Install** → **Activate**.
3. Vào menu **Internal Links** → bấm **Quét toàn bộ site**.

> Nên **backup database** trước lần sửa hàng loạt đầu tiên (dù plugin có hoàn tác).

## Plugin quét những đâu

| Nguồn | Lưu ở đâu trong DB |
|---|---|
| Bài viết (Gutenberg) | `post_content` |
| Trang, tour, cruise, transfer… dựng bằng **Bricks** | postmeta `_bricks_page_content_2` |
| Header / footer Bricks | postmeta `_bricks_page_header_2`, `_bricks_page_footer_2` của Bricks template |
| Trường **Meta Box** (itinerary_overview, chính sách…) | postmeta (kể cả group / clone dạng serialized) |
| Mô tả danh mục: tour-category, cruise-category… | `term_taxonomy.description` + termmeta |
| **Menu**: link tuỳ chỉnh và mục trỏ tới bài/danh mục | `nav_menu_item` |
| Rule của **Autolinks Manager** | bảng `daextam_autolink` |
| Ảnh nội bộ `<img src>` (cả ảnh qua Jetpack CDN `i0.wp.com`) | trong các nguồn trên |

## Cách xác định trạng thái

1. **File tĩnh** (`/wp-content/uploads/...`): kiểm tra file có tồn tại trên server không.
2. **Redirect của Rank Math / Redirection**: đọc thẳng bảng redirect, biết link nào đang là 301/302/410.
3. **Request HTTP thật** (không tự follow redirect, đi từng bước để ra toàn bộ chuỗi chuyển hướng).
4. Nếu HTTP **bị tường lửa / anti-bot chặn** (site hiện có lớp chống bot `recaptcha.cloud`) hoặc lỗi kết nối, plugin tự **dò nội bộ** bằng dữ liệu WordPress: bài/term còn tồn tại không, slug cũ, URL chuẩn có dấu `/` cuối… Cột trạng thái ghi rõ kết quả lấy từ nguồn nào.

Muốn mã trạng thái HTTP chính xác tuyệt đối, có hai cách: whitelist IP của server trong tường lửa, hoặc nhập IP server (thử `127.0.0.1`) vào **Cài đặt → IP kết nối nội bộ**.

## Xử lý

| Loại | Thao tác |
|---|---|
| **3xx** | **Thay bằng URL đích**: plugin đã dò sẵn URL cuối cùng; nếu đích cũng lỗi thì có cảnh báo. Làm được từng link, từng vị trí, hoặc hàng loạt. |
| **4xx** | **Thay URL…** (popup có ô tìm bài / tour / danh mục) hoặc **Gỡ link, giữ chữ**. |
| **Ảnh 4xx** | **Chọn ảnh khác** từ thư viện Media, hoặc **Gỡ ảnh** (xoá cả block ảnh Gutenberg / ảnh Bricks). |
| **Dị dạng** | **Sửa link** một chạm: `ttps://…`, `https//…`, link bọc `google.com/url?q=…` (copy từ Google Docs), `http://`, sai www / không www. |
| Mọi link | **Kiểm tra lại**, **Bỏ qua** (ẩn khỏi danh sách và email). |

- Bấm **"N vị trí ▾"** để xem link nằm ở bài nào, trường nào, anchor text gì. Từ đó có thể sửa riêng từng nguồn, mở trang sửa bài hoặc mở Bricks.
- **Nhật ký thay đổi** lưu nguyên dữ liệu cũ của từng nguồn. Nút **Hoàn tác** chỉ chạy khi dữ liệu chưa bị sửa thêm sau đó, nên hãy hoàn tác từ mới nhất trở về.
- **Xuất CSV** để gửi team SEO.

### Lưu ý
- Link do **Autolinks Manager** tự chèn: không gỡ được bằng nút "Gỡ link" mà phải tắt rule trong Autolinks Manager. Còn **Thay URL** thì sửa thẳng URL trong rule.
- Bricks link kiểu **internal (chọn bài theo ID)** và **dynamic data** (`{post_url}`) luôn trỏ đúng bài nên không được liệt kê.
- Gỡ link trong **nút Gutenberg** (wp:button) chỉ để lại chữ. Khi mở bài, editor có thể báo block lỗi; bấm "Attempt recovery" là xong.
- Plugin ghi thẳng vào database. Nếu dùng plugin cache trang (WP Rocket, LiteSpeed…), hãy xoá cache sau khi sửa hàng loạt.

## Quét tự động
- Mặc định quét toàn bộ site **mỗi tuần** (02:00) qua WP-Cron. Nếu có link **4xx/5xx mới** thì gửi email cho admin (đổi email nhận trong Cài đặt).
- WP-Cron chỉ chạy khi site có lượt truy cập. Nên tạo cron thật trên hosting gọi `wp-cron.php`.

## Cấu trúc code

```
vgt-link-manager/
├── vgt-link-manager.php          bootstrap
├── includes/
│   ├── class-vlm-url.php         nhận diện / chuẩn hoá internal link, phát hiện link dị dạng
│   ├── class-vlm-extractor.php   tách link từ HTML, chuỗi URL, mảng serialized (Bricks, Meta Box)
│   ├── class-vlm-sources.php     liệt kê / đọc / ghi từng nguồn dữ liệu
│   ├── class-vlm-checker.php     kiểm tra trạng thái (file, Rank Math, HTTP, dò nội bộ)
│   ├── class-vlm-scanner.php     job quét chia nhỏ theo lượt (AJAX + cron)
│   ├── class-vlm-fixer.php       thay / gỡ / sửa, ghi log, hoàn tác
│   ├── class-vlm-cron.php        quét hàng tuần + email
│   ├── class-vlm-admin.php       giao diện admin + AJAX
│   └── class-vlm-list-table.php  bảng danh sách link
└── assets/                       admin.js, admin.css
```

Yêu cầu: WordPress 6.0+, PHP 7.4+. Đã test trên WordPress 7.1.5 / PHP 8.3.

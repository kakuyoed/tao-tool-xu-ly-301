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
- Mỗi vị trí có **"Dưới mục"** (tiêu đề gần nhất phía trên link), **câu chữ quanh link** và nút **"Xem đúng chỗ trên trang ↗"**: mở bài, tự cuộn tới và tô vàng anchor text (Chrome, Edge, Safari). Trong editor thì bấm Ctrl+F, tìm theo vài chữ trong đoạn câu đó.
- **Xuất CSV** để gửi team SEO.

## Hoàn tác (back lại sau khi sửa)

Mỗi lần sửa, plugin lưu nguyên dữ liệu cũ của từng nguồn (nội dung bài, dữ liệu Bricks, Meta Box, menu, mô tả danh mục, rule Autolinks), nên khôi phục được chính xác.

- **Hoàn tác ngay:** sửa xong, thông báo phía trên có nút **Hoàn tác**; bấm là trở lại như cũ. Thao tác hàng loạt cũng có nút **Hoàn tác lượt này**.
- **Nhật ký thay đổi** (menu Internal Links → Nhật ký thay đổi): mỗi **lượt** là một lần bấm sửa hoặc một lần thao tác hàng loạt.
  - **Hoàn tác lượt này**: khôi phục mọi nguồn trong lượt bằng một lần bấm.
  - Bấm **"N nguồn · M chỗ ▾"** để mở lượt ra và **Hoàn tác nguồn này** cho từng bài riêng lẻ.
- **An toàn:** nếu một nguồn đã bị sửa tiếp sau lượt đó (sửa tay trong editor hoặc một lượt sửa sau), plugin **không** hoàn tác, để khỏi ghi đè mất phần sửa sau, và báo rõ nguồn nào bị vướng. Khi hoàn tác cả lượt, nếu có một nguồn bị vướng thì cả lượt giữ nguyên, không khôi phục nửa vời. Cách xử lý: hoàn tác từ lượt mới nhất trở về.
### Lưu ý
- **Bài dựng bằng Bricks** (có nút "Edit with Bricks"): Bricks hiển thị dữ liệu của nó và **giấu nội dung WordPress cũ** (`post_content`). Link nằm trong phần bị giấu thì khách không thấy, nên mặc định plugin **bỏ qua**. Muốn dọn cả phần đó thì bật **Cài đặt → Quét cả nội dung WordPress cũ của bài đã dựng bằng Bricks**; các vị trí này có nhãn "Không hiển thị ngoài trang (bài dùng Bricks)".
- Element **Code** của Bricks (có chữ ký bảo mật) và các ô custom CSS/JS **không bị đọc hay sửa**, vì sửa vào sẽ làm Bricks ngừng hiển thị element đó. Link nằm trong element Code thì phải sửa tay.
- Plugin ghi thẳng vào database nên không chạy các hook "lưu bài". Ngày "cập nhật" của bài vẫn được đổi, nhưng số liệu internal link trong Rank Math chỉ cập nhật ở lần lưu bài tiếp theo.
- Link do **Autolinks Manager** tự chèn: không gỡ được bằng nút "Gỡ link" mà phải tắt rule trong Autolinks Manager. Còn **Thay URL** thì sửa thẳng URL trong rule.
- Bricks link kiểu **internal (chọn bài theo ID)** và **dynamic data** (`{post_url}`) luôn trỏ đúng bài nên không được liệt kê.
- Gỡ link trong **nút Gutenberg** (wp:button) chỉ để lại chữ. Khi mở bài, editor có thể báo block lỗi; bấm "Attempt recovery" là xong.
- **Cache trang:** sửa hoặc hoàn tác xong, plugin tự xoá cache (Jetpack Boost, LiteSpeed, WP Rocket, W3 Total Cache, WP Super Cache, SiteGround, WP Fastest Cache, Hummingbird). Sửa trong bài thì xoá cache bài đó; sửa menu, header/footer Bricks, mô tả danh mục hoặc rule Autolinks thì xoá cache toàn site. Cache của **CDN / hosting** (Cloudflare, cache máy chủ) thì phải xoá tay. Tắt/bật trong Cài đặt → Cache trang.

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

---

# VGT Itinerary Fix (plugin phụ, file `vgt-itinerary-fix.zip`)

Sửa lỗi 83/98 trang tour không hiện **lịch trình chi tiết** (Day 1, Day 2…). Dữ liệu lịch trình vẫn có trong trang, nhưng đoạn code chèn lịch trình của site chỉ chèn vào mục có tiêu đề chứa "Itinerary". Template tour hiện chỉ có mục "Route", nên code không tìm thấy chỗ để chèn. Plugin này tạo sẵn mục Itinerary ngay sau mục Route. Code chèn lịch trình sẽ tự điền tiêu đề và các ngày vào mục đó, thanh mục cũng có thêm tab "Itinerary".

- Không ghi gì vào database; tắt plugin là trở lại như cũ.
- Tour nào đã có mục lịch trình thì plugin không làm gì.
- Đã thử trên cả 98 tour của site: tour nào cũng hiện lịch trình.
- Có cache trang (Jetpack Boost…) thì xoá cache sau khi kích hoạt.

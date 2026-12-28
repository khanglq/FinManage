# SQL hỗ trợ nâng cấp OSS v0.1.4-alpha.1

Thư mục này chứa script tham khảo cho đợt nâng cấp từ database OSS cũ đã được khảo sát. Với đường nâng cấp được hỗ trợ, dùng `php tools/upgrade.php --check` rồi `php tools/upgrade.php` theo [DEPLOY.md](../DEPLOY.md); không cần tự chạy các file SQL này trong luồng thông thường. Script không thay thế migration của Laravel và không phải bộ chuyển đổi tự động cho mọi cơ sở dữ liệu.

## Các file

- `preflight-v0.1.4-alpha.1.sql`: các câu **SELECT chỉ đọc** để khảo sát trước migration. Đối chiếu kết quả với schema, dữ liệu và lịch sử migration của chính database đích. Script không tự kết luận đạt hay sửa dữ liệu. Một số câu chỉ phù hợp schema cũ đã khảo sát và có thể lỗi trên schema khác.
- `post-migration-timezone-example-v0.1.4-alpha.1.sql`: **mẫu UPDATE sau migration**, chỉ dựa trên tình huống đã khảo sát: scope ID 1, 2, 3 thuộc một tổ chức và hai cá nhân. Đã bỏ các giá trị riêng; mặc định tham số NULL và cờ ghi 0. Bản mẫu phân phối chưa được chạy thử lại sau khi bỏ tham số. Không dùng nguyên mẫu như kịch bản phổ quát hoặc chạy lại trên database đã xử lý.
- `backups/`: nơi lưu bản sao database cục bộ; Git bỏ qua toàn bộ thư mục này. Backup có thể chứa dữ liệu riêng tư, không đưa vào repo, email hay gói source công khai. `.gitignore` không bảo vệ khỏi lệnh `git add -f`, công cụ nén thư mục thủ công hoặc chia sẻ file trực tiếp; kiểm tra nội dung gói trước khi phân phối.

## Tham khảo khi cần đối chiếu thủ công

1. Xác định database, môi trường và quyền; ngừng hoặc chặn thao tác ghi khi sao lưu và nâng cấp. Sao lưu ra SQL riêng, kiểm tra khả năng khôi phục trên database thử và đối chiếu dữ liệu.
2. Chạy `php tools/upgrade.php --check` và xem kết quả; SQL preflight là tài liệu bổ sung nếu cần khảo sát thủ công. Mốc 38 migration cũ/17 mới chỉ là kết quả của một database, không áp đặt cho cơ sở khác.
3. Làm theo quy trình trong `DEPLOY.md` trên bản sao phù hợp trước khi quyết định áp dụng ở đích thật. Laravel bỏ qua migration đã ghi nhận. Với database đã khảo sát không có UPDATE SQL bắt buộc trước migration; không chạy `migrate:fresh` trên database có dữ liệu.
4. Mẫu SQL múi giờ chỉ dành cho nghiên cứu hoặc phương án xử lý riêng đã được duyệt, không chạy tự động. Mẫu cố định ba scope từng khảo sát, mặc định không ghi và không tự COMMIT. Không dùng nguyên mẫu để xử lý database khác.

Bản backup trong `backups/` không được dự án cam kết có sẵn trên Git. Người dùng khác phải tự tạo và kiểm tra bản sao database của mình.

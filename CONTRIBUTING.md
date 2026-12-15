# Đóng góp cho FinManage

Cảm ơn bạn đã quan tâm đến FinManage. Các báo cáo lỗi, cải tiến tài liệu và pull request đều được hoan nghênh.

## Chuẩn bị môi trường

FinManage sử dụng PHP 8.3+, Composer, Node.js, MySQL, Laravel và Vue. Cài ứng dụng theo [hướng dẫn deploy](DEPLOY.md); khi phát triển từ mã nguồn, cài cả thư viện Composer dùng cho phát triển và build frontend:

```bash
composer install
npm install
npm run build
```

Dùng database riêng cho phát triển và kiểm thử. `phpunit.xml` cấu hình SQLite trong bộ nhớ; trước khi chạy test, kiểm tra các biến môi trường không trỏ tới database đang sử dụng.

## Gửi thay đổi

1. Tạo issue mô tả vấn đề hoặc đề xuất, kèm các bước tái hiện nếu có.
2. Tạo nhánh cho thay đổi, giữ phạm vi tập trung và cập nhật tài liệu khi cần.
3. Chạy các test liên quan, chẳng hạn `php artisan test --filter=SeedModesTest` khi sửa seeder, và build frontend khi thay đổi giao diện.
4. Tạo pull request, nêu vấn đề, cách giải quyết, kết quả kiểm thử và các giới hạn còn lại.

Không đưa mật khẩu, dữ liệu thật, file `.env`, log hay bản sao database vào issue hoặc pull request. Với lỗ hổng bảo mật, làm theo [SECURITY.md](SECURITY.md) thay vì đăng issue công khai.

Khi đóng góp, bạn đồng ý đóng góp của mình được phân phối theo [AGPL-3.0-only](LICENSE) của dự án và bảo đảm bạn có quyền gửi nội dung đó.

# Deploy FinManage trên hosting

Hướng dẫn cài mới trên hosting có PHP 8.3+, MySQL, Composer và SSH hoặc Terminal.

**Cấu hình Document Root của domain trỏ đến thư mục `public`**, không trỏ đến thư mục gốc Laravel. Ví dụ, nếu mã nguồn nằm tại `/home/user/finmanage`, Document Root phải là `/home/user/finmanage/public`. Chỉnh đường dẫn này trong phần cấu hình website hoặc domain của hosting.

## 1. Upload mã nguồn

Upload mã nguồn lên hosting, gồm cả `public/build` đã có sẵn. Bỏ qua `.git`, `.env`, `node_modules`, log và cache.

Nếu tải mã nguồn chưa có `public/build`, chạy `npm install` và `npm run build` trên máy có Node.js, sau đó upload cả thư mục `public/build`. Gói deploy có sẵn thư mục này không cần build lại.

Trong thư mục ứng dụng, cài thư viện và tạo file cấu hình:

```bash
composer install --no-dev --optimize-autoloader
cp .env.example .env
```

Có thể upload thư mục `vendor` đã cài tương ứng nếu hosting không có Composer. File frontend đã build sẵn, nên hosting không cần Node.js.

## 2. Cấu hình và khởi tạo

Tạo database MySQL trên hosting, rồi sửa `.env`:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://ten-mien-cua-ban

DB_CONNECTION=mysql
DB_HOST=localhost
DB_DATABASE=ten_database
DB_USERNAME=ten_user
DB_PASSWORD=mat_khau
```

Cấu hình SMTP trong `.env` để người dùng nhận email xác minh, khôi phục mật khẩu và lời mời.

Chạy các lệnh sau trong thư mục ứng dụng:

```bash
php artisan key:generate
php artisan migrate --force
php artisan storage:link
```

Cấp quyền ghi cho `storage`, `bootstrap/cache` và `public/upload` qua trình quản lý hosting. Chỉ chạy `key:generate` khi cài mới; giữ nguyên `.env` và `APP_KEY` khi cập nhật ứng dụng đang dùng.

## 3. Chọn dữ liệu khởi tạo

Chọn **một** trong hai phương án sau cho database mới.

**Dữ liệu hệ thống** tạo vai trò, quyền và thiết lập ứng dụng, không tạo tài khoản hay giao dịch mẫu:

```bash
php artisan db:seed --force
```

**Dữ liệu demo** bao gồm dữ liệu hệ thống, tài khoản demo, hạng mục, giao dịch, ngân sách và mục tiêu mẫu:

```bash
php artisan db:seed --class=DemoSeeder --force
```

Phương án demo dành cho môi trường thử nghiệm. Hai tài khoản có dữ liệu riêng trong vùng cá nhân và cùng tham gia `Default Organization`. Admin demo là chủ organization, user demo có quyền tài chính cơ bản. Hai email `.test` được khởi tạo ở trạng thái đã xác minh để thử các lời mời. Tài khoản và mật khẩu demo được khai báo trong `database/seeders/UserSeeder.php`. Chạy lại seeder có thể cập nhật thiết lập, quyền và dữ liệu demo đã có.

## 4. Tạo quản trị viên

Nếu chọn dữ liệu hệ thống, mở `https://ten-mien-cua-ban/register`, đăng ký và xác minh email. Sau đó gán quyền admin cho email vừa đăng ký bằng Terminal:

```bash
php artisan tinker --execute="\$user = App\\Models\\User::where('email', 'admin@example.com')->firstOrFail(); \$user->assignRole('admin');"
```

Thay `admin@example.com` bằng email thực tế, sau đó đăng nhập lại và mở `/admin`.

Nếu chọn dữ liệu demo, có thể đăng nhập bằng tài khoản admin demo trong `UserSeeder.php`.

## 5. Cron và kiểm tra

Thêm Cron Job chạy mỗi phút, thay đường dẫn PHP và ứng dụng theo hosting:

```cron
* * * * * cd /duong-dan/finmanage && php artisan schedule:run >> /dev/null 2>&1
```

Kiểm tra đăng nhập, tạo giao dịch, biểu đồ và gửi email. Khi gặp lỗi, xem `storage/logs/laravel.log`.

Nếu hosting không có SSH hoặc Terminal, cần thực hiện các lệnh Composer và Artisan bằng công cụ tương ứng do nhà cung cấp hỗ trợ.

# Deploy FinManage trên hosting

Hướng dẫn cài mới v0.1.4-alpha.1 hoặc nâng cấp từ v0.1.0-alpha.1 trên hosting có PHP 8.3+, Composer và SSH hoặc Terminal.

- **Cài mới v0.1.4-alpha.1:** dùng database trống và làm theo các mục 1–5 bên dưới, bao gồm migration Laravel thông thường. Không chạy `tools/upgrade.php` hay SQL chuyển đổi.
- **Nâng cấp từ v0.1.0-alpha.1 lên v0.1.4-alpha.1:** giữ database đang có dữ liệu và làm theo mục nâng cấp ở cuối tài liệu, dùng `tools/upgrade.php` để kiểm tra và điều phối quá trình nâng cấp.

Bản 0.1.4-alpha.1 đang trong giai đoạn thử nghiệm. Việc nâng cấp từ cơ sở dữ liệu đã sử dụng cần được kiểm chứng riêng; sao lưu và thử khôi phục trước khi thay đổi môi trường hiện có.

**Cấu hình Document Root của domain trỏ đến thư mục `public`**, không trỏ đến thư mục gốc Laravel. Ví dụ, nếu mã nguồn nằm tại `/home/user/finmanage`, Document Root phải là `/home/user/finmanage/public`. Chỉnh đường dẫn này trong phần cấu hình website hoặc domain của hosting.

## 1. Upload mã nguồn

Upload mã nguồn lên hosting, gồm cả `public/build` đã có sẵn. Bỏ qua `.git`, `.env`, `node_modules`, log và cache.

Nếu tải mã nguồn chưa có `public/build`, chạy `npm install` và `npm run build` trên máy có Node.js, sau đó upload cả thư mục `public/build`. Gói deploy có sẵn thư mục này không cần build lại.

Khi chuẩn bị một đợt cập nhật OSS, người duy trì có thể chạy `npm run build:oss` tại môi trường build. Lệnh tạo bộ frontend trong thư mục lượt riêng dưới `.local-work/runs/vite/oss-frontend`, kiểm manifest và ghi thông tin build. Đối chiếu bộ này với mã ứng viên rồi đưa manifest và asset vào `public/build` của nhánh OSS. Các asset cũ được giữ cho tới khi có quyết định xử lý riêng.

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

### Các chức năng mặc định tắt

Các tùy chọn sau mặc định là `false` nếu không được đặt trong `.env`. Chỉ bật sau khi đã kiểm tra quy trình và dữ liệu của môi trường:

- `FINMANAGE_TIMEZONE_CHANGE_ENABLED`: cho phép đổi múi giờ vùng làm việc.
- `FINMANAGE_CURRENCY_CHANGE_ENABLED`: cho phép luồng chuyển đổi tiền tệ đối với vùng đã có dữ liệu.
- `FINMANAGE_TEAM_LIFECYCLE_ENABLED`: cho phép lưu trữ và khôi phục nhóm.

`FINMANAGE_FRESH_PERIOD_SCHEMA_V2` cũng mặc định là `false`; đây là tùy chọn schema kỳ dành cho cài mới, không phải nút bật chung các chức năng trên. Việc thay đổi cấu hình cần tuân theo quy trình triển khai và quản lý cache cấu hình của môi trường.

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

## Nâng cấp từ v0.1.0-alpha.1 lên v0.1.4-alpha.1

Phần này dành cho hệ thống **v0.1.0-alpha.1 đã có dữ liệu** cần nâng cấp lên **v0.1.4-alpha.1** bằng `tools/upgrade.php`. Khi cập nhật, giữ nguyên `.env`, `APP_KEY`, dữ liệu và file upload; không chạy lại `key:generate`, seeder hay `migrate:fresh`. Chuẩn bị mã v0.1.4-alpha.1 và dependency PHP trước khi nâng cấp database. Nếu cài mới v0.1.4-alpha.1 trên database trống, dùng các mục 1–5 ở trên và không chạy công cụ nâng cấp hay SQL chuyển đổi.

1. Sao lưu database ra file SQL và **thử khôi phục** theo quy trình của mình. Giữ bản sao lưu ở nơi an toàn; `sql/backups/` chỉ là một vị trí tùy chọn được Git bỏ qua và có thể vẫn bị đưa vào ZIP nếu nén thủ công.
2. Ngừng website hoặc chặn thao tác ghi, đồng thời dừng worker và scheduler trong toàn bộ thời gian nâng cấp. Công cụ có khóa phối hợp giữa các lượt chạy của chính nó nhưng không tự chặn ứng dụng hay các công cụ khác ghi database.
3. Trong thư mục ứng dụng, chạy `php tools/upgrade.php --check`. Kiểm tra đúng máy chủ, tên database, danh sách migration và mọi thông báo. Lệnh này chỉ đọc; không kết luận trước những đối soát chỉ thực hiện được sau migration.
4. Chạy `php tools/upgrade.php` trong terminal tương tác. Nhập đường dẫn backup, xác nhận đã kiểm tra khôi phục, các writer đã dừng và gõ đúng tên database được hiển thị; nhấn Enter sau mỗi câu trả lời. Đường dẫn có khoảng trắng có thể nhập kèm hoặc không kèm cặp dấu nháy bao ngoài. Với câu hỏi `[y/N]`, nhập `y` để đồng ý; Enter trống sẽ dừng. Công cụ không có `--yes` để bỏ qua xác nhận. Nó chạy các migration Laravel còn thiếu, kiểm tra lại schema, sau đó trình bày các vùng cần đối soát.
5. Với mỗi vùng lịch sử còn thiếu múi giờ, nhập múi giờ IANA và nguồn xác nhận của chủ dữ liệu; với tiền tệ, kiểm tra mã được đề xuất dựa trên dữ liệu và xác nhận danh sách trước khi ghi. Chỉ định ID người dùng đang hoạt động, có quyền `settings.application.update` ở phạm vi hệ thống. Nếu mục tiêu không liên kết tài khoản cần bằng chứng tiền tệ, công cụ yêu cầu file JSON bằng chứng; nội dung và SHA-256 file nguồn phải khớp quy tắc của ứng dụng. Không suy ra VND hay múi giờ Việt Nam cho database khác.
6. Chỉ khởi động lại writer sau khi công cụ báo hoàn tất và người vận hành đã kiểm tra các chức năng, số dư và báo cáo phù hợp. Nếu công cụ dừng, giữ nguyên trạng thái và xem ledger/schema cùng thông báo. MariaDB có thể đã tự commit từng thay đổi DDL; công cụ không tự rollback hay phục hồi đè backup. Nếu ngắt sau khi xử lý một số vùng, chạy kiểm tra lại và đối chiếu audit trước khi tiếp tục.

Công cụ yêu cầu máy chủ MariaDB 11.4.x **và** kết nối Laravel cấu hình `DB_CONNECTION=mysql`; công cụ hiện từ chối driver `mariadb` của Laravel. Đây là giới hạn của đường nâng cấp bằng công cụ. Luồng đầy đủ đã được thử với MariaDB **11.4.14** trên một bản sao database OSS v0.1.0-alpha.1. Phiên bản nguồn khác, MySQL, SQLite, phiên bản engine khác và schema tùy biến chưa được xác nhận. Database rỗng phải theo hướng dẫn cài mới; công cụ không tạo dữ liệu khởi tạo. Các trường hợp tiền tệ hỗn hợp/thiếu bằng chứng, quyền không đủ, scope lưu trữ hoặc đang thay đổi, timezone đã có nhưng thiếu nguồn xác nhận, dữ liệu thay đổi sau preview, hay schema không nhận diện được sẽ cần đối chiếu riêng; không tự sửa để ép chạy.

Hai index cũ và ràng buộc `budgets.sub_category_id` NOT NULL, nếu có, được hiển thị để người vận hành biết và giữ nguyên; không mặc định coi chúng là lỗi hoặc tự xóa. Các file trong [sql/README.md](sql/README.md) là tài liệu tham khảo, không thay thế migration và không cần chạy riêng trong đường nâng cấp thông thường.

Nếu công cụ phát hiện cache cấu hình hoặc biến `APP_CONFIG_CACHE` được đặt từ môi trường, công cụ dừng để người vận hành kiểm tra cấu hình kết nối. Công cụ không tự xóa cache. Đường dẫn backup, dữ liệu tài chính, bằng chứng và thông tin đăng nhập không nên đưa vào log công khai.

Khi một mục tiêu không có tài khoản cùng vùng và công cụ yêu cầu bằng chứng tiền tệ, file JSON là một mảng; mỗi phần tử tương ứng một mục tiêu, chứa `goal_id`, `name`, `currency`, `opening_amount`, `target_amount`, `deposit_amount`, `source` và `source_sha256`. Ba giá trị tiền phải khớp dữ liệu mục tiêu; `source` là đường dẫn file chứng cứ đọc được, còn `source_sha256` là SHA-256 gồm 64 ký tự hex thường của chính file đó. Ví dụ cấu trúc dưới đây dùng giá trị minh họa, phải thay bằng thông tin đã được đối chiếu:

```json
[
  {
    "goal_id": 1,
    "name": "Example goal",
    "currency": "VND",
    "opening_amount": "0",
    "target_amount": "100000",
    "deposit_amount": "0",
    "source": "/private/evidence/goal-1.pdf",
    "source_sha256": "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"
  }
]
```

Trên Linux có thể tính hash bằng `sha256sum /duong-dan/chung-cu`; trong PowerShell dùng `(Get-FileHash -Algorithm SHA256 -LiteralPath 'duong-dan-chung-cu').Hash.ToLowerInvariant()`. File bằng chứng và JSON có thể chứa dữ liệu riêng tư; giữ chúng ngoài repo và gói phát hành.

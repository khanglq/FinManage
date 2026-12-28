# FinManage

FinManage là ứng dụng web tự triển khai để quản lý tài chính cá nhân và tài chính chung. Một người dùng có thể theo dõi sổ riêng, tham gia quỹ nhóm, làm việc trong các dự án và quản lý tài chính tổ chức ngay trong cùng hệ thống.

Ứng dụng được thiết kế cho cá nhân, hội nhóm, doanh nghiệp nhỏ và startup có nhu cầu ghi nhận thu chi, lập kế hoạch và phối hợp với nhiều thành viên. Bản **Alpha** dành cho cộng đồng trải nghiệm và phản hồi.

Phiên bản: **0.1.4-alpha.1** · Xem [lịch sử thay đổi](CHANGELOG.md).

Hướng dẫn cài mới và nâng cấp database đang sử dụng: [DEPLOY.md](DEPLOY.md). Các file SQL tham khảo: [sql/README.md](sql/README.md).

## Các vùng làm việc

FinManage tổ chức dữ liệu theo từng **vùng làm việc** (workspace). Người dùng chọn vùng mình muốn làm việc; danh sách, chức năng và quyền hiển thị theo vùng đang chọn.

```text
Người dùng
├── Cá nhân: sổ tài chính riêng
├── Tổ chức: tài chính và hoạt động chung
│   ├── Dự án A: sổ và thành viên riêng
│   └── Dự án B: sổ và thành viên riêng
└── Nhóm: quỹ chung, đóng góp và quyết toán
```

Một người có thể tham gia nhiều tổ chức, dự án và nhóm với các vai trò khác nhau. **Dự án thuộc một tổ chức; nhóm là vùng làm việc độc lập.** Số liệu cá nhân và nhóm không tự động được cộng vào báo cáo tổ chức. Tài khoản, hạng mục và giao dịch thuộc vùng ghi nhận; việc tham gia một vùng không tự tạo giao dịch trong sổ cá nhân.

### Cá nhân

Vùng dành cho mỗi người theo dõi tài chính của chính mình:

- Tạo tài khoản tài chính, quản lý số dư đầu kỳ và theo dõi biến động theo tài khoản.
- Tổ chức các khoản thu, chi bằng hạng mục và hạng mục con nhiều cấp.
- Ghi nhận, tìm kiếm và lọc giao dịch; theo dõi các khoản thu hoặc chi sắp tới và ghi nhận khi đến hạn; đính kèm chứng từ.
- Đặt ngân sách theo kỳ và hạng mục; theo dõi mức đã dùng. Tạo mục tiêu tiết kiệm và ghi nhận tiến độ.
- Xem tổng quan và báo cáo tài chính cá nhân theo dữ liệu trong vùng của mình.
- Theo dõi nghĩa vụ với nhóm, gửi thanh toán hoặc đóng góp quỹ từ tài khoản cá nhân.

### Tổ chức

Vùng dành cho người điều hành và thành viên làm việc với tài chính chung của tổ chức:

- Quản lý tài khoản, hạng mục, giao dịch, ngân sách và mục tiêu của chính tổ chức; theo dõi lịch, báo cáo và biểu đồ thu chi.
- Tạo, theo dõi các dự án trực thuộc; quản lý thành viên, lời mời và vai trò theo quyền được cấp.
- Ánh xạ hạng mục của dự án vào hệ thống hạng mục của tổ chức để lập báo cáo tổng hợp.
- Xem số liệu trực tiếp của tổ chức và số liệu dự án trong báo cáo hợp nhất; các khoản chưa có ánh xạ được thể hiện riêng để xử lý.
- Nhập giao dịch từ CSV qua bước xem trước và xuất dữ liệu, báo cáo theo chức năng và quyền được cấp.

### Dự án

Mỗi dự án có không gian tài chính và phân quyền riêng, gắn với tổ chức quản lý:

- Theo dõi tài khoản, hạng mục, thu chi, ngân sách và mục tiêu của dự án.
- Quản lý thành viên, lời mời và vai trò; người được mời vào dự án làm việc theo quyền tại dự án đó.
- Xem báo cáo, trạng thái ánh xạ hạng mục; nhập và xuất giao dịch CSV.
- Giữ hạng mục và giao dịch gốc của dự án khi số liệu được đưa lên báo cáo tổng hợp của tổ chức.

### Nhóm

Vùng dành cho quỹ chung của hội nhóm hoặc một nhóm người cùng chia sẻ chi phí:

- Quản lý tài khoản quỹ, hạng mục, giao dịch thu chi và báo cáo của nhóm.
- Mời thành viên, quản lý vai trò và phạm vi hạng mục được phép truy cập.
- Ghi chi phí chung và phân chia cho các thành viên được chọn; xem trước và chốt kỳ quyết toán để theo dõi nghĩa vụ từng người.
- Theo dõi khoản đóng góp và thanh toán chờ xác nhận; người có quyền có thể xác nhận hoặc từ chối sau khi đối chiếu.
- Ghi nhận khoản tiền thủ quỹ đã nhận bên ngoài hệ thống.

### Quản trị hệ thống

Khu vực quản trị hỗ trợ theo dõi người dùng, các vùng làm việc, lời mời, nhật ký và thông tin chất lượng dữ liệu. Quản trị hệ thống và quyền làm việc trong từng tổ chức, dự án hoặc nhóm là các phạm vi khác nhau.

## Các vùng liên thông như thế nào?

### Từ dự án đến báo cáo tổ chức

1. Thành viên ghi một khoản chi bằng **tài khoản và hạng mục của dự án**.
2. Tổ chức ánh xạ hạng mục dự án sang hạng mục dùng cho báo cáo chung; có thể xử lý ngoại lệ theo từng giao dịch.
3. Báo cáo hợp nhất trình bày số liệu tổ chức cùng các dự án trực thuộc theo kỳ và tiền tệ. Khoản chưa được ánh xạ được đưa vào nhóm chưa phân loại.
4. Giao dịch vẫn thuộc dự án và giữ hạng mục gốc. Quyền xem báo cáo tổng hợp không tự cấp quyền mở chi tiết hoặc chứng từ của dự án.

### Từ quỹ nhóm đến tài chính cá nhân

1. Thủ quỹ ghi một khoản chi của nhóm, chọn các thành viên cùng chia và chốt kỳ quyết toán.
2. Mỗi người xem phần nghĩa vụ của mình từ vùng cá nhân và có thể gửi thanh toán từ tài khoản cá nhân.
3. Hệ thống liên kết khoản chi cá nhân với khoản thu đang chờ ở nhóm để đối chiếu. Người có quyền tại nhóm xác nhận hoặc từ chối sau khi kiểm tra.
4. Thành viên cũng có thể đóng góp tự nguyện; khoản đóng góp này được theo dõi riêng với khoản thanh toán nghĩa vụ. Nếu thủ quỹ ghi nhận tiền đã nhận trực tiếp tại quỹ, thao tác đó không tự tạo giao dịch cá nhân.

Các nghiệp vụ trên ghi nhận và đối chiếu giao dịch trong FinManage; chúng không tự thực hiện chuyển tiền qua ngân hàng. Mỗi giao dịch thuộc một vùng, còn các bản ghi liên quan giữa các vùng được liên kết để theo dõi.

## Đặc điểm hệ thống

- **Quyền theo ngữ cảnh:** thành viên, vai trò và quyền thao tác được kiểm tra theo vùng; phạm vi truy cập hạng mục giúp giới hạn dữ liệu tài chính được xem và sử dụng.
- **Phân biệt tiền tệ và trạng thái:** tài khoản và giao dịch gắn với tiền tệ; báo cáo và ngân sách thể hiện số liệu theo phạm vi, kỳ và tiền tệ phù hợp. Khoản dự kiến được theo dõi riêng với giao dịch đã ghi nhận.
- **Lập kế hoạch cùng sổ thu chi:** ngân sách giúp so hạn mức với chi tiêu theo hạng mục; mục tiêu theo dõi tiến độ tiết kiệm mà không mặc nhiên tạo thêm giao dịch thu chi.
- **Chứng từ và lịch sử:** giao dịch có thể kèm chứng từ; các thao tác xem dữ liệu và chứng từ phụ thuộc quyền tại vùng sở hữu.
- **Tự triển khai:** ứng dụng chạy trên hạ tầng do người dùng quản lý, với dữ liệu lưu tại hệ thống của người triển khai.

Chức năng và dữ liệu hiển thị phụ thuộc loại vùng, cấu hình và quyền của từng thành viên. Dữ liệu demo hiện tập trung vào cá nhân và tổ chức mặc định; có thể tự tạo thêm dự án và nhóm để trải nghiệm các luồng tương ứng.

## Công nghệ

- PHP 8.3+, Laravel 13, MySQL.
- Vue 3, Inertia, Vite, Bootstrap và Apache ECharts.
- Phân quyền theo vai trò, không gian tài chính và hạng mục; giao diện hỗ trợ tiếng Việt và tiếng Anh.

## Cài đặt

Xem [hướng dẫn deploy trên hosting](DEPLOY.md) để cấu hình database, SMTP và Document Root trỏ vào thư mục `public`. Hướng dẫn có hai lựa chọn: khởi tạo dữ liệu hệ thống hoặc dữ liệu demo.

Mã nguồn OSS được phát hành kèm frontend trong `public/build`, nên hosting không cần Node.js để chạy giao diện. Người phát triển cần Node.js khi thay đổi và build lại frontend.

## Nâng cấp

Để nâng cấp từ **v0.1.0-alpha.1** lên **v0.1.4-alpha.1** và giữ database đã có dữ liệu, xem [hướng dẫn nâng cấp trong DEPLOY.md](DEPLOY.md).

Nếu cài mới **v0.1.4-alpha.1** trên database trống, làm theo hướng dẫn cài mới trong DEPLOY.md; không cần chạy công cụ nâng cấp hay SQL chuyển đổi.

## Dữ liệu demo

Trên database mới, chạy `php artisan db:seed --class=DemoSeeder --force` để tạo dữ liệu mẫu. Hai tài khoản demo có dữ liệu riêng trong vùng cá nhân và cùng tham gia **Default Organization**:

| Tài khoản | Mật khẩu | Vai trò tổ chức |
|---|---|---|
| `admin@example.test` | `Admin@2027` | Chủ tổ chức |
| `user@example.test` | `User@2027` | Thành viên tài chính |

Các tài khoản và mật khẩu này là công khai, chỉ dùng để thử nghiệm. Hai email `.test` được giả lập trạng thái đã xác minh. Với hệ thống sử dụng thật, chọn dữ liệu hệ thống và tạo tài khoản quản trị riêng theo [hướng dẫn deploy](DEPLOY.md).

## Đóng góp và báo lỗi

Dự án hướng tới phát triển cùng cộng đồng. Xem [hướng dẫn đóng góp](CONTRIBUTING.md) trước khi gửi thay đổi và [chính sách bảo mật](SECURITY.md) khi phát hiện lỗ hổng. Không đăng công khai dữ liệu tài chính, thông tin đăng nhập hoặc chi tiết lỗ hổng chưa được xử lý.

## Giấy phép

FinManage được phát hành theo [GNU Affero General Public License v3.0 (AGPL-3.0)](LICENSE). Các thư viện và tài nguyên bên thứ ba có thể có giấy phép riêng.

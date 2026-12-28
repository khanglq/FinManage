# Lịch sử thay đổi

## 0.1.4-alpha.1

- Cải thiện quyền truy cập tài chính dự án và dữ liệu báo cáo tổng hợp theo phạm vi được cấp.
- Bổ sung cấu hình múi giờ và tiền tệ theo vùng làm việc, cùng các chức năng chuyển đổi có kiểm soát.
- Cải thiện hồ sơ tổ chức, quản lý thành viên, lời mời và vòng đời nhóm.
- Bổ sung báo cáo, bộ lọc và xuất CSV cho cá nhân, dự án và nhóm.
- Phát hành frontend đã build trong `public/build`; bổ sung công cụ hỗ trợ nâng cấp database từ v0.1.0-alpha.1. Xem [DEPLOY.md](DEPLOY.md) để cài mới hoặc nâng cấp.

Các chức năng đổi múi giờ, chuyển đổi tiền tệ cho vùng đã có dữ liệu và lưu trữ/khôi phục nhóm mặc định tắt; xem cấu hình trong [DEPLOY.md](DEPLOY.md).

Các hành vi cần lưu ý trong bản Alpha:

- Tạo ngân sách cá nhân cùng vùng, hạng mục và tháng có thể cập nhật ngân sách đang hoạt động thay vì tạo bản ghi mới.
- Khi thanh toán quyết toán nhóm bị từ chối, khoản chi cá nhân đã ghi vẫn được giữ; việc từ chối không có nghĩa là tiền đã được hoàn. Kiểm tra khoản chuyển tiền thực tế và đối chiếu trước khi xử lý tiếp.
- Ở ca đã thử, biểu mẫu thanh toán có thể hiển thị hạng mục nhóm mà người dùng chưa được cấp quyền; server từ chối khi gửi với hạng mục đó.

Đây là bản Alpha. Việc nâng cấp từ cơ sở dữ liệu đã sử dụng cần được kiểm chứng theo môi trường và dữ liệu cụ thể.

## 0.1.0-alpha.1 — 15/12/2026

- Tài chính cá nhân, tổ chức, dự án và nhóm trong các không gian riêng.
- Quản lý tài khoản, giao dịch, hạng mục, ngân sách, mục tiêu và báo cáo theo quyền trong từng không gian.
- Dữ liệu hệ thống và dữ liệu demo có thể khởi tạo riêng; bản demo có hai tài khoản và tổ chức mẫu.
- Hướng dẫn triển khai trên hosting PHP và giấy phép AGPL-3.0.

Đây là bản Alpha đầu tiên. Bản cài demo đã được kiểm thử trên ServBay và bộ kiểm thử seeder dùng SQLite trong bộ nhớ; việc cài sạch từ gói phát hành trên hosting và kiểm thử toàn bộ chức năng vẫn cần tiếp tục. Mã nguồn tải từ Git cần build frontend theo [hướng dẫn deploy](DEPLOY.md).

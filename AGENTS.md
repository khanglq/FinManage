# Quy ước repository FinManage

- Làm việc từ thư mục gốc của bản sao FinManage đang mở. Xem [CONTRIBUTING.md](CONTRIBUTING.md) để chuẩn bị môi trường và gửi pull request.
- Viết tiêu đề và nội dung commit bằng tiếng Anh.

## Kiểm thử và commit từng bước triển khai

- Trước khi sửa, xác định hành vi đổi, class/function, caller dùng chung contract và ca chứng minh kết quả. Chỉ chạy unit, feature, integration hoặc E2E liên quan. Lọc PHPUnit theo method, Playwright theo spec và ca/vai bị ảnh hưởng. Chỉ chạy E2E khi thay đổi tác động tới hành trình người dùng hoặc cần chứng minh hành vi xuyên hệ thống. Không chạy toàn bộ suite theo thói quen sau mỗi bước hay tại gate.
- Nếu bước gồm nhiều hành vi có thể nghiệm thu riêng, chia thành các phần theo thứ tự phụ thuộc. Mỗi phần phải chạy độc lập với phần sau, gồm thay đổi và test tương ứng. Với mỗi phần, ghi lệnh và kết quả thực tế. Khi chỉ sửa tài liệu, kiểm nội dung, liên kết hoặc diff liên quan.
- Sau khi đạt toàn bộ tiêu chí của **mỗi bước**, stage đúng file/hunk và ưu tiên một commit cho cả bước trước khi sang bước tiếp theo; không commit những phần nhỏ khi bước còn dở. Chỉ chia thành các lớp lớn khi khối lượng của bước quá lớn. Nếu ca liên quan còn lỗi, báo nguyên nhân và giữ bước đó mở. Khi chỉ có biên bản ngoài repo hoặc hoạt động vận hành, ghi kết quả và SHA ứng dụng vào tracker nếu có, không tạo commit rỗng.
- Dùng `type(scope): summary` cho tiêu đề. Trong thân commit, nêu hành vi đã đổi, lý do và phép kiểm thực tế.


## Quy tắc commit theo yêu cầu của người dùng

Chỉ tạo Git commit khi người dùng chỉ thị rõ ràng cho lần commit đó. Không tự commit sau khi hoàn thành bước triển khai, kể cả khi quy ước khác đề xuất commit; quy tắc này được ưu tiên.

## Quy hoạch file phát sinh khi build và kiểm thử

- Mã nguồn, cấu hình dùng lâu dài, migration, fixture có chủ đích và test nằm tại các thư mục tương ứng trong repository và được Git quản lý. Không tạo file cấu hình Vite, script hay file kết quả mang tên ngày hoặc lượt chạy ở thư mục gốc để phục vụ tạm một lần.
- `public/build` là bộ giao diện mặc định. Khi cần chạy một bộ giao diện riêng qua web, dùng cơ chế `FINMANAGE_VITE_BUILD_DIRECTORY` hiện có và đặt bộ đó tại `public/build-runs/vite/<cong-viec>/<YYYYMMDD-HHMMSS>-build-<lan>`; đường dẫn tính từ `public` phải khớp giữa Vite và Laravel. Không tạo file cấu hình Vite riêng cho từng lượt. Ghi bộ đang chọn, môi trường, cách kiểm tra và hoàn nguyên vào tài liệu vận hành trước khi đổi bộ đang chạy.
- File tạm của một công việc nằm trong `.local-work/runs/<cong-cu-hoac-tien-trinh>/<cong-viec>/<YYYYMMDD-HHMMSS>-<build|test>-<ma-luot>/`. Tên thư mục đầu tiên xác định công cụ hoặc tiến trình tạo đầu ra, ví dụ `playwright`, `vite`, `phpunit`; dùng giờ Việt Nam và tên công việc ngắn có ý nghĩa. Mỗi lần build hoặc test tạo thư mục mới, kể cả khi chạy lại cùng công việc; mã lượt phải khác nhau cả khi chạy đồng thời (số lượt hoặc UUID). Phân biệt thư mục build, báo cáo, trace, ảnh và dữ liệu thử bên trong lượt chạy khi cần.
- Khi cần tách kết quả Playwright theo lượt chạy, dùng `--output` cho kết quả test và `PLAYWRIGHT_HTML_OUTPUT_DIR` cho báo cáo HTML. Chọn thư mục mới cho mỗi lượt vì Playwright có thể dọn thư mục đầu ra.
- Áp dụng quy hoạch theo công việc và lượt chạy cho mọi công cụ, script và phương thức build/test hiện tại hoặc bổ sung sau này. Khi công cụ không hỗ trợ đổi vị trí hoặc phát sinh cache/runtime riêng, xác định, ghi rõ vị trí và cách quản lý trước khi chạy; không tự ý di chuyển hoặc xóa dữ liệu để ép theo cấu trúc này.
- Khi chạy build thử không cần phục vụ qua web hoặc test, chỉ định đầu ra tới thư mục lượt chạy nếu công cụ hỗ trợ. Bộ build cần ứng dụng tải qua web đặt tại `public/build-runs` như trên. Không thay đổi luồng chạy mặc định của dự án chỉ để lưu kết quả một lần. Nếu công cụ có thể tự dọn thư mục đầu ra hoặc ghi đè báo cáo, chọn thư mục mới và kiểm tra tham số trước khi chạy. Không đưa dữ liệu thật, mật khẩu hoặc tệp bí mật vào báo cáo.
- `storage`, cache Laravel, `vendor`, `node_modules`, `public/upload` và các thư mục do công cụ quản lý có vai trò riêng; không gom hoặc di chuyển tùy tiện vào thư mục lượt chạy. Khi kiểm thử cần đầu ra có thể truy cập qua web, xác định cách phục vụ phù hợp và ghi lại đường dẫn trước khi thực hiện.
- `codegraph.json` ở gốc repository là cấu hình chủ động của CodeGraph, không phải file build tạm. Mục `exclude` giữ thêm lớp loại trừ cho các thư mục phát sinh vì một index cũ từng chứa file trong `.local-work` dù thư mục đã được Git bỏ qua; nguyên nhân chính xác chưa được xác định. Một số quy tắc trùng `.gitignore` có chủ ý: khi thay đổi danh sách thư mục phát sinh, rà soát cả hai file và kiểm tra phạm vi CodeGraph. Không coi việc loại trừ là bảo đảm WAL không tăng; theo dõi database và WAL riêng.
- Trong pull request, ghi lệnh kiểm thử, kết quả và giới hạn còn lại. Nếu cần đính kèm báo cáo hoặc ảnh, kiểm tra nội dung trước khi công bố. Giữ file tạm trong `.local-work/`.
- Kiểm tra dung lượng trống trên ổ chứa đầu ra trước và sau khi build hoặc chạy test. Trước khi ghi đè hoặc thay thế dữ liệu cũ, kiểm tra phạm vi, tác động và sao lưu khi cần. Trước khi xóa dữ liệu, xác định chính xác đối tượng, vị trí và tác động, rồi xin xác nhận theo quy tắc xóa. Không chạy thao tác có cơ chế tự xóa dữ liệu khi chưa được xác nhận. Chỉ commit khi người dùng chỉ thị rõ.

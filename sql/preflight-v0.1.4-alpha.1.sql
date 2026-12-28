-- FINMANAGE OSS v0.1.4-alpha.1 — KIỂM TRA DATABASE CŨ TRƯỚC MIGRATION
-- Chỉ đọc: các câu bên dưới là SELECT, không tự cập nhật hay sửa schema.
-- Phạm vi tham chiếu: database MariaDB OSS cũ đã khảo sát; schema khác có thể
-- không có một số bảng/cột. Không tự sửa để ép kết quả; dừng và đối chiếu.
--
-- Thứ tự: sao lưu database; xác nhận đúng kết nối và schema; chạy/đọc các
-- kết quả bên dưới; xử lý ngoại lệ bằng phương án riêng; rồi mới chạy các
-- migration Laravel chưa có trong bảng migrations. File này không thay thế
-- migration, không ghi bảng migrations, không tự xác nhận dữ liệu đã đúng.
-- Bản từng khảo sát có 38 migration, 17 migration mới; con số này không phải
-- điều kiện chung cho mọi bản cài. Xem sql/README.md trước khi sử dụng.
-- Kết quả có thể chứa dữ liệu riêng tư. Không đưa kết quả lên repo public.

-- A. Xác định database đang kết nối và lịch sử migration.
-- DATABASE() trả tên database hiện tại; VERSION() trả phiên bản máy chủ.
-- Bảng migrations cho biết Laravel đã ghi nhận những migration nào.
-- Lần khảo sát trước có 38 migration đã ghi nhận; ứng viên có 17 migration mới.
SELECT DATABASE() AS current_database, VERSION() AS server_version;

SELECT migration, batch
FROM migrations
ORDER BY id;

-- B. Đếm số bản ghi trong các bảng chính để có mốc đối chiếu.
-- So sánh kết quả trước và sau trên bản sao, không dùng số đếm làm bằng chứng
-- duy nhất rằng số tiền, quyền và nội dung dữ liệu đều không thay đổi.
SELECT 'finance_scopes' AS table_name, COUNT(*) AS row_count FROM finance_scopes
UNION ALL SELECT 'accounts', COUNT(*) FROM accounts
UNION ALL SELECT 'transactions', COUNT(*) FROM transactions
UNION ALL SELECT 'budgets', COUNT(*) FROM budgets
UNION ALL SELECT 'goals', COUNT(*) FROM goals
UNION ALL SELECT 'users', COUNT(*) FROM users
UNION ALL SELECT 'projects', COUNT(*) FROM projects
UNION ALL SELECT 'team_settlement_batches', COUNT(*) FROM team_settlement_batches
UNION ALL SELECT 'team_settlement_payments', COUNT(*) FROM team_settlement_payments
UNION ALL SELECT 'team_transaction_splits', COUNT(*) FROM team_transaction_splits;

-- C. Kiểm tra từng vùng tài chính (scope) và thông tin múi giờ sẵn có.
-- business_timezone là múi giờ của vùng; metadata_is_valid_json cho biết
-- metadata có đúng định dạng JSON hay không. Metadata NULL có thể cho kết quả NULL.
-- timezone_bootstrap và currency_bootstrap là thông tin khởi tạo nếu có.
-- has_timezone_provenance cho biết đã có thông tin nguồn xác nhận múi giờ hay chưa.
SELECT id, type, status, business_timezone,
       JSON_VALID(metadata) AS metadata_is_valid_json,
       JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.timezone_bootstrap')) AS timezone_bootstrap,
       JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.currency_bootstrap')) AS currency_bootstrap,
       CASE WHEN metadata IS NULL THEN 0
            WHEN JSON_VALID(metadata) = 1
            THEN JSON_CONTAINS_PATH(metadata, 'one', '$.timezone_provenance')
            ELSE NULL END AS has_timezone_provenance
FROM finance_scopes
ORDER BY id;

-- D. Thống kê tiền tệ và liên kết mục tiêu theo từng vùng tài chính.
-- Ba câu đầu đếm tài khoản, giao dịch và ngân sách theo mã tiền tệ.
-- Câu cuối kiểm tra mục tiêu gắn tài khoản cùng vùng, khác vùng hay thiếu tài khoản.
-- Các câu này tính cả bản ghi đã xóa mềm vì lịch sử vẫn cần được đối soát.
SELECT finance_scope_id, currency, COUNT(*) AS row_count
FROM accounts GROUP BY finance_scope_id, currency ORDER BY finance_scope_id, currency;
SELECT finance_scope_id, currency_snapshot, COUNT(*) AS row_count
FROM transactions GROUP BY finance_scope_id, currency_snapshot ORDER BY finance_scope_id, currency_snapshot;
SELECT finance_scope_id, currency_snapshot, COUNT(*) AS row_count
FROM budgets GROUP BY finance_scope_id, currency_snapshot ORDER BY finance_scope_id, currency_snapshot;
SELECT g.finance_scope_id,
       CASE WHEN a.id IS NULL THEN 'missing_account'
            WHEN a.finance_scope_id IS NULL OR a.finance_scope_id <> g.finance_scope_id THEN 'other_scope'
            ELSE 'same_scope' END AS account_link,
       COUNT(*) AS row_count
FROM goals g LEFT JOIN accounts a ON a.id = g.account_id
GROUP BY g.finance_scope_id, account_link ORDER BY g.finance_scope_id, account_link;

-- E. Kiểm tra những điểm cần đối soát trước khi nâng cấp.
-- budgets_without_scope: số ngân sách chưa gắn vùng tài chính.
SELECT COUNT(*) AS budgets_without_scope FROM budgets WHERE finance_scope_id IS NULL;
-- duplicate_budget_groups: số nhóm trùng vùng, hạng mục con và tháng.
SELECT COUNT(*) AS duplicate_budget_groups
FROM (
    SELECT finance_scope_id, sub_category_id, SUBSTR(period_start, 1, 7) AS period_group
    FROM budgets
    GROUP BY finance_scope_id, sub_category_id, SUBSTR(period_start, 1, 7)
    HAVING COUNT(*) > 1
) AS duplicates;
-- duplicate_global_setting_groups: số nhóm khóa thiết lập toàn cục bị trùng.
SELECT COUNT(*) AS duplicate_global_setting_groups
FROM (
    SELECT `key` FROM settings WHERE user_id IS NULL
    GROUP BY `key` HAVING COUNT(*) > 1
) AS duplicates;
-- transaction_account_mismatches: số giao dịch thiếu hoặc lệch mã tiền tệ,
-- hoặc có vùng tài chính không khớp với tài khoản được liên kết.
SELECT COUNT(*) AS transaction_account_mismatches
FROM transactions t JOIN accounts a ON a.id = t.account_id
WHERE t.currency_snapshot IS NULL OR t.currency_snapshot = ''
   OR UPPER(t.currency_snapshot) <> UPPER(a.currency)
   OR t.finance_scope_id IS NULL OR a.finance_scope_id IS NULL
   OR t.finance_scope_id <> a.finance_scope_id;
-- orphan_transaction_accounts: số giao dịch không tìm thấy tài khoản liên kết.
SELECT COUNT(*) AS orphan_transaction_accounts
FROM transactions t LEFT JOIN accounts a ON a.id = t.account_id
WHERE a.id IS NULL;

-- F. Kiểm tra cấu trúc database và những đối tượng migration mới sẽ dùng.
-- Câu đầu liệt kê kiểu dữ liệu, khả năng để trống và mặc định của các cột.
-- Câu thứ hai liệt kê chỉ mục của ngân sách, kỳ quyết toán và thiết lập.
-- Câu thứ ba tìm xem các bảng dự kiến tạo mới có tên trùng với bảng hiện có không.
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND ((TABLE_NAME = 'finance_scopes' AND COLUMN_NAME IN
        ('business_timezone', 'currency_code', 'data_revision', 'settings_version', 'active_change_id'))
    OR (TABLE_NAME = 'budgets' AND COLUMN_NAME IN
        ('sub_category_id', 'category_bucket', 'period_month', 'period_slot'))
    OR (TABLE_NAME = 'transactions' AND COLUMN_NAME = 'transaction_date')
    OR (TABLE_NAME = 'settings' AND COLUMN_NAME IN ('global_key', 'version'))
    OR (TABLE_NAME = 'team_settlement_batches' AND COLUMN_NAME = 'period_slot'))
ORDER BY TABLE_NAME, ORDINAL_POSITION;
SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('budgets', 'team_settlement_batches', 'settings')
ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX;
SELECT TABLE_NAME
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN (
      'scope_time_anchors', 'scope_time_anchor_history',
      'team_settlement_currency_bases', 'team_settlement_currency_allocations',
      'team_split_currency_bases', 'team_settlement_manual_rates',
      'scope_creation_requests'
  )
ORDER BY TABLE_NAME;


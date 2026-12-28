-- FINMANAGE OSS v0.1.4-alpha.1 — MẪU GHI MÚI GIỜ SAU MIGRATION
-- ĐÂY KHÔNG PHẢI SCRIPT CẦN CHẠY TRƯỚC MIGRATION.
-- Mẫu giới hạn: database cũ đã khảo sát có đúng ba scope ID 1, 2, 3,
-- tương ứng một organization và hai personal. Không dùng cho database khác
-- chỉ vì có cùng ID; phải đối chiếu loại, dữ liệu, nguồn và quyền thực tế.
-- Mẫu gốc từng được thử trên bản sao MariaDB, nhưng bản phân phối đã bỏ các
-- giá trị riêng và chưa được thử lại sau khi thay tham số. Không tự áp dụng.
--
-- Đọc sql/README.md và khảo sát dữ liệu trước. Sau migration Laravel và đối
-- soát tiền tệ bằng ứng dụng, người vận hành phải xác nhận nguồn múi giờ,
-- tên database, actor, múi giờ từng scope và điều kiện ghi. Các tham số dưới
-- đây để NULL, cờ ghi mặc định 0; UPDATE được giữ là SQL thực, không comment.
-- Chỉ sửa tham số sau khi đã xét đúng dữ liệu và được phép; không đoán chúng.
--
-- Khi thực thi, START TRANSACTION sẽ mở giao dịch và FOR UPDATE khóa các dòng;
-- không chạy để thử trên database đang sử dụng. Mẫu không tự COMMIT. Cờ 0 sẽ
-- không cập nhật dòng nào, nhưng không có nghĩa là file không giữ khóa. Phải
-- kiểm ready, số dòng, metadata và trạng thái cùng phiên trước quyết định chốt.
-- Không cập nhật currency_code và không thêm dòng vào bảng migrations.

SET @oss_expected_schema = NULL;
SET @oss_confirmed_source = NULL;
SET @oss_confirmed_at = NULL;
SET @oss_zone_1 = NULL;
SET @oss_zone_2 = NULL;
SET @oss_zone_3 = NULL;
SET @oss_apply_timezone = 0;

-- Mở một giao dịch và khóa ba dòng trong cùng phiên để kiểm tra trước khi ghi.
START TRANSACTION;

-- Tìm tài khoản đang hoạt động có vai trò admin hệ thống trong ngữ cảnh toàn cục.
-- Chỉ dùng ID khi kết quả có đúng một tài khoản; không đoán email hoặc ID.
-- Nếu không có hoặc có nhiều admin, dừng và xác nhận danh tính trước khi sửa.
SELECT COUNT(DISTINCT u.id), MIN(u.id)
INTO @oss_admin_count, @oss_confirmed_actor_id
FROM users u
JOIN model_has_roles mr ON mr.model_id = u.id
JOIN roles r ON r.id = mr.role_id
WHERE u.status = 'active'
  AND mr.model_type = CONCAT('App', CHAR(92), 'Models', CHAR(92), 'User')
  AND mr.finance_scope_id = 0
  AND r.name = 'admin' AND r.guard_name = 'web'
  AND r.is_system = 1 AND r.finance_scope_id IS NULL;
SELECT @oss_admin_count AS active_system_admin_count,
       @oss_confirmed_actor_id AS candidate_admin_id;

SELECT id, type, status, business_timezone, metadata, data_revision, settings_version
FROM finance_scopes
WHERE id IN (1, 2, 3)
ORDER BY id
FOR UPDATE;

-- Tính cờ sẵn sàng: chỉ bằng 1 khi các tham số được điền, đúng database,
-- đúng một admin hệ thống hoạt động, đủ 17 migration, đúng ba vùng còn hoạt động,
-- múi giờ còn trống, metadata hợp lệ/chưa có nguồn cũ, chưa có anchor và
-- không có thay đổi vùng đang chạy. Điều kiện này chưa kiểm đầy đủ nghiệp vụ,
-- không thay thế việc xác minh danh tính admin và quyền vận hành thực tế.
SET @oss_timezone_ready = (
    SELECT CASE WHEN
        @oss_apply_timezone = 1
        AND @oss_expected_schema IS NOT NULL
        AND DATABASE() = @oss_expected_schema
        AND @oss_admin_count = 1
        AND @oss_confirmed_actor_id IS NOT NULL
        AND EXISTS (SELECT 1 FROM users
                    WHERE id = @oss_confirmed_actor_id AND status = 'active')
        AND @oss_confirmed_source IS NOT NULL
        AND LENGTH(TRIM(@oss_confirmed_source)) > 0
        AND @oss_confirmed_at IS NOT NULL AND LENGTH(TRIM(@oss_confirmed_at)) > 0
        AND @oss_zone_1 IS NOT NULL AND LENGTH(@oss_zone_1) BETWEEN 1 AND 64
        AND @oss_zone_2 IS NOT NULL AND LENGTH(@oss_zone_2) BETWEEN 1 AND 64
        AND @oss_zone_3 IS NOT NULL AND LENGTH(@oss_zone_3) BETWEEN 1 AND 64
        AND (SELECT COUNT(DISTINCT migration) FROM migrations WHERE migration IN (
            '2026_12_23_000000_initialize_fresh_default_scope_timezone',
            '2026_12_23_000001_create_scope_time_anchors',
            '2026_12_23_000002_add_anchor_history_revision',
            '2026_12_23_000003_add_scope_change_coordination',
            '2026_12_23_000004_add_period_key_v2',
            '2026_12_23_000005_allow_planned_transaction_without_actual_date',
            '2026_12_24_000001_add_global_settings_currency_catalog',
            '2026_12_24_000002_add_scope_currency_code',
            '2026_12_24_000003_add_team_settlement_currency_basis',
            '2026_12_24_000004_allow_absent_settlement_zero_leg',
            '2026_12_25_000001_add_team_split_currency_basis',
            '2026_12_25_000002_version_team_split_currency_history',
            '2026_12_25_000003_create_team_settlement_manual_rates',
            '2026_12_25_000004_add_manual_settlement_components',
            '2026_12_25_000005_add_organization_profile_permission',
            '2026_12_26_000001_add_team_owner_report_export_permission',
            '2026_12_26_010000_create_scope_creation_requests'
        )) = 17
        AND (SELECT COUNT(*) FROM finance_scopes WHERE id IN (1, 2, 3)) = 3
        AND (SELECT COUNT(*) FROM finance_scopes
             WHERE ((id = 1 AND type = 'organization')
                 OR (id IN (2, 3) AND type = 'personal'))
               AND status = 'active' AND deleted_at IS NULL
               AND business_timezone IS NULL
               AND (metadata IS NULL OR
                    CASE WHEN JSON_VALID(metadata) = 1
                         THEN JSON_TYPE(metadata) = 'OBJECT'
                              AND JSON_CONTAINS_PATH(metadata, 'one', '$.timezone_provenance') = 0
                         ELSE 0 END)) = 3
        AND NOT EXISTS (SELECT 1 FROM scope_time_anchors WHERE scope_id IN (1, 2, 3))
        AND NOT EXISTS (SELECT 1 FROM finance_scopes
                        WHERE id IN (1, 2, 3) AND active_change_id IS NOT NULL)
        THEN 1 ELSE 0 END
);

-- Xem cờ trước khi ghi. Nếu khác 1, UPDATE bên dưới sẽ không sửa dòng nào.
SELECT @oss_timezone_ready AS ready_must_be_one;
-- Ghi múi giờ và nguồn xác nhận của từng vùng, giữ các khóa metadata khác.
-- Tăng hai phiên bản vùng để các thao tác dùng dữ liệu cũ có thể nhận biết thay đổi.
UPDATE finance_scopes
SET business_timezone = CASE id WHEN 1 THEN @oss_zone_1
                                WHEN 2 THEN @oss_zone_2
                                WHEN 3 THEN @oss_zone_3 END,
    metadata = JSON_SET(
        COALESCE(metadata, JSON_OBJECT()),
        '$.timezone_provenance',
        JSON_OBJECT(
            'zone', CASE id WHEN 1 THEN @oss_zone_1 WHEN 2 THEN @oss_zone_2 WHEN 3 THEN @oss_zone_3 END,
            'source', @oss_confirmed_source,
            'confirmed_by_user_id', @oss_confirmed_actor_id,
            'confirmed_at', @oss_confirmed_at
        )
    ),
    settings_version = settings_version + 1,
    data_revision = data_revision + 1
WHERE id IN (1, 2, 3) AND @oss_timezone_ready = 1;
-- Sau UPDATE phải đối chiếu số dòng bị ảnh hưởng và kết quả của cả ba vùng.
SELECT ROW_COUNT() AS affected_rows_must_be_three;
SELECT id, type, business_timezone,
       JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.timezone_provenance.zone')) AS provenance_zone,
       settings_version, data_revision
FROM finance_scopes WHERE id IN (1, 2, 3) ORDER BY id;

-- Bản nháp không tự COMMIT. Người vận hành phải đối chiếu cờ, số dòng và dữ liệu
-- trong cùng phiên; nếu có sai lệch thì dừng và xử lý theo phương án được duyệt.
-- Khi chỉ xem bản nháp, không chạy START TRANSACTION hay UPDATE.

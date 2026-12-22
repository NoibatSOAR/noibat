-- TA ta-spike 테스트용 고객 1,000명. 가상 이름, 이메일, 주소만 사용한다.
-- database.sql을 적용한 검증용 DB를 클라이언트에서 지정하고 실행한다.
-- 고객 1,000명은 로그인할 수 없는 비활성 데이터다. 주문은 별도로 만든 A·B 계정으로 검증한다.
-- 중복된 사용자명이나 이메일이 있으면 기존 행을 그대로 둔다.

SET NAMES utf8mb4;

INSERT INTO users (username, email, password, full_name, address, status)
SELECT
    CONCAT('noibat-seed-', LPAD(customer_number, 4, '0')),
    CONCAT('noibat-seed-', LPAD(customer_number, 4, '0'), '@example.test'),
    '!disabled-synthetic-fixture',
    CONCAT('가상고객 ', LPAD(customer_number, 4, '0')),
    CONCAT('가상시 예시구 실습로 ', LPAD(customer_number, 4, '0')),
    'inactive'
FROM (
    SELECT hundreds.digit * 100 + tens.digit * 10 + units.digit + 1 AS customer_number
    FROM (
        SELECT 0 AS digit UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
        UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9
    ) AS hundreds
    CROSS JOIN (
        SELECT 0 AS digit UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
        UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9
    ) AS tens
    CROSS JOIN (
        SELECT 0 AS digit UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
        UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9
    ) AS units
) AS numbers
ORDER BY customer_number
ON DUPLICATE KEY UPDATE username = users.username;

-- 정상 결과: synthetic_customers = 1000
SELECT COUNT(*) AS synthetic_customers
FROM users
WHERE username BETWEEN 'noibat-seed-0001' AND 'noibat-seed-1000'
  AND username REGEXP '^noibat-seed-[0-9]{4}$'
  AND email = CONCAT(username, '@example.test')
  AND status = 'inactive';

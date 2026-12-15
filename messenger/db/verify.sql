-- 스키마를 적용한 뒤, 메신저 서버를 켜기 전에 DB 서버에서 실행한다. 해시와 대화 내용은 출력하지 않는다.
-- 밑줄 두 개로 감싼 주소 자리는 스키마에 넣은 것과 같은 메신저 서버 주소로 채워서 실행한다.
SET NAMES utf8mb4;
SET SESSION time_zone = '+00:00';
USE messenger;

SHOW TABLES;
-- 서버 시간대는 OS를 따른다(SYSTEM). TIMESTAMP 저장 값은 시간대와 무관하게 UTC다.
SELECT @@collation_database AS db_collation, @@global.time_zone AS server_time_zone, @@system_time_zone AS os_time_zone;

SELECT TABLE_NAME, CONSTRAINT_TYPE,
       GROUP_CONCAT(CONSTRAINT_NAME ORDER BY CONSTRAINT_NAME SEPARATOR ', ') AS constraint_names
FROM information_schema.TABLE_CONSTRAINTS
WHERE CONSTRAINT_SCHEMA = DATABASE()
GROUP BY TABLE_NAME, CONSTRAINT_TYPE
ORDER BY TABLE_NAME, CONSTRAINT_TYPE;

SELECT EVENT_OBJECT_TABLE AS table_name, TRIGGER_NAME, ACTION_TIMING, EVENT_MANIPULATION
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA = DATABASE()
ORDER BY table_name, TRIGGER_NAME;

-- 정확한 행 수. 네 값 모두 0이어야 한다.
SELECT (SELECT COUNT(*) FROM users) AS users_count,
       (SELECT COUNT(*) FROM rooms) AS rooms_count,
       (SELECT COUNT(*) FROM room_members) AS members_count,
       (SELECT COUNT(*) FROM messages) AS messages_count;

-- 계정은 지정한 출발지 하나만. 전역 USAGE 이외의 권한은 README 표와 대조한다.
SELECT User, Host FROM mysql.user WHERE User = 'messenger';
SET @app = CONCAT(QUOTE('messenger'), '@', QUOTE('__APP_HOST__'));
SELECT db_name, table_name, PRIVILEGE_TYPE,
       GROUP_CONCAT(column_name ORDER BY column_name SEPARATOR ', ') AS granted_columns,
       IS_GRANTABLE
FROM (
    SELECT '*' AS db_name, '*' AS table_name, '*' AS column_name, PRIVILEGE_TYPE, IS_GRANTABLE
    FROM information_schema.USER_PRIVILEGES WHERE GRANTEE = @app
    UNION ALL
    SELECT TABLE_SCHEMA, '*', '*', PRIVILEGE_TYPE, IS_GRANTABLE
    FROM information_schema.SCHEMA_PRIVILEGES WHERE GRANTEE = @app
    UNION ALL
    SELECT TABLE_SCHEMA, TABLE_NAME, '*', PRIVILEGE_TYPE, IS_GRANTABLE
    FROM information_schema.TABLE_PRIVILEGES WHERE GRANTEE = @app
    UNION ALL
    SELECT TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME, PRIVILEGE_TYPE, IS_GRANTABLE
    FROM information_schema.COLUMN_PRIVILEGES WHERE GRANTEE = @app
) AS grants_by_column
GROUP BY db_name, table_name, PRIVILEGE_TYPE, IS_GRANTABLE
ORDER BY db_name, table_name, PRIVILEGE_TYPE;

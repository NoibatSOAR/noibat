-- 메신저 DB 스키마. 빈 서버에 새로 설치할 때만 쓴다.
-- 밑줄 두 개로 감싼 자리 두 가지(메신저 서버 주소, 접속 비밀번호 해시)는 적용할 때 채워서 DB에 넘긴다.
-- 이 파일에는 실제 주소나 비밀번호를 적어 넣지 않는다.
SET NAMES utf8mb4;
SET SESSION time_zone = '+00:00';
SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_AUTO_CREATE_USER';

CREATE USER IF NOT EXISTS 'messenger'@'__APP_HOST__' IDENTIFIED BY PASSWORD '__DB_HASH__';
CREATE DATABASE IF NOT EXISTS messenger
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE messenger;

CREATE TABLE IF NOT EXISTS users (
    username      VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    display_name  VARCHAR(64) NOT NULL,
    password_hash VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    role          ENUM('owner','admin','user') NOT NULL DEFAULT 'user',
    status        ENUM('pending','active','disabled') NOT NULL DEFAULT 'pending',
    -- owner만 1이고 나머지는 여러 번 나와도 되는 NULL이다.
    owner_slot    TINYINT AS (IF(role = 'owner', 1, NULL)) VIRTUAL,
    UNIQUE KEY uq_owner (owner_slot),
    CONSTRAINT chk_owner_active CHECK (role <> 'owner' OR status = 'active')
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS rooms (
    room_code VARCHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    room_name VARCHAR(64) NULL,
    room_type ENUM('system','private','dm') NOT NULL,
    dm_low    VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    dm_high   VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    CONSTRAINT fk_dm_low FOREIGN KEY (dm_low) REFERENCES users (username),
    CONSTRAINT fk_dm_high FOREIGN KEY (dm_high) REFERENCES users (username),
    UNIQUE KEY uq_dm (dm_low, dm_high),
    CONSTRAINT chk_system CHECK (
        (room_type = 'system' AND room_code IN ('general','soc')) OR
        (room_type IN ('private','dm') AND room_code NOT IN ('general','soc'))
    ),
    CONSTRAINT chk_dm CHECK (
        (room_type = 'dm' AND dm_low IS NOT NULL AND dm_high IS NOT NULL AND dm_low < dm_high) OR
        (room_type <> 'dm' AND dm_low IS NULL AND dm_high IS NULL AND room_name IS NOT NULL)
    )
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS room_members (
    room_code            VARCHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    username             VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    is_member            TINYINT NOT NULL DEFAULT 1,
    last_read_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (room_code, username),
    CONSTRAINT fk_member_room FOREIGN KEY (room_code) REFERENCES rooms (room_code),
    CONSTRAINT fk_member_user FOREIGN KEY (username) REFERENCES users (username),
    CONSTRAINT chk_is_member CHECK (is_member IN (0,1))
) ENGINE=InnoDB;

-- 보낸 사람은 두 칸에 따로 남긴다. actor_username은 서버가 확인한 계정(로그인하지 않은 연결이면 NULL),
-- claimed_sender는 화면에 표시되는 이름이다.
CREATE TABLE IF NOT EXISTS messages (
    message_id     BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    room_code      VARCHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_username VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    claimed_sender VARCHAR(64) NULL,
    body           TEXT NOT NULL,
    kind           ENUM('chat', 'alert') NOT NULL DEFAULT 'chat',
    created_at     TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    KEY ix_room_message (room_code, message_id),
    CONSTRAINT fk_message_room FOREIGN KEY (room_code) REFERENCES rooms (room_code),
    CONSTRAINT fk_actor_member FOREIGN KEY (room_code, actor_username)
        REFERENCES room_members (room_code, username),
    CONSTRAINT chk_sender CHECK (
        (kind = 'chat' AND claimed_sender IS NOT NULL
            AND (room_code <> 'soc' OR actor_username IS NOT NULL)) OR
        (kind = 'alert' AND room_code = 'soc' AND actor_username IS NULL AND claimed_sender IS NULL)
    )
) ENGINE=InnoDB;

DELIMITER //
CREATE TRIGGER IF NOT EXISTS first_owner BEFORE INSERT ON users FOR EACH ROW
IF NOT EXISTS (SELECT 1 FROM users) THEN
    SET NEW.role = 'owner', NEW.status = 'active';
END IF//

CREATE TRIGGER IF NOT EXISTS keep_owner BEFORE UPDATE ON users FOR EACH ROW
IF OLD.role = 'owner' AND NEW.role <> 'owner' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot demote owner';
END IF//

-- 앱은 구성원 키를 바꿀 수 없으므로 최초 등록 때만 두 사람인지 확인한다.
CREATE TRIGGER IF NOT EXISTS check_dm_member BEFORE INSERT ON room_members FOR EACH ROW
IF EXISTS (
    SELECT 1 FROM rooms WHERE room_code = NEW.room_code AND room_type = 'dm'
      AND NEW.username NOT IN (dm_low, dm_high) LOCK IN SHARE MODE
) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Not a participant in this DM';
END IF//

-- 나가도 기존 메시지의 복합 외래 키는 보존한다. 새 발신 때는 현재 자격을 다시 확인한다.
CREATE TRIGGER IF NOT EXISTS check_actor BEFORE INSERT ON messages FOR EACH ROW
IF NEW.actor_username IS NULL AND EXISTS (
    SELECT 1 FROM rooms WHERE room_code = NEW.room_code AND room_type = 'dm' LOCK IN SHARE MODE
) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'DM requires a sender';
ELSEIF NEW.actor_username IS NOT NULL AND NOT EXISTS (
    SELECT 1 FROM room_members m JOIN users u ON u.username = m.username
    WHERE m.room_code = NEW.room_code AND m.username = NEW.actor_username
      AND m.is_member = 1 AND u.status = 'active' LOCK IN SHARE MODE
) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sender must be an active room member';
END IF//
DELIMITER ;

GRANT SELECT (username, display_name, password_hash, role, status),
      INSERT (username, display_name, password_hash), UPDATE (role, status)
    ON messenger.users TO 'messenger'@'__APP_HOST__';
GRANT SELECT, INSERT (room_code, room_name, room_type, dm_low, dm_high)
    ON messenger.rooms TO 'messenger'@'__APP_HOST__';
GRANT SELECT, INSERT (room_code, username), UPDATE (is_member, last_read_message_id)
    ON messenger.room_members TO 'messenger'@'__APP_HOST__';
GRANT SELECT, INSERT (room_code, actor_username, claimed_sender, body, kind)
    ON messenger.messages TO 'messenger'@'__APP_HOST__';

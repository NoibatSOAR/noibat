# 메신저 DB

메신저 서버가 쓰는 MariaDB 스키마입니다. MariaDB 10.11 기준이고, 설치 직후에는 네 표 모두 0행입니다.

| 파일 | 내용 |
| --- | --- |
| `schema.sql` | DB, 표 4개, 트리거 4개, 앱 계정과 권한. 빈 서버에 새로 설치할 때만 씁니다 |
| `verify.sql` | 설치 뒤 표·제약·트리거·권한이 맞는지 보는 조회문. 아무것도 바꾸지 않습니다 |

두 파일에서 밑줄 두 개로 감싼 자리(`__APP_HOST__`는 메신저 서버 주소, `__DB_HASH__`는 접속 비밀번호 해시)는 적용할 때 채웁니다. 실제 값을 파일에 적어 올리지 않습니다.

실습용 메신저의 DB입니다. 메신저에는 실습을 위해 일부러 둔 취약점이 있어 대화가 다른 사람에게 읽힐 수 있으므로, 실제 비밀번호나 개인정보를 넣지 않습니다.

## 표와 규칙

- **users** — 가장 먼저 가입한 계정을 DB가 `owner`, `active`로 만듭니다. owner는 한 명뿐이고 강등하거나 막을 수 없습니다. 그 뒤 가입은 모두 `user`, `pending`으로 들어가고 관리자가 승인합니다. `password_hash`에는 앱이 만든 해시만 들어갑니다.
- **rooms** — `system` 방은 `general`(일반)과 `soc`(관제) 둘뿐이고 서버가 처음 켜질 때 만듭니다. `private`은 사람이 만드는 방, `dm`은 1:1 방입니다. 1:1 방은 두 아이디를 정렬해 `dm_low`, `dm_high`에 넣으므로 같은 두 사람의 방은 하나만 생깁니다.
- **room_members** — 방을 나가도 행을 지우지 않고 `is_member`를 0으로 바꿉니다. 지난 메시지의 발신 기록을 보존하기 위해서입니다. `last_read_message_id`보다 번호가 큰 메시지 수가 안 읽은 수입니다. 1:1 방에는 두 당사자만 등록할 수 있습니다.
- **messages** — 보낸 사람을 두 칸에 따로 남깁니다. `actor_username`은 서버가 확인한 계정(로그인하지 않은 연결이면 `NULL`), `claimed_sender`는 화면에 표시되는 이름입니다. `kind`는 `chat` 또는 `alert`입니다.
  - `alert`는 `soc` 방에만 쓰고 두 발신 칸을 비웁니다.
  - `soc` 방과 1:1 방의 대화는 `actor_username`이 반드시 있어야 합니다.
  - `actor_username`이 있으면 그 방의 현재 구성원이면서 `active` 계정이어야 합니다.
- **시간** — `created_at`은 `TIMESTAMP(6)`이라 서버 시간대와 관계없이 UTC로 저장됩니다. 앱은 연결마다 시간대를 `+00:00`으로 맞춰 읽고 씁니다.

제약은 기본 키 4개, 외래 키 6개, 유일 제약 2개, 검사 제약 5개, 트리거 4개입니다.

## 앱 계정 권한

`'messenger'@'<메신저 서버 주소>'` 계정 하나만 만듭니다. 누가 어떤 방을 볼 수 있는지는 앱이 판단하고, DB는 아래 범위만 허용합니다.

| 표 | 열 | 권한 | 쓰는 곳 |
| --- | --- | --- | --- |
| users | username, display_name, password_hash, role, status | SELECT | 로그인, 권한 확인 |
| users | username, display_name, password_hash | INSERT | 가입 |
| users | role, status | UPDATE | 등급, 승인, 차단 |
| rooms, room_members, messages | 전체 | SELECT | 방, 소속, 기록, 읽음 조회 |
| rooms | room_code, room_name, room_type, dm_low, dm_high | INSERT | 방 만들기 |
| room_members | room_code, username | INSERT | 구성원 등록 |
| room_members | is_member, last_read_message_id | UPDATE | 나가기, 다시 초대, 읽음 |
| messages | room_code, actor_username, claimed_sender, body, kind | INSERT | 대화와 알림 저장 |

# messenger

실습망 안에서 쓰는 사내 메신저입니다. 웹소켓 서버 하나가 웹 화면과 대화를 함께 처리하고, 대화는 MariaDB에 저장합니다.

실습용이라 일부러 둔 취약점이 있고, 해당 코드에는 `intentional-vuln:` 주석이 붙어 있습니다. 실제 비밀번호나 개인정보를 넣지 않습니다.

## 파일

| 경로 | 내용 |
| --- | --- |
| `server.py` | 웹소켓 서버. 한 포트에서 웹 화면(`static/`)과 `/ws` 소켓을 함께 처리 |
| `socketlog.py` | 소켓 로그. JSON 한 줄에 사건 하나 |
| `store.py`, `store_mariadb.py` | 저장 계층. 메모리판(DB 없이 돌려 볼 때)과 MariaDB판 |
| `passwords.py` | 비밀번호 해시(PBKDF2-HMAC-SHA256) |
| `static/` | 웹 화면과 글꼴 |
| `db/` | 메신저 DB 스키마와 확인 SQL |
| `requirements.txt` | 파이썬 패키지(Python 3.12 기준) |

## 설정

환경 변수로 정합니다.

| 이름 | 기본값 | 뜻 |
| --- | --- | --- |
| `MSG_HOST`, `MSG_PORT` | `0.0.0.0`, `8080` | 서버가 받는 주소와 포트 |
| `MSG_STORE` | `memory` | 저장소. `memory`(끄면 사라짐) 또는 `mariadb` |
| `MSG_DB_HOST`, `MSG_DB_PORT` | `127.0.0.1`, `3306` | 메신저 DB 주소와 포트 |
| `MSG_DB_USER`, `MSG_DB_NAME` | `messenger`, `messenger` | DB 계정과 DB 이름 |
| `MSG_DB_PASSWORD_FILE` | `/etc/noibat-messenger/db-password` | DB 비밀번호가 든 파일 |
| `MSG_SOCKET_LOG` | `logs/socket.log` | 소켓 로그 파일 |
| `MSG_SESSION_HOURS` | `12` | 로그인 유지 시간 |
| `MSG_HISTORY_MAX` | `20` | 방 기록 요청 한 번에 내주는 대화 수의 상한 |
| `MSG_HISTORY_WAIT_SECONDS` | `30` | 속하지 않은 방의 기록을 내준 뒤 다음 요청을 거절하는 시간(초). `0`이면 끔 |

## 방 기록 요청

- 방 기록(`history`)은 요청 한 번에 `MSG_HISTORY_MAX`건까지만 나갑니다. `limit`을 더 크게 적어도, 적지 않아도 같습니다. 앞의 대화는 `before`로 이어서 받습니다.
- 자기가 속하지 않은 방의 기록을 받아 가면, 그 뒤 `MSG_HISTORY_WAIT_SECONDS`초 동안 같은 계정과 같은 주소의 "속하지 않은 방" 기록 요청은 `history_wait`로 거절됩니다. 자기가 들어가 있는 방을 보는 요청은 걸리지 않습니다. 대기 시간은 서버 메모리에만 있어 서버를 다시 켜면 풀립니다.
- 속하지 않은 방의 기록 요청은 소켓 로그에 `history_not_member`로 남습니다.

| 칸 | 뜻 |
| --- | --- |
| `room` | 요청한 방 |
| `allowed` | 기록을 내줬으면 `true` |
| `before` | 어느 메시지 번호보다 앞을 요청했는지. 가장 최근부터면 `null` |
| `limit` | 요청이 적은 건수. 적지 않았으면 `null` |
| `returned` | 실제로 내준 대화 수. 거절이면 `0` |
| `reason` | 거절일 때만. `protected`(구성원만 보는 방) 또는 `wait`(대기 시간) |

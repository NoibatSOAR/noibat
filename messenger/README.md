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

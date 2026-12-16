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
| `deploy/noibat-messenger.service` | systemd 단위. 서버마다 다른 값은 담지 않음 |
| `deploy/config.example.env` | 서비스 설정 파일 예시 |

## 설정

환경 변수로 정합니다. 서비스로 돌릴 때는 `/etc/noibat-messenger/messenger.env`에 적습니다(아래 "서비스로 실행").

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

## 서비스로 실행

Ubuntu 24.04, Python 3.12 기준입니다. 서비스 계정 `noibat-msg`로 `/opt/noibat-messenger`에서 돌고, 쓰기는 `/var/log/noibat-messenger`에만 합니다.

```bash
sudo useradd --system --home-dir /opt/noibat-messenger --shell /usr/sbin/nologin noibat-msg
sudo mkdir -p /opt/noibat-messenger /var/log/noibat-messenger
sudo cp -r messenger/. /opt/noibat-messenger/
sudo python3 -m venv /opt/noibat-messenger/.venv
sudo /opt/noibat-messenger/.venv/bin/pip install -r /opt/noibat-messenger/requirements.txt
sudo chown -R root:root /opt/noibat-messenger
sudo chown noibat-msg:noibat-msg /var/log/noibat-messenger && sudo chmod 750 /var/log/noibat-messenger

# 설정 파일: 예시를 복사해 DB 주소 등을 고친다
sudo install -d -m 750 -o root -g noibat-msg /etc/noibat-messenger
sudo install -m 640 -o root -g noibat-msg /opt/noibat-messenger/deploy/config.example.env /etc/noibat-messenger/messenger.env
sudoedit /etc/noibat-messenger/messenger.env
```

DB 비밀번호는 설정 파일이 아니라 `MSG_DB_PASSWORD_FILE`(기본 `/etc/noibat-messenger/db-password`)에 둡니다. 소유자 `root:noibat-msg`, 권한 `640`으로 만들고, 명령줄 기록에 남지 않게 숨김 입력으로 넣습니다.

```bash
sudo cp /opt/noibat-messenger/deploy/noibat-messenger.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now noibat-messenger
sudo journalctl -u noibat-messenger -n 20 --no-pager
```

로그에 `메신저 서버 시작`과 `방 기록: 요청당 최대 …건`이 보이면 됩니다. 설정 값을 바꾼 뒤에는 `sudo systemctl restart noibat-messenger`만 하면 됩니다(단위 파일을 고쳤을 때만 `daemon-reload`). 실제 주소를 채운 설정 파일은 저장소에 올리지 않습니다.

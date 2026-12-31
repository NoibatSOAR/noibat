# Wazuh와 대응 엔진 연동

Wazuh 경보 가운데 대응 엔진이 받을 룰의 경보만 골라 폴더(inbox)에 파일로 놓습니다. 경보 1건이 파일 1개입니다. Wazuh와 엔진은 서로를 직접 부르지 않고 이 폴더로만 만납니다.

```text
Wazuh 경보 → Integrator(룰 번호로 고름) → custom-soar → /var/lib/noibat/inbox → 대응 엔진
```

Wazuh 4.14.11에서 확인했습니다.

## 파일

| 파일 | 넣는 곳 | 내용 |
|---|---|---|
| `custom-soar` | `/var/ossec/integrations/custom-soar` | 경보를 inbox에 놓는 스크립트. 경보를 바꾸거나 판단하지 않습니다 |
| `ossec-integration.xml` | `/var/ossec/etc/ossec.conf`의 끝 | 넘길 룰 번호를 적은 설정 |

## 넘기는 룰

| 번호 | 경보가 나는 때 |
|---|---|
| 100001 | 웹 방화벽이 공격으로 판단했지만 막지 않음 (탐지 전용 모드) |
| 100002 | 웹 방화벽이 공격으로 판단해 막음 (차단 모드) |
| 100150 | 같은 주소에서 쇼핑몰 관리자 로그인이 반복해서 거절됨 |
| 102001 | 로그인하지 않은 메신저 연결이 요청을 보냄 |
| 102002 | 구성원이 아닌 방의 대화 기록을 요청함 |
| 102003 | 보낸 사람 이름을 다른 계정으로 적어 메시지를 보냄 |
| 102005 | 관리자 화면에서 계정의 정지를 풂 |
| 102050 | 같은 주소에서 102002가 방을 바꿔 가며 반복됨 |

나머지 룰의 경보는 넘어가지 않고 Wazuh 대시보드에서만 봅니다. 룰의 level과 횟수는 [`../README.md`](../README.md)에 있습니다.

## 엔진과의 약속

### 파일

| 항목 | 값 |
|---|---|
| 폴더 | `/var/lib/noibat/inbox`, 소유 `wazuh:noibat`, 권한 2770 |
| 파일 | 소유 `wazuh:noibat`, 권한 640 |
| 이름 | `<초>.<12자리로 맞춘 뒷번호>.json`. 경보 `id`가 `1767574800.12345`이면 `1767574800.000000012345.json` |
| 내용 | `alerts.json`에 적힌 그 경보 한 줄 그대로 |

### 엔진이 지킬 것

- 이름이 `.json`으로 끝나고 점(`.`)으로 시작하지 않는 파일만 읽습니다. 쓰는 중인 파일은 점으로 시작하고 `.tmp`로 끝나며, 다 쓴 뒤에 이름을 바꿉니다. 그래서 `.json`으로 보이는 파일은 완성된 파일입니다.
- 그룹 `noibat`로 실행합니다. 파일을 읽고 옮기고 지울 수 있지만 내용을 고칠 수는 없습니다.
- DB에 저장한 파일은 지우고, 내용이 잘못돼 저장할 수 없는 파일은 `inbox/error/`로 옮깁니다. 권한 문제 등으로 열지 못한 파일은 그대로 두고 다시 시도합니다. `inbox/error/`는 엔진이 만듭니다.
- 같은 경보인지는 파일 이름이 아니라 내용의 `id`로 가립니다.
- 이름순으로 읽으면 경보가 난 순서입니다.
- 원문에 깨진 글자가 있어도 그대로 넘어옵니다. 바이트로 읽고, 글자로 바꾸지 못하면 `error/`로 옮깁니다.
- 모르는 룰 번호가 와도 멈추지 않습니다.
- 엔진이 꺼져 있어도 파일은 쌓입니다. 밀린 경보인지는 파일이 생긴 시각이 아니라, 로그에 찍힌 시각과 경보의 `timestamp` 가운데 이른 쪽으로 판단합니다.

### 파일 내용의 예

값은 모두 지어낸 것입니다. 실제 파일은 한 줄이고, 읽기 쉽게 줄을 나눴습니다.

```json
{
  "timestamp": "2026-01-05T10:00:00.123+0900",
  "rule": {
    "level": 6,
    "description": "웹 방화벽: 공격으로 판단한 요청, 막지 않음 (주소 203.0.113.10)",
    "id": "100001",
    "firedtimes": 1,
    "mail": false,
    "groups": ["noibat", "waf", "attack"]
  },
  "agent": { "id": "001", "name": "web", "ip": "10.0.0.10" },
  "manager": { "name": "manager" },
  "id": "1767574800.12345",
  "full_log": "[Mon Jan 05 10:00:00.123456 2026] [security2:error] [pid 1000] [client 203.0.113.10:50000] [client 203.0.113.10] ModSecurity: Warning. Operator GE matched 5 at TX:anomaly_score. [file \"/usr/share/modsecurity-crs/rules/REQUEST-949-BLOCKING-EVALUATION.conf\"] [line \"94\"] [id \"949110\"] [msg \"Inbound Anomaly Score Exceeded (Total Score: 5)\"] [severity \"CRITICAL\"] [ver \"OWASP_CRS/3.3.5\"] [hostname \"www.example.com\"] [uri \"/\"] [unique_id \"EXAMPLE0000000000000000001\"]",
  "decoder": { "parent": "apache-errorlog", "name": "apache-errorlog" },
  "data": { "srcip": "203.0.113.10", "id": "ModSecurity" },
  "location": "/var/log/apache2/error.log"
}
```

`data`에 들어 있는 항목은 로그 종류마다 다릅니다.

## 넣는 방법

Wazuh 관리 서버에서 합니다. [`../local_rules.xml`](../local_rules.xml)의 룰이 먼저 들어 있어야 합니다.

```bash
# 1. 지금 설정을 남겨 둔다. 비밀 값이 있을 수 있으니 다른 곳으로 옮기지 않는다
sudo cp -p /var/ossec/etc/ossec.conf /var/ossec/etc/ossec.conf.before

# 2. 엔진이 쓸 그룹과 inbox 폴더를 만든다
getent group noibat || sudo groupadd --system noibat
sudo install -d -m 755 -o root -g root /var/lib/noibat
sudo install -d -m 2770 -o wazuh -g noibat /var/lib/noibat/inbox

# 3. 스크립트를 넣는다
sudo install -m 750 -o root -g wazuh custom-soar /var/ossec/integrations/custom-soar

# 4. 설정을 끝에 붙인다. 한 번만 한다
sudo tee -a /var/ossec/etc/ossec.conf < ossec-integration.xml > /dev/null

# 5. 문법을 검사한다. 오류가 나오면 1에서 남긴 파일로 되돌리고 재시작하지 않는다
sudo /var/ossec/bin/wazuh-integratord -t
sudo /var/ossec/bin/wazuh-analysisd -t

# 6. 재시작해야 적용된다
sudo systemctl restart wazuh-manager
```

`/var/ossec/logs/ossec.log`에 `Enabling integration for: 'custom-soar'`가 있으면 켜진 것입니다.

빼려면 `ossec.conf`에서 `noibat custom-soar begin`과 `end` 사이를 지우고 재시작합니다. inbox의 파일은 남습니다.

## 경보가 inbox에 오지 않을 때

Integrator는 실패한 경보를 다시 보내지 않습니다. 아래 경우의 경보는 `alerts.json`에만 남습니다.

- **스크립트가 실패함:** 디스크가 가득 찼거나 폴더 권한이 바뀐 경우입니다. `ossec.log`에 `custom-soar FAILED`와 경보 `id`, 이유가 남습니다.
- **관리 서버를 재시작함:** 재시작할 때 아직 넘기지 못한 경보는 빠질 수 있습니다.

빠진 경보는 아래처럼 다시 넣습니다. `경보ID`만 바꿉니다.

```bash
sudo grep -hF '"id":"경보ID"' /var/ossec/logs/alerts/alerts.json > /tmp/resend.json
sudo -u wazuh /var/ossec/integrations/custom-soar /tmp/resend.json
rm /tmp/resend.json
```

## 바꿀 때

- **넘길 룰을 더하거나 뺄 때:** `ossec-integration.xml`과 서버의 `ossec.conf`에서 `<rule_id>`를 같이 고치고, 엔진 설정의 룰 목록도 맞춘 뒤 관리 서버를 재시작합니다. 번호는 한 줄로 씁니다. 줄을 바꾸면 그 뒤의 번호가 오류 없이 버려지고, 비워 두면 모든 경보가 넘어갑니다.
- **폴더의 소유자는 `wazuh`로 둡니다.** Integrator는 `wazuh` 계정이 속한 다른 그룹의 권한을 쓰지 않으므로, 그룹에 넣어 권한을 주는 방법은 통하지 않습니다.
- **스크립트는 짧게 끝나야 합니다.** Integrator는 스크립트가 끝날 때까지 다음 경보를 넘기지 않습니다. 지금 스크립트는 10초가 지나면 스스로 끝납니다.
- 넘기는 룰, 파일 이름, 내용의 형식은 엔진과의 약속이므로 바꾸는 변경은 동료 검토를 받습니다.

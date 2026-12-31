# Snort 3 탐지 룰

구역 사이 통신을 인라인으로 검사하는 Snort 3의 룰과 설정입니다. 실습 서버에서 돌고 있는 파일을 가져와(Snort 3.13.3) 공개 저장소에 둘 수 없는 값만 바꿨습니다.

지금은 모든 룰이 경보만 냅니다. 막도록 바꾸는 것은 따로 PR로 올립니다.

## 파일

| 파일 | 넣는 곳 | 내용 |
|---|---|---|
| `local.rules` | `/usr/local/etc/snort/rules/local.rules` | 직접 만든 SQL 삽입 룰 6개 |
| `noibat.lua` | `/usr/local/etc/snort/noibat.lua` | 네트워크 대역, 내장 룰, 경보에 남길 칸, 억제 설정. Snort 기본 설정 `snort.lua`를 먼저 읽습니다 |

## 직접 만든 룰

쇼핑몰 웹 서버에서 DB 서버(3306)로 가는 SQL 문장을 봅니다.

| sid | rev | 경보가 나는 때 |
|---|---|---|
| 1000010 | 3 | `UNION SELECT`. 괄호, `ALL`, `DISTINCT`, `DISTINCTROW`를 끼워 넣은 모양 포함 |
| 1000011 | 1 | `information_schema` 조회 |
| 1000012 | 2 | 숫자끼리 비교하는 참/거짓 조건, 시간 지연 함수, 한 글자씩 알아내는 함수 |
| 1000013 | 2 | 주석을 끼워 넣어 단어를 끊는 우회 |
| 1000014 | 2 | 주문 내역의 정렬 자리에 "칸 이름 + `ASC`/`DESC`"가 아닌 값이 들어감 |
| 1000015 | 1 | 괄호 안의 `SELECT`, 오류 메시지로 값을 빼내는 함수 |

## 내장 룰

`enable_builtin_rules`로 Snort 내장 룰을 함께 씁니다.

| gid | 설정 |
|---|---|
| 116 (sid 400·401·420·421·423) | 스캔 도구가 만드는 비정상 TCP 신호. `ips.states`에서 동작을 정합니다 |
| 112 (sid 1) | 정상 ARP 확인에서도 나와 억제합니다 |

`alert_json`에는 ICMP 경보의 원인을 가릴 수 있게 `icmp_type`과 `icmp_code`를 남깁니다.

## 서버 파일과 다른 곳

- **주소.** `local.rules`의 웹 서버와 DB 서버 주소, `noibat.lua`의 `HOME_NET`은 예시 값입니다. 서버에 넣을 때 실제 값으로 바꿉니다. 바꾸지 않으면 직접 만든 룰 6개가 울리지 않습니다.
- **주석.** 공개용으로 고쳤습니다. 룰의 조건, 번호, rev는 서버와 같습니다.

## 넣는 방법

Snort 서버에서 합니다. 인라인이라 Snort가 뜨지 못하면 구역 사이 통신이 끊깁니다. **3번 검사가 실패하면 적용하지 않습니다.**

```bash
# 1. 지금 파일을 남겨 둔다
sudo cp /usr/local/etc/snort/rules/local.rules ~/local.rules.before
sudo cp /usr/local/etc/snort/noibat.lua ~/noibat.lua.before

# 2. 예시 주소를 실제 값으로 바꾼 뒤 복사한다
sudo cp local.rules /usr/local/etc/snort/rules/local.rules
sudo cp noibat.lua /usr/local/etc/snort/noibat.lua

# 3. 문법을 검사한다. 오류가 나오면 1번 파일로 되돌린다
sudo snort -c /usr/local/etc/snort/noibat.lua -T

# 4. 적용한다. 통신이 끊기지 않는다
sudo systemctl reload snort3
sudo journalctl -u snort3 -n 20    # "reload complete"가 나온 뒤에 시험한다
```

`alert_json`의 칸을 바꿨을 때는 `reload` 대신 `restart`를 씁니다. 재시작하는 약 1초 동안 통신이 끊깁니다.

## 바꿀 때

- **번호.** Wazuh 룰 `103001`이 sid로 SQL 삽입 경보를 가립니다. sid를 새로 만들거나 바꾸면 Wazuh 룰도 같이 고치고 동료 검토를 받습니다.
- **1000014.** `web/public/orders.php`의 SQL 모양에 맞춘 룰입니다. 그 SQL이 바뀌면 룰도 다시 맞춥니다.
- **내장 룰의 동작.** `noibat.lua`의 `ips.states`에서 바꿉니다. `local.rules`에 같은 번호를 다시 쓰면 문법 검사에서 중복 오류가 납니다.
- **오탐 확인.** 공격 문장만 넣어 보지 말고 쇼핑몰의 정상 조회도 여러 번 보냅니다. DB에 접속할 때 오가는 무작위 값이 룰에 걸릴 수 있습니다.

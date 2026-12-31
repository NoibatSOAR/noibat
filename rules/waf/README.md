# 쇼핑몰 웹 방화벽 룰

쇼핑몰 Apache에 붙은 ModSecurity 2.9의 룰과 설정입니다. OWASP CRS 3.3에 더해서 쓰는, 직접 만든 부분만 있습니다. 실습 서버에서 돌고 있는 파일을 가져와 공개 저장소에 둘 수 없는 값만 바꿨습니다.

지금은 탐지 전용(`SecRuleEngine DetectionOnly`)이라 기록만 남기고 막지 않습니다. 차단 모드로 바꾸는 것은 따로 PR로 올립니다.

## 파일

모두 `/etc/modsecurity/`에 넣습니다. Ubuntu 패키지의 기본 설정이 이 폴더의 `*.conf`를 모두 읽습니다.

| 파일 | 내용 |
|---|---|
| `noibat-custom.conf` | 상품 번호 형식 검사 |
| `noibat-virtualpatch.conf` | 다른 사이트에서 보낸 주문 요청, 공개하지 않을 폴더 요청 |
| `noibat-privacy.conf` | 감사 로그에서 비밀번호, 쿠키, 개인정보 가리기 |

## 룰 표

| 번호 | 걸리는 때 | 차단 모드에서 |
|---|---|---|
| 10001~10004 | 모든 요청. 감사 로그의 값을 가리기만 함 | 막지 않음 |
| 10100 | `product.php`의 `id`가 1~10자리 숫자가 아님 | 점수를 더해 CRS `949110`이 막음 |
| 10200 | `cart.php`로 온 POST의 `Origin`이 이 사이트가 아님 | 바로 403 |
| 10201 | `cart.php`로 온 POST에 `Origin`이 없음 | 바로 403 |
| 10202 | 공개하지 않을 폴더의 목록이나 그 안의 파일을 요청함 | 점수를 더해 CRS `949110`이 막음 |

- 10100과 10202는 CRS 3.3의 점수 변수(`tx.anomaly_score_pl1`)를 씁니다. CRS 4는 변수 이름이 달라서 그대로 쓸 수 없습니다.
- 10200은 `Origin`을 `https://` 주소와 비교합니다. 쇼핑몰을 HTTP로 열면 정상 주문도 걸립니다.

## 기본 파일에서 바꾼 줄

아래 두 파일은 대부분 외부 원본이라 저장소에 올리지 않고 바꾼 줄만 적습니다.

`/etc/modsecurity/modsecurity.conf` (`modsecurity.conf-recommended` 기준). 감사 로그를 JSON으로 남깁니다.

```apache
SecAuditLogParts ABEFHIJZ
SecAuditLogFormat JSON
```

`/etc/modsecurity/crs/RESPONSE-999-EXCLUSION-RULES-AFTER-CRS.conf`의 맨 끝. 비밀번호 칸을 CRS 검사에서 뺍니다. `noibat-privacy.conf`는 탐지 문구까지 가리지 못해서, 검사하면 비밀번호가 `error.log`에 남을 수 있습니다.

```apache
SecRuleUpdateTargetByTag "OWASP_CRS" "!ARGS:password|!ARGS:password_confirmation|!ARGS:current_password|!ARGS:new_password|!ARGS:new_password_confirmation|!ARGS:confirmation"
```

## 서버 파일과 다른 곳

- **10202의 폴더 이름.** 저장소에는 자리 표시 `BLOCKED_DIR`로 적었습니다. 서버에 넣을 때 실제 폴더 이름으로 바꿉니다. 바꾸지 않으면 10202만 걸리지 않습니다.
- **`msg`와 주석.** 공개용으로 고쳤습니다. 룰의 조건과 번호는 서버와 같습니다.

## 넣는 방법

쇼핑몰 웹 서버에서 합니다.

```bash
# 1. 지금 설정을 남겨 둔다. 되돌릴 때 쓰므로 출력된 이름을 적어 둔다
BACKUP=~/modsecurity.$(date +%Y%m%d-%H%M%S)
sudo cp -a /etc/modsecurity "$BACKUP" && echo "$BACKUP"

# 2. 10202의 BLOCKED_DIR을 실제 폴더 이름으로 바꾼 뒤 복사한다
sudo cp noibat-custom.conf noibat-virtualpatch.conf noibat-privacy.conf /etc/modsecurity/

# 3. 문법을 검사한다. 오류가 나오면 4번을 하지 않고 아래처럼 1번의 백업으로 되돌린다
sudo apache2ctl configtest

# 4. 적용한다
sudo systemctl reload apache2
```

3번에서 오류가 나오면 1번에서 남겨 둔 백업으로 되돌립니다. 2번에서 이미 파일을 복사했기 때문에, 그대로 두면 다음에 서버를 다시 시작할 때 Apache가 뜨지 않습니다. 백업을 덮어쓰면 새로 넣은 파일이 남으므로 폴더째 바꿉니다. 터미널을 새로 열었으면 `BACKUP=` 뒤에 1번에서 나온 이름을 넣어 먼저 실행합니다.

```bash
[ -d "$BACKUP" ] && sudo mv /etc/modsecurity "$BACKUP.failed" \
  && sudo cp -a "$BACKUP" /etc/modsecurity && sudo apache2ctl configtest
```

지금 모드는 `grep '^SecRuleEngine' /etc/modsecurity/modsecurity.conf`로 확인합니다.

## 바꿀 때

- **번호.** Wazuh 룰이 `949110`, `10200`, `10201`을 번호로 찾습니다. 번호를 새로 만들거나 바꾸면 Wazuh 룰도 같이 고치고 동료 검토를 받습니다.
- **정상 이용 확인.** 룰을 고친 뒤에는 로그인, 장바구니, 주문을 브라우저로 한 번씩 해 봅니다.

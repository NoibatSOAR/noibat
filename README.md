> **의도적으로 취약하게 만든 실습 코드가 들어가니 인터넷에 노출된 서버에 배포하지 말 것**

# 음뱃 · Noibat

Noibat은 격리된 교육용 실습망에서 보안 사건을 탐지하고 대응하는 팀 프로젝트입니다.
일부 코드는 테스트를 위해 일부러 취약하게 만듭니다.

팀 조직의 공개 저장소 하나에서 함께 개발합니다.
작업마다 브랜치를 하나 만들고 Pull Request(PR)를 하나 엽니다. 검사를 거쳐 `main`에 Squash로 합칩니다.
각자 자기 PC에서 실행한 AI에 Git 작업을 맡길 수 있습니다. AI가 따르는 규칙은 [AGENTS.md](AGENTS.md)에 있습니다.

## 폴더 구성

| 폴더 | 들어가는 것 |
| --- | --- |
| `engine/` | 대응 엔진 |
| `web/` | 실습용 웹 서비스 |
| `messenger/` | 메신저 |
| `rules/` | 탐지 룰 |
| `local/` | 각자의 프로젝트 자료와 AI 작업 파일. GitHub에 올라가지 않음 |

각 폴더의 README에는 짧은 소개만 있습니다. 실행 방법이나 검사 명령이 생기면 담당자가 그 README에 적습니다.

### 프로젝트 자료는 각자 `local/`에 둡니다

네트워크·IP 계획, 공격 시나리오, 의도된 취약점 목록, 일정, 맡은 일처럼 프로젝트 설계에 해당하는 자료는 저장소에 올리지 않습니다.
팀이 공유한 자료를 각자 저장소 안 `local/` 폴더에 넣어 두면, 코드 작성처럼 프로젝트 맥락이 필요한 작업에서 AI가 읽습니다.
커밋·PR 같은 Git 작업에서는 읽지 않고, 그 내용을 코드·커밋 메시지·PR에 옮겨 적지 않습니다.
비밀번호, 키, 실제 접속값은 `local/`에도 두지 않습니다.

AI가 작업하며 만드는 계획, 메모, 임시 스크립트, 임시 테스트도 `local/`에 둡니다.
AI 도구가 스스로 만드는 설정 폴더(`.claude/`, `.codex/`, `.cursor/` 등)는 `.gitignore`에 들어 있습니다.
목록에 없는 도구 파일이 보이면 AI가 `local/`로 옮기거나 그 PC에서만 제외(`.git/info/exclude`)하고, 다른 팀원에게도 필요하면 `.gitignore` 추가를 제안합니다.

`local/`은 `.gitignore`에 들어 있어 커밋되지 않습니다. 강제로 추가하면 `gitleaks` 검사가 실패하지만, 그때는 이미 push되어 공개된 뒤입니다.
무시된 파일까지 지우는 정리 명령(`git clean -x`)은 `local/`도 지우므로 쓰지 않습니다. `local/`은 다른 곳에도 백업해 둡니다.

## 처음 시작하기

1. **계정과 초대를 확인합니다.** 조직이 2단계 인증을 요구하므로 인증 앱, 패스키, 보안 키, GitHub Mobile 중 하나로 켭니다(SMS는 안 됨). 메일로 온 `NoibatSOAR` 조직 초대를 수락합니다.
2. **이메일을 비공개로 설정합니다.** GitHub의 `Settings → Emails`에서 `Keep my email addresses private`와
   `Block command line pushes that expose my email`을 켭니다.
3. **프로그램을 설치합니다.** Git, GitHub CLI(`gh`), Claude Code 또는 Codex를 설치하고 AI 도구에 로그인합니다.
4. **GitHub에 로그인하고 저장소를 내려받습니다.** 팀원은 쓰기 권한이 있으므로 fork 없이 같은 저장소를 clone합니다.
5. **이 저장소에서만 쓸 작성자를 정합니다.** 이름은 GitHub 사용자 이름, 이메일은 `Settings → Emails`에 보이는 `noreply` 주소입니다.
6. **`local/`에 팀 자료를 넣고 저장소 폴더에서 AI를 실행합니다.** 첫 요청으로 “AGENTS.md 읽고 내 Git·GitHub 설정이 맞는지 확인해 줘”라고 말합니다.

### Windows PowerShell 명령

설치가 끝나면 새 PowerShell 창을 열어 이어갑니다. 따옴표 안의 값은 본인 것으로 바꿉니다.
받을 폴더는 `C:\src`처럼 짧은 경로가 좋습니다. 코드 파일은 UTF-8(BOM 없음)로 저장합니다.

```powershell
# 설치 (이미 있으면 건너뜀)
winget install --id Git.Git -e
winget install --id GitHub.cli -e

# GitHub 로그인과 push 인증 연결
gh auth login
gh auth setup-git

# 받을 폴더로 이동한 뒤 저장소 내려받기
cd "원하는 폴더"
gh repo clone NoibatSOAR/noibat
cd noibat

# 이 저장소에서만 쓸 작성자
git config user.name "GitHub 사용자 이름"
git config user.email "숫자+사용자이름@users.noreply.github.com"

# AI 실행
claude      # 또는 codex
```

Claude Code는 [CLAUDE.md](CLAUDE.md)를 통해 같은 [AGENTS.md](AGENTS.md)를 읽습니다. 개인 AI 설정이나 `AGENTS.override.md`로 이 규칙을 덮어쓰지 않습니다.

## 작업 방법

시작 전에 맡은 일을 팀에 한 줄로 공유합니다. 폴더 사이에 주고받는 형식(경보 필드, 룰 ID, 메시지 형식)을 바꿔야 하면 먼저 팀과 정합니다.

### 브랜치와 커밋

최신 `origin/main`에서 작업마다 새 브랜치를 만듭니다. 이름은 `바꾸는 폴더/작업`이고, 저장소 전체에 걸친 파일은 `docs/`로 시작합니다.
영어 소문자와 하이픈만 쓰고 이름·학번·날짜는 넣지 않습니다. 예: `engine/report`, `web/login-page`, `docs/readme`.
다른 사람이 이미 쓰는 브랜치 이름은 피하고, 다른 사람의 브랜치에는 허락 없이 push하지 않습니다.

커밋 메시지와 PR 제목은 `engine: 사건 보고서 생성 기능 추가`처럼 `폴더: 한글 설명`으로 씁니다.
`main`에 직접 push하거나 강제 push하지 않습니다. 합친 브랜치는 다시 쓰지 않습니다.

### AI에게 “올려 줘”

1. AI가 현재 브랜치, 커밋하지 않은 변경, 새 파일, 최신 `main`과의 차이를 요약합니다.
2. `main`에서 고친 것은 새 작업 브랜치로 옮깁니다. 이미 `main`에 커밋했다면 확인을 받은 뒤 로컬 `main`을 되돌립니다.
3. 초안을 보여 줍니다: 브랜치 이름, 커밋 메시지, PR 제목·본문, 넣을 파일과 뺄 파일, 일반·중요 구분과 그 이유. 일반 PR은 검사가 통과하는 즉시 합쳐진다는 점도 함께 적습니다.
4. 확인하거나 고친 대로 로컬에 커밋합니다. 그사이 `main`이 바뀌었으면 작업 브랜치에 합치고, 그 때문에 내용이 달라지면 바뀐 결과와 초안을 다시 보여 주고 확인받습니다.
5. 작업 브랜치에 push한 뒤 PR을 엽니다. 확인 없이는 push하지 않습니다.

**충돌이 나면** AI가 멈추고 파일별로 양쪽이 무엇을 바꿨는지 설명합니다. 직접 고쳐도 되고, AI에게 의견을 묻거나 “이쪽으로 해 줘”, “둘 다 살려 줘”처럼 맡겨도 됩니다. AI가 혼자 한쪽을 고르지는 않으며, 고친 결과와 초안을 다시 보여 주고 확인받은 뒤 올립니다.
다른 팀원이 쓴 쪽을 버리게 되면 그 팀원에게 알려 줍니다.

Squash 병합이라 PR 제목이 `main`의 커밋 메시지로 남습니다. 제목을 바꾸려면 원하는 문구를 말하면 그대로 씁니다.

### 직접 올리는 예

```sh
git status --short --branch
git fetch origin
git switch --no-track -c engine/report origin/main

# 수정을 마친 뒤 이번 작업 파일만 담습니다.
git add -- engine/report.py
git diff --cached --stat
git diff --cached

git commit -m "engine: 사건 보고서 생성 기능 추가"
git push -u origin engine/report
gh pr create --base main
```

[PR 양식](.github/pull_request_template.md)에 변경 내용, 영향받는 폴더·약속·의도된 취약점, 확인한 검사와 못 한 검사를 적습니다.
`Files changed`에서 의도한 파일만 바뀌었는지 확인합니다.

## 합치기 규칙

| 구분 | 판단 기준 | 합치는 방법 |
| --- | --- | --- |
| 일반 | 문서, 화면, 한 폴더 안의 기능 추가와 버그 수정, 룰 ID를 유지하는 룰 튜닝 | `gitleaks` 통과 후 자동 병합 |
| 중요 | 폴더 사이에 주고받는 형식, 의도된 취약점과 테스트 조건, 차단·격리·증거 수집 동작, 외부 코드 반입, 저장소 설정 | `gitleaks` 통과와 동료 1명 승인 후 사람이 `Squash and merge` |

판단이 애매하면 중요 변경으로 봅니다. 병합 구분은 기본값인 ‘동료 검토’로 두고, 일반 변경일 때만 ‘일반’으로 바꿉니다.
`.github/**`, `AGENTS.md`, `CLAUDE.md`, `.gitignore`, `**/.gitignore`, `.gitleaks.toml`, `.gitleaksignore`는 GitHub가 동료 승인을 요구합니다.
PR 작성자 본인이나 AI의 검토는 승인을 대신할 수 없고, 승인 뒤 내용이 바뀌면 기존 승인이 풀립니다.

- 필수 검사는 `gitleaks` 하나입니다. 모든 push와 PR에서 비밀값을 찾고, 무시 대상인데 커밋된 파일이 있으면 실패합니다.
- 일반 PR은 `gh pr merge --auto --squash`로 자동 병합을 예약합니다. 검사가 통과하면 GitHub가 합치고 브랜치를 지웁니다.
- 수정 요청은 같은 브랜치에서 처리합니다. 먼저 PR이 아직 열려 있는지 확인하고, 자동 병합을 예약했다면 `gh pr merge --disable-auto`로 풉니다. 이미 합쳐졌으면 새 브랜치에서 작업합니다.
- 되돌릴 때는 새 브랜치에서 `git revert <커밋>` 후 PR을 엽니다.

병합된 브랜치의 정리는 AI에게 맡기는 것이 안전합니다. AI는 PR이 합쳐졌고, 그 뒤 커밋이나 커밋하지 않은 변경이 없을 때만 로컬 브랜치를 지웁니다.
직접 할 때는 `main`으로 돌아와 최신으로 맞춥니다. 확실하지 않으면 브랜치는 지우지 말고 남겨 둡니다.

```sh
git switch main
git pull --ff-only origin main
```

## 의도된 취약점

일부러 둔 취약한 코드에는 `intentional-vuln:`으로 시작하는 주석을 답니다.

```php
// intentional-vuln: 실습 시나리오용 SQL 인젝션. 고치지 말 것
```

이 주석이 달린 코드는 AI가 다른 작업 중에 고치지 않습니다. 바꾸기로 팀이 정했을 때만 중요 변경으로 올립니다.
자동 검사가 취약점의 유지 여부를 확인하지는 않으므로, 테스트 전에 시나리오대로 실제 공격을 한 번 실행해 취약점이 살아 있는지 확인합니다.

## 공개 기준

**작업 브랜치에 push하는 순간 누구나 볼 수 있습니다.** 비밀번호·키 같은 실제 접속값은 AI에게도 주지 않습니다.

- 실제 공인·사설 IP, 내부 호스트명, 실제 도메인, VPN 상대 주소, 관리 URL, AWS 계정 ID·ARN은 올리지 않습니다.
- 실습망 계정과 비밀번호, 실제 접속값·키·VPN 설정·pfSense 백업은 올리지 않습니다.
- 실제 경보, 사건 보고서, 메모리 이미지, 패킷 캡처 같은 증거는 올리지 않습니다.
- `local/`에 둔 프로젝트 자료는 내용을 옮겨 적은 형태로도 올리지 않습니다.
- 화면 캡처, PR·Issue 첨부, 커밋 메시지와 Actions 로그에도 이 정보가 남지 않게 합니다.
- 예시 값(`203.0.113.x`, `10.0.0.x`, `example.com`), 예시 설정(`config.example.*`), 합성 로그(`*.log.txt`), 실습용 탐지 룰은 올릴 수 있습니다.

### 올리면 안 되는 것을 push했다면

1. 더 push하지 말고, 자동 병합을 예약했다면 풀고, 팀에 비공개로 알립니다.
2. 비밀번호·토큰·키가 들어 있었다면 바로 폐기하고 교체합니다.
3. 어디까지 노출됐는지 확인합니다: 브랜치, 커밋, PR 본문·첨부, Actions 로그.
4. 이력 정리는 저장소 관리자가 정합니다. 필요하면 GitHub Support에 요청합니다.
5. 정리가 끝날 때까지 각자 강제 push하거나 예전 사본을 다시 올리지 않습니다.

파일을 지우거나 `git revert`해도 이전 커밋에는 내용이 남아 있고, 이미 복제된 사본은 회수할 수 없습니다.
외부에서 문제를 발견하면 저장소 `Security` 탭의 `Report a vulnerability`로 비공개 제보할 수 있습니다.

## 서버 반영과 태그

GitHub Actions는 실습망에 접근하지 않습니다. 팀원이 병합한 코드를 로컬에서 확인한 뒤 실습 서버에 직접 반영합니다.

테스트한 상태는 태그로 남깁니다. Squash로 실제 생긴 `main` 커밋을 확인한 뒤 붙이고, 그 태그만 push합니다.

```sh
git fetch origin
git tag -a <태그 이름> <확인한 main 커밋 SHA> -m "<설명>"
git push origin refs/tags/<태그 이름>
```

`git push --tags`는 쓰지 않습니다. 태그는 옮기거나 지울 수 없게 막혀 있으므로, 잘못 붙였으면 `-2`를 붙여 새로 만듭니다.
서버 설정, VM, 클라우드·방화벽 상태는 태그에 담기지 않으므로 스냅숏과 백업을 따로 둡니다.

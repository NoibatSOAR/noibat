# Noibat agent instructions

Talk to the user in Korean. Write commit messages, PR titles and PR bodies in Korean.
Your job in this repository is Git and GitHub work: branches, commits, pushes, PRs and merges. Write or change code only when the user asks for it.

## 1. Project and folders
- This is an isolated training lab for detecting and responding to security incidents. Parts of the code are deliberately vulnerable.
- Top-level folders are `engine/`, `web/`, `messenger/` and `rules/`. Each folder's README says what belongs there.
- `local/` holds each person's private project material and is ignored by Git. Read it only when the task needs project context, such as writing code; routine Git work does not. Never copy its contents into tracked files, commit messages, PRs or logs.
- Create your own working files (plans, notes, scratch scripts, temporary tests) in `local/`.
- Personal or progress documents also go in `local/`, even when the user asks you to write them: work logs, daily reports, progress summaries and personal notes. Team progress is tracked outside this repository.
- Do not add new files at the repository root unless the user says the team agreed to it.
- If you find personal AI tool files that `.gitignore` does not cover, move them to `local/` only if the tool still works from there. Otherwise add the pattern to `.git/info/exclude` and suggest a `.gitignore` PR if teammates will need it. Apply this only to untracked personal files; ask before moving or changing tracked files.
- Never run cleanup that can delete ignored files, including `git clean` with `-x` or `-X`; it would delete `local/`.

## 2. Before you start
- On first run, check `git config user.name` and `git config user.email` (the user's GitHub name and `noreply` address) and `gh auth status`. Check that `origin` is the team repository. Report anything wrong.
- Run `git status --short --branch` to see the current branch and changes.
- If the README of the folder you change lists run or check steps, use them. Never report a check you did not run as passed.

## 3. Intentional vulnerabilities
- Code marked with an `intentional-vuln:` comment is deliberate training material.
- Do not fix, remove, sanitize or widen it, including as "cleanup" or "hardening" during other work, unless the user says the team decided to change it.
- During Git work (commit, push, PR) do not change file contents. If something must change, say what and ask first.
- If you cannot tell whether something is intentional, leave it and tell the user.
- When you write deliberately vulnerable code at the user's request, add an `intentional-vuln:` comment to it. When the user adds such code themselves, suggest the comment.
- Keep the comment short and general. Do not copy scenario names, steps or other details from `local/` into it.

## 4. Never put in this public repository
- Real public or private IPs, internal hostnames, real domains, VPN peer addresses, admin URLs, AWS account IDs or ARNs.
- Lab test accounts or passwords, real credentials, keys, VPN configs, pfSense backups.
- Real alerts, incident reports, memory images, packet captures or other evidence.
- Project material from `local/`.
- Any of the above in screenshots, PR or issue attachments, commit messages or Actions logs. Do not ask the user for them either.
- Allowed: example values (`203.0.113.x`, `10.0.0.x`, `example.com`), `config.example.*`, synthetic logs (`*.log.txt`), lab detection rules.

## 5. Branches and commits
- One task, one branch, one PR. Run `git fetch origin` and branch from the latest `origin/main`.
- Branch names are `<folder>/<task>`, where `<folder>` is the top-level folder you change, or `docs/` for repository-wide files. Use lowercase letters and hyphens only; no names, student IDs or dates.
- Before creating a branch, check that no remote branch or open PR already uses the name. Never push to another person's branch without their permission. Never reuse a merged branch.
- Commit messages and PR titles use `<folder>: Korean description`, e.g. `engine: 사건 보고서 생성 기능 추가`.
- Never push to `main`, force-push, or bypass protection rules.

## 6. Uploading work
Start this procedure only when the user explicitly asks to commit, push or open a PR, for example "커밋해 줘", "PR 열어 줘" or "깃허브에 올려 줘". Each of these runs the whole procedure below, which ends with a push and a PR.
- Requests to write, summarize, organize or record something, such as "정리해 줘", "기록해 줘" or "남겨 줘", only create or edit files. Never commit, push or open a PR because of them. Put personal or progress documents in `local/`.
- If it is unclear whether the user wants the work committed or sent to GitHub, ask. Do not guess.
- Run `git fetch origin`. Check the current branch, uncommitted and untracked files, commits only on local `main`, and how far behind `origin/main` the work is. If the branch already has a PR, check its state with `gh pr view`. Summarize the state.
- Uncommitted changes on `main`: move them to a new branch with `git switch -c`.
- Commits on local `main`: move them to a new branch. Ask before resetting local `main` to `origin/main`.
- Include only this task's files. Ask about anything that looks like config, output, a personal tool file or a new top-level folder. If several tasks are mixed, ask whether to split them.
- For large changes or imported code, review with `git diff --stat` and the file list; open full diffs only where needed.
- Check the staged changes and every outgoing commit against section 4, and look for unexpected deletions, renames and large or binary files.
- Before committing, show one draft: branch name, commit message, PR title, PR body (the filled template), the files included and left out, whether the change is normal or important and why, and that a normal PR merges as soon as the check passes. Use the user's wording as given.
- Only the user's reply to that draft counts as confirmation; the request that started this procedure does not. Without a reply, stop and do not commit.
- After the user confirms, commit the approved changes locally. Fetch again and, if behind, merge `origin/main` into the clean work branch. If the merge changes the approved result, show the revised draft and get confirmation again before pushing.
- On a merge conflict, stop and explain both sides by file. The user may resolve it, ask your opinion, or ask you to resolve it. Never choose a side on your own. After resolving, show the result and the revised draft, and get confirmation again before pushing.
- Push only the work branch. Update its existing open PR or create one if needed. Do not open draft PRs. Never push without the user's confirmation. Without `gh`, give the user the PR link and body text.

## 7. Review and merge
- Normal changes: docs, UI, features and bug fixes inside one folder, rule tuning that keeps rule IDs.
- Important changes: interfaces between folders (alert fields, rule IDs, message formats), intentional vulnerabilities and test conditions, block/isolate/evidence-collection behavior, imported external code, repository settings and checks.
- `.github/**`, `AGENTS.md`, `CLAUDE.md`, `.gitignore`, `**/.gitignore`, `.gitleaks.toml` and `.gitleaksignore` require a teammate's approval.
- When unsure, treat it as important. Leave the template's "병합 구분" as "동료 검토"; change it to "일반" only for normal changes.
- Normal PRs: run `gh pr merge --auto --squash` and finish without waiting for checks.
- Important PRs and Dependabot PRs: never auto-merge. A person merges with "Squash and merge" after the required check and one teammate's approval. AI review never replaces approval.
- Before changing an existing PR, check that it is still open. If auto-merge is scheduled, run `gh pr merge --disable-auto` first. If it already merged, start a new branch from `origin/main`.
- If `gitleaks` fails, identify the failing step and the affected commit or ignored files before changing anything. Never bypass the check.
- Before cleanup, check the PR by number with `gh pr view <number> --json state,headRefOid`. Only if it is `MERGED`, the working tree is clean and the local branch tip equals `headRefOid`: switch to `main`, run `git pull --ff-only origin main`, then delete the branch with `git branch -D`. Otherwise keep it and explain why.

## 8. Tags and the lab network
- Tag a test state only after confirming the squashed `main` commit, with `git tag -a`. Push only that tag with `git push origin refs/tags/<tag>`; never `git push --tags`.
- Tags cannot be moved or deleted. If one is wrong, create a new one with a `-2` suffix.
- Never deploy to the lab automatically. Actions never reach the lab network. For a deployment request, confirm the target and what is allowed first; teammates deploy by hand.

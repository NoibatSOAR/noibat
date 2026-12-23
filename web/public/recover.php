<?php

declare(strict_types=1);
require_once __DIR__ . '/includes/config.php';

$token = isPost() ? postText('token') : ($_GET['token'] ?? '');
$token = is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token) ? $token : '';
$message = '';
if (isPost()) {
    verifyCsrf();
    if (postText('action') === 'reset') {
        $password = $_POST['password'] ?? null;
        if ($token === '') {
            $message = '재설정 링크가 유효하지 않습니다.';
        } elseif (!validNewPassword($password) || $password !== ($_POST['confirmation'] ?? null)) {
            $message = NEW_PASSWORD_MIN_BYTES . '~' . PASSWORD_MAX_BYTES . '바이트의 새 비밀번호를 같은 값으로 두 번 입력해 주세요.';
        } else {
            $changed = dbQuery(
                "UPDATE users u JOIN account_recovery r ON r.user_id = u.id
                 SET u.password = ?, r.expires_at = CURRENT_TIMESTAMP
                 WHERE r.token_hash = ? AND r.expires_at > CURRENT_TIMESTAMP AND u.status = 'active'",
                [password_hash($password, PASSWORD_DEFAULT), hash('sha256', $token)]
            )->rowCount();
            $message = $changed ? '비밀번호를 변경했습니다. 새 비밀번호로 로그인해 주세요.' : '재설정 링크가 만료되었거나 이미 사용되었습니다.';
            $token = '';
        }
    } else {
        $email = postText('email');
        $baseUrl = rtrim(getenv('TA_RECOVERY_BASE_URL') ?: '', '/');
        $sender = getenv('TA_RECOVERY_FROM') ?: '';
        if (!validAccountEmail($email)) {
            $message = '이메일 주소를 확인해 주세요.';
        } elseif (!filter_var($baseUrl, FILTER_VALIDATE_URL) || parse_url($baseUrl, PHP_URL_SCHEME) !== 'https'
            || !filter_var($sender, FILTER_VALIDATE_EMAIL)) {
            $message = '이메일 발송이 아직 설정되지 않았습니다.';
        } else {
            $message = '등록된 이메일이면 아이디와 비밀번호 재설정 안내를 받을 수 있습니다.';
            $account = dbQuery("SELECT id, username, email FROM users WHERE email = ? AND status = 'active'", [$email])->fetch();
            if ($account) {
                $newToken = bin2hex(random_bytes(32));
                $hash = hash('sha256', $newToken);
                $expiry = 'CURRENT_TIMESTAMP + INTERVAL ' . RECOVERY_TOKEN_MINUTES . ' MINUTE';
                $canRequestAgain = 'requested_at <= CURRENT_TIMESTAMP - INTERVAL ' . RECOVERY_RETRY_MINUTES . ' MINUTE';
                dbQuery(
                    "INSERT INTO account_recovery (user_id, token_hash, expires_at)
                     VALUES (?, ?, $expiry)
                     ON DUPLICATE KEY UPDATE
                         token_hash = IF($canRequestAgain, VALUES(token_hash), token_hash),
                         expires_at = IF($canRequestAgain, VALUES(expires_at), expires_at),
                         requested_at = IF($canRequestAgain, CURRENT_TIMESTAMP, requested_at)",
                    [$account['id'], $hash]
                );
                $accepted = dbQuery('SELECT user_id FROM account_recovery WHERE user_id = ? AND token_hash = ?', [$account['id'], $hash])->fetch();
                if ($accepted) {
                    $body = "아이디 " . $account['username'] . "\n\n비밀번호를 재설정하려면 "
                        . RECOVERY_TOKEN_MINUTES . "분 안에 아래 주소를 여세요.\n"
                        . $baseUrl . '/recover.php?token=' . $newToken;
                    if (!mail($account['email'], '=?UTF-8?B?' . base64_encode('음벳 아웃도어 계정 안내') . '?=', $body,
                        "From: " . $sender . "\r\nContent-Type: text/plain; charset=UTF-8")) {
                        error_log('Account recovery email was not accepted for delivery.');
                    }
                }
            }
        }
    }
}
header('Referrer-Policy: no-referrer');
$pageTitle = $token !== '' ? '비밀번호 재설정' : '아이디·비밀번호 찾기';
require __DIR__ . '/includes/header.php';
?>
<section class="shop-page shop-page-narrow bg-white">
    <h1 class="shop-page-title"><?= displayData($pageTitle) ?></h1>
    <?php if ($message !== ''): ?><p class="mb-4" role="status"><?= displayData($message) ?></p><?php endif; ?>
    <form method="post" action="recover.php" class="shop-form">
        <input type="hidden" name="csrf" value="<?= displayData(csrfToken()) ?>">
        <?php if ($token !== ''): ?>
            <input type="hidden" name="action" value="reset">
            <input type="hidden" name="token" value="<?= displayData($token) ?>">
            <div class="shop-field">
                <label for="recovery-password">새 비밀번호</label>
                <input class="shop-input" type="password" id="recovery-password"
                       name="password" autocomplete="new-password" minlength="<?= NEW_PASSWORD_MIN_BYTES ?>" maxlength="<?= PASSWORD_MAX_BYTES ?>" required>
            </div>
            <div class="shop-field">
                <label for="recovery-confirmation">새 비밀번호 확인</label>
                <input class="shop-input" type="password" id="recovery-confirmation"
                       name="confirmation" autocomplete="new-password" minlength="<?= NEW_PASSWORD_MIN_BYTES ?>" maxlength="<?= PASSWORD_MAX_BYTES ?>" required>
            </div>
            <div class="shop-actions"><button class="outdoor-action" type="submit">비밀번호 변경</button></div>
        <?php else: ?>
            <div class="shop-field">
                <label for="recovery-email">등록한 이메일</label>
                <input class="shop-input" type="email" id="recovery-email"
                       name="email" autocomplete="email" maxlength="<?= EMAIL_MAX_BYTES ?>" required>
            </div>
            <div class="shop-actions"><button class="outdoor-action" type="submit">계정 안내 이메일 보내기</button></div>
        <?php endif; ?>
    </form>
    <p class="mt-4"><a class="outdoor-reset" href="login.php">로그인으로 돌아가기</a></p>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>

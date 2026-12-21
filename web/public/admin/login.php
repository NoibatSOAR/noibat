<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/shop.php';

$error = '';
$username = '';
$admin = null;

if (isPost()) {
    verifyCsrf();

    if (postText('action') === 'logout') {
        unset($_SESSION['shop_admin_id']);
        session_regenerate_id(true);
        redirect('login.php');
    }

    $username = postText('username');
    $password = $_POST['password'] ?? null;

    // intentional-vuln: no attempt limit or lockout on admin login (A-02)
    if ($username !== '' && strlen($username) <= USERNAME_MAX_BYTES
        && is_string($password) && $password !== ''
        && strlen($password) <= PASSWORD_MAX_BYTES
    ) {
        $account = dbQuery(
            "SELECT id, password FROM users WHERE username = ? AND status = 'active'",
            [$username]
        )->fetch();

        if ($account && password_verify($password, $account['password'])
            && isShopAdmin((int) $account['id'])
        ) {
            session_regenerate_id(true);
            $_SESSION['shop_admin_id'] = (int) $account['id'];
            redirect('login.php');
        }
    }

    // Same response regardless of whether the account or admin role exists.
    http_response_code(401);
    $error = '관리자 로그인 정보를 확인해 주세요.';
} else {
    $adminId = $_SESSION['shop_admin_id'] ?? null;

    if (is_int($adminId)) {
        $admin = dbQuery(
            "SELECT username FROM users WHERE id = ? AND status = 'active'",
            [$adminId]
        )->fetch() ?: null;

        if ($admin === null || !isShopAdmin($adminId)) {
            unset($_SESSION['shop_admin_id']);
            $admin = null;
        }
    }
}
?>
<!doctype html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <title>관리자 로그인</title>
</head>
<body>
<main>
    <h1>관리자 로그인</h1>

    <?php if ($admin !== null): ?>
        <p><?= displayData($admin['username']) ?>님, 관리자 로그인 완료</p>
        <form method="post" action="login.php">
            <input type="hidden" name="csrf" value="<?= displayData(csrfToken()) ?>">
            <button type="submit" name="action" value="logout">관리자 로그아웃</button>
        </form>
    <?php else: ?>
        <?php if ($error !== ''): ?>
            <p role="alert"><?= displayData($error) ?></p>
        <?php endif; ?>

        <form method="post" action="login.php">
            <input type="hidden" name="csrf" value="<?= displayData(csrfToken()) ?>">
            <label>아이디
                <input name="username" autocomplete="username"
                       maxlength="<?= USERNAME_MAX_BYTES ?>"
                       value="<?= displayData($username) ?>" required>
            </label>
            <label>비밀번호
                <input type="password" name="password"
                       autocomplete="current-password" required>
            </label>
            <button type="submit">관리자 로그인</button>
        </form>
    <?php endif; ?>
</main>
</body>
</html>

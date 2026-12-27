<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/shop.php';

$brand = require __DIR__ . '/../includes/brand.php';
$error = '';
$username = '';
$visitor = currentUser();
$isAdmin = $visitor !== null && ($_SESSION['admin_login'] ?? null) === true
    && isShopAdmin((int) $visitor['id']);

if (isPost()) {
    verifyCsrf();

    $username = postText('username');
    $password = $_POST['password'] ?? null;

    // intentional-vuln: no attempt limit or lockout on admin login
    if ($username !== '' && strlen($username) <= USERNAME_MAX_BYTES
        && is_string($password) && $password !== ''
        && strlen($password) <= PASSWORD_MAX_BYTES
    ) {
        $account = dbQuery(
            "SELECT id, password FROM users WHERE username = ? AND status = 'active'",
            [$username]
        )->fetch();

        $passwordOk = false;
        if ($account && ($passwordOk = password_verify($password, $account['password']))
            && isShopAdmin((int) $account['id'])
        ) {
            session_regenerate_id(true);
            $_SESSION = ['user_id' => (int) $account['id'], 'admin_login' => true];
            noibat_log('login_ok', $username, ['account_id' => (int) $account['id'], 'admin' => true]);
            redirect('../mypage.php?admin=1');
        }
        // The reason goes to the log only; the response stays the same for every failure.
        noibat_log('login_fail', null, [
            'target' => $username,
            'reason' => !$account ? 'no_such_user' : ($passwordOk ? 'not_admin' : 'bad_credentials'),
            'admin' => true,
        ]);
    } else {
        // Empty or over-long input fails before the account is looked up.
        noibat_log('login_fail', null, ['target' => $username, 'reason' => 'invalid_input', 'admin' => true]);
    }

    // Same response regardless of whether the account or admin role exists.
    http_response_code(401);
    $error = '관리자 로그인 정보를 확인해 주세요.';
}

$pageTitle = '관리자 로그인';
?>
<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= displayData($pageTitle) ?> · <?= displayData($brand['name']) ?></title>
    <link rel="stylesheet" crossorigin href="https://cdn.jsdelivr.net/gh/orioncactus/pretendard@v1.3.9/dist/web/static/pretendard.min.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@700;800&amp;display=swap">
    <link rel="stylesheet" href="../assets/shop.css">
    <link rel="stylesheet" href="../assets/outdoor.css?v=<?= (int) @filemtime(__DIR__ . '/../assets/outdoor.css') ?>">
</head>
<body class="min-h-screen bg-gray-50 text-gray-900">
<header class="outdoor-header">
    <nav class="outdoor-wrap outdoor-nav" aria-label="주 메뉴">
        <a class="outdoor-brand" href="../index.php"><?= displayData($brand['name']) ?></a>
        <div class="outdoor-nav-links">
            <a href="../index.php?view=all#products">전체 상품</a>
            <a href="../index.php#categories-heading">카테고리</a>
            <a href="../cart.php">장바구니</a>
            <?php if ($visitor): ?>
                <a href="../orders.php">주문 내역</a>
                <a href="../mypage.php">마이페이지</a>
            <?php endif; ?>
            <a href="../inquiry.php">1:1 문의</a>
            <?php if ($visitor): ?>
                <form method="post" action="../login.php">
                    <input type="hidden" name="csrf" value="<?= displayData(csrfToken()) ?>">
                    <button name="action" value="logout">로그아웃</button>
                </form>
            <?php else: ?>
                <a href="../login.php">로그인</a>
            <?php endif; ?>
        </div>
    </nav>
</header>
<main>
<section class="shop-page shop-page-narrow bg-white">
    <h1 class="shop-page-title">관리자 로그인</h1>
    <?php if ($error !== ''): ?>
        <p role="alert" class="mb-4 rounded-lg bg-red-50 p-3 text-red-800"><?= displayData($error) ?></p>
    <?php endif; ?>
    <?php if ($isAdmin && !isPost()): ?>
        <p role="status" class="mb-4"><?= displayData($visitor['username']) ?>님은 이미 관리자로 로그인되어 있습니다.</p>
        <div class="shop-actions">
            <a class="outdoor-action" href="../mypage.php?admin=1">관리자 현황</a>
        </div>
    <?php else: ?>
        <form method="post" action="login.php" class="shop-form">
            <input type="hidden" name="csrf" value="<?= displayData(csrfToken()) ?>">
            <div class="shop-field">
                <label for="admin-username">아이디</label>
                <input class="shop-input" id="admin-username" name="username" autocomplete="username"
                       maxlength="<?= USERNAME_MAX_BYTES ?>" required value="<?= displayData($username) ?>">
            </div>
            <div class="shop-field">
                <label for="admin-password">비밀번호</label>
                <input class="shop-input" id="admin-password" type="password" name="password"
                       autocomplete="current-password" required>
            </div>
            <div class="shop-actions">
                <button class="outdoor-action" type="submit">관리자 로그인</button>
            </div>
        </form>
    <?php endif; ?>
</section>
</main>
<footer class="outdoor-footer">
    <div class="outdoor-wrap"><?= displayData($brand['name']) ?></div>
</footer>
</body>
</html>

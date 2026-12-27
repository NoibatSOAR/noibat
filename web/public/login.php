<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/config.php';

$error = '';
$username = '';
$productId = filter_input(INPUT_GET, 'product', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$loginDestinations = ['cart' => 'cart.php', 'orders' => 'orders.php', 'account' => 'mypage.php'];
$next = $_GET['next'] ?? '';
$next = is_string($next) && isset($loginDestinations[$next]) ? $next : '';
$loginUrl = $productId ? 'login.php?product=' . $productId : ($next !== '' ? 'login.php?next=' . $next : 'login.php');
$afterLogin = $productId ? 'product.php?id=' . $productId : ($loginDestinations[$next] ?? 'mypage.php');
if (isPost()) {
    verifyCsrf();

    if (postText('action') === 'logout') {
        if (isset($_SESSION['user_id'])) {
            // Logging out must keep working without the database, so user is null when the name cannot be read.
            try {
                $logoutUser = currentUser()['username'] ?? null;
            } catch (Throwable $problem) {
                $logoutUser = null;
            }
            noibat_log('logout', $logoutUser, [
                'account_id' => (int) $_SESSION['user_id'],
                'admin' => ($_SESSION['admin_login'] ?? null) === true,
            ]);
        }
        $_SESSION = [];
        session_regenerate_id(true);
        redirect('index.php');
    }

    $username = postText('username');
    $password = $_POST['password'] ?? null;
    // intentional-vuln: no attempt limit or lockout on login
    if ($username !== '' && is_string($password) && $password !== '' && strlen($password) <= PASSWORD_MAX_BYTES) {
        // intentional-vuln: user input concatenated into SQL
        $account = dbQuery(
            "SELECT id, password FROM users WHERE username = '$username' AND status = 'active'"
        )->fetch();
        // Unknown usernames are checked against a dummy hash so the message and response time stay the same.
        $passwordHash = $account['password'] ?? '$2y$10$IkZ7VEKzFSdeQO8C1k9Gi.FtNHvQMqy723KwXn8u6L3jlH1jPmiZq';
        if (password_verify($password, $passwordHash) && $account) {
            session_regenerate_id(true);
            $_SESSION = ['user_id' => (int) $account['id']];
            // account_id shows the account actually entered, whatever was typed as the username.
            noibat_log('login_ok', $username, ['account_id' => (int) $account['id'], 'admin' => false]);
            redirect($afterLogin);
        }
        // The reason goes to the log only; the page shows the same message for both.
        noibat_log('login_fail', null, [
            'target' => $username,
            'reason' => $account ? 'bad_credentials' : 'no_such_user',
            'admin' => false,
        ]);
    } else {
        // Empty or over-long input fails before the account is looked up.
        noibat_log('login_fail', null, ['target' => $username, 'reason' => 'invalid_input', 'admin' => false]);
    }
    if ($error === '') {
        $error = '아이디와 비밀번호를 확인해 주세요.';
    }
}

if (currentUser()) {
    redirect($afterLogin);
}
$registrationComplete = !empty($_SESSION['registration_complete']);
unset($_SESSION['registration_complete']);
$pageTitle = '로그인';
require __DIR__ . '/includes/header.php';
?>
<section class="shop-page shop-page-narrow bg-white">
    <h1 class="shop-page-title">로그인</h1>
    <?php if ($registrationComplete): ?>
        <p role="status" class="mb-4 rounded-lg bg-green-50 p-3 text-green-800">회원가입이 완료됐습니다. 새 계정으로 로그인해 주세요.</p>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <p role="alert" class="mb-4 rounded-lg bg-red-50 p-3 text-red-800"><?= displayData($error) ?></p>
    <?php endif; ?>
    <?php if ($next === 'cart' || $next === 'orders'): ?>
        <p class="mb-4">장바구니와 주문 내역은 로그인 후 이용할 수 있습니다.</p>
    <?php endif; ?>
    <form method="post" action="<?= displayData($loginUrl) ?>" class="shop-form">
        <input type="hidden" name="csrf" value="<?= displayData(csrfToken()) ?>">
        <div class="shop-field">
            <label for="username">아이디</label>
            <input class="shop-input" id="username"
                   name="username" autocomplete="username" required value="<?= displayData($username) ?>">
        </div>
        <div class="shop-field">
            <label for="password">비밀번호</label>
            <input class="shop-input" id="password"
                   type="password" name="password" autocomplete="current-password" required>
        </div>
        <div class="shop-actions">
            <button class="outdoor-action" type="submit">로그인</button>
            <a class="outdoor-action" href="register.php">회원가입</a>
            <a class="outdoor-action" href="recover.php">아이디·비밀번호 찾기</a>
        </div>
    </form>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>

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
        if (!$account) {
            // intentional-vuln: distinct error message reveals which usernames exist
            $error = '존재하지 않는 아이디입니다.';
        } elseif (!password_verify($password, $account['password'])) {
            $error = '비밀번호가 올바르지 않습니다.';
        } else {
            // intentional-vuln: session id is not regenerated after login
            $_SESSION = ['user_id' => (int) $account['id']];
            redirect($afterLogin);
        }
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

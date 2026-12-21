<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/config.php';

if (currentUser()) {
    redirect('mypage.php');
}

$error = '';
$username = '';
$email = '';
if (isPost()) {
    verifyCsrf();
    $username = postText('username');
    $email = postText('email');
    $password = $_POST['password'] ?? null;
    $confirmation = $_POST['password_confirmation'] ?? null;

    if (!preg_match('/^[a-zA-Z0-9_.-]{1,' . USERNAME_MAX_BYTES . '}$/D', $username)) {
        $error = '아이디에는 영문, 숫자, 밑줄(_), 마침표(.), 하이픈(-)을 사용할 수 있습니다.';
    } elseif (!validAccountEmail($email)) {
        $error = '올바른 이메일 주소를 입력해 주세요.';
    } elseif (!validNewPassword($password) || str_contains($password, "\0")) {
        $error = '비밀번호는 영문·숫자 기준 ' . NEW_PASSWORD_MIN_BYTES
            . '~' . PASSWORD_MAX_BYTES . '자 길이로 입력해 주세요.';
    } elseif ($password !== $confirmation) {
        $error = '비밀번호 확인이 일치하지 않습니다.';
    } else {
        try {
            dbQuery(
                'INSERT INTO users (username, email, password) VALUES (?, ?, ?)',
                [$username, $email, password_hash($password, PASSWORD_DEFAULT)]
            );
            $_SESSION['registration_complete'] = true;
            redirect('login.php');
        } catch (PDOException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                $error = '이미 사용 중인 아이디 또는 이메일입니다.';
            } else {
                error_log('Customer registration failed (SQLSTATE ' . $exception->getCode() . ').');
                http_response_code(503);
                $error = '지금은 회원가입을 처리할 수 없습니다. 잠시 후 다시 시도해 주세요.';
            }
        }
    }
}

$pageTitle = '회원가입';
require __DIR__ . '/includes/header.php';
?>
<section class="shop-page shop-page-narrow bg-white">
    <h1 class="shop-page-title">회원가입</h1>
    <?php if ($error !== ''): ?>
        <p role="alert" class="mb-4 rounded-lg bg-red-50 p-3 text-red-800"><?= displayData($error) ?></p>
    <?php endif; ?>
    <form method="post" action="register.php" class="shop-form">
        <input type="hidden" name="csrf" value="<?= displayData(csrfToken()) ?>">
        <div class="shop-field">
            <label for="username">아이디</label>
            <input class="shop-input" id="username" name="username" maxlength="<?= USERNAME_MAX_BYTES ?>"
                   autocomplete="username" required value="<?= displayData($username) ?>">
        </div>
        <div class="shop-field">
            <label for="email">이메일</label>
            <input class="shop-input" id="email" type="email" name="email" maxlength="<?= EMAIL_MAX_BYTES ?>"
                   autocomplete="email" required value="<?= displayData($email) ?>">
        </div>
        <div class="shop-field">
            <label for="password">비밀번호</label>
            <input class="shop-input" id="password" type="password" name="password"
                   minlength="<?= NEW_PASSWORD_MIN_BYTES ?>" maxlength="<?= PASSWORD_MAX_BYTES ?>"
                   autocomplete="new-password" aria-describedby="password-hint" required>
            <p id="password-hint">영문·숫자 기준 <?= NEW_PASSWORD_MIN_BYTES ?>~<?= PASSWORD_MAX_BYTES ?>자</p>
        </div>
        <div class="shop-field">
            <label for="password-confirmation">비밀번호 확인</label>
            <input class="shop-input" id="password-confirmation" type="password" name="password_confirmation"
                   autocomplete="new-password" required>
        </div>
        <div class="shop-actions">
            <button class="outdoor-action" type="submit">회원가입</button>
            <a class="outdoor-action" href="login.php">로그인</a>
        </div>
    </form>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>

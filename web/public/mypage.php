<?php

declare(strict_types=1);
require_once __DIR__ . '/includes/shop.php';

if (($_GET['admin'] ?? null) === '1') {
    $admin = currentUser();
    if ($admin === null) {
        redirect('admin/login.php');
    }
    if (!isShopAdmin((int) $admin['id'])) {
        http_response_code(403);
        exit('관리자 권한이 필요합니다.');
    }
    if (($_SESSION['admin_login'] ?? null) !== true) {
        redirect('admin/login.php');
    }
    $productCount = (int) dbQuery("SELECT COUNT(*) FROM products WHERE status = 'active'")->fetchColumn();
    $pendingOrderCount = (int) dbQuery("SELECT COUNT(*) FROM orders WHERE status = 'pending'")->fetchColumn();
    $pageTitle = '관리자 현황';
    require __DIR__ . '/includes/header.php';
    ?>
    <section class="shop-page bg-white">
        <h1 class="shop-page-title">관리자 현황</h1>
        <dl class="shop-form">
            <div class="shop-field"><dt class="shop-field-label">판매 중인 상품</dt><dd><?= $productCount ?>개</dd></div>
            <div class="shop-field"><dt class="shop-field-label">접수 상태인 주문</dt><dd><?= $pendingOrderCount ?>건</dd></div>
        </dl>
        <p class="mt-4"><a class="outdoor-reset" href="mypage.php">마이페이지로 돌아가기</a></p>
    </section>
    <?php
    require __DIR__ . '/includes/footer.php';
    return;
}
$user = requireUser('account');
$isAdmin = isShopAdmin((int) $user['id']);
$name = $user['full_name'] ?? '';
$shipping = profileShipping($user['address'] ?? '');
$address = $shipping['address'];
$phone = $shipping['phone'];
$error = '';
$passwordError = '';
$passwordSaved = $_SESSION['password_saved'] ?? false;
unset($_SESSION['password_saved']);
$passwordPost = isPost() && postText('action') === 'change_password';
$showPassword = $passwordPost || ($_GET['password'] ?? null) === '1';
$editing = (isPost() && !$passwordPost) || ($_GET['edit'] ?? null) === '1';
if (isPost()) {
    verifyCsrf();
}
if ($passwordPost) {
    $current = $_POST['current_password'] ?? null;
    $new = $_POST['new_password'] ?? null;
    $confirmation = $_POST['new_password_confirmation'] ?? null;
    $account = dbQuery("SELECT password FROM users WHERE id = ? AND status = 'active'", [$user['id']])->fetch();
    if (!is_string($current) || $current === '' || strlen($current) > PASSWORD_MAX_BYTES || strpos($current, "\0") !== false
        || !$account || !password_verify($current, $account['password'])
    ) {
        $passwordError = '현재 비밀번호를 확인해 주세요.';
    } elseif (!validNewPassword($new)) {
        $passwordError = '새로운 비밀번호를 ' . NEW_PASSWORD_MIN_BYTES . '~' . PASSWORD_MAX_BYTES
            . '바이트로 입력해 주세요. 영문·숫자는 한 글자가 1바이트입니다.';
    } elseif ($new !== $confirmation) {
        $passwordError = '새로운 비밀번호와 확인란이 일치하지 않습니다.';
    } elseif ($new === $current) {
        $passwordError = '현재 비밀번호와 다른 비밀번호를 입력해 주세요.';
    } else {
        $changed = dbQuery(
            "UPDATE users SET password = ? WHERE id = ? AND status = 'active' AND BINARY password = ?",
            [password_hash($new, PASSWORD_DEFAULT), $user['id'], $account['password']]
        )->rowCount();
        if ($changed) {
            session_regenerate_id(true);
            unset($_SESSION['csrf']);
            $_SESSION['password_saved'] = true;
            redirect('mypage.php');
        }
        $passwordError = '현재 비밀번호를 다시 확인해 주세요.';
    }
}
if (isPost() && !$passwordPost) {
    $name = postText('full_name');
    $address = postText('address');
    $phone = postText('phone');
    if (!preg_match('/^.{1,' . SHIPPING_NAME_MAX_CHARS . '}$/us', $name)
        || !preg_match('/^.{0,' . SHIPPING_ADDRESS_MAX_CHARS . '}$/us', $address)
    ) {
        $error = '이름은 ' . SHIPPING_NAME_MAX_CHARS . '자, 배송지는 ' . SHIPPING_ADDRESS_MAX_CHARS . '자 이내로 입력해 주세요.';
    } elseif ($phone !== '' && !validShippingPhone($phone)) {
        $error = '연락처를 확인해 주세요.';
    } else {
        dbQuery('UPDATE users SET full_name = ?, address = ? WHERE id = ?', [$name, shippingProfileValue($phone, $address), $user['id']]);
        $_SESSION['profile_saved'] = true;
        redirect('mypage.php');
    }
}
$saved = $_SESSION['profile_saved'] ?? false;
unset($_SESSION['profile_saved']);
$pageTitle = '마이페이지';
require __DIR__ . '/includes/header.php';
?>
<section class="shop-page bg-white">
    <h1 class="shop-page-title">마이페이지</h1>
    <h2 class="shop-section-title">주문자 정보</h2>
    <?php if ($passwordSaved): ?><p class="mb-4" role="status">비밀번호를 변경했습니다.</p><?php endif; ?>
    <?php if ($saved): ?><p class="mb-4" role="status">주문자 정보를 저장했습니다.</p><?php endif; ?>
    <?php if ($error !== ''): ?><p class="mb-4 text-red-800" role="alert"><?= displayData($error) ?></p><?php endif; ?>
    <?php if ($editing): ?>
    <form method="post" action="mypage.php" class="shop-form">
        <input type="hidden" name="csrf" value="<?= displayData(csrfToken()) ?>">
        <div class="shop-field">
            <p class="shop-field-label">아이디</p>
            <p><?= displayData($user['username']) ?></p>
        </div>
        <div class="shop-field">
            <label for="full-name">이름</label>
            <input class="shop-input" id="full-name" name="full_name"
                   autocomplete="name" maxlength="<?= SHIPPING_NAME_MAX_CHARS ?>" required value="<?= displayData($name) ?>">
        </div>
        <div class="shop-field">
            <label for="profile-phone">기본 연락처</label>
            <input class="shop-input" id="profile-phone" type="tel"
                   name="phone" autocomplete="tel" maxlength="<?= SHIPPING_PHONE_MAX_CHARS ?>" value="<?= displayData($phone) ?>">
        </div>
        <div class="shop-field">
            <label for="profile-address">기본 배송지</label>
            <textarea class="shop-input" id="profile-address" name="address"
                      autocomplete="street-address" maxlength="<?= SHIPPING_ADDRESS_MAX_CHARS ?>" rows="3"><?= displayData($address) ?></textarea>
        </div>
        <div class="shop-actions">
            <a class="outdoor-reset" href="mypage.php">취소</a>
            <button class="outdoor-action" type="submit">정보 저장</button>
        </div>
    </form>
    <?php else: ?>
        <div class="shop-form">
            <dl class="shop-form">
                <div class="shop-field"><dt class="shop-field-label">아이디</dt><dd><?= displayData($user['username']) ?></dd></div>
                <div class="shop-field"><dt class="shop-field-label">이름</dt><dd><?= displayData($name !== '' ? $name : '등록된 이름이 없습니다.') ?></dd></div>
                <?php if ($phone !== ''): ?><div class="shop-field"><dt class="shop-field-label">기본 연락처</dt><dd><?= displayData($phone) ?></dd></div><?php endif; ?>
                <div class="shop-field"><dt class="shop-field-label">기본 배송지</dt><dd><?= $address !== '' ? nl2br(displayData($address)) : '등록된 배송지가 없습니다.' ?></dd></div>
            </dl>
            <div class="shop-actions">
                <?php if ($isAdmin): ?><a class="outdoor-reset" href="mypage.php?admin=1">관리자 현황</a><?php endif; ?>
                <a class="outdoor-reset" href="mypage.php?password=1#password-dialog">비밀번호 변경</a>
                <a class="outdoor-action" href="mypage.php?edit=1">정보 수정</a>
            </div>
        </div>
    <?php endif; ?>
</section>
<dialog class="outdoor-dialog shop-password-dialog" id="password-dialog" aria-labelledby="password-title"<?= $showPassword ? ' open' : '' ?>>
    <h2 class="shop-section-title" id="password-title">비밀번호 변경</h2>
    <?php if ($passwordError !== ''): ?><p class="mb-4 rounded-lg bg-red-50 p-3 text-red-800" role="alert"><?= displayData($passwordError) ?></p><?php endif; ?>
    <form method="post" action="mypage.php?password=1" class="shop-form">
        <input type="hidden" name="csrf" value="<?= displayData(csrfToken()) ?>">
        <input type="hidden" name="action" value="change_password">
        <div class="shop-field">
            <label for="current-password">현재 비밀번호</label>
            <input class="shop-input" id="current-password" type="password"
                   name="current_password" autocomplete="current-password" maxlength="<?= PASSWORD_MAX_BYTES ?>" required autofocus>
        </div>
        <div class="shop-field">
            <label for="new-password">새로운 비밀번호</label>
            <input class="shop-input" id="new-password" type="password"
                   name="new_password" autocomplete="new-password" maxlength="<?= PASSWORD_MAX_BYTES ?>" required aria-describedby="new-password-hint">
            <p id="new-password-hint" class="shop-meta"><?= NEW_PASSWORD_MIN_BYTES ?>~<?= PASSWORD_MAX_BYTES ?>바이트. 영문과 숫자는 한 글자가 1바이트입니다.</p>
        </div>
        <div class="shop-field">
            <label for="new-password-confirmation">새로운 비밀번호 확인</label>
            <input class="shop-input" id="new-password-confirmation" type="password"
                   name="new_password_confirmation" autocomplete="new-password" maxlength="<?= PASSWORD_MAX_BYTES ?>" required>
        </div>
        <div class="shop-actions">
            <a class="outdoor-reset" href="mypage.php">취소</a>
            <button class="outdoor-action" type="submit">변경하기</button>
        </div>
    </form>
</dialog>
<script>
    const passwordDialog = document.getElementById('password-dialog');
    if (passwordDialog.open && typeof passwordDialog.showModal === 'function') {
        passwordDialog.removeAttribute('open');
        passwordDialog.showModal();
    }
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>

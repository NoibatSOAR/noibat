<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/config.php';

$error = '';
$username = '';
if (isPost()) {
    verifyCsrf();

    if (postText('action') === 'logout') {
        $_SESSION = [];
        session_regenerate_id(true);
        redirect('index.php');
    }

    $username = postText('username');
    $password = $_POST['password'] ?? null;
    if ($username !== '' && strlen($username) <= 50 && is_string($password)
        && $password !== '' && strlen($password) <= 72
    ) {
        $account = dbQuery(
            "SELECT id, password FROM users WHERE username = ? AND status = 'active'",
            [$username]
        )->fetch();
        if ($account && password_verify($password, $account['password'])) {
            session_regenerate_id(true);
            $_SESSION = ['user_id' => (int) $account['id']];
            redirect('index.php');
        }
    }
    $error = 'Check your username and password.';
}

if (currentUser()) {
    redirect('index.php');
}
$pageTitle = 'Login';
require __DIR__ . '/includes/header.php';
?>
<section class="mx-auto my-12 max-w-md rounded-2xl bg-white p-8 shadow-xl">
    <h1 class="mb-6 text-3xl font-bold text-gray-900">Login</h1>
    <?php if ($error !== ''): ?>
        <p role="alert" class="mb-4 rounded-lg bg-red-50 p-3 text-red-800"><?= displayData($error) ?></p>
    <?php endif; ?>
    <form method="post" action="login.php" class="space-y-4">
        <input type="hidden" name="csrf" value="<?= displayData(csrfToken()) ?>">
        <div>
            <label class="mb-1 block font-semibold" for="username">Username</label>
            <input class="w-full rounded-lg border border-gray-300 px-3 py-2" id="username"
                   name="username" maxlength="50" autocomplete="username" required value="<?= displayData($username) ?>">
        </div>
        <div>
            <label class="mb-1 block font-semibold" for="password">Password</label>
            <input class="w-full rounded-lg border border-gray-300 px-3 py-2" id="password"
                   type="password" name="password" autocomplete="current-password" required>
        </div>
        <button class="w-full rounded-lg bg-blue-600 px-4 py-3 font-semibold text-white" type="submit">Log in</button>
    </form>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>

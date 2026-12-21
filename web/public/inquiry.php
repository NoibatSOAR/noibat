<?php

declare(strict_types=1);
require_once __DIR__ . '/includes/config.php';

$user = currentUser();
$error = '';
$subject = '';
$message = '';
if (isPost()) {
    $user = requireUser();
    verifyCsrf();
    $subject = postText('subject');
    $message = postText('message');
    if (!preg_match('/^.{1,' . INQUIRY_SUBJECT_MAX_CHARS . '}$/us', $subject)
        || !preg_match('/^.{1,' . INQUIRY_MESSAGE_MAX_CHARS . '}$/us', $message)
    ) {
        $error = '제목은 ' . number_format(INQUIRY_SUBJECT_MAX_CHARS) . '자, 내용은 '
            . number_format(INQUIRY_MESSAGE_MAX_CHARS) . '자 이내로 입력해 주세요.';
    } else {
        dbQuery('INSERT INTO customer_inquiries (user_id, subject, message) VALUES (?, ?, ?)', [$user['id'], $subject, $message]);
        $_SESSION['inquiry_submitted'] = true;
        redirect('inquiry.php');
    }
}
$submitted = $_SESSION['inquiry_submitted'] ?? false;
unset($_SESSION['inquiry_submitted']);
$inquiries = $user ? dbQuery(
    'SELECT subject, message, created_at FROM customer_inquiries WHERE user_id = ? ORDER BY id DESC LIMIT 50',
    [$user['id']]
)->fetchAll() : [];
$pageTitle = '1:1 문의';
require __DIR__ . '/includes/header.php';
?>
<section class="shop-page bg-white">
    <h1 class="shop-page-title">1:1 문의</h1>
    <?php if (!$user): ?>
        <div class="shop-form">
            <p>로그인 후 문의를 등록할 수 있습니다.</p>
            <div class="shop-actions"><a class="outdoor-action" href="login.php">로그인</a></div>
        </div>
    <?php else: ?>
        <?php if ($submitted): ?><p class="mb-4" role="status">문의가 접수되었습니다.</p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="mb-4 text-red-800" role="alert"><?= displayData($error) ?></p><?php endif; ?>
        <form method="post" action="inquiry.php" class="shop-form">
            <input type="hidden" name="csrf" value="<?= displayData(csrfToken()) ?>">
            <div class="shop-field">
                <label for="inquiry-subject">제목</label>
                <input class="shop-input" id="inquiry-subject" name="subject"
                       maxlength="<?= INQUIRY_SUBJECT_MAX_CHARS ?>" required value="<?= displayData($subject) ?>">
            </div>
            <div class="shop-field">
                <label for="inquiry-message">문의 내용</label>
                <textarea class="shop-input" id="inquiry-message" name="message"
                          maxlength="<?= INQUIRY_MESSAGE_MAX_CHARS ?>" rows="5" required><?= displayData($message) ?></textarea>
            </div>
            <div class="shop-actions"><button class="outdoor-action" type="submit">문의 등록</button></div>
        </form>
        <section class="shop-inquiry-history" aria-labelledby="inquiry-history-title">
            <h2 class="shop-section-title" id="inquiry-history-title">내 문의 내역</h2>
            <?php if (!$inquiries): ?><p class="shop-inquiry-empty">등록한 문의가 없습니다.</p><?php endif; ?>
            <?php foreach ($inquiries as $inquiry): ?>
                <details class="shop-inquiry-entry">
                    <summary><span class="shop-item-title"><?= displayData($inquiry['subject']) ?></span> <time class="shop-meta"><?= displayData($inquiry['created_at']) ?></time></summary>
                    <p class="mt-3"><?= nl2br(displayData($inquiry['message'])) ?></p>
                </details>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>

<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/shop.php';

$user = requireUser('orders');
$error = '';
if (isPost()) {
    verifyCsrf();
    $orderId = filter_var(postText('cancel_order'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    try {
        if ($orderId === false) {
            throw new DomainException('취소할 주문을 확인해 주세요.');
        }
        cancelOrder((int) $user['id'], $orderId);
        $_SESSION['order_cancelled'] = true;
        redirect('orders.php');
    } catch (DomainException $problem) {
        $error = $problem->getMessage();
    }
}
$cancelled = $_SESSION['order_cancelled'] ?? false;
unset($_SESSION['order_cancelled']);

$sort = is_string($_GET['sort'] ?? null) && trim($_GET['sort']) !== '' ? $_GET['sort'] : 'o.id DESC';
// intentional-vuln: user input concatenated into ORDER BY
$rows = dbQuery(
    'SELECT o.id, o.order_number, o.status, o.payment_status, o.created_at, o.total_amount, o.shipping_address,
            i.product_name, i.quantity, i.subtotal
     FROM orders o LEFT JOIN order_items i ON i.order_id = o.id
     WHERE o.user_id = ? ORDER BY ' . $sort . ', i.id',
    [$user['id']]
)->fetchAll();

$detail = null;
$detailId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if ($detailId !== false && $detailId !== null) {
    $detail = dbQuery(
        'SELECT o.id, o.user_id, o.order_number, o.status, o.payment_status, o.total_amount, o.shipping_address, o.created_at
         FROM orders o WHERE o.id = ? AND o.user_id = ?',
        [$detailId, $user['id']]
    )->fetch() ?: null;
    if ($detail === null) {
        // Another member's order looks like a missing one on the page, so the attempt is recorded here.
        $ownerId = dbQuery('SELECT user_id FROM orders WHERE id = ?', [$detailId])->fetchColumn();
        if ($ownerId !== false) {
            noibat_log('idor_access', $user['username'], [
                'order_id' => $detailId,
                'owner_id' => (int) $ownerId,
                'success' => false,
            ]);
        }
    }
}

$orders = [];
foreach ($rows as $row) {
    if (!isset($orders[$row['id']])) {
        $orders[$row['id']] = ['summary' => $row, 'items' => []];
    }
    if ($row['product_name'] !== null) {
        $orders[$row['id']]['items'][] = $row;
    }
}
$placedOrder = $_SESSION['placed_order'] ?? null;
unset($_SESSION['placed_order']);

$orderStages = ['pending' => '주문 접수', 'processing' => '상품 준비 중', 'shipped' => '배송 중', 'delivered' => '배송 완료'];
$paymentLabels = ['pending' => '결제 대기', 'paid' => '결제 완료', 'failed' => '결제 실패'];
$pageTitle = '주문 내역';
require __DIR__ . '/includes/header.php';
?>
<section class="shop-page bg-white">
    <h1 class="shop-page-title">주문 내역</h1>
    <?php if ($error !== ''): ?><p role="alert" class="mb-4 rounded-lg bg-red-50 p-3 text-red-800"><?= displayData($error) ?></p><?php endif; ?>
    <?php if ($cancelled): ?><p role="status" class="mb-5 rounded-lg bg-green-50 p-4 text-green-800">주문을 취소했습니다.</p><?php endif; ?>
    <?php if ($placedOrder): ?>
        <ol class="shop-checkout-steps" aria-label="구매 진행 단계">
            <li>장바구니</li><li>배송지 입력</li><li aria-current="step">주문 완료</li>
        </ol>
        <p role="status" class="mb-5 rounded-lg bg-green-50 p-4 text-green-800">
            주문 <?= displayData($placedOrder) ?>이 접수되었습니다.
        </p>
    <?php endif; ?>
    <p class="mb-4 shop-meta">
        정렬:
        <a class="outdoor-reset" href="orders.php?sort=o.id+DESC">최신순</a> ·
        <a class="outdoor-reset" href="orders.php?sort=o.id+ASC">오래된순</a> ·
        <a class="outdoor-reset" href="orders.php?sort=o.total_amount+DESC">금액순</a>
    </p>
    <?php if ($detail): ?>
        <article class="shop-order-card shop-divider-row mb-6">
            <h2 class="shop-item-title">주문 <?= displayData($detail['order_number']) ?></h2>
            <p class="shop-meta">고객 #<?= (int) $detail['user_id'] ?> · <?= displayData($orderStages[$detail['status']] ?? $detail['status']) ?></p>
            <p class="mt-2">배송지: <?= nl2br(displayData($detail['shipping_address'] ?? '')) ?></p>
            <p class="mt-2 shop-money">합계 <?= formatCurrency($detail['total_amount']) ?></p>
        </article>
    <?php endif; ?>
    <?php if ($orders === []): ?>
        <p>주문 내역이 없습니다.</p>
    <?php endif; ?>
    <div class="shop-order-list shop-divider-list">
        <?php foreach ($orders as $order): $summary = $order['summary']; ?>
            <article class="shop-order-card shop-divider-row">
                <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
                    <h2 class="shop-item-title"><a href="orders.php?id=<?= (int) $summary['id'] ?>"><?= displayData($summary['order_number']) ?></a></h2>
                    <time class="shop-meta"><?= displayData($summary['created_at']) ?></time>
                </div>
                <p class="shop-order-payment">결제 상태 <strong><?= displayData($paymentLabels[$summary['payment_status']] ?? '상태 확인 중') ?></strong></p>
                <?php if ($summary['status'] === 'cancelled'): ?>
                    <p class="shop-order-cancelled">주문 취소</p>
                <?php else: ?>
                    <ol class="shop-order-stages" aria-label="주문·배송 진행 단계">
                        <?php foreach ($orderStages as $status => $label): ?>
                            <li<?= $status === $summary['status'] ? ' aria-current="step"' : '' ?>><?= displayData($label) ?></li>
                        <?php endforeach; ?>
                    </ol>
                <?php endif; ?>
                <ul class="shop-divider-list">
                    <?php foreach ($order['items'] as $item): ?>
                        <li class="shop-item-grid shop-divider-row">
                            <span class="shop-item-name"><?= displayData($item['product_name']) ?></span>
                            <span>× <?= (int) $item['quantity'] ?></span>
                            <strong class="shop-money"><?= formatCurrency($item['subtotal']) ?></strong>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <p class="shop-divider-summary text-right shop-money">합계 <?= formatCurrency($summary['total_amount']) ?></p>
                <?php if (trim($summary['shipping_address'] ?? '') !== ''): ?>
                    <?php /* intentional-vuln: unescaped stored output */ ?>
                    <p class="mt-4 shop-order-address"><strong>배송지</strong> <?= nl2br($summary['shipping_address']) ?></p>
                <?php endif; ?>
                <?php if (canCancelOrder($summary['status'], $summary['payment_status'])): ?>
                    <form method="post" action="orders.php" class="shop-actions mt-4">
                        <input type="hidden" name="csrf" value="<?= displayData(csrfToken()) ?>">
                        <button class="shop-row-remove" type="submit" name="cancel_order" value="<?= (int) $summary['id'] ?>">주문 취소</button>
                    </form>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>

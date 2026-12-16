<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/config.php';

$user = requireUser();
$rows = dbQuery(
    'SELECT o.id, o.order_number, o.status, o.created_at, o.total_amount,
            i.product_name, i.quantity, i.subtotal
     FROM orders o LEFT JOIN order_items i ON i.order_id = o.id
     WHERE o.user_id = ? ORDER BY o.id DESC, i.id',
    [$user['id']]
)->fetchAll();
$orders = [];
foreach ($rows as $row) {
    $orders[$row['id']] ??= ['summary' => $row, 'items' => []];
    if ($row['product_name'] !== null) {
        $orders[$row['id']]['items'][] = $row;
    }
}
$placedOrder = $_SESSION['placed_order'] ?? null;
unset($_SESSION['placed_order']);

$pageTitle = 'Orders';
require __DIR__ . '/includes/header.php';
?>
<section class="container mx-auto max-w-4xl px-4 py-10">
    <h1 class="mb-6 text-3xl font-bold">Orders</h1>
    <?php if ($placedOrder): ?>
        <p role="status" class="mb-5 rounded-lg bg-green-50 p-4 text-green-800">
            Order <?= displayData($placedOrder) ?> was placed.
        </p>
    <?php endif; ?>
    <?php if ($orders === []): ?>
        <p class="rounded-lg bg-white p-5">You have no orders yet.</p>
    <?php endif; ?>
    <div class="space-y-5">
        <?php foreach ($orders as $order): $summary = $order['summary']; ?>
            <article class="rounded-2xl bg-white p-6 shadow">
                <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
                    <h2 class="font-semibold"><?= displayData($summary['order_number']) ?></h2>
                    <span class="text-sm text-gray-600"><?= displayData($summary['created_at']) ?> · <?= displayData(ucfirst($summary['status'])) ?></span>
                </div>
                <ul class="divide-y divide-gray-200">
                    <?php foreach ($order['items'] as $item): ?>
                        <li class="flex items-center justify-between gap-4 py-2">
                            <span><?= displayData($item['product_name']) ?> × <?= (int) $item['quantity'] ?></span>
                            <span><?= formatCurrency($item['subtotal']) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <p class="mt-4 text-right font-bold">Total <?= formatCurrency($summary['total_amount']) ?></p>
            </article>
        <?php endforeach; ?>
    </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>

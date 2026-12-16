<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/shop.php';

$user = requireUser();
$userId = (int) $user['id'];
$error = '';
$address = $user['address'] ?? '';

if (isPost()) {
    verifyCsrf();
    $action = postText('action');
    try {
        if ($action === 'place_order') {
            $address = postText('shipping_address');
            if (preg_match('/^.{1,300}$/us', $address) !== 1) {
                throw new DomainException('Enter a shipping address of up to 300 characters.');
            }
            $_SESSION['placed_order'] = placeOrder($userId, $address);
            redirect('orders.php');
        }
        if ($action !== 'add' && $action !== 'update') {
            http_response_code(400);
            exit('Unknown cart action.');
        }

        $productId = filter_var(postText('product_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $quantity = filter_var(
            postText('quantity'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => $action === 'add' ? 1 : 0, 'max_range' => 99]]
        );
        if ($productId === false || $quantity === false) {
            throw new DomainException('Choose a valid product and quantity.');
        }
        changeCart($userId, $productId, $quantity, $action === 'add');
        redirect('cart.php');
    } catch (DomainException $problem) {
        $error = $problem->getMessage();
    }
}

$items = cartItems($userId);
$total = array_sum(array_column($items, 'subtotal'));
$pageTitle = 'Cart';
require __DIR__ . '/includes/header.php';
?>
<section class="container mx-auto max-w-4xl px-4 py-10">
    <h1 class="mb-6 text-3xl font-bold">Cart</h1>
    <?php if ($error !== ''): ?>
        <p role="alert" class="mb-4 rounded-lg bg-red-50 p-3 text-red-800"><?= displayData($error) ?></p>
    <?php endif; ?>
    <?php if ($items === []): ?>
        <p class="mb-4 rounded-lg bg-white p-5">Your cart is empty.</p>
        <a class="font-semibold text-blue-600" href="index.php#products">Browse products</a>
    <?php else: ?>
        <ul class="mb-6 divide-y divide-gray-200 rounded-2xl bg-white p-5 shadow">
            <?php foreach ($items as $item): ?>
                <li class="flex flex-wrap items-center justify-between gap-4 py-4">
                    <div>
                        <h2 class="font-semibold"><?= displayData($item['name']) ?></h2>
                        <p class="text-sm text-gray-600"><?= formatCurrency($item['price']) ?> each</p>
                        <?php if ($item['status'] !== 'active' || $item['quantity'] > $item['stock']): ?>
                            <p class="text-sm text-red-800">Quantity unavailable</p>
                        <?php endif; ?>
                    </div>
                    <form class="flex flex-wrap items-center gap-3" method="post" action="cart.php">
                        <input type="hidden" name="csrf" value="<?= displayData(csrfToken()) ?>">
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="product_id" value="<?= (int) $item['product_id'] ?>">
                        <label for="quantity-<?= (int) $item['product_id'] ?>" class="text-sm">Quantity</label>
                        <input class="w-20 rounded-lg border border-gray-300 px-2 py-1"
                               id="quantity-<?= (int) $item['product_id'] ?>" name="quantity" type="number"
                               min="0" max="99" required value="<?= (int) $item['quantity'] ?>">
                        <button class="font-semibold text-blue-600" type="submit">Update</button>
                        <strong><?= formatCurrency($item['subtotal']) ?></strong>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
        <p class="mb-6 text-sm text-gray-600">Set the quantity to 0 to remove an item.</p>
        <form class="space-y-4 rounded-2xl bg-white p-6 shadow" method="post" action="cart.php">
            <input type="hidden" name="csrf" value="<?= displayData(csrfToken()) ?>">
            <input type="hidden" name="action" value="place_order">
            <div>
                <label class="mb-1 block font-semibold" for="shipping-address">Shipping address</label>
                <textarea class="w-full rounded-lg border border-gray-300 px-3 py-2" id="shipping-address"
                          name="shipping_address" autocomplete="street-address" rows="3"
                          maxlength="300" required><?= displayData($address) ?></textarea>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-4">
                <strong class="text-xl">Total <?= formatCurrency($total) ?></strong>
                <button class="rounded-lg bg-blue-600 px-5 py-3 font-semibold text-white" type="submit">Place order</button>
            </div>
        </form>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>

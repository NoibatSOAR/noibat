<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/shop.php';

$user = requireUser('cart');
$userId = (int) $user['id'];
$error = '';
$form = $_SESSION['cart_form'] ?? [];
unset($_SESSION['cart_form']);
$profile = profileShipping($user['address'] ?? '');
$recipient = $user['full_name'] ?? '';
$phone = $profile['phone'];
$address = $profile['address'];
$selected = $form['selected'] ?? null;
$quantities = $form['quantities'] ?? [];
$added = $_SESSION['cart_added'] ?? false;
unset($_SESSION['cart_added']);
$draft = $_SESSION['cart_checkout'] ?? null;
if ($draft !== null && $draft['user_id'] !== $userId) {
    $draft = null;
    unset($_SESSION['cart_checkout']);
}
$step = $_GET['step'] ?? '';
$shipping = $step === 'shipping' && $draft !== null;
// intentional-vuln: an order POST is accepted without visiting the cart first
if (!isPost() && $step === 'shipping' && !$shipping) {
    redirect('cart.php');
}
if ($shipping || ($step === 'items' && $draft !== null)) {
    $quantities = $draft['quantities'];
    $selected = array_fill_keys(array_keys($quantities), true);
}

// Checks the chosen items against the cart and returns product id => quantity.
$orderQuantitiesFor = static function (int $userId, array $selected, array $quantities): array {
    if (!$selected) {
        throw new DomainException('주문할 상품을 한 개 이상 선택해 주세요.');
    }
    $available = array_column(cartItems($userId), null, 'product_id');
    $orderQuantities = [];
    foreach (array_keys($selected) as $id) {
        $quantity = parseCartQuantity($quantities[$id] ?? '');
        if ($quantity === false) {
            throw new DomainException('선택한 상품의 수량을 1~' . CART_MAX_QUANTITY . '개로 입력해 주세요.');
        }
        $item = $available[$id] ?? null;
        if (!$item) {
            throw new DomainException('이미 주문했거나 장바구니가 바뀌었습니다. 주문 내역을 확인해 주세요.');
        }
        if ($item['status'] !== 'active' || $quantity > (int) $item['stock']) {
            throw new DomainException('선택한 상품의 재고와 수량을 확인해 주세요.');
        }
        $orderQuantities[$id] = $quantity;
    }
    return $orderQuantities;
};

// Names the shipping step a form came from, so that one step places one order.
$orderRef = preg_match('/^[a-f0-9]{32}$/D', postText('order_ref')) ? postText('order_ref') : '';

if (isPost()) {
    $action = postText('action');
    $removeId = postText('remove_product');
    $rowId = $removeId;
    if ($removeId !== '') {
        $action = 'remove';
    }
    // intentional-vuln: CSRF token is not checked for update and place_order
    if ($action !== 'update' && $action !== 'place_order') {
        verifyCsrf();
    }
    // Pages of this site always send the token, so these requests without a valid one are recorded, not blocked.
    $csrf = postText('csrf');
    $csrfSuspect = in_array($action, ['update', 'place_order'], true)
        && ($csrf === '' || !hash_equals($_SESSION['csrf'] ?? '', $csrf));
    if ($csrfSuspect) {
        // Record only whether the request came from this site, never header or token values.
        $origin = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
        $sameOrigin = $origin === '' ? null : parse_url($origin, PHP_URL_HOST)
            === parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
        $csrfFields = ['action' => $action, 'same_origin' => $sameOrigin];
    }
    // An order request names the items shown on its screen; without them the prepared draft is used.
    $orderFromDraft = $action === 'place_order' && $draft !== null && !isset($_POST['selected']);
    if ($action === 'prepare_order' || $rowId !== '' || ($action === 'place_order' && !$orderFromDraft)) {
        $selected = [];
        $posted = $_POST['selected'] ?? [];
        if (is_array($posted)) {
            foreach ($posted as $value) {
                $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id !== false) {
                    $selected[$id] = true;
                }
            }
        }
        $quantities = is_array($_POST['quantities'] ?? null) ? $_POST['quantities'] : [];
    }

    try {
        if ($action === 'place_order') {
            // A repeat from a step that already ordered shows the order list. The number
            // is not required, so a request without it is handled as before.
            if ($orderRef !== '' && in_array($orderRef, $_SESSION['used_order_refs'] ?? [], true)) {
                redirect('orders.php');
            }
            $orderQuantities = $orderFromDraft
                ? $draft['quantities']
                : $orderQuantitiesFor($userId, $selected, $quantities);
            $recipient = postText('shipping_recipient');
            $phone = postText('shipping_phone');
            $address = postText('shipping_address');
            if (!preg_match('/^.{1,' . SHIPPING_NAME_MAX_CHARS . '}$/uD', $recipient)) {
                throw new DomainException('수령인을 ' . SHIPPING_NAME_MAX_CHARS . '자 이내로 입력해 주세요.');
            }
            if (!validShippingPhone($phone)) {
                throw new DomainException('연락처를 확인해 주세요.');
            }
            if (!preg_match('/^.{1,' . SHIPPING_ADDRESS_MAX_CHARS . '}$/us', $address)) {
                throw new DomainException('배송지를 ' . SHIPPING_ADDRESS_MAX_CHARS . '자 이내로 입력해 주세요.');
            }
            $shippingAddress = '수령인 ' . $recipient . "\n" . '연락처 ' . $phone . "\n" . $address;
            $_SESSION['placed_order'] = placeOrder($userId, $shippingAddress, $orderQuantities);
            if ($csrfSuspect) {
                noibat_log('csrf_suspect', $user['username'], $csrfFields + [
                    'success' => true,
                    'order_number' => $_SESSION['placed_order'],
                ]);
            }
            if ($orderRef !== '') {
                $_SESSION['used_order_refs'] = array_slice(array_merge($_SESSION['used_order_refs'] ?? [], [$orderRef]), -20);
            }
            unset($_SESSION['cart_checkout']);
            redirect('orders.php');
        }
        if ($action === 'prepare_order') {
            $_SESSION['cart_checkout'] = [
                'user_id' => $userId,
                'quantities' => $orderQuantitiesFor($userId, $selected, $quantities),
                'ref' => bin2hex(random_bytes(16)),
            ];
            redirect('cart.php?step=shipping');
        }
        if (!in_array($action, ['add', 'update', 'remove'], true)) {
            http_response_code(400);
            exit('지원하지 않는 장바구니 요청입니다.');
        }

        $productId = filter_var($rowId !== '' ? $rowId : postText('product_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $quantity = $action === 'remove' ? 0 : parseCartQuantity(postText('quantity'));
        if ($productId === false || $quantity === false) {
            throw new DomainException('상품과 수량을 확인해 주세요.');
        }
        changeCart($userId, $productId, $quantity, $action === 'add');
        if ($csrfSuspect) {
            noibat_log('csrf_suspect', $user['username'], $csrfFields + [
                'success' => true,
                'product_id' => $productId,
                'quantity' => $quantity,
            ]);
        }
        unset($_SESSION['cart_checkout']);
        if ($action === 'add') {
            $_SESSION['cart_added'] = true;
        } elseif ($rowId !== '') {
            if ($action === 'remove') {
                unset($selected[$productId], $quantities[$productId]);
            }
            $_SESSION['cart_form'] = ['selected' => $selected, 'quantities' => $quantities];
        }
        redirect('cart.php');
    } catch (DomainException $problem) {
        $error = $problem->getMessage();
        if ($csrfSuspect) {
            noibat_log('csrf_suspect', $user['username'], $csrfFields + ['success' => false]);
        }
    }
}

$items = cartItems($userId);
$totalCents = 0;
$totalQuantity = 0;
foreach ($items as &$item) {
    $id = (int) $item['product_id'];
    $typedQuantity = parseCartQuantity($quantities[$id] ?? '');
    $item['display_quantity'] = $typedQuantity === false ? (int) $item['quantity'] : $typedQuantity;
    $item['max_quantity'] = $item['status'] === 'active' ? min((int) $item['stock'], CART_MAX_QUANTITY) : 0;
    $item['unit_cents'] = (int) round((float) $item['price'] * 100);
    $item['subtotal_cents'] = $item['unit_cents'] * $item['display_quantity'];
    $item['selected'] = $selected === null || isset($selected[$id]);
    if ($item['selected']) {
        $totalQuantity += $item['display_quantity'];
        $totalCents += $item['subtotal_cents'];
    }
}
unset($item);
$shippingItems = [];
if ($shipping) {
    foreach ($items as $item) {
        if ($item['selected']) {
            $shippingItems[] = $item;
        }
    }
    if (count($shippingItems) !== count($selected)) {
        $error = '장바구니가 바뀌었습니다. 주문할 상품을 다시 선택해 주세요.';
        $shippingItems = [];
    }
}
$pageTitle = $shipping ? '배송지 입력' : '장바구니';
require __DIR__ . '/includes/header.php';
?>
<section class="shop-page bg-white">
    <h1 class="shop-page-title"><?= displayData($pageTitle) ?></h1>
    <?php if ($added): ?>
        <div class="shop-cart-added mb-4">
            <p role="status">상품을 장바구니에 담았습니다.</p>
            <a class="outdoor-reset" href="index.php?view=all#products">계속 쇼핑하기</a>
        </div>
    <?php endif; ?>
    <ol class="shop-checkout-steps" aria-label="구매 진행 단계">
        <li<?= !$shipping ? ' aria-current="step"' : '' ?>>장바구니</li>
        <li<?= $shipping ? ' aria-current="step"' : '' ?>>배송지 입력</li>
        <li>주문 완료</li>
    </ol>
    <?php if ($error !== ''): ?>
        <p role="alert" class="mb-4 rounded-lg bg-red-50 p-3 text-red-800"><?= displayData($error) ?></p>
    <?php endif; ?>
    <?php if ($shipping): ?>
        <?php if ($shippingItems !== []): ?>
            <ul class="shop-cart-list shop-divider-list" aria-label="선택한 상품">
                <?php foreach ($shippingItems as $item): ?>
                    <li class="shop-item-grid shop-divider-row">
                        <span class="shop-item-name"><?= displayData($item['name']) ?></span>
                        <span><?= $item['display_quantity'] ?>개</span>
                        <strong class="shop-money" data-cart-subtotal><?= formatCurrency($item['subtotal_cents'] / 100) ?></strong>
                    </li>
                <?php endforeach; ?>
            </ul>
            <div class="shop-cart-summary shop-divider-summary shop-item-grid">
                <p>주문 수량 <strong><?= $totalQuantity ?>개</strong></p>
                <p>총 결제금액 <strong class="shop-money" id="shop-cart-total"><?= formatCurrency($totalCents / 100) ?></strong></p>
            </div>
            <form method="post" action="cart.php?step=shipping" class="shop-form">
                <input type="hidden" name="csrf" value="<?= displayData(csrfToken()) ?>">
                <input type="hidden" name="action" value="place_order">
                <input type="hidden" name="order_ref" value="<?= displayData($orderRef !== '' ? $orderRef : ($draft['ref'] ?? '')) ?>">
                <?php foreach ($shippingItems as $item): $id = (int) $item['product_id']; ?>
                    <input type="hidden" name="selected[]" value="<?= $id ?>">
                    <input type="hidden" name="quantities[<?= $id ?>]" value="<?= $item['display_quantity'] ?>">
                <?php endforeach; ?>
                <div class="shop-field">
                    <label for="shipping-recipient">수령인</label>
                    <input class="shop-input" id="shipping-recipient"
                           name="shipping_recipient" autocomplete="shipping name" maxlength="<?= SHIPPING_NAME_MAX_CHARS ?>" required value="<?= displayData($recipient) ?>">
                </div>
                <div class="shop-field">
                    <label for="shipping-phone">연락처</label>
                    <input class="shop-input" id="shipping-phone" type="tel"
                           name="shipping_phone" autocomplete="shipping tel" maxlength="<?= SHIPPING_PHONE_MAX_CHARS ?>" required value="<?= displayData($phone) ?>">
                </div>
                <div class="shop-field">
                    <label for="shipping-address">배송지</label>
                    <textarea class="shop-input" id="shipping-address"
                              name="shipping_address" autocomplete="shipping street-address" rows="3"
                              maxlength="<?= SHIPPING_ADDRESS_MAX_CHARS ?>" required><?= displayData($address) ?></textarea>
                </div>
                <div class="shop-actions">
                    <a class="outdoor-reset" href="cart.php?step=items">이전 · 상품 선택</a>
                    <button class="outdoor-action" type="submit">선택 상품 주문하기</button>
                </div>
            </form>
        <?php else: ?>
            <div class="shop-actions"><a class="outdoor-action" href="cart.php?step=items">장바구니로 돌아가기</a></div>
        <?php endif; ?>
    <?php elseif ($items === []): ?>
        <p class="mb-4">장바구니가 비어 있습니다.</p>
        <div class="shop-actions"><a class="outdoor-action" href="index.php?view=all#products">상품 둘러보기</a></div>
    <?php else: ?>
        <form method="post" action="cart.php" id="shop-cart-form">
            <input type="hidden" name="csrf" value="<?= displayData(csrfToken()) ?>">
            <input type="hidden" name="action" value="prepare_order">
            <div class="shop-actions shop-cart-selection">
                <button type="button" id="shop-cart-select-all">전체 선택</button>
                <button type="button" id="shop-cart-clear-all">전체 해제</button>
            </div>
            <ul class="shop-cart-list shop-divider-list">
                <?php foreach ($items as $item): $id = (int) $item['product_id']; ?>
                    <li class="shop-item-grid shop-divider-row" data-unit-cents="<?= $item['unit_cents'] ?>">
                        <div>
                            <label class="shop-cart-name">
                                <input type="checkbox" name="selected[]" value="<?= $id ?>" <?= $item['selected'] ? 'checked' : '' ?>
                                       aria-label="<?= displayData($item['name'] . ' 주문 선택') ?>">
                                <span><?= displayData($item['name']) ?></span>
                            </label>
                            <button class="shop-row-remove shop-cart-remove" type="submit" name="remove_product" value="<?= $id ?>"
                                    aria-label="<?= displayData($item['name'] . ' 삭제') ?>" formnovalidate>삭제</button>
                            <p class="shop-cart-stock-warning text-red-800" data-cart-stock-warning<?= $item['display_quantity'] <= $item['max_quantity'] ? ' hidden' : '' ?>>현재 수량으로는 주문할 수 없습니다.</p>
                        </div>
                        <div class="shop-cart-quantity">
                            <label for="quantity-<?= $id ?>" class="shop-field-label">수량</label>
                            <input class="shop-input shop-quantity-input"
                                   id="quantity-<?= $id ?>" name="quantities[<?= $id ?>]" type="number"
                                   min="1" max="<?= $item['max_quantity'] ?>" value="<?= $item['display_quantity'] ?>" required>
                        </div>
                        <strong class="shop-money" data-cart-subtotal><?= formatCurrency($item['subtotal_cents'] / 100) ?></strong>
                    </li>
                <?php endforeach; ?>
            </ul>
            <p class="mb-4" id="shop-cart-validation" role="status" hidden>선택한 상품의 수량을 재고 범위에서 입력해 주세요.</p>
            <div class="shop-cart-summary shop-divider-summary shop-item-grid" aria-live="polite" aria-atomic="true">
                <p>주문 수량 <strong id="shop-cart-quantity"><?= $totalQuantity ?>개</strong></p>
                <p>총 결제금액 <strong class="shop-money" id="shop-cart-total"><?= formatCurrency($totalCents / 100) ?></strong></p>
            </div>
            <div class="shop-actions">
                <button class="outdoor-action" id="shop-cart-checkout" type="submit" formnovalidate>다음 · 배송지 입력</button>
            </div>
        </form>
        <script src="assets/cart.js" defer></script>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>

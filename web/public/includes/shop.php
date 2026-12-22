<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';

function isShopAdmin(int $userId): bool
{
    try {
        return (bool) dbQuery('SELECT 1 FROM shop_admins WHERE user_id = ?', [$userId])->fetchColumn();
    } catch (PDOException $error) {
        // Databases created before administrator accounts may lack the role table.
        if ($error->getCode() === '42S02') {
            return false;
        }
        throw $error;
    }
}

function validShippingPhone(string $phone): bool
{
    $digits = preg_replace('/[^0-9]/', '', $phone);
    return strlen($phone) <= SHIPPING_PHONE_MAX_CHARS && preg_match(SHIPPING_PHONE_PATTERN, $phone) === 1
        && strlen($digits) >= SHIPPING_PHONE_MIN_DIGITS && strlen($digits) <= SHIPPING_PHONE_MAX_DIGITS;
}

function profileShipping(string $saved): array
{
    // Address values saved by earlier versions are plain text.
    if (strpos($saved, 'shipping:') === 0) {
        $decoded = json_decode(substr($saved, strlen('shipping:')), true);
        if (is_array($decoded) && is_string($decoded['phone'] ?? null) && is_string($decoded['address'] ?? null)) {
            return $decoded;
        }
    }
    return ['phone' => '', 'address' => $saved];
}

function shippingProfileValue(string $phone, string $address): string
{
    return $phone === '' ? $address : 'shipping:' . json_encode(
        ['phone' => $phone, 'address' => $address],
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    );
}

function cartItems(int $userId): array
{
    return dbQuery(
        'SELECT c.product_id, c.quantity, p.name, p.price, p.stock, p.status,
                p.price * c.quantity AS subtotal
         FROM cart c JOIN products p ON p.id = c.product_id
         WHERE c.user_id = ? ORDER BY p.id',
        [$userId]
    )->fetchAll();
}

function changeCart(int $userId, int $productId, int $quantity, bool $add): void
{
    $db = taCatalogConnection();
    $db->beginTransaction();
    try {
        // Serialize updates and checkout for the same account.
        dbQuery('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);

        if (!$add && $quantity === 0) {
            dbQuery('DELETE FROM cart WHERE user_id = ? AND product_id = ?', [$userId, $productId]);
        } else {
            $product = dbQuery("SELECT stock FROM products WHERE id = ? AND status = 'active'", [$productId])->fetch();
            $line = dbQuery(
                'SELECT id, quantity FROM cart WHERE user_id = ? AND product_id = ?',
                [$userId, $productId]
            )->fetch();
            $nextQuantity = $add ? (int) ($line['quantity'] ?? 0) + $quantity : $quantity;

            if (!$product || $nextQuantity > (int) $product['stock'] || $nextQuantity > CART_MAX_QUANTITY) {
                throw new DomainException('재고 범위에서 상품당 최대 ' . CART_MAX_QUANTITY . '개까지 담을 수 있습니다.');
            }
            if ($line) {
                dbQuery('UPDATE cart SET quantity = ? WHERE id = ? AND user_id = ?', [$nextQuantity, $line['id'], $userId]);
            } elseif ($add) {
                dbQuery(
                    'INSERT INTO cart (user_id, product_id, quantity) VALUES (?, ?, ?)',
                    [$userId, $productId, $nextQuantity]
                );
            } else {
                throw new DomainException('장바구니에 해당 상품이 없습니다.');
            }
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function placeOrder(int $userId, string $address, array $quantities): string
{
    if (!$quantities) {
        throw new DomainException('주문할 상품을 한 개 이상 선택해 주세요.');
    }
    $products = implode(', ', array_fill(0, count($quantities), '?'));
    $db = taCatalogConnection();
    $db->beginTransaction();
    try {
        dbQuery('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
        $items = dbQuery(
            'SELECT p.id, p.name, p.price, p.stock, p.status, c.quantity AS cart_quantity
             FROM cart c JOIN products p ON p.id = c.product_id
             WHERE c.user_id = ? AND p.id IN (' . $products . ') ORDER BY p.id FOR UPDATE',
            array_merge([$userId], array_keys($quantities))
        )->fetchAll();
        if (count($items) !== count($quantities)) {
            throw new DomainException('선택한 상품 중 장바구니에 없는 상품이 있습니다.');
        }

        $totalCents = 0;
        foreach ($items as $item) {
            $quantity = $quantities[$item['id']];
            if ($item['status'] !== 'active' || $quantity < 1 || $quantity > CART_MAX_QUANTITY || $quantity > $item['stock']) {
                throw new DomainException('재고가 바뀌었습니다. 장바구니에서 수량을 확인해 주세요.');
            }
            $totalCents += (int) round((float) $item['price'] * 100) * $quantity;
        }

        $number = 'TA-' . strtoupper(bin2hex(random_bytes(8)));
        dbQuery(
            'INSERT INTO orders (user_id, order_number, total_amount, shipping_address)
             VALUES (?, ?, ?, ?)',
            [$userId, $number, number_format($totalCents / 100, 2, '.', ''), $address]
        );
        $orderId = $db->lastInsertId();
        foreach ($items as $item) {
            $quantity = $quantities[$item['id']];
            $subtotal = number_format((int) round((float) $item['price'] * 100) * $quantity / 100, 2, '.', '');
            dbQuery(
                'INSERT INTO order_items (order_id, product_id, product_name, product_price, quantity, subtotal)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [$orderId, $item['id'], $item['name'], $item['price'], $quantity, $subtotal]
            );
            dbQuery('UPDATE products SET stock = stock - ? WHERE id = ?', [$quantity, $item['id']]);
            // Subtract only the ordered quantity from the cart; whatever is left stays.
            $remaining = max(0, (int) $item['cart_quantity'] - $quantity);
            if ($remaining > 0) {
                dbQuery('UPDATE cart SET quantity = ? WHERE user_id = ? AND product_id = ?', [$remaining, $userId, $item['id']]);
            } else {
                dbQuery('DELETE FROM cart WHERE user_id = ? AND product_id = ?', [$userId, $item['id']]);
            }
        }
        $db->commit();
        return $number;
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function cancelOrder(int $userId, int $orderId): void
{
    $db = taCatalogConnection();
    $db->beginTransaction();
    try {
        dbQuery('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
        $order = dbQuery(
            'SELECT status, payment_status FROM orders WHERE id = ? AND user_id = ? FOR UPDATE',
            [$orderId, $userId]
        )->fetch();
        if (!$order || !canCancelOrder($order['status'], $order['payment_status'])) {
            throw new DomainException('취소할 수 있는 주문이 아닙니다.');
        }
        $items = dbQuery(
            'SELECT product_id, quantity FROM order_items WHERE order_id = ? ORDER BY product_id',
            [$orderId]
        )->fetchAll();
        foreach ($items as $item) {
            dbQuery('UPDATE products SET stock = stock + ? WHERE id = ?', [$item['quantity'], $item['product_id']]);
        }
        dbQuery("UPDATE orders SET status = 'cancelled' WHERE id = ? AND user_id = ?", [$orderId, $userId]);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';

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

            if (!$product || $nextQuantity > (int) $product['stock'] || $nextQuantity > 99) {
                throw new DomainException('Select a quantity that is available, up to 99 per item.');
            }
            if ($line) {
                dbQuery('UPDATE cart SET quantity = ? WHERE id = ? AND user_id = ?', [$nextQuantity, $line['id'], $userId]);
            } elseif ($add) {
                dbQuery(
                    'INSERT INTO cart (user_id, product_id, quantity) VALUES (?, ?, ?)',
                    [$userId, $productId, $nextQuantity]
                );
            } else {
                throw new DomainException('That product is no longer in your cart.');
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

function placeOrder(int $userId, string $address): string
{
    $db = taCatalogConnection();
    $db->beginTransaction();
    try {
        dbQuery('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
        $items = dbQuery(
            'SELECT p.id, p.name, p.price, p.stock, p.status, c.quantity,
                    p.price * c.quantity AS subtotal
             FROM cart c JOIN products p ON p.id = c.product_id
             WHERE c.user_id = ? ORDER BY p.id FOR UPDATE',
            [$userId]
        )->fetchAll();
        if ($items === []) {
            throw new DomainException('Your cart is empty.');
        }

        $totalCents = 0;
        foreach ($items as $item) {
            if ($item['status'] !== 'active' || $item['quantity'] < 1 || $item['quantity'] > $item['stock']) {
                throw new DomainException('An item is no longer available in that quantity. Update your cart.');
            }
            $totalCents += (int) round((float) $item['subtotal'] * 100);
        }

        $number = 'TA-' . strtoupper(bin2hex(random_bytes(8)));
        dbQuery(
            'INSERT INTO orders (user_id, order_number, total_amount, shipping_address)
             VALUES (?, ?, ?, ?)',
            [$userId, $number, number_format($totalCents / 100, 2, '.', ''), $address]
        );
        $orderId = $db->lastInsertId();
        foreach ($items as $item) {
            dbQuery(
                'INSERT INTO order_items (order_id, product_id, product_name, product_price, quantity, subtotal)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [$orderId, $item['id'], $item['name'], $item['price'], $item['quantity'], $item['subtotal']]
            );
            dbQuery('UPDATE products SET stock = stock - ? WHERE id = ?', [$item['quantity'], $item['id']]);
        }
        dbQuery('DELETE FROM cart WHERE user_id = ?', [$userId]);
        $db->commit();
        return $number;
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

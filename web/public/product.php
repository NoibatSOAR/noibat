<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/config.php';

$visitor = currentUser();
$idRaw = $_GET['id'] ?? null;
$id = (is_string($idRaw) || is_int($idRaw)) ? trim((string) $idRaw) : '';
// intentional-vuln: user input concatenated into SQL (numeric context)
$product = $id !== '' ? dbQuery(
    "SELECT p.id, p.name, p.description, p.price, p.stock, c.name AS category_name
     FROM products p LEFT JOIN categories c ON p.category_id = c.id
     WHERE p.id = $id AND p.status = 'active'"
)->fetch() : false;

if (!$product) {
    http_response_code(404);
}
$photos = [];
if ($product) {
    $media = require __DIR__ . '/includes/product-media.php';
    $mediaId = $media[$product['name']] ?? null;
    if ($mediaId !== null) {
        foreach (['제품 정면', '제품 디테일', '야외 사용 예시'] as $index => $caption) {
            $path = 'assets/products/' . $mediaId . '-' . ($index + 1) . '.jpg';
            if (is_file(__DIR__ . '/' . $path)) {
                $photos[] = ['path' => $path, 'caption' => $caption];
            }
        }
    }
}

$pageTitle = $product ? $product['name'] : '상품을 찾을 수 없습니다';
require __DIR__ . '/includes/header.php';
?>
<section class="outdoor-wrap outdoor-detail">
    <a class="outdoor-reset" href="index.php#categories-heading">← 상품 카테고리</a>
    <?php if (!$product): ?>
        <h1>상품을 찾을 수 없습니다.</h1>
    <?php else: $stock = (int) $product['stock']; ?>
        <div class="outdoor-detail-layout<?= $photos !== [] ? ' outdoor-detail-with-photos' : '' ?>">
            <?php if ($photos !== []): ?>
                <div>
                    <fieldset class="outdoor-gallery">
                        <legend class="outdoor-sr-only">상품 사진 선택</legend>
                        <?php foreach ($photos as $index => $photo): $number = $index + 1; ?>
                            <input class="outdoor-sr-only" type="radio" name="gallery"
                                   id="product-photo-<?= $number ?>" aria-label="<?= displayData($photo['caption']) ?>"<?= $index === 0 ? ' checked' : '' ?>>
                        <?php endforeach; ?>
                        <div class="outdoor-gallery-stage">
                            <?php foreach ($photos as $index => $photo): ?>
                                <img class="outdoor-gallery-image-<?= $index + 1 ?>" src="<?= displayData($photo['path']) ?>"
                                     alt="<?= displayData($product['name'] . ' · ' . $photo['caption']) ?>">
                            <?php endforeach; ?>
                        </div>
                        <div class="outdoor-gallery-thumbs" style="--thumb-count: <?= count($photos) ?>;">
                            <?php foreach ($photos as $index => $photo): ?>
                                <label for="product-photo-<?= $index + 1 ?>">
                                    <img src="<?= displayData($photo['path']) ?>" alt="" width="42" height="51">
                                    <span><?= displayData($photo['caption']) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                    <?php require __DIR__ . '/includes/product-description.php'; ?>
                </div>
            <?php endif; ?>
            <div class="outdoor-detail-content">
                <p class="outdoor-detail-category"><?= displayData($product['category_name'] ?? '기타') ?></p>
                <h1><?= displayData($product['name']) ?></h1>

                <strong class="outdoor-price"><?= formatCurrency($product['price']) ?></strong>
                <?php if ($stock === 0): ?>
                    <p class="outdoor-stock">품절</p>
                <?php else: ?>
                    <?php if ($stock <= 5): ?><p class="outdoor-stock">5개 이하 남았어요</p><?php endif; ?>
                    <?php if ($visitor): ?>
                        <form method="post" action="cart.php">
                            <input type="hidden" name="csrf" value="<?= displayData(csrfToken()) ?>">
                            <input type="hidden" name="action" value="add">
                            <input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>">
                            <div class="mb-4">
                                <label class="mr-2 font-semibold" for="product-quantity">수량</label>
                                <input class="w-20 rounded-lg border border-gray-300 px-2 py-1" id="product-quantity"
                                       name="quantity" type="number" min="1" max="<?= min($stock, CART_MAX_QUANTITY) ?>" value="1" required data-unit-cents="<?= (int) round((float) $product['price'] * 100) ?>">
                            </div>
                            <p class="mb-4">선택 금액 <output id="product-quantity-total" aria-live="polite"><?= formatCurrency($product['price']) ?></output></p>
                            <div class="shop-actions">
                                <button class="outdoor-action outdoor-buy-button" type="submit">장바구니 담기</button>
                            </div>
                        </form>
                    <?php else: ?>
                        <div class="shop-actions">
                            <button class="outdoor-action outdoor-buy-button" type="button" id="shop-cart-open">장바구니 담기</button>
                        </div>
                        <dialog class="outdoor-dialog" id="shop-cart-dialog" aria-labelledby="shop-cart-title">
                            <h2 id="shop-cart-title">로그인 후 장바구니에 담을 수 있어요</h2>
                            <p>로그인하면 이 상품으로 돌아옵니다.</p>
                            <div class="outdoor-dialog-actions">
                                <form method="dialog"><button type="submit">닫기</button></form>
                                <a class="outdoor-action" href="login.php?product=<?= (int) $product['id'] ?>">로그인</a>
                            </div>
                        </dialog>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($photos === []): ?><?php require __DIR__ . '/includes/product-description.php'; ?><?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</section>
<?php if ($product && $stock > 0): ?><script src="assets/product.js" defer></script><?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>

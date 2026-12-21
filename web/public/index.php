<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/config.php';

$brand = require __DIR__ . '/includes/brand.php';
$productMedia = require __DIR__ . '/includes/product-media.php';
$search = $_GET['q'] ?? '';
$search = is_string($search) ? trim($search) : '';
$viewAll = ($_GET['view'] ?? null) === 'all';
$category = $_GET['category'] ?? '';
$category = is_string($category) ? $category : '';
$categoryName = $brand['categories'][$category] ?? '';
if ($categoryName === '') {
    $category = '';
}
$showProducts = $viewAll || $search !== '' || $category !== '';
$products = [];

if ($showProducts) {
    $sql = "SELECT p.id, p.name, p.description, p.price, c.name AS category_name
            FROM products p LEFT JOIN categories c ON p.category_id = c.id
            WHERE p.status = 'active'";
    $parameters = [];
    if ($category !== '') {
        $sql .= ' AND c.name = ?';
        $parameters[] = $categoryName;
    }
    if ($search !== '') {
        // intentional-vuln: user input concatenated into SQL (S-01) — LIKE 와일드카드만 가리고
        // 작은따옴표는 의도적으로 그대로 둠(인젝션 지점 유지)
        $likeSearch = strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']);
        $sql .= " AND p.name LIKE '%" . $likeSearch . "%' ESCAPE '!'";
    }
    $products = dbQuery($sql . ' ORDER BY p.created_at DESC, p.id', $parameters)->fetchAll();
}

$pageTitle = $viewAll ? '전체 상품' : ($categoryName !== '' ? $categoryName : ($showProducts ? '검색 결과' : '아웃도어 장비'));
$catalogParams = $viewAll ? ['view' => 'all'] : [];
if ($category !== '') {
    $catalogParams['category'] = $category;
}
$resetUrl = $catalogParams ? 'index.php?' . http_build_query($catalogParams) . '#products' : 'index.php';
require __DIR__ . '/includes/header.php';
?>
<div class="outdoor-home"<?= $viewAll ? ' id="products"' : '' ?>>
    <div class="outdoor-quick-search">
      <div class="outdoor-wrap">
        <form class="outdoor-search" action="index.php#products" method="get" role="search">
            <?php if ($category !== ''): ?>
                <input name="category" type="hidden" value="<?= displayData($category) ?>">
            <?php endif; ?>
            <?php if ($viewAll): ?>
                <input name="view" type="hidden" value="all">
            <?php endif; ?>
            <label class="outdoor-sr-only" for="product-search">상품명</label>
            <input id="product-search" name="q" type="search" value="<?= displayData($search) ?>" placeholder="상품명 검색 · 예: 헤드램프">
            <button type="submit">검색</button>
        </form>
      </div>
    </div>
    <section class="outdoor-hero<?= $showProducts ? ' outdoor-hero-compact' : '' ?>">
        <div class="outdoor-wrap outdoor-hero-inner<?= $viewAll ? ' shop-catalog-hero-tools' : '' ?>">
            <?php if (!$showProducts): ?>
                <p class="outdoor-mark"><?= displayData($brand['mark']) ?></p>
                <h1><?= displayData($brand['headline']) ?></h1>
                <p><?= displayData($brand['description']) ?></p>
            <?php else: ?>
                <div>
                    <?php if (!$viewAll): ?>
                        <a class="outdoor-back" href="index.php">← 카테고리 전체</a>
                    <?php endif; ?>
                    <h1 class="shop-page-title"><?= displayData($pageTitle) ?></h1>
                </div>
                <?php if ($viewAll): ?>
                    <form class="shop-catalog-filter" method="get" action="index.php#products">
                        <input type="hidden" name="view" value="all">
                        <?php if ($search !== ''): ?>
                            <input type="hidden" name="q" value="<?= displayData($search) ?>">
                        <?php endif; ?>
                        <div class="shop-field">
                            <label for="catalog-category">카테고리</label>
                            <select class="shop-input" id="catalog-category" name="category" onchange="this.form.requestSubmit()">
                                <option value="">전체</option>
                                <?php foreach ($brand['categories'] as $slug => $label): ?>
                                    <option value="<?= displayData($slug) ?>"<?= $category === $slug ? ' selected' : '' ?>><?= displayData($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <noscript><button class="outdoor-action" type="submit">적용</button></noscript>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </section>

    <section class="outdoor-wrap outdoor-catalog" id="<?= $viewAll ? 'product-results' : 'products' ?>" aria-labelledby="<?= $showProducts ? 'products-heading' : 'categories-heading' ?>">
        <?php if ($showProducts): ?>
            <div class="outdoor-heading">
                <div>
                    <h2 class="shop-section-title" id="products-heading"><?= displayData($search !== '' ? '검색 결과' : ($viewAll && $categoryName !== '' ? $categoryName : '상품 목록')) ?></h2>
                    <?php /* intentional-vuln: unescaped reflected output (X-01) */ ?>
                    <p><?= $search === '' ? '' : '“' . $search . '” · ' ?><?= count($products) ?>개</p>
                </div>
                <?php if ($search !== ''): ?>
                    <a class="outdoor-reset" href="<?= displayData($resetUrl) ?>">검색 초기화</a>
                <?php endif; ?>
            </div>
            <?php if ($products === []): ?>
                <p class="outdoor-empty">표시할 상품이 없습니다.</p>
            <?php else: ?>
                <div class="outdoor-grid">
                    <?php foreach ($products as $product):
                        $mediaId = $productMedia[$product['name']] ?? null;
                        $thumbnail = $mediaId === null ? null : 'assets/products/' . $mediaId . '-1.jpg';
                    ?>
                        <a class="outdoor-product" href="product.php?id=<?= (int) $product['id'] ?>">
                            <?php if ($thumbnail !== null && is_file(__DIR__ . '/' . $thumbnail)): ?>
                                <img class="outdoor-product-thumbnail" src="<?= displayData($thumbnail) ?>" alt="<?= displayData($product['name']) ?>"
                                     width="630" height="630" loading="lazy" decoding="async">
                            <?php endif; ?>
                            <span class="outdoor-product-top"><?= displayData($product['category_name'] ?? '기타') ?></span>
                            <h3 class="shop-item-title"><?= displayData($product['name']) ?></h3>
                            <p><?= displayData($product['description']) ?></p>
                            <div class="outdoor-product-bottom">
                                <strong><?= formatCurrency($product['price']) ?></strong>
                                <span>상품 보기 <span aria-hidden="true">→</span></span>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
        <?php if (!$showProducts): ?>
            <div>
                <div class="outdoor-heading"><h2 class="shop-section-title" id="categories-heading">카테고리</h2></div>
                <div class="outdoor-categories">
                    <?php foreach ($brand['categories'] as $slug => $label):
                        $cardParams = ['category' => $slug];
                    ?>
                        <a class="outdoor-category" href="index.php?<?= displayData(http_build_query($cardParams)) ?>#products">
                            <img src="assets/categories/<?= displayData($slug) ?>.jpg" alt="<?= displayData($label) ?>" decoding="async" width="600" height="400">
                            <span><?= displayData($label) ?> <span aria-hidden="true">↗</span></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
    </section>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>

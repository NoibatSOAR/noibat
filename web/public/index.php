<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/config.php';

$products = dbQuery(
    "SELECT p.id, p.name, p.description, p.price, p.stock, c.name AS category_name
     FROM products p LEFT JOIN categories c ON p.category_id = c.id
     WHERE p.status = 'active'
     ORDER BY p.created_at DESC, p.id LIMIT 8"
)->fetchAll();
$pageTitle = 'Welcome';
require __DIR__ . '/includes/header.php';
?>
<div class="min-h-screen bg-gradient-to-br from-gray-50 to-gray-100">
    <div class="container mx-auto px-4 py-8">
        <section class="relative mb-12 overflow-hidden rounded-3xl bg-gradient-to-r from-blue-600 via-purple-600 to-blue-800 p-12 text-center shadow-2xl">
            <div class="absolute inset-0 bg-black bg-opacity-20"></div>
            <div class="relative z-10">
                <h1 class="mb-6 text-6xl font-bold leading-tight text-white">
                    Welcome to <span class="bg-gradient-to-r from-yellow-400 to-orange-500 bg-clip-text text-transparent">Click &amp; Smile</span>
                </h1>
                <p class="mx-auto mb-8 max-w-2xl text-xl leading-relaxed text-blue-100">
                    Your trusted online shopping destination for quality products at great prices!
                </p>
                <a href="#products" class="inline-block rounded-xl bg-gradient-to-r from-yellow-400 to-orange-500 px-8 py-4 text-lg font-bold text-gray-900 transition-all hover:shadow-2xl">
                    <svg aria-hidden="true" class="mr-2 inline h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 11V7a4 4 0 00-8 0v4M5 9h14l1 12H4L5 9z"></path>
                    </svg>
                    Shop Now
                </a>
            </div>
            <div class="absolute left-10 top-10 h-20 w-20 rounded-full bg-white bg-opacity-10"></div>
            <div class="absolute bottom-10 right-10 h-16 w-16 rounded-full bg-white bg-opacity-10"></div>
            <div class="absolute left-1/4 top-1/2 h-12 w-12 rounded-full bg-white bg-opacity-10"></div>
        </section>

        <section id="products" class="mb-12 scroll-mt-24">
            <div class="mb-12 text-center">
                <h2 class="mb-4 text-4xl font-bold text-gray-900">
                    <span class="bg-gradient-to-r from-blue-600 to-purple-600 bg-clip-text text-transparent">
                        Featured Products
                    </span>
                </h2>
                <p class="mx-auto max-w-2xl text-lg leading-relaxed text-gray-600">
                    Discover our latest and most popular products, carefully selected for quality and value.
                </p>
            </div>
            <?php if ($products === []): ?>
                <p class="rounded-xl bg-white p-5 text-center text-gray-600">No products are available right now.</p>
            <?php else: ?>
                <div class="mb-12 grid grid-cols-1 gap-8 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                    <?php foreach ($products as $product): $stock = (int) $product['stock']; ?>
                        <article class="group overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-lg transition-all hover:shadow-2xl">
                            <div class="relative aspect-square overflow-hidden">
                                <div class="flex h-full w-full items-center justify-center bg-gradient-to-br from-gray-100 to-gray-200">
                                    <svg aria-hidden="true" class="h-20 w-20 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"></path>
                                    </svg>
                                </div>
                                <div class="absolute left-4 top-4">
                                    <?php if ($stock > 10): ?>
                                        <span class="rounded-full bg-green-100 px-3 py-1 text-xs font-semibold text-green-800">In Stock</span>
                                    <?php elseif ($stock > 0): ?>
                                        <span class="rounded-full bg-yellow-100 px-3 py-1 text-xs font-semibold text-yellow-800">Low Stock</span>
                                    <?php else: ?>
                                        <span class="rounded-full bg-red-100 px-3 py-1 text-xs font-semibold text-red-800">Out of Stock</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="p-6">
                                <span class="mb-3 inline-block rounded-full bg-blue-100 px-3 py-1 text-xs font-semibold text-blue-800">
                                    <?= displayData($product['category_name'] ?? 'Uncategorized') ?>
                                </span>
                                <h3 class="mb-2 text-lg font-bold leading-tight"><?= displayData($product['name']) ?></h3>
                                <p class="mb-4 line-clamp-2 text-sm text-gray-600"><?= displayData($product['description']) ?></p>
                                <div class="mb-4 flex items-center justify-between gap-2">
                                    <span class="text-2xl font-bold text-blue-600"><?= formatCurrency($product['price']) ?></span>
                                    <span class="text-sm text-gray-500"><?= $stock ?> in stock</span>
                                </div>
                                <?php if ($stock > 0 && $visitor): ?>
                                    <form method="post" action="cart.php">
                                        <input type="hidden" name="csrf" value="<?= displayData(csrfToken()) ?>">
                                        <input type="hidden" name="action" value="add">
                                        <input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>">
                                        <input type="hidden" name="quantity" value="1">
                                        <button class="w-full rounded-lg bg-blue-600 px-4 py-3 font-semibold text-white" type="submit">Add to cart</button>
                                    </form>
                                <?php elseif ($stock > 0): ?>
                                    <a class="block rounded-lg bg-blue-600 px-4 py-3 text-center font-semibold text-white" href="login.php">Login to buy</a>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>

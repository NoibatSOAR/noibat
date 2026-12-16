<?php $visitor = currentUser(); ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= displayData($pageTitle) ?> · Click &amp; Smile</title>
    <link rel="stylesheet" href="assets/shop.css">
</head>
<body class="min-h-screen bg-gray-50 text-gray-900">
<header class="sticky top-0 z-50 bg-gradient-to-r from-blue-600 via-purple-600 to-blue-800 text-white shadow-xl">
    <nav class="container mx-auto flex flex-wrap items-center justify-between gap-3 px-4 py-4" aria-label="Main navigation">
        <a href="index.php" class="flex items-center gap-3 text-2xl font-bold text-white">
            <span aria-hidden="true" class="text-3xl">🛒</span> Click &amp; Smile
        </a>
        <div class="flex flex-wrap items-center gap-4">
            <a class="text-white hover:text-yellow-300" href="index.php#products">Products</a>
            <a class="text-white hover:text-yellow-300" href="cart.php">Cart</a>
            <?php if ($visitor): ?>
                <a class="text-white hover:text-yellow-300" href="orders.php">Orders</a>
                <form method="post" action="login.php">
                    <input type="hidden" name="csrf" value="<?= displayData(csrfToken()) ?>">
                    <button class="rounded-lg bg-yellow-400 px-4 py-2 font-bold text-gray-900"
                            name="action" value="logout">Log out</button>
                </form>
            <?php else: ?>
                <a class="rounded-lg bg-yellow-400 px-4 py-2 font-bold text-gray-900" href="login.php">Login</a>
            <?php endif; ?>
        </div>
    </nav>
</header>
<main>

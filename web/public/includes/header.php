<?php
$brand = $brand ?? require __DIR__ . '/brand.php';
$visitor = currentUser();
?>
<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= displayData($pageTitle) ?> · <?= displayData($brand['name']) ?></title>
    <link rel="stylesheet" crossorigin href="https://cdn.jsdelivr.net/gh/orioncactus/pretendard@v1.3.9/dist/web/static/pretendard.min.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@700;800&amp;display=swap">
    <link rel="stylesheet" href="assets/shop.css">
    <link rel="stylesheet" href="assets/outdoor.css?v=<?= (int) filemtime(__DIR__ . '/../assets/outdoor.css') ?>">
</head>
<body class="min-h-screen bg-gray-50 text-gray-900">
<header class="outdoor-header">
    <nav class="outdoor-wrap outdoor-nav" aria-label="주 메뉴">
        <a class="outdoor-brand" href="index.php"><?= displayData($brand['name']) ?></a>
        <div class="outdoor-nav-links">
            <a href="index.php?view=all#products">전체 상품</a>
            <a href="index.php#categories-heading">카테고리</a>
            <a href="cart.php">장바구니</a>
            <?php if ($visitor): ?>
                <a href="orders.php">주문 내역</a>
                <a href="mypage.php">마이페이지</a>
            <?php endif; ?>
            <a href="inquiry.php">1:1 문의</a>
            <?php if ($visitor): ?>
                <form method="post" action="login.php">
                    <input type="hidden" name="csrf" value="<?= displayData(csrfToken()) ?>">
                    <button name="action" value="logout">로그아웃</button>
                </form>
            <?php else: ?>
                <a href="login.php">로그인</a>
            <?php endif; ?>
        </div>
    </nav>
</header>
<main>

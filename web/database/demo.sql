-- Noibat outdoor catalog for new and existing shop databases.
SET NAMES utf8mb4;
USE noibat_shop;

CREATE TEMPORARY TABLE noibat_catalog_seed (
    category_name VARCHAR(100) NOT NULL,
    product_name VARCHAR(255) PRIMARY KEY,
    description TEXT NOT NULL,
    price DECIMAL(10,2) NOT NULL,
    stock INT NOT NULL,
    legacy_name VARCHAR(255)
);

INSERT INTO noibat_catalog_seed
    (category_name, product_name, description, price, stock, legacy_name)
VALUES
    ('조명·전원', '충전식 헤드램프', '양손을 자유롭게 쓰는 야간 산책용 조명', 24900, 18, NULL),
    ('조명·전원', '미니 손전등', '주머니에 넣고 다니기 좋은 소형 손전등', 12900, 28, NULL),
    ('조명·전원', '캠핑 랜턴', '캠핑 테이블 주변을 넓게 밝히는 랜턴', 29900, 16, NULL),
    ('조명·전원', '텐트 걸이형 랜턴', '고리로 텐트 안에 걸 수 있는 랜턴', 17900, 22, NULL),
    ('조명·전원', '클립형 안전등', '배낭이나 옷에 끼우는 야간 표시등', 7900, 36, NULL),
    ('조명·전원', '보조배터리', '야외에서 휴대폰과 충전식 조명에 쓰는 배터리', 29900, 14, NULL),
    ('야간 안전·우천', '반사 팔밴드', '야간 산책 때 팔에 감는 반사 밴드', 5900, 40, NULL),
    ('야간 안전·우천', '반사 조끼', '겉옷 위에 가볍게 입는 반사 조끼', 14900, 20, NULL),
    ('야간 안전·우천', '접이식 우비', '갑작스러운 비에 대비해 챙기는 휴대용 우비', 11900, 26, NULL),
    ('야간 안전·우천', '방수 휴대폰 파우치', '비 오는 날 휴대폰을 넣어 두는 파우치', 9900, 0, NULL),
    ('야간 안전·우천', '휴대용 구급 파우치', '밴드와 소독용품을 정리하는 작은 파우치', 15900, 18, NULL),
    ('야간 안전·우천', '비상 보온포', '접어서 챙길 수 있는 비상용 보온포', 4900, 30, NULL),
    ('캠핑 식기', '캠핑 머그컵', '캠핑장에서 차나 커피를 마실 때 쓰는 컵', 12500, 4, 'Noibat Ceramic Mug'),
    ('캠핑 식기', '미니 도마', '야외에서 간단한 식재료를 손질하는 도마', 23900, 13, 'Noibat Cutting Board'),
    ('캠핑 식기', '접이식 수저 세트', '접어서 보관하는 숟가락·포크 세트', 9900, 24, NULL),
    ('캠핑 식기', '밀폐 용기', '간식이나 식재료를 나눠 담는 용기', 11900, 22, NULL),
    ('캠핑 식기', '보온병', '따뜻한 음료를 챙겨 갈 때 쓰는 병', 32900, 12, NULL),
    ('캠핑 식기', '실리콘 접시', '가볍게 챙겨 야외에서 쓰는 접시', 8900, 25, NULL),
    ('휴대·수납', '캠핑 타월', '캠핑장과 야외 활동에서 쓰는 휴대용 타월', 8900, 24, 'Noibat Kitchen Towel'),
    ('휴대·수납', '접이식 배낭', '사용 후 작게 접어 보관하는 배낭', 22900, 18, NULL),
    ('휴대·수납', '방수 수납백', '젖은 물건과 마른 짐을 나눠 담는 가방', 16900, 20, NULL),
    ('휴대·수납', '장비 정리 파우치', '케이블과 소형 장비를 모아 넣는 파우치', 13900, 28, NULL),
    ('휴대·수납', '랜턴 케이스', '이동할 때 랜턴을 따로 담는 케이스', 12900, 16, NULL),
    ('휴대·수납', '접이식 장바구니', '간단한 장보기와 캠핑용품 운반에 쓰는 가방', 6900, 35, NULL),
    ('휴식·보온', '접이식 방석', '벤치나 야외 바닥에서 펼쳐 쓰는 방석', 9900, 22, NULL),
    ('휴식·보온', '경량 담요', '저녁 캠핑 때 어깨나 무릎에 덮는 담요', 27900, 15, NULL),
    ('휴식·보온', '에어 베개', '공기를 넣어 쓰고 작게 접는 캠핑 베개', 15900, 18, NULL),
    ('휴식·보온', '발열 손난로', '추운 날 주머니에 챙기는 손난로 묶음', 5900, 32, NULL),
    ('휴식·보온', '방풍 장갑', '바람 부는 날 야외에서 착용하는 장갑', 19900, 20, NULL),
    ('휴식·보온', '담요 고정 스트랩', '둘둘 만 담요를 묶어 운반하는 스트랩', 6900, 25, NULL);

START TRANSACTION;

-- Reuse the preview category when it contains only the original demo items.
SELECT MIN(legacy.id) INTO @noibat_legacy_category_id
FROM categories AS legacy
WHERE legacy.name = 'Noibat Kitchen Category'
  AND NOT EXISTS (
      SELECT 1
      FROM products AS p
      LEFT JOIN noibat_catalog_seed AS item ON item.legacy_name = p.name
      WHERE p.category_id = legacy.id AND item.legacy_name IS NULL
  );

UPDATE categories AS legacy
LEFT JOIN categories AS target ON target.name = '캠핑 식기'
SET legacy.name = '캠핑 식기'
WHERE legacy.id = @noibat_legacy_category_id AND target.id IS NULL;

INSERT INTO categories (name)
SELECT DISTINCT item.category_name
FROM noibat_catalog_seed AS item
LEFT JOIN categories AS c ON c.name = item.category_name
WHERE c.id IS NULL;

-- Keep the original product IDs, prices, and current stock.
UPDATE products AS p
JOIN categories AS source ON source.id = p.category_id
JOIN noibat_catalog_seed AS item ON item.legacy_name = p.name
JOIN (SELECT name, MIN(id) AS id FROM categories GROUP BY name) AS target
    ON target.name = item.category_name
LEFT JOIN products AS existing ON existing.name = item.product_name
SET p.name = item.product_name,
    p.description = CASE
        WHEN p.description IS NULL OR p.description = 'Catalog preview sample' THEN item.description
        ELSE p.description
    END,
    p.category_id = target.id
WHERE source.name IN ('Noibat Kitchen Category', '캠핑 식기')
  AND existing.id IS NULL;

INSERT INTO products (name, description, price, stock, category_id)
SELECT item.product_name, item.description, item.price, item.stock, target.id
FROM noibat_catalog_seed AS item
JOIN (SELECT name, MIN(id) AS id FROM categories GROUP BY name) AS target
    ON target.name = item.category_name
LEFT JOIN products AS existing ON existing.name = item.product_name
WHERE existing.id IS NULL
ORDER BY item.category_name, item.product_name;

COMMIT;
DROP TEMPORARY TABLE noibat_catalog_seed;

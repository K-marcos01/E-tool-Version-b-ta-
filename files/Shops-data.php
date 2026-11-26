<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/security.php';
require_once dirname(__DIR__) . '/config/db.php';

function formatPrice(float|int|string $price): string
{
    return number_format((float)$price, 0, ',', ' ') . ' FCFA';
}

function getStockInfo(int $stock): array
{
    if ($stock <= 0) {
        return ['class' => 'stock-out', 'label' => 'Rupture de stock'];
    }
    if ($stock <= 5) {
        return ['class' => 'stock-low', 'label' => "Plus que {$stock} en stock"];
    }
    return ['class' => 'stock-ok', 'label' => "En stock ({$stock})"];
}

function getAllShops(): array
{
    $pdo = get_pdo();
    $sql = "SELECT s.id, s.name, s.description, s.location,
                   s.banner_image, s.avatar_image, s.rating, s.is_open,
                   u.name AS vendor_name, u.avatar AS vendor_avatar,
                   u.bio AS vendor_bio, EXTRACT(YEAR FROM u.created_at) AS vendor_since,
                   COUNT(p.id) AS products_count
            FROM shops s
            INNER JOIN users u ON u.id = s.user_id
            LEFT JOIN products p ON p.shop_id = s.id AND p.is_active = TRUE
            WHERE s.is_active = TRUE
            GROUP BY s.id, u.id
            ORDER BY s.id ASC";

    $rows = $pdo->query($sql)->fetchAll();
    $defaultImg = '../Img/' . rawurlencode("Dynamic 'E' Logo for E-tool Project.png");

    return array_map(static function (array $r) use ($defaultImg): array {
        $banner = $r['banner_image'] ?: '../Img/HOME.jpeg';
        $avatar = $r['avatar_image'] ?: $defaultImg;
        return [
            'id'             => (int)$r['id'],
            'name'           => $r['name'],
            'description'    => $r['description'] ?? '',
            'location'       => $r['location'] ?? 'Pointe-Noire, Congo',
            'banner'         => $banner,
            'image'          => $banner,
            'avatar'         => $avatar,
            'rating'         => (float)$r['rating'],
            'is_open'        => (bool)$r['is_open'],
            'vendor'         => $r['vendor_name'],
            'vendor_name'    => $r['vendor_name'],
            'vendor_avatar'  => $r['vendor_avatar'] ?: $defaultImg,
            'vendor_bio'     => $r['vendor_bio'] ?: 'Artisan partenaire vérifié sur E-tool.',
            'vendor_since'   => (string)($r['vendor_since'] ?? date('Y')),
            'products_count' => (int)$r['products_count'],
        ];
    }, $rows);
}

function getShopById(int $shopId): ?array
{
    $pdo = get_pdo();
    $sql = "SELECT s.id, s.name, s.description, s.location,
                   s.banner_image, s.avatar_image, s.rating, s.is_open,
                   u.name AS vendor_name, u.avatar AS vendor_avatar,
                   u.bio AS vendor_bio, EXTRACT(YEAR FROM u.created_at) AS vendor_since
            FROM shops s
            INNER JOIN users u ON u.id = s.user_id
            WHERE s.id = :id AND s.is_active = TRUE
            LIMIT 1";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([':id' => $shopId]);
    $r = $stmt->fetch();

    if (!$r) {
        return null;
    }

    $defaultImg = '../Img/' . rawurlencode("Dynamic 'E' Logo for E-tool Project.png");
    $banner = $r['banner_image'] ?: '../Img/HOME.jpeg';

    return [
        'id'            => (int)$r['id'],
        'name'          => $r['name'],
        'description'   => $r['description'] ?? '',
        'location'      => $r['location'] ?? 'Pointe-Noire, Congo',
        'banner'        => $banner,
        'image'         => $banner,
        'avatar'        => $r['avatar_image'] ?: $defaultImg,
        'rating'        => (float)$r['rating'],
        'is_open'       => (bool)$r['is_open'],
        'vendor'        => $r['vendor_name'],
        'vendor_name'   => $r['vendor_name'],
        'vendor_avatar' => $r['vendor_avatar'] ?: $defaultImg,
        'vendor_bio'    => $r['vendor_bio'] ?: 'Artisan partenaire vérifié sur E-tool.',
        'vendor_since'  => (string)($r['vendor_since'] ?? date('Y')),
    ];
}

function getFirstShopId(): ?int
{
    $pdo = get_pdo();
    $id = $pdo->query("SELECT id FROM shops WHERE is_active = TRUE ORDER BY id ASC LIMIT 1")->fetchColumn();
    return $id !== false ? (int)$id : null;
}

function getProductsByShop(int $shopId): array
{
    $pdo = get_pdo();
    $sql = "SELECT p.id, p.shop_id, p.category_id, p.name, p.description,
                   p.price, p.old_price, p.image, p.stock, p.rating, p.is_new,
                   COALESCE(c.name, 'Artisanat') AS category_name,
                   COALESCE(c.slug, 'artisanat') AS category_slug,
                   s.name AS shop_name
            FROM products p
            INNER JOIN shops s ON s.id = p.shop_id
            LEFT JOIN categories c ON c.id = p.category_id
            WHERE p.shop_id = :shop_id AND p.is_active = TRUE
            ORDER BY p.id ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([':shop_id' => $shopId]);
    $rows = $stmt->fetchAll();

    return array_map(static function (array $p): array {
        return [
            'id'          => (int)$p['id'],
            'shop_id'     => (int)$p['shop_id'],
            'shop_name'   => $p['shop_name'],
            'category_id' => $p['category_id'] ? (int)$p['category_id'] : null,
            'category'    => $p['category_name'],
            'cat_slug'    => $p['category_slug'],
            'name'        => $p['name'],
            'description' => $p['description'] ?? '',
            'price'       => (float)$p['price'],
            'old_price'   => $p['old_price'] !== null ? (float)$p['old_price'] : null,
            'image'       => $p['image'] ?: '../Img/Deco%201.jpeg',
            'stock'       => (int)$p['stock'],
            'rating'      => (float)$p['rating'],
            'is_new'      => (bool)$p['is_new'],
        ];
    }, $rows);
}

function getAllProducts(): array
{
    $pdo = get_pdo();
    $sql = "SELECT p.id, p.shop_id, p.category_id, p.name, p.description,
                   p.price, p.old_price, p.image, p.stock, p.rating, p.is_new,
                   COALESCE(c.name, 'Artisanat') AS category_name,
                   COALESCE(c.slug, 'artisanat') AS category_slug,
                   s.name AS shop_name
            FROM products p
            INNER JOIN shops s ON s.id = p.shop_id
            LEFT JOIN categories c ON c.id = p.category_id
            WHERE p.is_active = TRUE AND s.is_active = TRUE
            ORDER BY p.id ASC";

    $rows = $pdo->query($sql)->fetchAll();

    return array_map(static function (array $p): array {
        return [
            'id'          => (int)$p['id'],
            'shop_id'     => (int)$p['shop_id'],
            'shop_name'   => $p['shop_name'],
            'category_id' => $p['category_id'] ? (int)$p['category_id'] : null,
            'category'    => $p['category_name'],
            'cat_slug'    => $p['category_slug'],
            'name'        => $p['name'],
            'description' => $p['description'] ?? '',
            'price'       => (float)$p['price'],
            'old_price'   => $p['old_price'] !== null ? (float)$p['old_price'] : null,
            'image'       => $p['image'] ?: '../Img/Deco%201.jpeg',
            'stock'       => (int)$p['stock'],
            'rating'      => (float)$p['rating'],
            'is_new'      => (bool)$p['is_new'],
        ];
    }, $rows);
}

function getCategoriesFromProducts(array $products): array
{
    $map = [];
    foreach ($products as $p) {
        $slug = $p['cat_slug'] ?? 'artisanat';
        $name = $p['category'] ?? 'Artisanat';
        if (!isset($map[$slug])) {
            $map[$slug] = ['name' => $name, 'slug' => $slug, 'count' => 0];
        }
        $map[$slug]['count']++;
    }
    return array_values($map);
}

/* Compatibilité ascendante avec les pages qui lisent $SHOPS_DATA / $PRODUCTS_DATA */
try {
    $SHOPS_DATA    = getAllShops();
    $PRODUCTS_DATA = getAllProducts();
} catch (Throwable $e) {
    error_log('[E-tool Shops-data] ' . $e->getMessage());
    $SHOPS_DATA    = [];
    $PRODUCTS_DATA = [];
}
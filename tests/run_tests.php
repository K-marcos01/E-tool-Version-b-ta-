<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/security.php';
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/config/order_service.php';

// Initialise la session avant toute sortie CLI
init_secure_session();

$passed = 0;
$failed = 0;

function assert_true(bool $condition, string $label): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        fwrite(STDERR, "[FAIL] {$label}\n");
    }
}

echo "=== 1. Tests unitaires : Sécurité & Anti-deadlock ===\n";

// XSS escaping
assert_true(
    e('<script>alert("xss")</script>') === '&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;',
    'e() échappe les balises HTML et guillemets'
);

// CSRF token
$token = csrf_token();
assert_true(strlen($token) === 64 && ctype_xdigit($token), 'csrf_token() génère 64 caractères hex');
assert_true(csrf_verify($token) === true, 'csrf_verify() accepte le jeton valide');
assert_true(csrf_verify(str_repeat('a', 64)) === false, 'csrf_verify() rejette un jeton altéré');
assert_true(csrf_verify(null) === false, 'csrf_verify() rejette un jeton null');

// Open Redirect & CRLF
$_SERVER['HTTP_HOST'] = 'localhost:8080';
assert_true(safe_redirect_path('/files/Orders.php?ref=CMD-1') === '/files/Orders.php?ref=CMD-1', 'safe_redirect_path() autorise un chemin interne');
assert_true(safe_redirect_path('https://evil.example/phish') === '/files/Home.php', 'safe_redirect_path() bloque les domaines externes');
assert_true(safe_redirect_path('//evil.example/phish') === '/files/Home.php', 'safe_redirect_path() bloque les URL protocol-relative');
assert_true(safe_redirect_path('javascript:alert(1)') === '/files/Home.php', 'safe_redirect_path() bloque javascript:');
assert_true(safe_redirect_path("/files/Home.php\r\nSet-Cookie: a=b") === '/files/Home.php', 'safe_redirect_path() bloque les injections CRLF');
assert_true(safe_redirect_path('/\\evil.example') === '/files/Home.php', 'safe_redirect_path() bloque les antislashs');

// Tri déterministe anti-deadlock (SQLSTATE 40P01)
$normalized = normalize_cart_for_lock([
    ['id' => 9, 'qty' => 2],
    ['id' => 2, 'qty' => 1],
    ['id' => 9, 'qty' => 3],
    ['id' => 0, 'qty' => 5],
]);
assert_true(
    array_keys($normalized) === [2, 9] && $normalized[2] === 1 && $normalized[9] === 5,
    'normalize_cart_for_lock() fusionne les doublons et trie les product_id par ordre croissant'
);

echo "\n=== 2. Tests d'intégration : PostgreSQL 16 & Transactions ACID ===\n";

$pdo = get_pdo();

// Vérification du schéma et de l'idempotence du seed
$tables = $pdo->query(
    "SELECT table_name FROM information_schema.tables WHERE table_schema = 'public'"
)->fetchAll(PDO::FETCH_COLUMN);
foreach (['users', 'categories', 'shops', 'products', 'orders', 'order_items'] as $table) {
    assert_true(in_array($table, $tables, true), "Table '{$table}' présente");
}

assert_true((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 2, 'Seed idempotent : exactement 2 utilisateurs');
assert_true((int)$pdo->query('SELECT COUNT(*) FROM shops')->fetchColumn() === 2, 'Seed idempotent : exactement 2 boutiques');
assert_true((int)$pdo->query('SELECT COUNT(*) FROM products')->fetchColumn() === 12, 'Seed idempotent : exactement 12 produits');

// Contrainte CHECK PostgreSQL (SQLSTATE 23514)
$checkBlocked = false;
try {
    $pdo->exec("INSERT INTO products (shop_id, name, price, stock) VALUES (1, 'Produit invalide', -100, 1)");
} catch (PDOException $e) {
    $checkBlocked = ($e->getCode() === '23514');
}
assert_true($checkBlocked, 'Contrainte CHECK price >= 0 bloquée par PostgreSQL (SQLSTATE 23514)');

// Transaction ACID : succès + recalcul serveur du prix + décrément du stock
$stockBeforeP1 = (int)$pdo->query('SELECT stock FROM products WHERE id = 1')->fetchColumn();
$stockBeforeP2 = (int)$pdo->query('SELECT stock FROM products WHERE id = 2')->fetchColumn();
$priceP1       = (float)$pdo->query('SELECT price FROM products WHERE id = 1')->fetchColumn();
$priceP2       = (float)$pdo->query('SELECT price FROM products WHERE id = 2')->fetchColumn();

$createdOrderId = null;
try {
    $orderResult = place_order_transaction(
        $pdo,
        2, // client@etool.cg
        [
            ['id' => 2, 'qty' => 1, 'price' => 1.0], // prix volontairement falsifié côté client
            ['id' => 1, 'qty' => 2, 'price' => 1.0],
        ],
        'Quartier Loandjili, Pointe-Noire',
        'Mobile Money',
        'Test automatisé'
    );
    $createdOrderId = $orderResult['order_id'];

    $expectedSubtotal = ($priceP1 * 2) + $priceP2;
    $stockAfterP1     = (int)$pdo->query('SELECT stock FROM products WHERE id = 1')->fetchColumn();
    $stockAfterP2     = (int)$pdo->query('SELECT stock FROM products WHERE id = 2')->fetchColumn();

    assert_true($createdOrderId > 0, 'place_order_transaction() crée la commande et retourne son ID');
    assert_true(abs($orderResult['subtotal'] - $expectedSubtotal) < 0.01, 'Le sous-total est recalculé depuis PostgreSQL (prix client ignoré)');
    assert_true(abs($orderResult['total_amount'] - ($expectedSubtotal + ORDER_SHIPPING_FEE)) < 0.01, 'Le total inclut les frais de livraison');
    assert_true($stockAfterP1 === $stockBeforeP1 - 2 && $stockAfterP2 === $stockBeforeP2 - 1, 'Les stocks sont décrémentés exactement dans la transaction');
} finally {
    if ($createdOrderId !== null) {
        $stmtDel = $pdo->prepare('DELETE FROM orders WHERE id = :id');
        $stmtDel->execute([':id' => $createdOrderId]);
    }
    $pdo->prepare('UPDATE products SET stock = :s WHERE id = 1')->execute([':s' => $stockBeforeP1]);
    $pdo->prepare('UPDATE products SET stock = :s WHERE id = 2')->execute([':s' => $stockBeforeP2]);
}

// Transaction ACID : rollBack() atomique si un produit du panier manque de stock
$ordersCountBefore = (int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();
$rollbackTriggered = false;
try {
    place_order_transaction(
        $pdo,
        2,
        [
            ['id' => 1, 'qty' => 1],       // stock suffisant
            ['id' => 12, 'qty' => 999999], // rupture garantie
        ],
        'Quartier Centre-Ville, Pointe-Noire'
    );
} catch (RuntimeException $e) {
    $rollbackTriggered = str_contains($e->getMessage(), 'Stock insuffisant');
}

$stockP1AfterRollback = (int)$pdo->query('SELECT stock FROM products WHERE id = 1')->fetchColumn();
$ordersCountAfter     = (int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();

assert_true($rollbackTriggered, 'place_order_transaction() rejette un panier en rupture de stock');
assert_true($stockP1AfterRollback === $stockBeforeP1, 'rollBack() préserve intact le stock du 1er produit');
assert_true($ordersCountAfter === $ordersCountBefore, 'rollBack() ne laisse aucune commande orpheline en base');

echo "\nRésumé : {$passed} réussi(s), {$failed} échoué(s).\n";
exit($failed > 0 ? 1 : 0);
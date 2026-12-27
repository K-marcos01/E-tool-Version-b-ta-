<?php
declare(strict_types=1);

require_once __DIR__ . '/config/security.php';
require_once __DIR__ . '/config/db.php';

init_secure_session();
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Méthode non autorisée.']);
    exit();
}

$csrfToken = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
if (!csrf_verify(is_string($csrfToken) ? $csrfToken : null)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Session expirée ou jeton CSRF invalide. Rechargez la page.']);
    exit();
}

/* Vérification d'authentification */
if (!isset($_SESSION['user_id'])) {
    $shopUrl     = safe_redirect_path($_SERVER['HTTP_REFERER'] ?? '/files/Home.php');
    $registerUrl = '/Auth/Register.php?redirect_to=' . urlencode($shopUrl);

    echo json_encode([
        'success'  => false,
        'redirect' => $registerUrl,
        'message'  => 'Connexion requise pour commander.',
    ]);
    exit();
}

$productId = filter_input(INPUT_POST, 'product_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$quantity  = filter_input(INPUT_POST, 'quantity', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 99]]) ?? 1;

if (!$productId) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Produit invalide.']);
    exit();
}

try {
    $pdo  = get_pdo();
    $stmt = $pdo->prepare('SELECT id, name, price, image, stock FROM products WHERE id = :id AND is_active = TRUE LIMIT 1');
    $stmt->execute([':id' => $productId]);
    $product = $stmt->fetch();

    if (!$product) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Produit introuvable.']);
        exit();
    }

    if ((int)$product['stock'] <= 0) {
        echo json_encode(['success' => false, 'message' => 'Ce produit est en rupture de stock.']);
        exit();
    }

    if (!isset($_SESSION['cart'])) {
        $_SESSION['cart'] = [];
    }

    $found = false;
    foreach ($_SESSION['cart'] as &$item) {
        if ((int)$item['id'] === $productId) {
            $item['qty'] = min($item['qty'] + $quantity, (int)$product['stock']);
            $found = true;
            break;
        }
    }
    unset($item);

    if (!$found) {
        $_SESSION['cart'][] = [
            'id'    => $productId,
            'name'  => $product['name'],
            'price' => (float)$product['price'],
            'image' => $product['image'] ?? '',
            'qty'   => min($quantity, (int)$product['stock']),
        ];
    }

    $cartCount = array_sum(array_column($_SESSION['cart'], 'qty'));

    echo json_encode([
        'success'    => true,
        'cart_count' => $cartCount,
        'message'    => $product['name'] . ' ajouté au panier.',
    ]);
} catch (Throwable $e) {
    error_log('[E-tool Cart] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Erreur serveur lors de l\'ajout au panier.']);
}
exit();
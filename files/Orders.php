<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/security.php';
require_once dirname(__DIR__) . '/config/db.php';
init_secure_session();

if (!isset($_SESSION['user_id'])) {
    header('Location: /Auth/Login.php?redirect_to=' . urlencode('/files/Orders.php'));
    exit();
}

require_once __DIR__ . '/Shops-data.php';

$userId       = (int)$_SESSION['user_id'];
$checkoutErr  = '';
$checkoutOk   = $_SESSION['order_success'] ?? '';
unset($_SESSION['order_success']);

/* ════════════════════════════════════════════════════════════
   TRAITEMENT POST : VIDER LE PANIER OU VALIDER LA COMMANDE (ACID)
════════════════════════════════════════════════════════════ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['csrf_token'] ?? null)) {
        $checkoutErr = 'Jeton de sécurité invalide. Veuillez recharger la page.';
    } else {
        $postAction = $_POST['action'] ?? '';

        if ($postAction === 'clear_cart') {
            unset($_SESSION['cart']);
            header('Location: /files/Orders.php');
            exit();
        }

        if ($postAction === 'place_order' && !empty($_SESSION['cart'])) {
            $address = trim($_POST['shipping_address'] ?? '');
            $payment = trim($_POST['payment_method'] ?? 'Mobile Money');
            $note    = trim($_POST['note'] ?? '');

            $allowedPayments = ['Mobile Money', 'Airtel Money', 'Carte bancaire', 'Paiement à la livraison'];
            if (!in_array($payment, $allowedPayments, true)) {
                $payment = 'Mobile Money';
            }

            if (mb_strlen($address) < 5) {
                $checkoutErr = 'Veuillez renseigner une adresse de livraison valide (quartier, ville).';
            } else {
                $pdo = get_pdo();
                try {
                    $pdo->beginTransaction();

                    $subtotal   = 0.0;
                    $shipping   = 2500.0;
                    $validLines = [];

                    /* Verrouillage pessimiste (FOR UPDATE) pour garantir la cohérence des stocks */
                    $lockStmt = $pdo->prepare(
                        'SELECT id, name, price, stock
                         FROM products
                         WHERE id = :id AND is_active = TRUE
                         FOR UPDATE'
                    );

                    foreach ($_SESSION['cart'] as $cartItem) {
                        $pid = (int)$cartItem['id'];
                        $qty = max(1, (int)$cartItem['qty']);

                        $lockStmt->execute([':id' => $pid]);
                        $dbProd = $lockStmt->fetch();

                        if (!$dbProd) {
                            throw new RuntimeException('Un produit du panier n\'est plus disponible.');
                        }
                        if ((int)$dbProd['stock'] < $qty) {
                            throw new RuntimeException('Stock insuffisant pour : ' . $dbProd['name']);
                        }

                        $unitPrice = (float)$dbProd['price'];
                        $subtotal += $unitPrice * $qty;
                        $validLines[] = [
                            'product_id' => $pid,
                            'quantity'   => $qty,
                            'unit_price' => $unitPrice,
                        ];
                    }

                    $totalAmount = $subtotal + $shipping;
                    $orderRef    = 'CMD-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));

                    $insertOrder = $pdo->prepare(
                        'INSERT INTO orders (order_number, user_id, total_amount, shipping_fee, status, payment_method, shipping_address, note)
                         VALUES (:ref, :uid, :total, :ship, :status, :pay, :addr, :note)
                         RETURNING id'
                    );
                    $insertOrder->execute([
                        ':ref'    => $orderRef,
                        ':uid'    => $userId,
                        ':total'  => $totalAmount,
                        ':ship'   => $shipping,
                        ':status' => 'confirmed',
                        ':pay'    => $payment,
                        ':addr'   => $address,
                        ':note'   => $note !== '' ? $note : null,
                    ]);
                    $orderId = (int)$insertOrder->fetchColumn();

                    $insertItem = $pdo->prepare(
                        'INSERT INTO order_items (order_id, product_id, quantity, unit_price)
                         VALUES (:oid, :pid, :qty, :price)'
                    );
                    $updateStock = $pdo->prepare(
                        'UPDATE products SET stock = stock - :qty, updated_at = CURRENT_TIMESTAMP WHERE id = :pid'
                    );

                    foreach ($validLines as $line) {
                        $insertItem->execute([
                            ':oid'   => $orderId,
                            ':pid'   => $line['product_id'],
                            ':qty'   => $line['quantity'],
                            ':price' => $line['unit_price'],
                        ]);
                        $updateStock->execute([
                            ':qty' => $line['quantity'],
                            ':pid' => $line['product_id'],
                        ]);
                    }

                    $pdo->commit();

                    unset($_SESSION['cart']);
                    $_SESSION['order_success'] = 'Commande #' . $orderRef . ' confirmée et enregistrée !';
                    header('Location: /files/Orders.php?ref=' . urlencode($orderRef));
                    exit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('[E-tool Order Transaction] ' . $e->getMessage());
                    $checkoutErr = $e instanceof RuntimeException
                        ? $e->getMessage()
                        : 'Erreur lors de l\'enregistrement de la commande.';
                }
            }
        }
    }
}

/* ════════════════════════════════════════════════════════════
   LECTURE DES COMMANDES DEPUIS POSTGRESQL (PDO)
════════════════════════════════════════════════════════════ */
$pdo = get_pdo();
$ordersStmt = $pdo->prepare(
    'SELECT id, order_number, total_amount, shipping_fee, status, payment_method, shipping_address, note, created_at
     FROM orders
     WHERE user_id = :uid
     ORDER BY created_at DESC'
);
$ordersStmt->execute([':uid' => $userId]);
$dbOrders = $ordersStmt->fetchAll();

$itemsStmt = $pdo->prepare(
    'SELECT oi.quantity, oi.unit_price, p.id AS product_id, p.name AS product_name, p.image AS product_image,
            s.id AS shop_id, s.name AS shop_name, u.name AS vendor_name
     FROM order_items oi
     INNER JOIN products p ON p.id = oi.product_id
     INNER JOIN shops s ON s.id = p.shop_id
     INNER JOIN users u ON u.id = s.user_id
     WHERE oi.order_id = :oid'
);

$orders = [];
foreach ($dbOrders as $o) {
    $itemsStmt->execute([':oid' => (int)$o['id']]);
    $rawItems = $itemsStmt->fetchAll();

    $items = [];
    $subtotal = 0.0;
    foreach ($rawItems as $it) {
        $subtotal += (float)$it['unit_price'] * (int)$it['quantity'];
        $items[] = [
            'id'    => (int)$it['product_id'],
            'name'  => $it['product_name'],
            'qty'   => (int)$it['quantity'],
            'price' => (float)$it['unit_price'],
            'image' => $it['product_image'] ?: '../Img/Deco%201.jpeg',
        ];
    }

    $firstItem   = $rawItems[0] ?? [];
    $createdTs   = strtotime($o['created_at']);
    $deliveryTs  = strtotime($o['created_at'] . ' +4 days');
    $status      = $o['status'];

    $orders[] = [
        'ref'          => $o['order_number'],
        'date'         => date('d/m/Y à H:i', $createdTs),
        'delivery_est' => date('d/m/Y', $deliveryTs),
        'delivered_at' => $status === 'delivered' ? date('d/m/Y', $deliveryTs) : null,
        'status'       => $status,
        'shop_id'      => (int)($firstItem['shop_id'] ?? 1),
        'shop_name'    => $firstItem['shop_name'] ?? 'Boutique E-tool',
        'vendor_name'  => $firstItem['vendor_name'] ?? 'Artisan E-tool',
        'payment'      => $o['payment_method'],
        'address'      => $o['shipping_address'],
        'items'        => $items,
        'subtotal'     => $subtotal,
        'shipping'     => (float)$o['shipping_fee'],
        'total'        => (float)$o['total_amount'],
        'note'         => $o['note'] ?? '',
        'tracking'     => [
            ['status' => 'confirmed',  'label' => 'Commande confirmée',     'date' => date('d/m/Y H:i', $createdTs), 'done' => true],
            ['status' => 'processing', 'label' => 'Préparation en cours',    'date' => in_array($status, ['processing', 'shipped', 'delivered'], true) ? 'En cours' : 'À venir', 'done' => in_array($status, ['processing', 'shipped', 'delivered'], true)],
            ['status' => 'shipped',    'label' => 'Expédiée par le vendeur', 'date' => in_array($status, ['shipped', 'delivered'], true) ? 'Expédiée' : 'À venir', 'done' => in_array($status, ['shipped', 'delivered'], true)],
            ['status' => 'delivered',  'label' => 'Livrée',                  'date' => $status === 'delivered' ? date('d/m/Y', $deliveryTs) : 'Prévue le ' . date('d/m/Y', $deliveryTs), 'done' => $status === 'delivered'],
        ],
    ];
}

$ref          = $_GET['ref'] ?? null;
$currentOrder = null;
if ($ref) {
    foreach ($orders as $o) {
        if ($o['ref'] === $ref) {
            $currentOrder = $o;
            break;
        }
    }
}

$statusMeta = [
    'pending'    => ['label' => 'En attente',  'color' => '#F59E0B', 'bg' => 'rgba(245,158,11,.12)'],
    'confirmed'  => ['label' => 'Confirmée',   'color' => '#10B981', 'bg' => 'rgba(16,185,129,.12)'],
    'processing' => ['label' => 'En cours',    'color' => '#3B82F6', 'bg' => 'rgba(59,130,246,.12)'],
    'shipped'    => ['label' => 'Expédiée',    'color' => '#8B5CF6', 'bg' => 'rgba(139,92,246,.12)'],
    'delivered'  => ['label' => 'Livrée',      'color' => '#10B981', 'bg' => 'rgba(16,185,129,.12)'],
    'cancelled'  => ['label' => 'Annulée',     'color' => '#EF4444', 'bg' => 'rgba(239,68,68,.12)'],
];

$cartItems    = $_SESSION['cart'] ?? [];
$cartSubtotal = 0.0;
foreach ($cartItems as $ci) {
    $cartSubtotal += (float)$ci['price'] * (int)$ci['qty'];
}

include '../Includes/Header.php';
?>

<link rel="stylesheet" href="../assets/Css/Commandes/orders.css">
<link rel="stylesheet" href="../assets/Css/fix-overflow.css">
<link rel="stylesheet" href="../assets/Css/Home_Css/global.css">

<div class="orders-page">

    <div class="orders-header reveal">
        <div class="orders-header__left">
            <?php if ($currentOrder): ?>
            <a href="../files/Orders.php" class="orders-back">
                <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                    <path d="M19 12H5M12 19l-7-7 7-7"/>
                </svg>
                Toutes mes commandes
            </a>
            <h1 class="orders-page-title">Commande #<?php echo e($currentOrder['ref']); ?></h1>
            <?php else: ?>
            <h1 class="orders-page-title">Panier &amp; Commandes</h1>
            <p class="orders-page-sub"><?php echo count($orders); ?> commande<?php echo count($orders) > 1 ? 's' : ''; ?> enregistrée<?php echo count($orders) > 1 ? 's' : ''; ?></p>
            <?php endif; ?>
        </div>
        <a href="./Shop-detail.php" class="btn-outline" style="flex-shrink:0; font-size:.875rem;">
            Continuer mes achats
        </a>
    </div>

    <?php if ($checkoutOk): ?>
    <div style="background:#ECFDF5;border:1px solid #10B981;color:#065F46;padding:1rem 1.25rem;border-radius:12px;margin-bottom:1.5rem;font-weight:600;">
        <?php echo e($checkoutOk); ?>
    </div>
    <?php endif; ?>

    <?php if ($checkoutErr): ?>
    <div style="background:#FEF2F2;border:1px solid #EF4444;color:#991B1B;padding:1rem 1.25rem;border-radius:12px;margin-bottom:1.5rem;font-weight:600;">
        <?php echo e($checkoutErr); ?>
    </div>
    <?php endif; ?>

    <!-- ══ PANIER ACTIF : VALIDATION DE COMMANDE (TRANSACTION SQL) ══ -->
    <?php if (!empty($cartItems) && !$currentOrder): ?>
    <div style="background:#fff;border:1px solid #E5E1D8;border-radius:16px;padding:1.5rem;margin-bottom:2rem;box-shadow:0 4px 20px rgba(0,0,0,.04);">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:1rem;flex-wrap:wrap;gap:.5rem;">
            <h2 style="font-family:'Playfair Display',serif;font-size:1.35rem;font-weight:900;color:#111111;margin:0;">
                Votre panier en cours (<?php echo array_sum(array_column($cartItems, 'qty')); ?> article(s))
            </h2>
            <form method="POST" action="Orders.php" style="margin:0;">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                <input type="hidden" name="action" value="clear_cart">
                <button type="submit" style="background:none;border:none;color:#DC2626;font-size:.85rem;font-weight:600;cursor:pointer;">
                    Vider le panier
                </button>
            </form>
        </div>

        <div class="receipt__items" style="margin-bottom:1.25rem;">
            <?php foreach ($cartItems as $item): ?>
            <div class="receipt__item">
                <img src="<?php echo e($item['image'] ?: '../Img/Deco%201.jpeg'); ?>" alt="<?php echo e($item['name']); ?>" class="receipt__item-img">
                <div class="receipt__item-info">
                    <p class="receipt__item-name"><?php echo e($item['name']); ?></p>
                    <p class="receipt__item-qty">Quantité : <?php echo (int)$item['qty']; ?> × <?php echo formatPrice($item['price']); ?></p>
                </div>
                <div class="receipt__item-price">
                    <?php echo formatPrice($item['price'] * $item['qty']); ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <form method="POST" action="Orders.php" style="display:grid;gap:1rem;border-top:1px solid #E5E1D8;padding-top:1.25rem;">
            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="place_order">

            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:1rem;">
                <div>
                    <label for="shipping_address" style="display:block;font-size:.85rem;font-weight:600;color:#374151;margin-bottom:.35rem;">
                        Adresse de livraison *
                    </label>
                    <input type="text" id="shipping_address" name="shipping_address" required
                           placeholder="Ex: Quartier Loandjili, Pointe-Noire"
                           style="width:100%;padding:.65rem .85rem;border:1px solid #D1D5DB;border-radius:10px;font-size:.9rem;">
                </div>
                <div>
                    <label for="payment_method" style="display:block;font-size:.85rem;font-weight:600;color:#374151;margin-bottom:.35rem;">
                        Mode de paiement
                    </label>
                    <select id="payment_method" name="payment_method"
                            style="width:100%;padding:.65rem .85rem;border:1px solid #D1D5DB;border-radius:10px;font-size:.9rem;background:#fff;">
                        <option value="Mobile Money">MTN Mobile Money</option>
                        <option value="Airtel Money">Airtel Money</option>
                        <option value="Carte bancaire">Carte bancaire</option>
                        <option value="Paiement à la livraison">Paiement à la livraison</option>
                    </select>
                </div>
            </div>

            <div>
                <label for="order_note" style="display:block;font-size:.85rem;font-weight:600;color:#374151;margin-bottom:.35rem;">
                    Note au vendeur (optionnel)
                </label>
                <input type="text" id="order_note" name="note"
                       placeholder="Instructions de livraison..."
                       style="width:100%;padding:.65rem .85rem;border:1px solid #D1D5DB;border-radius:10px;font-size:.9rem;">
            </div>

            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem;background:#F9FAFB;padding:1rem;border-radius:12px;">
                <div>
                    <div style="font-size:.85rem;color:#6B7280;">Sous-total : <?php echo formatPrice($cartSubtotal); ?> + Livraison : 2 500 FCFA</div>
                    <div style="font-size:1.15rem;font-weight:800;color:#111111;">Total à payer : <?php echo formatPrice($cartSubtotal + 2500); ?></div>
                </div>
                <button type="submit" class="btn-primary" style="padding:.8rem 1.6rem;font-weight:700;">
                    Confirmer la commande →
                </button>
            </div>
        </form>
    </div>
    <?php endif; ?>

    <?php if ($currentOrder): ?>
    <!-- VUE DÉTAIL D'UNE COMMANDE — REÇU NUMÉRIQUE -->
    <div class="receipt">
        <div class="receipt__actions reveal">
            <button onclick="window.print()" class="btn-print">
                Imprimer / Télécharger
            </button>
            <a href="./Contact.php?vendor=<?php echo urlencode($currentOrder['vendor_name']); ?>&order=<?php echo urlencode($currentOrder['ref']); ?>"
               class="btn-contact-vendor">
                Contacter <?php echo e($currentOrder['vendor_name']); ?>
            </a>
        </div>

        <div class="receipt__body reveal">
            <div class="receipt__head">
                <div class="receipt__logo">
                    <img src="../Img/<?php echo rawurlencode("Dynamic 'E' Logo for E-tool Project.png"); ?>" alt="E-tool" class="receipt__logo-img">
                    <span class="receipt__logo-text">E<span>-</span>tool</span>
                </div>
                <div class="receipt__head-meta">
                    <div class="receipt__ref">Reçu #<?php echo e($currentOrder['ref']); ?></div>
                    <?php $sm = $statusMeta[$currentOrder['status']] ?? $statusMeta['confirmed']; ?>
                    <span class="receipt__status" style="color:<?php echo $sm['color']; ?>; background:<?php echo $sm['bg']; ?>;">
                        <?php echo e($sm['label']); ?>
                    </span>
                </div>
            </div>

            <div class="receipt__info-grid">
                <div class="receipt__info-block">
                    <div class="receipt__info-title">Commandé le</div>
                    <div class="receipt__info-val"><?php echo e($currentOrder['date']); ?></div>
                </div>
                <div class="receipt__info-block">
                    <div class="receipt__info-title">Livraison estimée</div>
                    <div class="receipt__info-val"><?php echo e($currentOrder['delivery_est']); ?></div>
                </div>
                <div class="receipt__info-block">
                    <div class="receipt__info-title">Boutique</div>
                    <div class="receipt__info-val"><?php echo e($currentOrder['shop_name']); ?></div>
                    <div class="receipt__info-note">par <?php echo e($currentOrder['vendor_name']); ?></div>
                </div>
                <div class="receipt__info-block">
                    <div class="receipt__info-title">Paiement</div>
                    <div class="receipt__info-val"><?php echo e($currentOrder['payment']); ?></div>
                </div>
                <div class="receipt__info-block receipt__info-block--full">
                    <div class="receipt__info-title">Adresse de livraison</div>
                    <div class="receipt__info-val"><?php echo e($currentOrder['address']); ?></div>
                </div>
                <?php if ($currentOrder['note']): ?>
                <div class="receipt__info-block receipt__info-block--full">
                    <div class="receipt__info-title">Note au vendeur</div>
                    <div class="receipt__info-val" style="font-style:italic;">"<?php echo e($currentOrder['note']); ?>"</div>
                </div>
                <?php endif; ?>
            </div>

            <div class="receipt__section-title">Articles commandés</div>
            <div class="receipt__items">
                <?php foreach ($currentOrder['items'] as $item): ?>
                <div class="receipt__item">
                    <img src="<?php echo e($item['image']); ?>" alt="<?php echo e($item['name']); ?>" class="receipt__item-img" loading="lazy">
                    <div class="receipt__item-info">
                        <p class="receipt__item-name"><?php echo e($item['name']); ?></p>
                        <p class="receipt__item-qty">Qté : <?php echo (int)$item['qty']; ?></p>
                    </div>
                    <div class="receipt__item-price">
                        <?php echo formatPrice($item['price'] * $item['qty']); ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <div class="receipt__totals">
                <div class="receipt__total-row">
                    <span>Sous-total</span>
                    <span><?php echo formatPrice($currentOrder['subtotal']); ?></span>
                </div>
                <div class="receipt__total-row">
                    <span>Frais de livraison</span>
                    <span><?php echo formatPrice($currentOrder['shipping']); ?></span>
                </div>
                <div class="receipt__total-row receipt__total-row--grand">
                    <span>Total payé</span>
                    <span><?php echo formatPrice($currentOrder['total']); ?></span>
                </div>
            </div>

            <div class="receipt__section-title">Suivi de livraison</div>
            <div class="tracking-timeline">
                <?php foreach ($currentOrder['tracking'] as $i => $step): ?>
                <div class="tracking-step <?php echo $step['done'] ? 'tracking-step--done' : ''; ?>">
                    <div class="tracking-step__dot"></div>
                    <?php if ($i < count($currentOrder['tracking']) - 1): ?>
                    <div class="tracking-step__line <?php echo $step['done'] ? 'tracking-step__line--done' : ''; ?>"></div>
                    <?php endif; ?>
                    <div class="tracking-step__info">
                        <span class="tracking-step__label"><?php echo e($step['label']); ?></span>
                        <span class="tracking-step__date"><?php echo e($step['date']); ?></span>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <?php else: ?>
    <!-- VUE LISTE DES COMMANDES -->
    <?php if (empty($orders)): ?>
    <div class="orders-empty reveal">
        <h2>Aucune commande enregistrée</h2>
        <p>Explorez les boutiques artisanales et ajoutez des articles à votre panier pour passer commande.</p>
        <a href="./Home.php" class="btn-primary">Découvrir les boutiques</a>
    </div>
    <?php else: ?>
    <div class="orders-list-full reveal-group">
        <?php foreach ($orders as $order):
            $sm = $statusMeta[$order['status']] ?? $statusMeta['confirmed'];
            $shop = getShopById($order['shop_id']);
        ?>
        <div class="order-row reveal">
            <div class="order-row__shop-img">
                <?php if ($shop): ?>
                <img src="<?php echo e($shop['image']); ?>" alt="<?php echo e($shop['name']); ?>">
                <?php endif; ?>
            </div>
            <div class="order-row__main">
                <div class="order-row__top">
                    <span class="order-row__ref">#<?php echo e($order['ref']); ?></span>
                    <span class="order-row__status" style="color:<?php echo $sm['color']; ?>; background:<?php echo $sm['bg']; ?>;">
                        <?php echo e($sm['label']); ?>
                    </span>
                </div>
                <p class="order-row__shop"><?php echo e($order['shop_name']); ?></p>
                <p class="order-row__meta">
                    <?php echo count($order['items']); ?> article<?php echo count($order['items']) > 1 ? 's' : ''; ?>
                    &nbsp;·&nbsp; <?php echo formatPrice($order['total']); ?>
                    &nbsp;·&nbsp; <?php echo e($order['date']); ?>
                </p>
            </div>
            <div class="order-row__actions">
                <a href="Orders.php?ref=<?php echo urlencode($order['ref']); ?>" class="btn-view-order">
                    Voir le reçu →
                </a>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>

</div>

<script src="../assets/Js/Commandes/orders.js"></script>
<?php include '../Includes/Footerr.php'; ?>
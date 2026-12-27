<?php
declare(strict_types=1);

const ORDER_SHIPPING_FEE = 2500.0;
const ORDER_ALLOWED_PAYMENTS = [
    'Mobile Money',
    'Airtel Money',
    'Carte bancaire',
    'Paiement à la livraison',
];

/**
 * Fusionne les doublons du panier et trie les product_id par ordre croissant
 * afin d'acquérir les verrous FOR UPDATE dans un ordre déterministe (anti-deadlock 40P01).
 *
 * @param array<int, array<string, mixed>> $cartItems
 * @return array<int, int> Map [product_id => quantity] triée par product_id croissant
 */
function normalize_cart_for_lock(array $cartItems): array
{
    $quantities = [];

    foreach ($cartItems as $item) {
        $pid = (int)($item['id'] ?? 0);
        $qty = (int)($item['qty'] ?? 0);
        if ($pid <= 0 || $qty <= 0) {
            continue;
        }
        $quantities[$pid] = ($quantities[$pid] ?? 0) + $qty;
    }

    ksort($quantities, SORT_NUMERIC);

    return $quantities;
}

/**
 * Exécute la création d'une commande dans une transaction ACID avec verrouillage pessimiste.
 *
 * @param array<int, array<string, mixed>> $cartItems
 * @return array{order_id:int, order_number:string, subtotal:float, shipping_fee:float, total_amount:float}
 */
function place_order_transaction(
    PDO $pdo,
    int $userId,
    array $cartItems,
    string $address,
    string $payment = 'Mobile Money',
    string $note = '',
    float $shipping = ORDER_SHIPPING_FEE
): array {
    $address = trim($address);
    $payment = trim($payment);
    $note    = trim($note);

    if (mb_strlen($address) < 5) {
        throw new InvalidArgumentException('Veuillez renseigner une adresse de livraison valide (quartier, ville).');
    }

    if (!in_array($payment, ORDER_ALLOWED_PAYMENTS, true)) {
        $payment = 'Mobile Money';
    }

    $orderedCart = normalize_cart_for_lock($cartItems);
    if (empty($orderedCart)) {
        throw new RuntimeException('Votre panier est vide.');
    }

    try {
        $pdo->beginTransaction();

        $subtotal   = 0.0;
        $validLines = [];

        $lockStmt = $pdo->prepare(
            'SELECT id, name, price, stock
             FROM products
             WHERE id = :id AND is_active = TRUE
             FOR UPDATE'
        );

        foreach ($orderedCart as $pid => $qty) {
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

        return [
            'order_id'     => $orderId,
            'order_number' => $orderRef,
            'subtotal'     => $subtotal,
            'shipping_fee' => $shipping,
            'total_amount' => $totalAmount,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
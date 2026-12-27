<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/security.php';
require_once dirname(__DIR__) . '/config/db.php';

init_secure_session();

if (!isset($_SESSION['user_id'])) {
    header('Location: /Auth/Login.php?redirect_to=' . urlencode('/files/Profile.php'));
    exit();
}

$userId = (int)$_SESSION['user_id'];
$pdo    = get_pdo();

/* TRAITEMENT POST : MISE À JOUR DU PROFIL (CSRF + PDO) */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['csrf_token'] ?? null)) {
        $_SESSION['profile_error'] = 'Session expirée ou jeton CSRF invalide. Veuillez réessayer.';
        header('Location: /files/Profile.php');
        exit();
    }

    if (($_POST['action'] ?? '') === 'update_profile') {
        $name       = trim($_POST['name'] ?? '');
        $email      = trim(strtolower($_POST['email'] ?? ''));
        $phone      = trim($_POST['phone'] ?? '');
        $address    = trim($_POST['address'] ?? '');
        $pwdCurrent = $_POST['password_current'] ?? '';
        $pwdNew     = $_POST['password_new'] ?? '';

        $errors = [];
        if (mb_strlen($name) < 2) {
            $errors[] = 'Le nom doit contenir au moins 2 caractères.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Adresse e-mail invalide.';
        }

        $newHash = null;
        if ($pwdNew !== '' || $pwdCurrent !== '') {
            if (strlen($pwdNew) < 8) {
                $errors[] = 'Le nouveau mot de passe doit contenir au moins 8 caractères.';
            } else {
                $pwdStmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id LIMIT 1');
                $pwdStmt->execute([':id' => $userId]);
                $currentHash = (string)$pwdStmt->fetchColumn();

                if ($currentHash === '' || !password_verify($pwdCurrent, $currentHash)) {
                    $errors[] = 'Le mot de passe actuel est incorrect.';
                } else {
                    $newHash = password_hash($pwdNew, PASSWORD_BCRYPT);
                }
            }
        }

        if (empty($errors)) {
            try {
                $checkEmail = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = :email AND id <> :id LIMIT 1');
                $checkEmail->execute([':email' => $email, ':id' => $userId]);

                if ($checkEmail->fetch()) {
                    $errors[] = 'Cette adresse e-mail est déjà utilisée par un autre compte.';
                } else {
                    if ($newHash !== null) {
                        $update = $pdo->prepare(
                            'UPDATE users SET name = :name, email = :email, phone = :phone, password_hash = :hash WHERE id = :id'
                        );
                        $update->execute([
                            ':name'  => $name,
                            ':email' => $email,
                            ':phone' => $phone !== '' ? $phone : null,
                            ':hash'  => $newHash,
                            ':id'    => $userId,
                        ]);
                        session_regenerate_id(true);
                    } else {
                        $update = $pdo->prepare(
                            'UPDATE users SET name = :name, email = :email, phone = :phone WHERE id = :id'
                        );
                        $update->execute([
                            ':name'  => $name,
                            ':email' => $email,
                            ':phone' => $phone !== '' ? $phone : null,
                            ':id'    => $userId,
                        ]);
                    }

                    $_SESSION['user_name']       = $name;
                    $_SESSION['user_email']      = $email;
                    $_SESSION['user_phone']      = $phone;
                    $_SESSION['user_address']    = $address;
                    $_SESSION['profile_success'] = 'Vos informations ont été mises à jour.';
                }
            } catch (Throwable $e) {
                error_log('[E-tool Profile] ' . $e->getMessage());
                $errors[] = 'Erreur technique lors de la mise à jour du profil.';
            }
        }

        if (!empty($errors)) {
            $_SESSION['profile_error'] = implode(' ', $errors);
        }

        header('Location: /files/Profile.php');
        exit();
    }
}

/* LECTURE DES DONNÉES DEPUIS POSTGRESQL (PDO) */
$user = [
    'id'     => $userId,
    'name'   => $_SESSION['user_name']   ?? 'Utilisateur',
    'email'  => $_SESSION['user_email']  ?? '',
    'role'   => $_SESSION['user_role']   ?? 'client',
    'phone'  => $_SESSION['user_phone']  ?? '',
    'avatar' => $_SESSION['user_avatar'] ?? '',
    'since'  => $_SESSION['user_since']  ?? date('Y'),
];

$isVendor = ($user['role'] === 'vendor');

$ordersStmt = $pdo->prepare(
    'SELECT order_number, status, total_amount, created_at
     FROM orders
     WHERE user_id = :uid
     ORDER BY created_at DESC'
);
$ordersStmt->execute([':uid' => $userId]);
$orders = $ordersStmt->fetchAll();

$myShop = null;
if ($isVendor) {
    $shopStmt = $pdo->prepare(
        'SELECT id, name, description, location, banner_image, avatar_image, rating, is_open
         FROM shops
         WHERE user_id = :uid AND is_active = TRUE
         ORDER BY id ASC
         LIMIT 1'
    );
    $shopStmt->execute([':uid' => $userId]);
    $shopRow = $shopStmt->fetch();
    if ($shopRow) {
        $defaultImg = '../Img/' . rawurlencode("Dynamic 'E' Logo for E-tool Project.png");
        $myShop = [
            'id'          => (int)$shopRow['id'],
            'name'        => $shopRow['name'],
            'description' => $shopRow['description'] ?? '',
            'location'    => $shopRow['location'] ?? 'Pointe-Noire, Congo',
            'banner'      => $shopRow['banner_image'] ?: '../Img/HOME.jpeg',
            'avatar'      => $shopRow['avatar_image'] ?: $defaultImg,
            'rating'      => (float)$shopRow['rating'],
            'is_open'     => (bool)$shopRow['is_open'],
        ];
    }
}

$messages = $_SESSION['messages'] ?? [];
$cartQty  = isset($_SESSION['cart']) ? array_sum(array_column($_SESSION['cart'], 'qty')) : 0;

$stats = [
    'orders'   => count($orders),
    'cart'     => $cartQty,
    'messages' => count($messages),
];

$success = $_SESSION['profile_success'] ?? '';
$error   = $_SESSION['profile_error']   ?? '';
unset($_SESSION['profile_success'], $_SESSION['profile_error']);

$statusLabels = [
    'pending'    => 'En attente',
    'confirmed'  => 'Confirmée',
    'processing' => 'En cours',
    'shipped'    => 'Expédiée',
    'delivered'  => 'Livrée',
    'cancelled'  => 'Annulée',
];

include '../Includes/Header.php';
?>

<link rel="stylesheet" href="../assets/Css/Profil/profile.css">
<link rel="stylesheet" href="../assets/Css/fix-overflow.css">
<div class="profile-page">

    <!-- HERO PROFIL -->
    <section class="profile-hero">
        <div class="profile-hero__inner">

            <!-- Avatar + identité -->
            <div class="profile-identity reveal">
                <div class="profile-avatar-wrap">
                    <?php if (!empty($user['avatar'])): ?>
                        <img src="<?php echo e($user['avatar']); ?>"
                             alt="Avatar" class="profile-avatar">
                    <?php else: ?>
                        <div class="profile-avatar profile-avatar--initials">
                            <?php echo e(strtoupper(mb_substr($user['name'], 0, 1))); ?>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="profile-identity__text">
                    <div class="profile-role-badge">
                        <?php if ($isVendor): ?>
                            <svg width="12" height="12" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z"/>
                            </svg>
                            Vendeur
                        <?php else: ?>
                            <svg width="12" height="12" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/>
                            </svg>
                            Client
                        <?php endif; ?>
                    </div>
                    <h1 class="profile-name"><?php echo e($user['name']); ?></h1>
                    <p class="profile-email"><?php echo e($user['email']); ?></p>
                    <p class="profile-since">Membre depuis <?php echo e((string)$user['since']); ?></p>
                </div>
            </div>

            <!-- Stats rapides -->
            <div class="profile-stats reveal-group">
                <div class="profile-stat reveal">
                    <span class="profile-stat__num"><?php echo (int)$stats['orders']; ?></span>
                    <span class="profile-stat__label">Commandes</span>
                </div>
                <div class="profile-stat reveal">
                    <span class="profile-stat__num"><?php echo (int)$stats['cart']; ?></span>
                    <span class="profile-stat__label">Au panier</span>
                </div>
                <div class="profile-stat reveal">
                    <span class="profile-stat__num"><?php echo (int)$stats['messages']; ?></span>
                    <span class="profile-stat__label">Messages</span>
                </div>
            </div>
        </div>
    </section>

    <!-- CONTENU PRINCIPAL : onglets -->
    <div class="profile-body">
<?php
declare(strict_types=1);

require_once __DIR__ . '/config/security.php';
require_once __DIR__ . '/config/db.php';

init_secure_session();

/* Déconnexion rapide via GET si lien externe, sinon POST avec CSRF */
if (isset($_GET['logout'])) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
    header('Location: /Auth/Login.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /Auth/Login.php');
    exit();
}

/* Vérification CSRF obligatoire sur toute requête POST */
if (!csrf_verify($_POST['csrf_token'] ?? null)) {
    $_SESSION['auth_error'] = 'Session expirée ou requête invalide (CSRF). Veuillez réessayer.';
    header('Location: /Auth/Login.php');
    exit();
}

$action      = $_POST['action'] ?? '';
$redirect_to = safe_redirect_path($_POST['redirect_to'] ?? '/files/Home.php');

/* ════════════════════════════════════════════════════════════
   ACTION : LOGOUT
════════════════════════════════════════════════════════════ */
if ($action === 'logout') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
    header('Location: /Auth/Login.php');
    exit();
}

/* ════════════════════════════════════════════════════════════
   ACTION : LOGIN (PDO + password_verify)
════════════════════════════════════════════════════════════ */
if ($action === 'login') {
    $email    = trim(strtolower($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';

    if ($email === '' || $password === '') {
        $_SESSION['auth_error'] = 'Veuillez remplir tous les champs.';
        header('Location: /Auth/Login.php?redirect_to=' . urlencode($redirect_to));
        exit();
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $_SESSION['auth_error'] = 'Adresse e-mail invalide.';
        header('Location: /Auth/Login.php?redirect_to=' . urlencode($redirect_to));
        exit();
    }

    try {
        $pdo  = get_pdo();
        $stmt = $pdo->prepare('SELECT id, name, email, phone, password_hash, role, avatar, created_at FROM users WHERE LOWER(email) = :email LIMIT 1');
        $stmt->execute([':email' => $email]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            $_SESSION['auth_error'] = 'Email ou mot de passe incorrect.';
            header('Location: /Auth/Login.php?redirect_to=' . urlencode($redirect_to));
            exit();
        }

        session_regenerate_id(true);
        $_SESSION['user_id']     = (int)$user['id'];
        $_SESSION['user_name']   = $user['name'];
        $_SESSION['user_email']  = $user['email'];
        $_SESSION['user_role']   = $user['role'];
        $_SESSION['user_phone']  = $user['phone'] ?? '';
        $_SESSION['user_avatar'] = $user['avatar'] ?? '';
        $_SESSION['user_since']  = date('Y', strtotime($user['created_at']));

        header('Location: ' . $redirect_to);
        exit();
    } catch (Throwable $e) {
        error_log('[E-tool Login] ' . $e->getMessage());
        $_SESSION['auth_error'] = 'Erreur technique de connexion à la base de données.';
        header('Location: /Auth/Login.php?redirect_to=' . urlencode($redirect_to));
        exit();
    }
}

/* ════════════════════════════════════════════════════════════
   ACTION : REGISTER (PDO + password_hash)
════════════════════════════════════════════════════════════ */
if ($action === 'register') {
    $name     = trim($_POST['name'] ?? '');
    $email    = trim(strtolower($_POST['email'] ?? ''));
    $phone    = trim($_POST['phone'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm  = $_POST['password_confirm'] ?? '';
    $role     = in_array($_POST['role'] ?? '', ['client', 'vendor'], true) ? $_POST['role'] : 'client';
    $terms    = isset($_POST['terms']);

    $_SESSION['auth_old'] = ['name' => $name, 'email' => $email, 'phone' => $phone];

    $errors = [];
    if (mb_strlen($name) < 2) {
        $errors[] = 'Le nom doit contenir au moins 2 caractères.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Adresse e-mail invalide.';
    }
    if (strlen($password) < 8) {
        $errors[] = 'Le mot de passe doit contenir au moins 8 caractères.';
    }
    if ($password !== $confirm) {
        $errors[] = 'Les mots de passe ne correspondent pas.';
    }
    if (!$terms) {
        $errors[] = 'Veuillez accepter les conditions d\'utilisation.';
    }

    if (!empty($errors)) {
        $_SESSION['auth_error'] = implode(' ', $errors);
        header('Location: /Auth/Register.php?redirect_to=' . urlencode($redirect_to));
        exit();
    }

    try {
        $pdo = get_pdo();

        $check = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = :email LIMIT 1');
        $check->execute([':email' => $email]);
        if ($check->fetch()) {
            $_SESSION['auth_error'] = 'Cette adresse e-mail est déjà utilisée.';
            header('Location: /Auth/Register.php?redirect_to=' . urlencode($redirect_to));
            exit();
        }

        $hash = password_hash($password, PASSWORD_BCRYPT);
        $insert = $pdo->prepare(
            'INSERT INTO users (name, email, phone, password_hash, role)
             VALUES (:name, :email, :phone, :hash, :role)
             RETURNING id'
        );
        $insert->execute([
            ':name'  => $name,
            ':email' => $email,
            ':phone' => $phone !== '' ? $phone : null,
            ':hash'  => $hash,
            ':role'  => $role,
        ]);

        $newId = (int)$insert->fetchColumn();

        session_regenerate_id(true);
        $_SESSION['user_id']     = $newId;
        $_SESSION['user_name']   = $name;
        $_SESSION['user_email']  = $email;
        $_SESSION['user_role']   = $role;
        $_SESSION['user_phone']  = $phone;
        $_SESSION['user_avatar'] = '';
        $_SESSION['user_since']  = date('Y');

        unset($_SESSION['auth_old']);
        $_SESSION['auth_success'] = 'Bienvenue ' . $name . ' ! Votre compte a été créé.';

        header('Location: ' . $redirect_to);
        exit();
    } catch (Throwable $e) {
        error_log('[E-tool Register] ' . $e->getMessage());
        $_SESSION['auth_error'] = 'Impossible de créer le compte pour le moment.';
        header('Location: /Auth/Register.php?redirect_to=' . urlencode($redirect_to));
        exit();
    }
}

header('Location: /Auth/Login.php');
exit();
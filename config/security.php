<?php
declare(strict_types=1);

/**
 * Initialise une session sécurisée (HttpOnly, SameSite=Lax, HTTPS auto-détecté)
 */
function init_secure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    ini_set('session.use_strict_mode', '1');
    session_start();
}

/**
 * Échappement HTML contre les failles XSS
 */
function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Génère ou retourne le jeton CSRF de la session courante
 */
function csrf_token(): string
{
    init_secure_session();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Vérifie le jeton CSRF soumis en POST en temps constant
 */
function csrf_verify(?string $token): bool
{
    init_secure_session();
    if (empty($_SESSION['csrf_token']) || empty($token)) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Valide une URL de redirection interne (empêche les failles Open Redirect)
 */
function safe_redirect_path(?string $target, string $default = '/files/Home.php'): string
{
    $target = trim((string)$target);
    if ($target === '') {
        return $default;
    }

    // Corrige les anciens liens relatifs hérités de Int_Clients
    $target = str_replace(['../Int_Clients/', 'Int_Clients/'], '/files/', $target);

    // Rejette toute URL externe (http://, https://, //, javascript:, etc.)
    if (preg_match('#^(?:[a-z][a-z0-9+.-]*:|//)#i', $target)) {
        $parsed = parse_url($target);
        $host   = $parsed['host'] ?? '';
        $currentHost = $_SERVER['HTTP_HOST'] ?? '';
        if ($host !== '' && strcasecmp($host, $currentHost) !== 0) {
            return $default;
        }
        $path  = $parsed['path'] ?? '/files/Home.php';
        $query = isset($parsed['query']) ? '?' . $parsed['query'] : '';
        $target = $path . $query;
    }

    // Normalise les chemins relatifs ../files/ ou ../Auth/ vers la racine web
    if (str_starts_with($target, '../')) {
        $target = '/' . ltrim(substr($target, 3), '/');
    } elseif (!str_starts_with($target, '/')) {
        $target = '/' . ltrim($target, '/');
    }

    return $target;
}
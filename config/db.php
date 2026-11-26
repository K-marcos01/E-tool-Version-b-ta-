<?php
declare(strict_types=1);

/**
 * Retourne une instance PDO connectée à PostgreSQL (Neon / Docker local)
 */
function get_pdo(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $databaseUrl = getenv('DATABASE_URL') ?: ($_ENV['DATABASE_URL'] ?? '');

    if ($databaseUrl === '') {
        throw new RuntimeException('Variable d\'environnement DATABASE_URL manquante.');
    }

    $parts = parse_url($databaseUrl);
    if ($parts === false || empty($parts['host']) || empty($parts['path'])) {
        throw new RuntimeException('Format de DATABASE_URL invalide.');
    }

    $host   = $parts['host'];
    $port   = $parts['port'] ?? 5432;
    $dbname = ltrim($parts['path'], '/');
    $user   = urldecode($parts['user'] ?? '');
    $pass   = urldecode($parts['pass'] ?? '');

    parse_str($parts['query'] ?? '', $queryParams);
    $sslmode = $queryParams['sslmode'] ?? 'require';

    $dsn = sprintf(
        'pgsql:host=%s;port=%d;dbname=%s;sslmode=%s',
        $host,
        $port,
        $dbname,
        $sslmode
    );

    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    return $pdo;
}
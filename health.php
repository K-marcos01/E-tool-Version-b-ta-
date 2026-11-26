<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
header('Content-Type: application/json; charset=utf-8');

try {
    $pdo = get_pdo();
    $pdo->query('SELECT 1');
    echo json_encode([
        'status'   => 'ok',
        'service'  => 'E-tool',
        'database' => 'connected',
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'status'  => 'error',
        'message' => 'Database connection failed',
    ]);
}
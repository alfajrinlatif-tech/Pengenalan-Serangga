<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

function startUserSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    session_set_cookie_params([
        'httponly' => true,
        'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
    ]);
    session_start();
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}

function authenticatedUserId(): ?int
{
    startUserSession();
    return isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
}


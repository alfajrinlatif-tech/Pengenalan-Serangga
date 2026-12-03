<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

startUserSession();
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    jsonResponse([
        'logged_in' => isset($_SESSION['user_id']),
        'username' => $_SESSION['username'] ?? null,
        'csrf_token' => $_SESSION['csrf_token'],
    ]);
}

if ($method !== 'POST') {
    jsonResponse(['error' => 'Gunakan GET atau POST untuk mengelola akun.'], 405);
}

$payload = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($payload)
    || !is_string($payload['csrf_token'] ?? null)
    || !hash_equals($_SESSION['csrf_token'], $payload['csrf_token'])) {
    jsonResponse(['error' => 'Sesi formulir tidak valid. Muat ulang halaman lalu coba lagi.'], 403);
}

$action = $payload['action'] ?? '';
if ($action === 'logout') {
    $_SESSION = [];
    session_regenerate_id(true);
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    jsonResponse(['logged_in' => false]);
}

if (!in_array($action, ['login', 'register'], true)) {
    jsonResponse(['error' => 'Aksi akun tidak dikenal.'], 400);
}

enforceApiRateLimit('account_' . $action, 10, 10);

$username = $payload['username'] ?? null;
$password = $payload['password'] ?? null;
if (!is_string($username) || !preg_match('/^[A-Za-z0-9_]{3,32}$/', $username)) {
    jsonResponse(['error' => 'Username harus 3–32 karakter: huruf, angka, atau garis bawah.'], 400);
}
if (!is_string($password) || strlen($password) < 8 || strlen($password) > 72) {
    jsonResponse(['error' => 'Password harus terdiri dari 8–72 karakter.'], 400);
}

try {
    $connection = database();
    if ($action === 'register') {
        $statement = $connection->prepare(
            'INSERT INTO users (username, password_hash) VALUES (:username, :password_hash)'
        );
        try {
            $statement->execute([
                ':username' => $username,
                ':password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ]);
        } catch (PDOException $error) {
            if ($error->getCode() === '23000') {
                jsonResponse(['error' => 'Username sudah digunakan. Pilih username lain.'], 409);
            }
            throw $error;
        }
        $user = ['id' => (int) $connection->lastInsertId(), 'username' => $username];
    } else {
        $statement = $connection->prepare(
            'SELECT id, username, password_hash FROM users WHERE username = :username LIMIT 1'
        );
        $statement->execute([':username' => $username]);
        $user = $statement->fetch();
        if (!$user || !password_verify($password, $user['password_hash'])) {
            jsonResponse(['error' => 'Username atau password salah.'], 401);
        }
    }

    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    jsonResponse([
        'logged_in' => true,
        'username' => $user['username'],
        'csrf_token' => $_SESSION['csrf_token'],
    ]);
} catch (Throwable $error) {
    error_log('Unable to authenticate InsectID account: ' . $error->getMessage());
    jsonResponse(['error' => 'Layanan akun tidak tersedia. Pastikan database insectid sudah diperbarui.'], 500);
}


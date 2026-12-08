<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');

function jsonResponse(array $body, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function database(): PDO
{
    static $connection = null;
    if ($connection instanceof PDO) {
        return $connection;
    }

    $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    $connection = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $connection;
}

function enforceApiRateLimit(string $endpoint, int $guestLimit, int $userLimit): void
{
    $userId = function_exists('authenticatedUserId') ? authenticatedUserId() : null;
    $identifier = $userId === null
        ? 'ip:' . (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown')
        : 'user:' . $userId;
    $bucketKey = hash_hmac('sha256', $endpoint . ':' . $identifier, APP_SECRET);
    $connection = database();

    $connection->exec(
        'DELETE FROM api_rate_limits
         WHERE window_started_at < UTC_TIMESTAMP() - INTERVAL 1 DAY'
    );
    $statement = $connection->prepare(
        'INSERT INTO api_rate_limits (bucket_key, window_started_at, request_count)
         VALUES (:bucket_key, UTC_TIMESTAMP(), 1)
         ON DUPLICATE KEY UPDATE
            request_count = IF(
                window_started_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR),
                1,
                request_count + 1
            ),
            window_started_at = IF(
                window_started_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR),
                UTC_TIMESTAMP(),
                window_started_at
            )'
    );
    $statement->execute([':bucket_key' => $bucketKey]);

    $statement = $connection->prepare(
        'SELECT request_count,
                GREATEST(1, 3600 - TIMESTAMPDIFF(SECOND, window_started_at, UTC_TIMESTAMP())) AS retry_after
         FROM api_rate_limits
         WHERE bucket_key = :bucket_key'
    );
    $statement->execute([':bucket_key' => $bucketKey]);
    $usage = $statement->fetch();
    $limit = $userId === null ? $guestLimit : $userLimit;
    if (!$usage || (int) $usage['request_count'] > $limit) {
        $retryAfter = max(1, (int) ($usage['retry_after'] ?? 3600));
        header('Retry-After: ' . $retryAfter);
        jsonResponse([
            'error' => 'Batas penggunaan tercapai. Coba lagi setelah jendela pembatasan berakhir.',
        ], 429);
    }
}

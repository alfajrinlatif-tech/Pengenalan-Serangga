<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonResponse(['error' => 'Gunakan metode GET untuk mengambil foto.'], 405);
}

$userId = authenticatedUserId();
if ($userId === null) {
    jsonResponse(['error' => 'Masuk untuk membuka foto riwayat.'], 401);
}

$scanId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if ($scanId === false || $scanId === null || $scanId < 1) {
    jsonResponse(['error' => 'Foto tidak ditemukan.'], 404);
}

try {
    $statement = database()->prepare(
        'SELECT photo_path FROM scans WHERE id = :id AND user_id = :user_id LIMIT 1'
    );
    $statement->execute([':id' => $scanId, ':user_id' => $userId]);
    $scan = $statement->fetch();
} catch (Throwable $error) {
    error_log('Unable to authorize stored identification photo: ' . $error->getMessage());
    jsonResponse(['error' => 'Foto riwayat tidak dapat dibuka.'], 500);
}

if (!$scan || !is_string($scan['photo_path']) || $scan['photo_path'] === '') {
    jsonResponse(['error' => 'Foto tidak ditemukan.'], 404);
}

$uploadDirectory = realpath(dirname(__DIR__) . '/uploads/identifikasi');
$photoPath = realpath(dirname(__DIR__) . '/' . $scan['photo_path']);
if ($uploadDirectory === false
    || $photoPath === false
    || strpos($photoPath, $uploadDirectory . DIRECTORY_SEPARATOR) !== 0
    || !is_file($photoPath)) {
    jsonResponse(['error' => 'Foto tidak ditemukan.'], 404);
}

$mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($photoPath);
$allowedMimeTypes = ['image/jpeg', 'image/png', 'image/webp'];
if (!is_string($mimeType) || !in_array($mimeType, $allowedMimeTypes, true)) {
    jsonResponse(['error' => 'Format foto riwayat tidak didukung.'], 415);
}

header('Content-Type: ' . $mimeType);
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
readfile($photoPath);

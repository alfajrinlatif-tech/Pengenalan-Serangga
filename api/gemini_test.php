<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/gemini_client.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonResponse(['error' => 'Gunakan metode GET untuk menguji koneksi Gemini.'], 405);
}

try {
    $settings = loadGeminiSettings();
} catch (RuntimeException $error) {
    jsonResponse(['error' => $error->getMessage()], 500);
}

if ($settings['api_key'] === '') {
    jsonResponse(['error' => 'API Key belum dikonfigurasi. Set GEMINI_API_KEY pada environment variable Railway atau file .env lokal, lalu redeploy.'], 503);
}

enforceApiRateLimit('gemini_test', 20, 60);

$url = 'https://generativelanguage.googleapis.com/v1beta/models/'
    . rawurlencode($settings['model']);
$result = geminiApiCall('GET', $url, null, $settings['api_key']);
if ($result['transport_error'] !== null
    || $result['status'] < 200
    || $result['status'] >= 300
    || !is_string($result['body']['name'] ?? null)) {
    geminiErrorResponse($result);
}

jsonResponse([
    'ok' => true,
    'message' => 'Koneksi Gemini berhasil.',
    'model' => $settings['model'],
]);

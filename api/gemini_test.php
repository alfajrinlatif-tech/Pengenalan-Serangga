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

$payload = [
    'contents' => [[
        'parts' => [['text' => 'Balas dengan satu kata: OK']],
    ]],
];
$result = null;
$usedModel = $settings['model'];
foreach (geminiModelCandidates($settings['model']) as $candidate) {
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
        . rawurlencode($candidate) . ':generateContent';
    $candidateResult = geminiApiCall('POST', $url, $payload, $settings['api_key']);
    $candidateStatus = (int) $candidateResult['status'];

    if ($candidateResult['transport_error'] === null
        && $candidateStatus >= 200
        && $candidateStatus < 300) {
        $result = $candidateResult;
        $usedModel = $candidate;
        break;
    }

    if ($candidateStatus !== 404) {
        $result = $candidateResult;
        break;
    }
    $result = $candidateResult;
}

if ($result === null
    || $result['transport_error'] !== null
    || $result['status'] < 200
    || $result['status'] >= 300) {
    geminiErrorResponse($result);
}

jsonResponse([
    'ok' => true,
    'message' => 'Koneksi Gemini berhasil.',
    'model' => $usedModel,
]);

<?php
declare(strict_types=1);

require_once __DIR__ . '/gemini_config.php';

function geminiApiCall(string $method, string $url, ?array $payload = null, string $apiKey = ''): array
{
    if (!function_exists('curl_init')) {
        return ['status' => 500, 'body' => null, 'transport_error' => 'Ekstensi PHP cURL belum aktif.'];
    }

    $handle = curl_init($url);
    if ($handle === false) {
        return ['status' => 500, 'body' => null, 'transport_error' => 'Klien HTTP tidak dapat dimulai.'];
    }

    $headers = ['Content-Type: application/json'];
    if ($apiKey !== '') {
        $headers[] = 'x-goog-api-key: ' . $apiKey;
    }
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => $headers,
    ];
    if ($method === 'POST') {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            curl_close($handle);
            return ['status' => 500, 'body' => null, 'transport_error' => 'Data gambar tidak dapat dikodekan.'];
        }
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = $json;
    }

    curl_setopt_array($handle, $options);
    $response = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    $transportError = $response === false;
    curl_close($handle);

    if ($transportError) {
        return ['status' => 502, 'body' => null, 'transport_error' => 'Koneksi ke Gemini gagal.'];
    }

    $body = json_decode((string) $response, true);
    return [
        'status' => $status,
        'body' => is_array($body) ? $body : null,
        'transport_error' => null,
    ];
}

function geminiErrorResponse(array $result): void
{
    if ($result['transport_error'] !== null) {
        error_log((string) $result['transport_error']);
        jsonResponse(['error' => 'Tidak dapat terhubung ke Gemini. Periksa koneksi internet server dan coba lagi.'], 502);
    }

    $status = (int) $result['status'];
    $apiMessage = (string) ($result['body']['error']['message'] ?? '');
    $apiStatus = strtoupper((string) ($result['body']['error']['status'] ?? ''));
    if (stripos($apiMessage, 'API key') !== false
        || stripos($apiMessage, 'api_key') !== false
        || $apiStatus === 'API_KEY_INVALID') {
        jsonResponse(['error' => 'API Key Gemini tidak valid atau permintaan ditolak. Periksa GEMINI_API_KEY pada environment variable Railway atau file .env lokal.'], 401);
    }
    if ($status === 401 || $status === 403) {
        jsonResponse(['error' => 'Gemini menolak akses. Periksa API Key, izin Gemini API, dan akses model pada Google AI Studio.'], 403);
    }
    if ($status === 429 || $apiStatus === 'RESOURCE_EXHAUSTED') {
        jsonResponse(['error' => 'Batas penggunaan Gemini tercapai. Tunggu hingga kuota tersedia kembali, lalu coba lagi.'], 429);
    }
    if ($status === 404) {
        $detail = trim($apiMessage);
        $bodyDetail = json_encode($result['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        jsonResponse([
            'error' => $detail !== ''
                ? 'Gemini menolak model atau format permintaan: ' . $detail
                : 'Gemini 404: ' . ($bodyDetail !== false ? $bodyDetail : 'Respons model tidak tersedia.'),
        ], 502);
    }
    if ($status >= 500) {
        jsonResponse(['error' => 'Layanan Gemini sedang mengalami gangguan. Coba lagi beberapa saat.'], 502);
    }

    $bodyDetail = json_encode($result['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    error_log('Gemini API returned HTTP ' . $status . '.');
    jsonResponse([
        'error' => 'Gemini HTTP ' . $status . ': '
            . ($bodyDetail !== false ? $bodyDetail : 'Respons tidak dapat dibaca.'),
    ], 502);
}

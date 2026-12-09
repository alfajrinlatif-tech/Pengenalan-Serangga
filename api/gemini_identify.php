<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/gemini_client.php';

set_time_limit(90);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => 'Gunakan metode POST untuk mengirim foto.'], 405);
}

try {
    $settings = loadGeminiSettings();
} catch (RuntimeException $error) {
    jsonResponse(['error' => $error->getMessage()], 500);
}
if ($settings['api_key'] === '') {
    jsonResponse(['error' => 'API Key belum dikonfigurasi. Set GEMINI_API_KEY pada environment variable Railway atau file .env lokal, lalu redeploy.'], 503);
}

enforceApiRateLimit('gemini_identify', 5, 30);

if (!isset($_FILES['image']['tmp_name']) || !is_uploaded_file($_FILES['image']['tmp_name'])) {
    jsonResponse(['error' => 'Foto tidak diterima. Pilih atau ambil foto lagi.'], 400);
}

$upload = $_FILES['image'];
if ($upload['error'] !== UPLOAD_ERR_OK) {
    $message = $upload['error'] === UPLOAD_ERR_INI_SIZE || $upload['error'] === UPLOAD_ERR_FORM_SIZE
        ? 'Ukuran foto terlalu besar. Coba foto dengan resolusi lebih rendah.'
        : 'Upload foto gagal. Silakan coba lagi.';
    jsonResponse(['error' => $message], 400);
}
if ($upload['size'] <= 0 || $upload['size'] > 8 * 1024 * 1024) {
    jsonResponse(['error' => 'Ukuran foto harus lebih kecil dari 8 MB.'], 413);
}

$fileInfo = new finfo(FILEINFO_MIME_TYPE);
$mimeType = $fileInfo->file($upload['tmp_name']);
$allowedMimeTypes = ['image/jpeg', 'image/png', 'image/webp'];
if (!getimagesize($upload['tmp_name']) || !in_array($mimeType, $allowedMimeTypes, true)) {
    jsonResponse(['error' => 'File harus berupa gambar JPEG, PNG, atau WebP yang valid.'], 415);
}

$imageData = file_get_contents($upload['tmp_name']);
if ($imageData === false) {
    jsonResponse(['error' => 'Foto tidak dapat dibaca oleh server.'], 500);
}

$prompt = 'Analisis foto ini untuk identifikasi serangga. Jawab dalam bahasa Indonesia. '
    . 'Tentukan is_insect hanya jika objek utama jelas merupakan serangga (kelas Insecta), bukan laba-laba, '
    . 'hewan lain, benda, atau foto yang tidak jelas. Jangan menebak spesies. Jika spesies tidak dapat '
    . 'dipastikan, gunakan tingkat taksonomi paling spesifik yang benar-benar didukung foto untuk nama '
    . 'umum dan nama ilmiah. confidence adalah keyakinan antara 0 dan 1 bahwa identifikasi serangga '
    . 'tersebut benar. Bila bukan serangga atau tidak yakin, is_insect=false atau confidence rendah, '
    . 'dan kosongkan nama/deskripsi. Jangan mengarang fakta; untuk makanan, habitat, ciri, atau peran '
    . 'ekosistem yang tidak dapat diketahui, isi "Belum diketahui". '
    . 'Balas HANYA dengan satu objek JSON valid tanpa markdown atau teks lain. '
    . 'Gunakan kunci tepat: is_insect, confidence, common_name, scientific_name, description, '
    . 'food_info, habitat, physical_traits, ecosystem_role.';
$payload = [
    'contents' => [[
        'parts' => [
            ['text' => $prompt],
            ['inlineData' => [
                'mimeType' => $mimeType,
                'data' => base64_encode($imageData),
            ]],
        ],
    ]],
    'generationConfig' => [
        'temperature' => 0.1,
        'maxOutputTokens' => 700,
    ],
];

$result = null;
$usedModel = $settings['model'];
$modelsResult = geminiApiCall(
    'GET',
    'https://generativelanguage.googleapis.com/v1beta/models?pageSize=100',
    null,
    $settings['api_key']
);
$models = [];
if ($modelsResult['transport_error'] === null && $modelsResult['status'] >= 200 && $modelsResult['status'] < 300) {
    foreach (($modelsResult['body']['models'] ?? []) as $model) {
        $name = $model['name'] ?? null;
        $methods = $model['supportedGenerationMethods'] ?? [];
        if (!is_string($name) || !is_array($methods) || !in_array('generateContent', $methods, true)) {
            continue;
        }
        $shortName = preg_replace('#^models/#', '', $name);
        if (is_string($shortName)
            && preg_match('/^gemini-(?:3\.5|3|4)/', $shortName)
            && stripos($shortName, 'embedding') === false) {
            $models[] = $shortName;
        }
    }
}

$preferredModels = [];
$modelCandidates = array_merge([$settings['model']], geminiModelCandidates($settings['model']), $models);
foreach ($modelCandidates as $candidate) {
    $candidate = trim((string) $candidate);
    if ($candidate !== ''
        && !in_array($candidate, $preferredModels, true)
        && stripos($candidate, 'embedding') === false
        && stripos($candidate, 'tts') === false
        && stripos($candidate, 'image') === false) {
        $preferredModels[] = $candidate;
    }
}

foreach ($preferredModels as $candidate) {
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

    $openAiPayload = [
        'model' => $candidate,
        'messages' => [[
            'role' => 'user',
            'content' => [
                ['type' => 'text', 'text' => $prompt],
                ['type' => 'image_url', 'image_url' => [
                    'url' => 'data:' . $mimeType . ';base64,' . base64_encode($imageData),
                ]],
            ],
        ]],
        'temperature' => 0.1,
        'max_tokens' => 700,
    ];
    $openAiUrl = 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions';
    $openAiResult = geminiApiCall('POST', $openAiUrl, $openAiPayload, $settings['api_key']);
    $openAiStatus = (int) $openAiResult['status'];
    $openAiText = $openAiResult['body']['choices'][0]['message']['content'] ?? null;
    if ($openAiResult['transport_error'] === null
        && $openAiStatus >= 200
        && $openAiStatus < 300
        && is_string($openAiText)) {
        $openAiResult['body'] = [
            'candidates' => [[
                'content' => ['parts' => [['text' => $openAiText]]],
            ]],
        ];
        $result = $openAiResult;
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

$text = $result['body']['candidates'][0]['content']['parts'][0]['text'] ?? null;
$identification = null;
if (is_string($text)) {
    $text = trim($text);
    if (str_starts_with($text, '```')) {
        $text = preg_replace('/^```(?:json)?\s*/i', '', $text);
        $text = preg_replace('/\s*```$/', '', (string) $text);
    }
    $identification = json_decode(trim($text), true);
}
if (!is_array($identification) || json_last_error() !== JSON_ERROR_NONE) {
    jsonResponse(['error' => 'Respons Gemini tidak dapat dibaca. Coba ambil foto yang lebih jelas.'], 502);
}

$confidence = $identification['confidence'] ?? null;
if (!is_bool($identification['is_insect'] ?? null)
    || !is_numeric($confidence)
    || !is_finite((float) $confidence)
    || (float) $confidence < 0
    || (float) $confidence > 1) {
    jsonResponse(['error' => 'Respons identifikasi Gemini tidak lengkap. Silakan coba lagi.'], 502);
}
if (!$identification['is_insect'] || (float) $confidence < 0.65) {
    jsonResponse([
        'recognized' => false,
        'error' => 'Serangga belum dapat dikenali dengan yakin. Coba foto lebih dekat, fokus, dan pastikan serangga terlihat jelas.',
    ], 422);
}

$fields = [
    'common_name' => 255,
    'scientific_name' => 255,
    'description' => 2000,
    'food_info' => 1000,
    'habitat' => 1000,
    'physical_traits' => 1000,
    'ecosystem_role' => 1000,
];
foreach ($fields as $field => $maxLength) {
    $value = $identification[$field] ?? null;
    if (!is_string($value) || strlen($value) > $maxLength) {
        jsonResponse(['error' => 'Respons identifikasi tidak lengkap. Coba foto yang lebih jelas.'], 502);
    }
    $identification[$field] = trim($value);
}
if ($identification['common_name'] === '' || $identification['scientific_name'] === '') {
    jsonResponse([
        'recognized' => false,
        'error' => 'Serangga belum dapat dikenali dengan yakin. Coba foto yang lebih jelas.',
    ], 422);
}

$userId = authenticatedUserId();
$relativePhotoPath = '';
$photoPath = '';
if ($userId !== null) {
    $uploadDirectory = dirname(__DIR__) . '/uploads/identifikasi';
    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
        error_log('Unable to create local photo upload directory.');
        jsonResponse(['error' => 'Folder penyimpanan foto tidak dapat dibuat.'], 500);
    }

    try {
        $extension = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mimeType];
        $filename = bin2hex(random_bytes(16)) . '.' . $extension;
    } catch (Throwable $error) {
        error_log('Unable to generate secure image filename.');
        jsonResponse(['error' => 'Server tidak dapat menyiapkan penyimpanan foto.'], 500);
    }

    $photoPath = $uploadDirectory . '/' . $filename;
    if (!move_uploaded_file($upload['tmp_name'], $photoPath)) {
        jsonResponse(['error' => 'Foto hasil identifikasi tidak dapat disimpan di server.'], 500);
    }
    $relativePhotoPath = 'uploads/identifikasi/' . $filename;

    try {
        $statement = database()->prepare(
            'INSERT INTO scans
                (user_id, common_name, scientific_name, description, food_info, habitat,
                 physical_traits, ecosystem_role, confidence, photo_path)
             VALUES
                (:user_id, :common_name, :scientific_name, :description, :food_info, :habitat,
                 :physical_traits, :ecosystem_role, :confidence, :photo_path)'
        );
        $statement->execute([
            ':user_id' => $userId,
            ':common_name' => $identification['common_name'],
            ':scientific_name' => $identification['scientific_name'],
            ':description' => $identification['description'],
            ':food_info' => $identification['food_info'],
            ':habitat' => $identification['habitat'],
            ':physical_traits' => $identification['physical_traits'],
            ':ecosystem_role' => $identification['ecosystem_role'],
            ':confidence' => (float) $confidence,
            ':photo_path' => $relativePhotoPath,
        ]);
    } catch (Throwable $error) {
        if (is_file($photoPath)) {
            unlink($photoPath);
        }
        error_log('Unable to save Gemini insect identification: ' . $error->getMessage());
        jsonResponse(['error' => 'Identifikasi berhasil, tetapi hasil gagal disimpan. Periksa database MySQL.'], 500);
    }
}

jsonResponse([
    'id' => $userId === null ? null : (int) database()->lastInsertId(),
    'recognized' => true,
    'common_name' => $identification['common_name'],
    'scientific_name' => $identification['scientific_name'],
    'description' => $identification['description'],
    'food_info' => $identification['food_info'],
    'habitat' => $identification['habitat'],
    'physical_traits' => $identification['physical_traits'],
    'ecosystem_role' => $identification['ecosystem_role'],
    'confidence' => (float) $confidence,
    'photo_path' => $userId === null ? null : 'api/photo.php?id=' . (int) database()->lastInsertId(),
    'saved' => $userId !== null,
    'model_name' => $usedModel,
]);

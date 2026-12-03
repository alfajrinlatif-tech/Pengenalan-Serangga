<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/taxonomy_service.php';

function readBioClipPackHeader(string $path): ?array
{
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        return null;
    }

    $magic = fread($handle, 4);
    $lengthBytes = fread($handle, 4);
    if ($magic !== 'FPK1' || $lengthBytes === false || strlen($lengthBytes) !== 4) {
        fclose($handle);
        return null;
    }

    $lengthInfo = unpack('Vlength', $lengthBytes);
    $headerLength = $lengthInfo['length'] ?? 0;
    if ($headerLength <= 0 || $headerLength > 16 * 1024 * 1024) {
        fclose($handle);
        return null;
    }

    $headerJson = fread($handle, $headerLength);
    fclose($handle);
    if ($headerJson === false || strlen($headerJson) !== $headerLength) {
        return null;
    }

    $header = json_decode($headerJson, true);
    if (!is_array($header)
        || ($header['format'] ?? '') !== 'fpack'
        || ($header['model_id'] ?? '') !== 'bioclip-2'
        || ($header['dtype'] ?? '') !== 'f16'
        || ($header['dim'] ?? 0) !== 768
        || !is_int($header['rows'] ?? null)
        || !is_array($header['labels'] ?? null)
        || count($header['labels']) !== $header['rows']) {
        return null;
    }
    $expectedLength = 8 + $headerLength + $header['rows'] * 768 * 2;
    if (filesize($path) !== $expectedLength) {
        return null;
    }
    return $header;
}

function bioClipPackLabelName(array $label): string
{
    $ranks = array_map(
        static fn($value): string => is_string($value) ? $value : '',
        array_slice($label, 0, 7)
    );
    if (($ranks[0] ?? '') === 'none') {
        return trim($ranks[6] ?? '') ?: trim((string) ($label[7] ?? 'Kategori non-serangga'));
    }

    $genus = trim($ranks[5] ?? '');
    $species = trim($ranks[6] ?? '');
    if ($species !== '') {
        return trim($genus . ' ' . $species);
    }
    for ($index = 5; $index >= 2; $index--) {
        if (trim($ranks[$index] ?? '') !== '') {
            return trim($ranks[$index]);
        }
    }
    return '';
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => 'Gunakan metode POST untuk mengirim foto.'], 405);
}

if (!isset($_FILES['image']) || !is_uploaded_file($_FILES['image']['tmp_name'])) {
    jsonResponse(['error' => 'Foto tidak diterima. Pilih atau ambil foto lagi.'], 400);
}

$upload = $_FILES['image'];
if ($upload['error'] !== UPLOAD_ERR_OK) {
    $message = $upload['error'] === UPLOAD_ERR_INI_SIZE || $upload['error'] === UPLOAD_ERR_FORM_SIZE
        ? 'Ukuran foto terlalu besar. Coba foto dengan resolusi lebih rendah.'
        : 'Upload foto gagal. Silakan coba lagi.';
    jsonResponse(['error' => $message], 400);
}

if ($upload['size'] > 8 * 1024 * 1024) {
    jsonResponse(['error' => 'Ukuran foto maksimal 8 MB.'], 413);
}

$imageInfo = getimagesize($upload['tmp_name']);
$allowedMimeTypes = ['image/jpeg', 'image/png', 'image/webp'];
$fileInfo = new finfo(FILEINFO_MIME_TYPE);
$mimeType = $fileInfo->file($upload['tmp_name']);
if (!$imageInfo || !in_array($mimeType, $allowedMimeTypes, true)) {
    jsonResponse(['error' => 'File harus berupa gambar JPEG, PNG, atau WebP yang valid.'], 415);
}

$modelIdInput = $_POST['model_id'] ?? 'insectdct-v7';
if (!is_string($modelIdInput) || !in_array($modelIdInput, ['insectdct-v7', 'bioclip-2'], true)) {
    jsonResponse(['error' => 'Model klasifikasi tidak dikenal. Muat ulang halaman lalu coba kembali.'], 400);
}
$modelId = $modelIdInput;
$classIndexInput = $_POST['class_index'] ?? null;
$classIndex = is_string($classIndexInput)
    ? filter_var($classIndexInput, FILTER_VALIDATE_INT)
    : false;
$scoreInput = $_POST['score'] ?? null;
if ($classIndex === false || !is_numeric($scoreInput)) {
    jsonResponse(['error' => 'Hasil klasifikasi model lokal tidak lengkap. Ulangi pemindaian foto.'], 400);
}

$confidence = (float) $scoreInput;
if (!is_finite($confidence) || $confidence < 0 || $confidence > 1) {
    jsonResponse(['error' => 'Skor model lokal tidak valid. Ulangi pemindaian foto.'], 400);
}

$classLabels = null;
if ($modelId === 'insectdct-v7') {
    $labelsPath = dirname(__DIR__) . '/assets/models/insectdct/insectdct-cls-v7-eff2s_224_fp16.json';
    if (!is_file($labelsPath)) {
        error_log('Local insect classifier label manifest is missing.');
        jsonResponse(['error' => 'Daftar kategori model lokal tidak ditemukan.'], 500);
    }

    $labelsJson = file_get_contents($labelsPath);
    $labelsManifest = $labelsJson === false ? null : json_decode($labelsJson, true);
    $classLabels = $labelsManifest['heads'][2]['classes'] ?? null;
    if (!is_array($classLabels) || count($classLabels) !== 104) {
        error_log('Local insect classifier label manifest is invalid.');
        jsonResponse(['error' => 'Daftar kategori model lokal tidak dapat dibaca.'], 500);
    }
} else {
    $packPath = dirname(__DIR__) . '/assets/models/bioclip-2/bioclip-2_pollinator-orders-asia_v1.fpack';
    $packHeader = is_file($packPath) ? readBioClipPackHeader($packPath) : null;
    if ($packHeader === null) {
        error_log('BioCLIP Asia label pack is missing or invalid.');
        jsonResponse(['error' => 'Daftar spesies BioCLIP tidak ditemukan atau tidak valid.'], 500);
    }
    $classLabels = $packHeader['labels'];
}
$classCount = count($classLabels);
if ($classIndex < 0 || $classIndex >= $classCount) {
    jsonResponse(['error' => 'Kategori hasil model lokal tidak valid. Ulangi pemindaian foto.'], 400);
}
if ($modelId === 'bioclip-2' && !is_array($classLabels[$classIndex] ?? null)) {
    jsonResponse(['error' => 'Kategori BioCLIP tidak valid. Ulangi pemindaian foto.'], 400);
}

$scientificName = $modelId === 'bioclip-2'
    ? bioClipPackLabelName($classLabels[$classIndex])
    : trim((string) $classLabels[$classIndex]);
if ($scientificName === '') {
    jsonResponse(['error' => 'Model lokal tidak mengembalikan nama kategori.'], 500);
}
if ($modelId === 'bioclip-2' && ($classLabels[$classIndex][0] ?? '') === 'none') {
    jsonResponse(['error' => 'Model tidak menemukan serangga yang cocok pada foto. Coba foto lebih dekat dan fokus.'], 422);
}

$taxonomyInput = $_POST['taxonomy_json'] ?? '';
$taxonomyPayload = [];
if ($taxonomyInput !== '') {
    if (!is_string($taxonomyInput) || strlen($taxonomyInput) > 20000) {
        jsonResponse(['error' => 'Data taksonomi tidak valid. Ulangi pemindaian foto.'], 400);
    }
    $taxonomyPayload = json_decode($taxonomyInput, true);
    if (!is_array($taxonomyPayload) || json_last_error() !== JSON_ERROR_NONE) {
        jsonResponse(['error' => 'Data taksonomi tidak dapat dibaca. Ulangi pemindaian foto.'], 400);
    }
}

$rawCandidates = $taxonomyPayload['candidates'] ?? [];
if (!is_array($rawCandidates) || count($rawCandidates) > 3) {
    jsonResponse(['error' => 'Daftar kandidat model tidak valid. Ulangi pemindaian foto.'], 400);
}

$allowedRanks = [
    'class', 'family', 'genus', 'order', 'species', 'subfamily', 'superfamily',
    'subspecies', 'tribe', 'variety', 'form', 'complex', 'suborder', 'phylum', 'kingdom',
    'model_category',
];
$candidates = [];
$seenCandidateIndices = [];
foreach ($rawCandidates as $candidate) {
    if (!is_array($candidate)) {
        jsonResponse(['error' => 'Kandidat model tidak valid. Ulangi pemindaian foto.'], 400);
    }

    $candidateIndex = $candidate['classIndex'] ?? null;
    $candidateIndex = is_int($candidateIndex)
        ? $candidateIndex
        : (is_string($candidateIndex) ? filter_var($candidateIndex, FILTER_VALIDATE_INT) : false);
    $candidateScore = $candidate['score'] ?? null;
    if ($candidateIndex === false || $candidateIndex === null
        || $candidateIndex < 0 || $candidateIndex >= $classCount
        || !is_numeric($candidateScore)
        || !is_finite((float) $candidateScore)
        || (float) $candidateScore < 0
        || (float) $candidateScore > 1) {
        jsonResponse(['error' => 'Skor kandidat model tidak valid. Ulangi pemindaian foto.'], 400);
    }
    if (isset($seenCandidateIndices[$candidateIndex])) {
        jsonResponse(['error' => 'Daftar kandidat model berisi kategori duplikat.'], 400);
    }

    $rank = $candidate['rank'] ?? '';
    $commonCandidateName = $candidate['commonName'] ?? '';
    $order = $candidate['order'] ?? '';
    $family = $candidate['family'] ?? '';
    foreach ([
        'tingkat taksonomi' => [$rank, 48],
        'nama umum' => [$commonCandidateName, 255],
        'ordo' => [$order, 128],
        'famili' => [$family, 128],
    ] as $fieldName => [$value, $maxLength]) {
        if (!is_string($value) || strlen($value) > $maxLength) {
            jsonResponse(['error' => 'Data ' . $fieldName . ' terlalu panjang atau tidak valid.'], 400);
        }
    }
    $rank = strtolower(trim($rank));
    if ($rank !== '' && !in_array($rank, $allowedRanks, true)) {
        $rank = '';
    }

    $taxonId = $candidate['taxonId'] ?? null;
    $taxonId = is_numeric($taxonId) && (int) $taxonId > 0 ? (int) $taxonId : null;
    $candidateLabel = $modelId === 'bioclip-2'
        ? bioClipPackLabelName($classLabels[$candidateIndex])
        : trim((string) $classLabels[$candidateIndex]);
    $submittedLabel = $candidate['label'] ?? null;
    if (!is_string($submittedLabel) || strlen($submittedLabel) > 255 || trim($submittedLabel) !== $candidateLabel) {
        jsonResponse(['error' => 'Nama kandidat tidak cocok dengan model. Ulangi pemindaian foto.'], 400);
    }
    $candidates[] = [
        'class_index' => $candidateIndex,
        'scientific_name' => $candidateLabel,
        'common_name' => trim($commonCandidateName),
        'taxonomic_rank' => $rank,
        'taxonomic_order' => trim($order),
        'taxonomic_family' => trim($family),
        'taxon_id' => $taxonId,
        'taxon_url' => $taxonId === null ? '' : 'https://www.inaturalist.org/taxa/' . $taxonId,
        'score' => (float) $candidateScore,
    ];
    $seenCandidateIndices[$candidateIndex] = true;
}

if ($candidates && (
    $candidates[0]['class_index'] !== $classIndex
    || abs($candidates[0]['score'] - $confidence) > 0.000001
)) {
    jsonResponse(['error' => 'Kandidat utama tidak cocok dengan hasil model. Ulangi pemindaian foto.'], 400);
}

$unsupportedLabels = ['Aranaea', 'Birds', 'Herpetofauna', 'Isopoda', 'Milipedes', 'Slugs', 'Snails', 'Vegetation'];
if (in_array($scientificName, $unsupportedLabels, true)) {
    jsonResponse(['error' => 'Model memperkirakan foto ini bukan salah satu kategori serangga yang didukung. Coba foto serangga dengan lebih jelas.'], 422);
}

$taxonomyWarnings = [];
$candidates = enrichTaxonCandidates($candidates, $taxonomyWarnings);

$commonNames = [
    'Acrididae' => 'Belalang',
    'Aglais io' => 'Kupu-kupu merak',
    'Apis mellifera' => 'Lebah madu',
    'Apidae' => 'Lebah',
    'Bombus' => 'Lebah bumblebee',
    'Coccinella septempunctata' => 'Kepik tujuh titik',
    'Coleoptera' => 'Kumbang',
    'Dermaptera' => 'Cocopet',
    'Diptera' => 'Lalat',
    'Hemiptera' => 'Kepik dan wereng',
    'Hymenoptera_bees' => 'Lebah',
    'Hymenoptera_nobees' => 'Tawon atau semut',
    'Lepidoptera' => 'Kupu-kupu atau ngengat',
    'Odonata' => 'Capung',
    'Orthoptera' => 'Belalang atau jangkrik',
    'Pieridae' => 'Keluarga kupu-kupu putih dan kuning',
    'Syrphidae' => 'Lalat bunga',
    'Vanessa atalanta' => 'Kupu-kupu red admiral',
    'Vanessa cardui' => 'Kupu-kupu painted lady',
    'Vespula vulgaris' => 'Tawon biasa',
    'Vespidae' => 'Tawon',
];
$descriptions = [
    'Acrididae' => 'Famili belalang bertanduk pendek; banyak jenisnya memiliki kaki belakang yang kuat untuk melompat.',
    'Apis mellifera' => 'Lebah madu, serangga sosial yang mengumpulkan nektar dan serbuk sari.',
    'Apidae' => 'Famili lebah yang mencakup lebah madu, lebah bumblebee, dan beberapa kelompok lebah lainnya.',
    'Apoidea' => 'Kelompok lebah dan kerabat tawonnya; kategori ini belum tentu menunjuk satu spesies tertentu.',
    'Bombus' => 'Genus lebah bumblebee yang berbulu dan sering mengunjungi bunga.',
    'Coccinella septempunctata' => 'Kepik tujuh titik, kumbang kecil yang dikenal memangsa kutu daun.',
    'Coccinellidae' => 'Famili kepik; banyak anggotanya memangsa kutu daun dan hama kecil.',
    'Coleoptera' => 'Ordo kumbang; banyak anggotanya memiliki sayap depan keras yang melindungi sayap belakang.',
    'Dermaptera' => 'Kelompok cocopet, umumnya dikenali dari sepasang capit di bagian ujung tubuh.',
    'Diptera' => 'Ordo lalat, kelompok serangga yang umumnya memiliki satu pasang sayap untuk terbang.',
    'Hemiptera' => 'Kelompok kepik, wereng, dan kerabatnya; banyak jenis memiliki alat mulut untuk menusuk dan mengisap.',
    'Hymenoptera_bees' => 'Kelompok lebah; banyak jenisnya mengunjungi bunga dan membantu penyerbukan.',
    'Hymenoptera_nobees' => 'Kelompok tawon dan semut dengan bentuk serta kebiasaan hidup yang beragam.',
    'Lepidoptera' => 'Kelompok kupu-kupu dan ngengat, yang sayapnya biasanya tertutup sisik halus.',
    'Nymphalidae' => 'Famili kupu-kupu yang beragam; beberapa anggotanya dikenal sebagai kupu-kupu berkaki sikat.',
    'Odonata' => 'Kelompok capung dan capung jarum, serangga predator yang aktif di sekitar air.',
    'Orthoptera' => 'Kelompok belalang dan jangkrik; banyak jenis memiliki kaki belakang yang kuat untuk melompat.',
    'Pieridae' => 'Famili kupu-kupu yang mencakup kelompok kupu-kupu putih dan kuning.',
    'Syrphidae' => 'Famili lalat bunga; beberapa jenis menyerupai lebah atau tawon dan sering mengunjungi bunga.',
    'Vanessa cardui' => 'Kupu-kupu migran yang dikenal dalam bahasa Inggris sebagai painted lady.',
    'Vanessa atalanta' => 'Kupu-kupu yang dikenal sebagai red admiral; identifikasi model ini tetap perlu diperiksa.',
    'Vespula vulgaris' => 'Tawon sosial yang dalam bahasa Inggris dikenal sebagai common wasp.',
    'Vespidae' => 'Famili tawon yang mencakup tawon sosial, lebah jaket kuning, dan kerabatnya.',
];
$primaryCandidate = $candidates[0] ?? null;
$commonName = ($primaryCandidate['common_name'] ?? '')
    ? ($commonNames[$scientificName] ?? $primaryCandidate['common_name'])
    : ($commonNames[$scientificName] ?? str_replace('_', ' ', $scientificName));
$description = ($primaryCandidate['description'] ?? '')
    ?: ($descriptions[$scientificName]
        ?? 'Perkiraan model lokal: ' . str_replace('_', ' ', $scientificName) . '. Model ini terbatas pada kategori yang tersedia dan hasilnya perlu diverifikasi.');
$taxonomicRank = $primaryCandidate['taxonomic_rank'] ?? '';
$taxonomicOrder = $primaryCandidate['taxonomic_order'] ?? '';
$taxonomicFamily = $primaryCandidate['taxonomic_family'] ?? '';
$taxonUrl = $primaryCandidate['taxon_url'] ?? '';
$referencePhotoUrl = $primaryCandidate['reference_photo_url'] ?? '';
$wikipediaUrl = $primaryCandidate['wikipedia_url'] ?? '';
$descriptionCitation = $primaryCandidate['description_citation'] ?? '';
$candidatesJson = json_encode($candidates, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if ($candidatesJson === false) {
    jsonResponse(['error' => 'Kandidat hasil model tidak dapat disimpan. Ulangi pemindaian foto.'], 500);
}
$descriptionLicenseName = '';
$descriptionLicenseUrl = '';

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
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $filename = bin2hex(random_bytes(16)) . '.' . $extensions[$mimeType];
    } catch (Throwable $error) {
        error_log('Unable to generate secure image filename: ' . $error->getMessage());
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
                (user_id, common_name, scientific_name, taxonomic_rank, taxonomic_order,
                 taxonomic_family, taxon_url, reference_photo_url, wikipedia_url,
                 candidates_json, description, description_citation,
                 description_license_name, description_license_url, confidence, photo_path)
             VALUES
                (:user_id, :common_name, :scientific_name, :taxonomic_rank, :taxonomic_order,
                 :taxonomic_family, :taxon_url, :reference_photo_url, :wikipedia_url,
                 :candidates_json, :description, :description_citation,
                 :description_license_name, :description_license_url, :confidence, :photo_path)'
        );
        $statement->execute([
            ':user_id' => $userId,
            ':common_name' => $commonName,
            ':scientific_name' => $scientificName,
            ':taxonomic_rank' => $taxonomicRank,
            ':taxonomic_order' => $taxonomicOrder,
            ':taxonomic_family' => $taxonomicFamily,
            ':taxon_url' => $taxonUrl,
            ':reference_photo_url' => $referencePhotoUrl,
            ':wikipedia_url' => $wikipediaUrl,
            ':candidates_json' => $candidatesJson,
            ':description' => $description,
            ':description_citation' => $descriptionCitation,
            ':description_license_name' => $descriptionLicenseName,
            ':description_license_url' => $descriptionLicenseUrl,
            ':confidence' => $confidence,
            ':photo_path' => $relativePhotoPath,
        ]);
    } catch (Throwable $error) {
        if (is_file($photoPath)) {
            unlink($photoPath);
        }
        error_log('Unable to save insect identification: ' . $error->getMessage());
        jsonResponse(['error' => 'Hasil dikenali, tetapi gagal disimpan ke MySQL. Periksa database XAMPP.'], 500);
    }
}

jsonResponse([
    'id' => $userId === null ? null : (int) database()->lastInsertId(),
    'common_name' => $commonName,
    'scientific_name' => $scientificName,
    'taxonomic_rank' => $taxonomicRank,
    'taxonomic_order' => $taxonomicOrder,
    'taxonomic_family' => $taxonomicFamily,
    'taxon_url' => $taxonUrl,
    'reference_photo_url' => $referencePhotoUrl,
    'wikipedia_url' => $wikipediaUrl,
    'candidates' => $candidates,
    'description' => $description,
    'description_citation' => $descriptionCitation,
    'description_license_name' => $descriptionLicenseName,
    'description_license_url' => $descriptionLicenseUrl,
    'confidence' => $confidence,
    'photo_path' => $userId === null ? null : 'api/photo.php?id=' . (int) database()->lastInsertId(),
    'saved' => $userId !== null,
    'taxonomy_warning' => $taxonomyWarnings
        ? implode(' ', array_values(array_unique($taxonomyWarnings)))
        : '',
]);

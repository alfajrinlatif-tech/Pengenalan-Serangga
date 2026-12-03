<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonResponse(['error' => 'Gunakan metode GET untuk mengambil riwayat.'], 405);
}

$userId = authenticatedUserId();
try {
    $connection = database();
    $registeredUsers = (int) $connection->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $history = [];
    $stats = ['today' => 0, 'total' => 0, 'categories' => 0];

    if ($userId !== null) {
        $historyStatement = $connection->prepare(
            'SELECT id, common_name, scientific_name, taxonomic_rank, taxonomic_order,
                    taxonomic_family, taxon_url, reference_photo_url, wikipedia_url,
                    candidates_json, description, food_info, habitat,
                    physical_traits, ecosystem_role, description_citation,
                    description_license_name, description_license_url, confidence, photo_path,
                    DATE_FORMAT(scanned_at, "%Y-%m-%d %H:%i") AS scanned_at
             FROM scans
             WHERE user_id = :user_id
             ORDER BY scanned_at DESC, id DESC
             LIMIT 10'
        );
        $historyStatement->execute([':user_id' => $userId]);
        $history = $historyStatement->fetchAll();
        foreach ($history as &$scan) {
            $scan['photo_path'] = $scan['photo_path'] !== ''
                ? 'api/photo.php?id=' . (int) $scan['id']
                : null;
        }
        unset($scan);

        $statsStatement = $connection->prepare(
            'SELECT
                SUM(CASE WHEN DATE(scanned_at) = CURDATE() THEN 1 ELSE 0 END) AS today,
                COUNT(*) AS total,
                COUNT(DISTINCT scientific_name) AS categories
             FROM scans
             WHERE user_id = :user_id'
        );
        $statsStatement->execute([':user_id' => $userId]);
        $stats = $statsStatement->fetch() ?: $stats;
    }
} catch (Throwable $error) {
    error_log('Unable to load scan history: ' . $error->getMessage());
    jsonResponse(['error' => 'Tidak dapat membaca database. Pastikan skema akun insectid sudah diterapkan.'], 500);
}

jsonResponse([
    'logged_in' => $userId !== null,
    'username' => $_SESSION['username'] ?? null,
    'registered_users' => $registeredUsers,
    'stats' => [
        'today' => (int) ($stats['today'] ?? 0),
        'total' => (int) ($stats['total'] ?? 0),
        'categories' => (int) ($stats['categories'] ?? 0),
    ],
    'history' => $history,
]);

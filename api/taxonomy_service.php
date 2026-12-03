<?php
declare(strict_types=1);

function fetchPublicJson(string $url, array &$warnings): ?array
{
    if (!function_exists('curl_init')) {
        $warnings[] = 'Ekstensi cURL PHP belum aktif; informasi daring tidak tersedia.';
        return null;
    }

    $handle = curl_init($url);
    if ($handle === false) {
        $warnings[] = 'Permintaan informasi daring tidak dapat disiapkan.';
        return null;
    }

    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_USERAGENT => 'InsectID/1.0 (inaturalist and wikipedia metadata lookup)',
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    $response = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    $error = curl_error($handle);
    curl_close($handle);

    if (!is_string($response) || $status < 200 || $status >= 300) {
        error_log('Public taxonomy lookup failed: HTTP ' . $status . ' ' . $error);
        $warnings[] = 'Informasi taksonomi daring sementara tidak tersedia.';
        return null;
    }

    $decoded = json_decode($response, true);
    if (!is_array($decoded)) {
        error_log('Public taxonomy service returned invalid JSON.');
        $warnings[] = 'Respons informasi taksonomi tidak dapat dibaca.';
        return null;
    }
    return $decoded;
}

function cachedTaxonDetails(string $scientificName, array &$warnings): ?array
{
    $cacheKey = function_exists('mb_strtolower')
        ? mb_strtolower(trim($scientificName), 'UTF-8')
        : strtolower(trim($scientificName));

    try {
        $statement = database()->prepare(
            'SELECT payload_json FROM taxon_info_cache
             WHERE cache_key = :cache_key AND cached_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)'
        );
        $statement->execute([':cache_key' => $cacheKey]);
        $cached = $statement->fetchColumn();
        if (is_string($cached)) {
            $payload = json_decode($cached, true);
            if (is_array($payload)) {
                return $payload;
            }
            error_log('Cached taxonomy data is invalid for key: ' . $cacheKey);
        }
    } catch (Throwable $error) {
        error_log('Unable to read taxonomy cache: ' . $error->getMessage());
    }

    $query = http_build_query(['q' => $scientificName, 'per_page' => 20], '', '&', PHP_QUERY_RFC3986);
    $lookup = fetchPublicJson('https://api.inaturalist.org/v1/taxa/autocomplete?' . $query, $warnings);
    if ($lookup === null) {
        return null;
    }

    $taxon = null;
    $normalizedName = function_exists('mb_strtolower')
        ? mb_strtolower(trim($scientificName), 'UTF-8')
        : strtolower(trim($scientificName));
    foreach (($lookup['results'] ?? []) as $result) {
        if (!is_array($result) || !isset($result['name']) || !is_string($result['name'])) {
            continue;
        }
        $resultName = function_exists('mb_strtolower')
            ? mb_strtolower(trim($result['name']), 'UTF-8')
            : strtolower(trim($result['name']));
        if ($resultName === $normalizedName) {
            $taxon = $result;
            break;
        }
    }

    $details = [
        'common_name' => is_array($taxon) && is_string($taxon['preferred_common_name'] ?? null)
            ? $taxon['preferred_common_name']
            : '',
        'taxonomic_rank' => is_array($taxon) && is_string($taxon['rank'] ?? null)
            ? $taxon['rank']
            : '',
        'taxon_id' => is_array($taxon) && is_numeric($taxon['id'] ?? null)
            ? (int) $taxon['id']
            : null,
        'taxonomic_order' => '',
        'taxonomic_family' => '',
        'taxon_url' => '',
        'reference_photo_url' => '',
        'description' => '',
        'wikipedia_url' => '',
        'description_citation' => '',
    ];

    if (is_array($taxon)) {
        if ($details['taxon_id'] !== null) {
            $details['taxon_url'] = 'https://www.inaturalist.org/taxa/' . $details['taxon_id'];
        }
        $photoUrl = $taxon['default_photo']['medium_url'] ?? '';
        if (is_string($photoUrl) && preg_match(
            '#^https://(?:static\.inaturalist\.org|inaturalist-open-data\.s3\.amazonaws\.com)/#i',
            $photoUrl
        )) {
            $details['reference_photo_url'] = $photoUrl;
        }

        $ancestorIds = $taxon['ancestor_ids'] ?? [];
        if (is_array($ancestorIds) && $ancestorIds && $details['taxon_id'] !== null) {
            $ancestorIds[] = $details['taxon_id'];
            $ancestorIds = array_values(array_unique(array_filter($ancestorIds, 'is_numeric')));
            if ($ancestorIds) {
                $ancestorQuery = http_build_query(
                    ['id' => implode(',', $ancestorIds), 'per_page' => 500],
                    '',
                    '&',
                    PHP_QUERY_RFC3986
                );
                $lineage = fetchPublicJson(
                    'https://api.inaturalist.org/v1/taxa?' . $ancestorQuery,
                    $warnings
                );
                foreach (($lineage['results'] ?? []) as $ancestor) {
                    if (!is_array($ancestor)) {
                        continue;
                    }
                    if (($ancestor['rank'] ?? '') === 'order') {
                        $details['taxonomic_order'] = (string) ($ancestor['name'] ?? '');
                    } elseif (($ancestor['rank'] ?? '') === 'family') {
                        $details['taxonomic_family'] = (string) ($ancestor['name'] ?? '');
                    }
                }
            }
        }

        $wikipediaUrl = $taxon['wikipedia_url'] ?? '';
        $wikipediaParts = is_string($wikipediaUrl) ? parse_url($wikipediaUrl) : false;
        $host = is_array($wikipediaParts) ? ($wikipediaParts['host'] ?? '') : '';
        $path = is_array($wikipediaParts) ? ($wikipediaParts['path'] ?? '') : '';
        if (preg_match('/^(?:[a-z]{2,3}\.)?wikipedia\.org$/i', $host)
            && str_starts_with($path, '/wiki/')) {
            $title = rawurldecode(substr($path, 6));
            $summaryUrl = 'https://' . strtolower($host) . '/api/rest_v1/page/summary/'
                . rawurlencode($title);
            $summary = fetchPublicJson($summaryUrl, $warnings);
            if (is_array($summary)) {
                $extract = $summary['extract'] ?? '';
                if (is_string($extract)) {
                    $details['description'] = trim($extract);
                }
                $pageUrl = $summary['content_urls']['desktop']['page'] ?? $wikipediaUrl;
                if (is_string($pageUrl) && preg_match('#^https://[a-z.]+wikipedia\.org/#i', $pageUrl)) {
                    $details['wikipedia_url'] = $pageUrl;
                }
                $details['description_citation'] = 'Wikipedia: ' . ($summary['title'] ?? $scientificName);
            }
        }
    }

    $encoded = json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($encoded !== false) {
        try {
            $statement = database()->prepare(
                'INSERT INTO taxon_info_cache (cache_key, payload_json, cached_at)
                 VALUES (:cache_key, :payload_json, NOW())
                 ON DUPLICATE KEY UPDATE payload_json = VALUES(payload_json), cached_at = NOW()'
            );
            $statement->execute([
                ':cache_key' => $cacheKey,
                ':payload_json' => $encoded,
            ]);
        } catch (Throwable $error) {
            error_log('Unable to update taxonomy cache: ' . $error->getMessage());
        }
    }

    return $details;
}

function enrichTaxonCandidates(array $candidates, array &$warnings): array
{
    foreach ($candidates as &$candidate) {
        $details = cachedTaxonDetails($candidate['scientific_name'], $warnings);
        if ($details === null) {
            continue;
        }

        if ($details['common_name'] !== '') {
            $candidate['common_name'] = $details['common_name'];
        }
        if ($details['taxonomic_rank'] !== '') {
            $candidate['taxonomic_rank'] = $details['taxonomic_rank'];
        }
        if ($details['taxonomic_order'] !== '') {
            $candidate['taxonomic_order'] = $details['taxonomic_order'];
        }
        if ($details['taxonomic_family'] !== '') {
            $candidate['taxonomic_family'] = $details['taxonomic_family'];
        }
        if ($details['taxon_id'] !== null) {
            $candidate['taxon_id'] = $details['taxon_id'];
            $candidate['taxon_url'] = $details['taxon_url'];
        }
        $candidate['reference_photo_url'] = $details['reference_photo_url'];
        $candidate['wikipedia_url'] = $details['wikipedia_url'];
        $candidate['description'] = $details['description'];
        $candidate['description_citation'] = $details['description_citation'];
    }
    unset($candidate);

    return $candidates;
}

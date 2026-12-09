<?php
declare(strict_types=1);

require_once __DIR__ . '/env.php';

function loadGeminiSettings(): array
{
    loadProjectEnvironment();

    $apiKey = getenv('GEMINI_API_KEY');
    $model = getenv('GEMINI_MODEL');
    $model = is_string($model) && trim($model) !== ''
        ? trim($model)
        : 'gemini-2.5-flash';

    // gemini-3.5-flash-lite is not a valid public model name.
    if ($model === 'gemini-3.5-flash-lite') {
        $model = 'gemini-2.5-flash';
    }

    if (!preg_match('/^[A-Za-z0-9._-]{1,100}$/', $model)) {
        throw new RuntimeException('Nilai GEMINI_MODEL tidak valid.');
    }

    return [
        'api_key' => is_string($apiKey) ? trim($apiKey) : '',
        'model' => $model,
    ];
}

function geminiModelCandidates(string $configuredModel): array
{
    $candidates = [
        $configuredModel,
        'gemini-2.5-flash',
        'gemini-2.5-flash-lite',
        'gemini-2.0-flash',
        'gemini-1.5-flash',
        'gemini-1.5-flash-latest',
    ];

    $unique = [];
    foreach ($candidates as $candidate) {
        $candidate = trim($candidate);
        if ($candidate !== '' && !in_array($candidate, $unique, true)) {
            $unique[] = $candidate;
        }
    }

    return $unique;
}

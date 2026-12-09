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
        : 'gemini-3.5-flash-lite';

    if (in_array($model, [
        'gemini-1.5-flash',
        'gemini-1.5-flash-latest',
        'gemini-2.0-flash',
        'gemini-2.5-flash',
        'gemini-2.5-flash-lite',
    ], true)) {
        $model = 'gemini-3.5-flash-lite';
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
        'gemini-3.5-flash-lite',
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

<?php
declare(strict_types=1);

require_once __DIR__ . '/env.php';
loadProjectEnvironment();

function environmentValue(array $names): ?string
{
    foreach ($names as $name) {
        $value = getenv($name);
        if ($value === false && isset($_ENV[$name])) {
            $value = $_ENV[$name];
        }
        if ($value === false && isset($_SERVER[$name])) {
            $value = $_SERVER[$name];
        }
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }
    }

    return null;
}

$requestHost = strtolower(explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''))[0]);
$configuredEnvironment = environmentValue(['APP_ENV']);
$isLocalDevelopment = in_array($requestHost, ['localhost', '127.0.0.1', '::1'], true)
    && ($configuredEnvironment === null || $configuredEnvironment === 'development');
$appEnvironment = $configuredEnvironment === null
    ? ($isLocalDevelopment ? 'development' : 'production')
    : $configuredEnvironment;

if (!in_array($appEnvironment, ['development', 'production'], true)) {
    throw new RuntimeException('APP_ENV harus bernilai development atau production.');
}

$databaseDefaults = $appEnvironment === 'development'
    ? ['DB_HOST' => '127.0.0.1', 'DB_NAME' => 'insectid', 'DB_USER' => 'root', 'DB_PASS' => '']
    : ['DB_HOST' => null, 'DB_NAME' => null, 'DB_USER' => null, 'DB_PASS' => null];
$databaseVariableNames = [
    'DB_HOST' => ['DB_HOST', 'MYSQLHOST'],
    'DB_NAME' => ['DB_NAME', 'MYSQLDATABASE'],
    'DB_USER' => ['DB_USER', 'MYSQLUSER'],
    'DB_PASS' => ['DB_PASS', 'MYSQLPASSWORD'],
];
$databaseSettings = [];
foreach ($databaseDefaults as $name => $default) {
    $value = environmentValue($databaseVariableNames[$name]);
    $databaseSettings[$name] = $value ?? $default;
    if ($databaseSettings[$name] === null || $databaseSettings[$name] === '') {
        if ($name !== 'DB_PASS' || $appEnvironment === 'production') {
            throw new RuntimeException('Konfigurasi ' . $name . ' belum disetel.');
        }
    }
}

$databasePort = environmentValue(['DB_PORT', 'MYSQLPORT']);
$databasePort = $databasePort === null
    ? 3306
    : filter_var($databasePort, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 65535],
    ]);
if ($databasePort === false) {
    throw new RuntimeException('Konfigurasi DB_PORT harus berupa angka antara 1 dan 65535.');
}

$applicationSecret = environmentValue(['APP_SECRET']);
if ($appEnvironment === 'production'
    && ($applicationSecret === null || strlen($applicationSecret) < 32
        || $databaseSettings['DB_USER'] === 'root'
        || $databaseSettings['DB_PASS'] === '')) {
    throw new RuntimeException(
        'Production memerlukan APP_SECRET minimal 32 karakter serta akun database non-root dengan password.'
    );
}

define('APP_ENV', $appEnvironment);
define(
    'APP_SECRET',
    $applicationSecret !== null
        ? $applicationSecret
        : 'local-development-secret-do-not-deploy'
);
define('DB_HOST', $databaseSettings['DB_HOST']);
define('DB_PORT', (int) $databasePort);
define('DB_NAME', $databaseSettings['DB_NAME']);
define('DB_USER', $databaseSettings['DB_USER']);
define('DB_PASS', $databaseSettings['DB_PASS']);

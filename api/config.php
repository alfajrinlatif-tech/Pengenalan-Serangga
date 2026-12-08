<?php
declare(strict_types=1);

require_once __DIR__ . '/env.php';
loadProjectEnvironment();

$requestHost = strtolower(explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''))[0]);
$configuredEnvironment = getenv('APP_ENV');
$isLocalDevelopment = in_array($requestHost, ['localhost', '127.0.0.1', '::1'], true)
    && ($configuredEnvironment === false || $configuredEnvironment === 'development');
$appEnvironment = $configuredEnvironment === false
    ? ($isLocalDevelopment ? 'development' : 'production')
    : $configuredEnvironment;

if (!in_array($appEnvironment, ['development', 'production'], true)) {
    throw new RuntimeException('APP_ENV harus bernilai development atau production.');
}

$databaseDefaults = $appEnvironment === 'development'
    ? ['DB_HOST' => '127.0.0.1', 'DB_NAME' => 'insectid', 'DB_USER' => 'root', 'DB_PASS' => '']
    : ['DB_HOST' => null, 'DB_NAME' => null, 'DB_USER' => null, 'DB_PASS' => null];
$databaseSettings = [];
foreach ($databaseDefaults as $name => $default) {
    $value = getenv($name);
    $databaseSettings[$name] = $value === false ? $default : trim($value);
    if ($databaseSettings[$name] === null || $databaseSettings[$name] === '') {
        if ($name !== 'DB_PASS' || $appEnvironment === 'production') {
            throw new RuntimeException('Konfigurasi ' . $name . ' belum disetel.');
        }
    }
}

$databasePort = getenv('DB_PORT');
$databasePort = $databasePort === false || trim($databasePort) === ''
    ? 3306
    : filter_var(trim($databasePort), FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 65535],
    ]);
if ($databasePort === false) {
    throw new RuntimeException('Konfigurasi DB_PORT harus berupa angka antara 1 dan 65535.');
}

$applicationSecret = getenv('APP_SECRET');
if ($appEnvironment === 'production'
    && (!is_string($applicationSecret) || strlen($applicationSecret) < 32
        || $databaseSettings['DB_USER'] === 'root'
        || $databaseSettings['DB_PASS'] === '')) {
    throw new RuntimeException(
        'Production memerlukan APP_SECRET minimal 32 karakter serta akun database non-root dengan password.'
    );
}

define('APP_ENV', $appEnvironment);
define(
    'APP_SECRET',
    is_string($applicationSecret) && $applicationSecret !== ''
        ? $applicationSecret
        : 'local-development-secret-do-not-deploy'
);
define('DB_HOST', $databaseSettings['DB_HOST']);
define('DB_PORT', (int) $databasePort);
define('DB_NAME', $databaseSettings['DB_NAME']);
define('DB_USER', $databaseSettings['DB_USER']);
define('DB_PASS', $databaseSettings['DB_PASS']);

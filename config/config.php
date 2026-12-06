<?php
declare(strict_types=1);

$envPath = dirname(__DIR__) . '/.env';
if (is_file($envPath)) {
    $envLines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($envLines !== false) {
        foreach ($envLines as $envLine) {
            $envLine = trim($envLine);
            if ($envLine === '' || str_starts_with($envLine, '#') || !str_contains($envLine, '=')) {
                continue;
            }

            [$envKey, $envValue] = explode('=', $envLine, 2);
            $envKey = trim($envKey);
            $envValue = trim(trim($envValue), "\"'");

            if ($envKey === '' || getenv($envKey) !== false) {
                continue;
            }

            putenv($envKey . '=' . $envValue);
            $_ENV[$envKey] = $envValue;
        }
    }
}

function env_value(string $key, string $default = ''): string
{
    $value = getenv($key);

    return $value === false || $value === '' ? $default : $value;
}

define('APP_NAME', 'GymSync');
define('APP_VERSION', '1.0.0');
define('APP_SUBTITLE', 'Gymnasium Reservation System');
define('APP_TIMEZONE', 'Asia/Manila');
define('DB_HOST', env_value('DB_HOST', '127.0.0.1'));
define('DB_PORT', env_value('DB_PORT', '3306'));
define('DB_NAME', env_value('DB_NAME', 'gymsync'));
define('DB_USER', env_value('DB_USER', 'root'));
define('DB_PASS', getenv('DB_PASS') !== false ? (string) getenv('DB_PASS') : '');
define('APP_DEBUG', getenv('APP_DEBUG') !== false ? filter_var(getenv('APP_DEBUG'), FILTER_VALIDATE_BOOLEAN) : true);

define('MAIL_HOST', env_value('MAIL_HOST'));
define('MAIL_PORT', (int) env_value('MAIL_PORT', '587'));
define('MAIL_ENCRYPTION', strtolower(env_value('MAIL_ENCRYPTION', 'tls')));
define('MAIL_USERNAME', env_value('MAIL_USERNAME'));
define('MAIL_PASSWORD', getenv('MAIL_PASSWORD') !== false ? (string) getenv('MAIL_PASSWORD') : '');
define('MAIL_FROM_ADDRESS', env_value('MAIL_FROM_ADDRESS'));
define('MAIL_FROM_NAME', env_value('MAIL_FROM_NAME', APP_NAME));
define('MAIL_TIMEOUT', max(1, (int) env_value('MAIL_TIMEOUT', '10')));
define('MAILERSEND_API_KEY', env_value('MAILERSEND_API_KEY'));
define('MAILERSEND_API_KEY', env_value('MAILERSEND_API_KEY'));
define('APP_URL', rtrim(env_value('APP_URL'), '/'));

date_default_timezone_set(APP_TIMEZONE);

define('ROOT_PATH', dirname(__DIR__));

$documentRoot = isset($_SERVER['DOCUMENT_ROOT']) ? str_replace('\\', '/', realpath($_SERVER['DOCUMENT_ROOT']) ?: $_SERVER['DOCUMENT_ROOT']) : '';
$projectRoot = str_replace('\\', '/', ROOT_PATH);
$basePath = '';

if ($documentRoot !== '' && str_starts_with($projectRoot, $documentRoot)) {
    $basePath = substr($projectRoot, strlen($documentRoot));
} elseif (isset($_SERVER['SCRIPT_NAME'])) {
    $basePath = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));
    if ($basePath === '/' || $basePath === '.') {
        $basePath = '';
    }
}

define('APP_BASE', rtrim($basePath, '/'));

if (session_status() === PHP_SESSION_NONE) {
    session_name('gymsync_session');
    $isSecure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => APP_BASE !== '' ? APP_BASE . '/' : '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => $isSecure,
    ]);
    session_start();
}

if (APP_DEBUG) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    error_reporting(E_ALL);
}

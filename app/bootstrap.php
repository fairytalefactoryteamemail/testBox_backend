<?php
declare(strict_types=1);

use App\Controllers\AuthController;
use App\Infrastructure\Database;
use App\Security\PasswordHasher;
use App\Security\RateLimiter;
use App\Services\AmootSmsSender;
use App\Services\AuthService;
use App\Services\LogSmsSender;
use App\Services\OtpService;
use App\Support\ApiException;
use App\Support\Request;
use App\Support\Response;

// Polyfill برای PHP 7.4
if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool {
        return strpos($haystack, $needle) !== false;
    }
}

if (!function_exists('str_starts_with')) {
    function str_starts_with(string $haystack, string $needle): bool {
        return strpos($haystack, $needle) === 0;
    }
}

if (!function_exists('str_ends_with')) {
    function str_ends_with(string $haystack, string $needle): bool {
        return substr($haystack, -strlen($needle)) === $needle;
    }
}

if (!defined('TESTBOX_PRIVATE_ROOT')) {
    throw new RuntimeException('Private application root is not configured.');
}

// ✅ اصلاح باگ بحرانی: !== 0 به جای === 0
spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = TESTBOX_PRIVATE_ROOT . '/app/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

$configFile = TESTBOX_PRIVATE_ROOT . '/config/config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"ok":false,"error":{"code":"server_not_configured","message":"Server is not configured."}}';
    exit;
}
$config = require $configFile;

$environment = (string)($config['app']['env'] ?? 'production');

// ✅ فقط یک بار تنظیم شود (برای production خاموش باشد)
ini_set('display_errors', '0');
error_reporting(E_ALL);

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new \ErrorException($message, 0, $severity, $file, $line);
});

$logFile = (string)($config['app']['log_file'] ?? TESTBOX_PRIVATE_ROOT . '/storage/logs/app.log');

set_exception_handler(static function (Throwable $exception) use ($logFile, $environment): void {
    $requestId = bin2hex(random_bytes(8));
    $line = sprintf("%s request_id=%s exception=%s message=%s file=%s line=%d\n",
        gmdate('c'),
        $requestId,
        get_class($exception),
        str_replace(["\r", "\n"], ' ', $exception->getMessage()),
        $exception->getFile(),
        $exception->getLine()
    );
    $directory = dirname($logFile);
    if (!is_dir($directory)) {
        @mkdir($directory, 0700, true);
    }
    @error_log($line, 3, $logFile);
    @chmod($logFile, 0600);

    if ($exception instanceof ApiException) {
        Response::json([
            'ok' => false,
            'error' => [
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
                'request_id' => $requestId,
            ],
        ], $exception->httpStatus);
    }

    Response::json([
        'ok' => false,
        'error' => [
            'code' => 'internal_error',
            'message' => 'An unexpected server error occurred.',
            'request_id' => $requestId,
        ],
    ], 500);
});

if (!is_array($config) || !isset($config['app'], $config['database'], $config['sms'], $config['auth'])) {
    throw new RuntimeException('Configuration structure is invalid.');
}

$appKey = (string)($config['app']['app_key'] ?? '');
if (strlen($appKey) < 64 || strpos($appKey, 'REPLACE_WITH') !== false) {
    throw new RuntimeException('APP_KEY must be replaced with a long random secret.');
}

date_default_timezone_set('UTC');

if (($config['app']['force_https'] ?? false) === true) {
    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
    if (!$isHttps) {
        Response::json(['ok' => false, 'error' => ['code' => 'https_required', 'message' => 'HTTPS is required.']], 400);
    }
}

if (Request::method() === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$pdo = Database::connect($config['database']);
$rateLimiter = new RateLimiter($pdo, $appKey);
$passwordHasher = new PasswordHasher();

$smsDriver = (string)($config['sms']['driver'] ?? '');
if ($smsDriver === 'log') {
    $smsSender = new LogSmsSender((string)$config['app']['dev_otp_log_file'], $environment);
} elseif ($smsDriver === 'amoot') {
    $smsSender = new AmootSmsSender(
        (string)$config['sms']['amoot_token'],
        (string)$config['sms']['amoot_endpoint'],
        (int)$config['sms']['timeout_seconds'],
        (int)$config['sms']['otp_length']
    );
} else {
    throw new RuntimeException('Unsupported SMS driver.');
}

$otpLength = (int)$config['sms']['otp_length'];
if ($otpLength < 4 || $otpLength > 8) {
    throw new RuntimeException('OTP length must be between 4 and 8 digits for Amoot Quick OTP.');
}

$otpService = new OtpService(
    $pdo,
    $rateLimiter,
    $smsSender,
    $appKey,
    $otpLength,
    (int)$config['auth']['otp_ttl_seconds'],
    (int)$config['auth']['otp_max_attempts'],
    (int)$config['auth']['registration_phone_cooldown'],
    (int)$config['auth']['registration_phone_hour_limit'],
    (int)$config['auth']['registration_ip_hour_limit']
);
$authConfig = $config['auth'];
$authConfig['otp_length'] = $otpLength;
$authService = new AuthService($pdo, $otpService, $passwordHasher, $appKey, $authConfig);
$controller = new AuthController($authService, (int)$config['app']['max_request_bytes']);

$method = Request::method();
$path = Request::path();
$basePath = rtrim((string)($config['app']['base_path'] ?? ''), '/');

// ✅ استفاده از str_starts_with که حالا polyfill دارد
if ($basePath !== '' && ($path === $basePath || str_starts_with($path, $basePath . '/'))) {
    $path = substr($path, strlen($basePath));
    $path = $path === '' ? '/' : $path;
}

$routes = [
    'POST /v1/auth/register/request-code' => [$controller, 'registerRequestCode'],
    'POST /v1/auth/register/complete' => [$controller, 'registerComplete'],
    'POST /v1/auth/login' => [$controller, 'login'],
    'POST /v1/auth/refresh' => [$controller, 'refresh'],
    'POST /v1/auth/logout' => [$controller, 'logout'],
    'GET /v1/auth/me' => [$controller, 'me'],
    'POST /v1/auth/password/reset/request-code' => [$controller, 'passwordResetRequestCode'],
    'POST /v1/auth/password/reset/complete' => [$controller, 'passwordResetComplete'],
    'POST /v1/auth/profile' => [$controller, 'updateProfile'],
    'GET /v1/books' => [new \App\Controllers\BookController($pdo), 'getBooks'],
    'POST /v1/exam/start' => [new \App\Controllers\ExamController($pdo), 'start'],
    'POST /v1/exam/submit-answer' => [new \App\Controllers\ExamController($pdo), 'submitAnswer'],
    'POST /v1/exam/finish' => [new \App\Controllers\ExamController($pdo), 'finish'],
    'GET /v1/exam/history' => [new \App\Controllers\ExamController($pdo), 'history'],
    'GET /v1/exam/details' => [new \App\Controllers\ExamController($pdo), 'details'],
       // مسیرهای پیام‌رسانی و پشتیبانی (موقتاً غیرفعال شدند)
     'GET /v1/messages' => [new \App\Controllers\MessageController($pdo), 'index'],
     'GET /v1/messages/unread-count' => [new \App\Controllers\MessageController($pdo), 'unreadCount'],
     'POST /v1/messages/mark-as-read' => [new \App\Controllers\MessageController($pdo), 'markAsRead'],
     'POST /v1/support/send' => [new \App\Controllers\MessageController($pdo), 'send'],
     'GET /v1/support/history' => [new \App\Controllers\MessageController($pdo), 'getSupportHistory'],
     'POST /v1/payment/verify' => [new \App\Controllers\PaymentController($pdo), 'verifyPurchase'],
     
     'GET /v1/packages/coins' => [new \App\Controllers\PackageController($pdo), 'getCoinPackages'],
]; // ✅ بستن آرایه

$routeKey = $method . ' ' . $path;
if ($routeKey === 'GET /health') {
    Response::json(['ok' => true, 'service' => 'testbox-auth']);
}
if (!isset($routes[$routeKey])) {
    Response::json(['ok' => false, 'error' => ['code' => 'not_found', 'message' => 'Endpoint not found.']], 404);
}

$routes[$routeKey]();
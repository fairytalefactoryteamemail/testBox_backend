<?php
declare(strict_types=1);

// ====== محافظت: فقط درخواست‌های از دامنه خودمان ======
$allowedHost = 'testbox.taleai.ir';

// ۱. چک Host (جلوگیری از دسترسی مستقیم با IP یا دامنه دیگر)
$currentHost = $_SERVER['HTTP_HOST'] ?? '';
if ($currentHost !== $allowedHost && $currentHost !== 'www.' . $allowedHost) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"ok":false,"error":{"code":"forbidden","message":"Invalid host."}}';
    exit;
}

// ۲. چک Origin (به جای Referer) — برای API و اپ
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'OPTIONS') {
    // Preflight request — فقط header برگردون
    http_response_code(204);
    exit;
}

if ($method !== 'GET') {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $referer = $_SERVER['HTTP_REFERER'] ?? '';
    
    // اجازه بده اگه:
    // - Origin خالیه (اپ native)
    // - Origin دامنه ماست
    // - Referer دامنه ماست
    $isValidOrigin = empty($origin) || 
                     strpos($origin, 'https://testbox.taleai.ir') !== false ||
                     strpos($origin, 'https://taleai.ir') !== false ||
                     strpos($referer, 'https://testbox.taleai.ir') !== false;
    
    if (!$isValidOrigin) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo '{"ok":false,"error":{"code":"forbidden","message":"Invalid request origin."}}';
        exit;
    }
}

// ۳. چک User-Agent (شل‌تر شده)
$userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
if (empty($userAgent)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"ok":false,"error":{"code":"forbidden","message":"Invalid user agent."}}';
    exit;
}
// ========================================================

// XAMPP: the whole project is one folder, with app/ next to public/.
// cPanel: the private code is outside the document root in testbox-auth-private/.
$privateCandidates = [
    dirname(__DIR__),
    dirname(__DIR__) . '/testbox-auth-private',
    dirname(__DIR__, 2) . '/testbox-auth-private',
];

$privateRoot = null;
foreach (array_unique($privateCandidates) as $candidate) {
    if (is_file($candidate . '/app/bootstrap.php')) {
        $privateRoot = $candidate;
        break;
    }
}

if ($privateRoot === null) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"ok":false,"error":{"code":"private_files_missing","message":"Private server files are missing."}}';
    exit;
}

define('TESTBOX_PRIVATE_ROOT', $privateRoot);
require $privateRoot . '/app/bootstrap.php';
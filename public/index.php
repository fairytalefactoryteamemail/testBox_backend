<?php
declare(strict_types=1);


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

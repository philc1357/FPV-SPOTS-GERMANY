<?php
declare(strict_types=1);
// =============================================================
// "Überall abmelden": alle Sessions, Remember-Me-Tokens und
// Geräte-Cookies des Kontos entwerten.
//
// War DIESER Browser ein bekanntes Gerät, bekommt er ein NEUES
// Geräte-Cookie: Es meldet niemanden an, bewahrt den Inhaber aber
// davor, bei einem laufenden Sperrangriff ausgesperrt zu werden.
// =============================================================
require_once __DIR__ . "/../core/session_init.php";
require_once __DIR__ . "/../core/auth_check.php"; // Remember-Me, Session-Freshness, Admin-Status, ToS-Wall
require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/login_devices.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /dashboard.php');
    exit;
}

if (!isset($_SESSION['user_id'])) {
    header('Location: /');
    exit;
}

if (!csrf_valid(post_str('csrf_token'))) {
    http_response_code(403);
    die('CSRF-Fehler');
}

$userId = (int)$_SESSION['user_id'];

try {
    $hadDevice = has_valid_device_cookie($pdo, $userId);

    $pdo->beginTransaction();
    $newVersion = revoke_user_sessions($pdo, $userId);
    $pdo->prepare("INSERT INTO audit_logs (user_id, action, ip_address) VALUES (?, 'LOGOUT_ALL', ?)")
        ->execute([$userId, client_ip()]);
    $pdo->commit();

    if ($hadDevice) {
        issue_device_cookie($pdo, $userId, $newVersion);
    }
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('logout_all_submit.php error: ' . $e->getMessage());
    http_response_code(500);
    die('Abmelden fehlgeschlagen. Bitte versuche es erneut.');
}

clear_remember_cookie();
reset_session_to_guest();
$_SESSION['login_flash'] = ['type' => 'success', 'msg' => 'Du wurdest auf allen Geräten abgemeldet.'];
header('Location: /?showLogin=1');
exit;

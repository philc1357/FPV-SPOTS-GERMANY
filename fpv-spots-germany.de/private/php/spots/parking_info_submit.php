<?php
declare(strict_types=1);
// =============================================================
// Parkmöglichkeit bearbeiten – jeder eingeloggte Nutzer
// =============================================================
require_once __DIR__ . "/../core/session_init.php";
require_once __DIR__ . "/../core/auth_check.php"; // Remember-Me, Session-Freshness, Admin-Status, ToS-Wall

require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/spot_visibility.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /');
    exit;
}

if (!isset($_SESSION['user_id'])) {
    header('Location: /');
    exit;
}

if (!csrf_valid(post_str('csrf_token'))) {
    die('CSRF-Fehler');
}

$spotId      = (int)($_POST['spot_id'] ?? 0);
$parkingInfo = trim(post_str('parking_info'));

if ($spotId <= 0) {
    header('Location: /');
    exit;
}

// Parkinfo: leer => "Unbekannt"
if ($parkingInfo === '') {
    $parkingInfo = 'Unbekannt';
}

if (strlen($parkingInfo) > 500) {
    header("Location: /spot_detail.php?id=$spotId");
    exit;
}

// Existenz + Sichtbarkeit: nicht sichtbar = wie unbekannter Spot (spot_visibility.php)
if (!spot_check_access($pdo, $spotId, (int)$_SESSION['user_id'], !empty($_SESSION['is_admin']))) {
    header('Location: /');
    exit;
}

try {
    $stmt = $pdo->prepare("UPDATE spots SET parking_info = ?, parking_updated_by = ?, parking_updated_at = NOW() WHERE id = ?");
    $stmt->execute([$parkingInfo, $_SESSION['user_id'], $spotId]);
} catch (PDOException $e) {
    error_log('parking_info_submit.php error: ' . $e->getMessage());
}

header("Location: /spot_detail.php?id=$spotId");
exit;

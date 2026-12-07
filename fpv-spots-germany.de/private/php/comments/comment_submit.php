<?php
declare(strict_types=1);
// =============================================================
// Kommentar erstellen
// =============================================================
require_once __DIR__ . "/../core/session_init.php";
require_once __DIR__ . "/../core/auth_check.php"; // Remember-Me, Session-Freshness, Admin-Status, ToS-Wall

require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/spot_visibility.php';
require_once __DIR__ . '/../core/analytics.php';   // PRG-Marker fuer die Reichweitenmessung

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

$spotId = (int)($_POST['spot_id'] ?? 0);
$body   = trim(post_str('body'));
$userId = (int)$_SESSION['user_id'];

if ($spotId <= 0 || strlen($body) < 3 || strlen($body) > 1000) {
    header("Location: /spot_detail.php?id=$spotId");
    exit;
}

// Sichtbarkeit: nicht sichtbarer Spot = wie unbekannter Spot (spot_visibility.php)
if (!spot_check_access($pdo, $spotId, (int)$_SESSION['user_id'], !empty($_SESSION['is_admin']))) {
    header('Location: /');
    exit;
}

$erfolg = false;
try {
    $stmt = $pdo->prepare("INSERT INTO comments (spot_id, user_id, body) VALUES (?, ?, ?)");
    $stmt->execute([$spotId, $userId, $body]);
    $commentId = (int)$pdo->lastInsertId();
    $erfolg    = true;

    // In-App-Benachrichtigung an Spot-Owner (nicht an sich selbst)
    $ownerStmt = $pdo->prepare("SELECT user_id FROM spots WHERE id = ?");
    $ownerStmt->execute([$spotId]);
    $ownerId = (int)$ownerStmt->fetchColumn();
    if ($ownerId > 0 && $ownerId !== $userId) {
        $nStmt = $pdo->prepare(
            "INSERT INTO user_notifications (user_id, type, reference_id) VALUES (?, 'new_spot_comment', ?)"
        );
        $nStmt->execute([$ownerId, $commentId]);
    }
} catch (PDOException $e) {
    error_log('comment_submit.php error: ' . $e->getMessage());
}

$ziel = "/spot_detail.php?id=$spotId";
header('Location: ' . ($erfolg ? umami_prg_marker($ziel, 'kommentar') : $ziel));
exit;

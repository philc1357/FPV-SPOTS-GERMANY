<?php
declare(strict_types=1);
// =============================================================
// FPV Spots Germany – Bio-Update API
// POST /api/update_bio.php
// Body (JSON): { bio: string, csrf_token: string }
// =============================================================
require_once __DIR__ . "/../../../private/php/core/session_init.php";
require_once __DIR__ . '/../../../private/php/core/auth_check.php';
require_once __DIR__ . '/../../../private/php/core/db.php';

header('Content-Type: application/json');
header('Cache-Control: private, no-store'); // nutzerbezogen, nie cachen

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Nicht eingeloggt.']);
    exit;
}

$body = json_decode(file_get_contents('php://input'), true);

if (!csrf_valid($body['csrf_token'] ?? null)) {
    http_response_code(403);
    echo json_encode(['error' => 'Ungültiger CSRF-Token.']);
    exit;
}

$bio = trim($body['bio'] ?? '');

if (mb_strlen($bio, 'UTF-8') < 1 || mb_strlen($bio, 'UTF-8') > 1000) {
    http_response_code(422);
    echo json_encode(['error' => 'Beschreibung muss 1–1000 Zeichen lang sein.']);
    exit;
}

$stmt = $pdo->prepare("UPDATE users SET bio = ? WHERE id = ?");
$stmt->execute([$bio, (int)$_SESSION['user_id']]);

echo json_encode(['success' => true]);

<?php
declare(strict_types=1);
// =============================================================
// FPV Spots Germany – Bio-Update API
// POST /api/update_bio.php
// Body (JSON): { bio: string, csrf_token: string }
// Antwort:     { success: true, bio: <bereinigter Text> } oder { error }
// =============================================================
require_once __DIR__ . "/../../../private/php/core/session_init.php";
require_once __DIR__ . '/../../../private/php/core/auth_check.php';
require_once __DIR__ . '/../../../private/php/core/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store'); // nutzerbezogen, nie cachen

const BIO_MAX_LENGTH   = 1000;
const BIO_MAX_PER_HOUR = 30;

// =============================================================
// Antwort-Helfer
// =============================================================
function bio_fail(string $message, int $status): never
{
    http_response_code($status);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

// =============================================================
// Grundprüfungen: Methode, Login, Body-Format, CSRF
// =============================================================
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    bio_fail('Methode nicht erlaubt.', 405);
}

if (!isset($_SESSION['user_id'])) {
    bio_fail('Nicht eingeloggt.', 401);
}

// Body muss ein JSON-Objekt sein, Felder müssen Strings sein –
// sonst würde trim()/mb_strlen() unter strict_types einen
// TypeError (500) werfen.
$body = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($body)) {
    bio_fail('Ungültige Anfrage.', 400);
}

if (!csrf_valid($body['csrf_token'] ?? null)) {
    bio_fail('Ungültiger CSRF-Token.', 403);
}

$bio = $body['bio'] ?? '';
if (!is_string($bio)) {
    bio_fail('Ungültige Anfrage.', 400);
}

// =============================================================
// Bereinigen
//  - Zeilenumbrüche vereinheitlichen
//  - Steuer- und Formatzeichen entfernen: Bidi-Overrides (U+202E)
//    drehen sonst die Anzeige um, Zero-Width-Zeichen verstecken
//    Inhalte. \P{C} = alles außer Kategorie "Other". Ausnahmen:
//    \n und der Zero-Width-Joiner U+200D (Emoji-Sequenzen wie 👨‍👩‍👧).
// =============================================================
$bio = str_replace(["\r\n", "\r"], "\n", $bio);
$bio = preg_replace('/[^\P{C}\n\x{200D}]/u', '', $bio);
if ($bio === null) {
    // Ungültiges UTF-8
    bio_fail('Ungültige Zeichen in der Beschreibung.', 422);
}
$bio = trim($bio);

if (mb_strlen($bio, 'UTF-8') > BIO_MAX_LENGTH) {
    bio_fail('Beschreibung darf höchstens ' . BIO_MAX_LENGTH . ' Zeichen lang sein.', 422);
}

$userId = (int)$_SESSION['user_id'];

// =============================================================
// Rate-Limit (Admins unbegrenzt) und Speichern
// Leere Beschreibung = Bio löschen (NULL)
// =============================================================
try {
    if (empty($_SESSION['is_admin'])) {
        $rl = $pdo->prepare(
            "SELECT COUNT(*) FROM audit_logs
             WHERE action = 'BIO_UPDATED' AND user_id = ?
               AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)"
        );
        $rl->execute([$userId]);
        if ((int)$rl->fetchColumn() >= BIO_MAX_PER_HOUR) {
            bio_fail('Zu viele Änderungen. Bitte später erneut versuchen.', 429);
        }
    }

    $pdo->prepare("UPDATE users SET bio = ? WHERE id = ?")
        ->execute([$bio === '' ? null : $bio, $userId]);
    $pdo->prepare("INSERT INTO audit_logs (user_id, action, ip_address) VALUES (?, 'BIO_UPDATED', ?)")
        ->execute([$userId, client_ip()]);
} catch (PDOException $e) {
    error_log('api/update_bio.php error: ' . $e->getMessage());
    bio_fail('Fehler beim Speichern.', 500);
}

echo json_encode(['success' => true, 'bio' => $bio], JSON_UNESCAPED_UNICODE);

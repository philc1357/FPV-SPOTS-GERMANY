<?php
declare(strict_types=1);
// =============================================================
// Kontaktanfrage speichern
// =============================================================
require_once __DIR__ . "/../core/session_init.php";
require_once __DIR__ . "/../core/auth_check.php"; // Remember-Me, Session-Freshness, Admin-Status, ToS-Wall

require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/analytics.php';   // PRG-Marker fuer die Reichweitenmessung

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /kontakt.php');
    exit;
}

if (!csrf_valid(post_str('csrf_token'))) {
    die('CSRF-Fehler');
}

$email   = trim(post_str('email'));
$message = trim(post_str('contact_field'));
$userId  = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$ip      = client_ip();

if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL) || empty($message) || strlen($message) > 5000) {
    header('Location: /kontakt_error.php');
    exit;
}

// Rate-Limit: max. 5 Submits pro IP ODER pro E-Mail in der letzten Stunde
// (Schutz gegen Mail-Flood / SMTP-Quotas-DoS, auch wenn der Angreifer eine
// gültige Session und CSRF-Token besitzt).
$rl = $pdo->prepare(
    "SELECT COUNT(*) FROM contact_requests
     WHERE created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)
       AND (email = ? OR (? IS NOT NULL AND user_id = ?))"
);
$rl->execute([$email, $userId, $userId]);
$byEmailOrUser = (int)$rl->fetchColumn();

// Zusätzliches IP-Limit über audit_logs: verhindert, dass anonyme Nutzer
// das E-Mail-Limit mit ständig wechselnden Adressen umgehen.
$rlIp = $pdo->prepare(
    "SELECT COUNT(*) FROM audit_logs
     WHERE action = 'CONTACT_SUBMITTED'
       AND ip_address = ?
       AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)"
);
$rlIp->execute([$ip]);
$byIp = (int)$rlIp->fetchColumn();

if ($byEmailOrUser >= 5 || $byIp >= 5) {
    http_response_code(429);
    header('Location: /kontakt_error.php?rl=1');
    exit;
}

try {
    $stmt = $pdo->prepare(
        "INSERT INTO contact_requests (user_id, email, message) VALUES (?, ?, ?)"
    );
    $stmt->execute([$userId, $email, $message]);

    $pdo->prepare("INSERT INTO audit_logs (user_id, action, ip_address) VALUES (?, 'CONTACT_SUBMITTED', ?)")
        ->execute([$userId, $ip]);
} catch (PDOException $e) {
    error_log('kontakt_submit.php DB error: ' . $e->getMessage());
    header('Location: /kontakt_error.php');
    exit;
}

// E-Mail-Benachrichtigung senden
try {
    require_once __DIR__ . '/../core/mailer.php';

    $mailer->addAddress('kontakt@fpv-spots-germany.de', 'FPV Spots Germany');
    $mailer->addReplyTo($email);
    $mailer->Subject = 'Neue Kontaktanfrage – FPV Spots Germany';
    $mailer->isHTML(false);
    $mailer->Body =
        "Neue Kontaktanfrage\n" .
        "===================\n\n" .
        "Von: {$email}\n\n" .
        "Nachricht:\n" . $message;

    $mailer->send();
} catch (Exception $e) {
    error_log('kontakt_submit.php mailer error: ' . $e->getMessage());
    // E-Mail-Fehler soll den Nutzer nicht blockieren – Anfrage wurde bereits gespeichert
}

header('Location: ' . umami_prg_marker('/kontakt_erfolg.php', 'kontakt'));
exit;

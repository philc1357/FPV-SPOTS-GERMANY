<?php
declare(strict_types=1);
// =============================================================
// E-Mail-Änderung rückgängig machen – Form-Submit
//
// Notbremse für den Inhaber nach einer Kontoübernahme. In EINER
// Transaktion:
//  1. Revert-Token sperren und prüfen
//  2. Alte Adresse zurückschreiben
//  3. Alle Anmeldungen beenden (wie bei einer Passwortänderung)
//  4. ALLE E-Mail-Änderungs-Tokens des Kontos löschen – auch die
//     Revert-Links weiterer Änderungen des Angreifers
//  5. Passwort-Reset-Token anlegen
// Danach direkt weiter zur Seite "Neues Passwort setzen": Hat der
// Angreifer das Passwort geändert, holt sich der Inhaber so das
// Konto vollständig zurück.
// =============================================================
require_once __DIR__ . "/../core/session_init.php";

require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/session_guard.php';
require_once __DIR__ . '/../core/email_change.php';
require_once __DIR__ . '/../core/password_reset.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /');
    exit;
}

if (!csrf_valid(post_str('csrf_token'))) {
    die('CSRF-Fehler');
}

$selector  = post_str('selector');
$validator = post_str('validator');

// =============================================================
// Token einlösen + Adresse zurücksetzen
// =============================================================
try {
    $pdo->beginTransaction();

    $token = email_change_find_token($pdo, $selector, $validator, 'revert', true);
    if ($token === null) {
        $pdo->rollBack();
        $error = 'Dieser Link ist ungültig, abgelaufen oder wurde bereits verwendet.';
    }

    if (!isset($error)) {
        $userId = (int)$token['user_id'];

        $stmt = $pdo->prepare("SELECT id FROM users WHERE id = ? FOR UPDATE");
        $stmt->execute([$userId]);

        try {
            $pdo->prepare("UPDATE users SET email = ? WHERE id = ?")
                ->execute([$token['old_email'], $userId]);
        } catch (PDOException $e) {
            // 23000: alte Adresse gehört inzwischen einem anderen Konto –
            // das lässt sich nur von Hand klären
            if ($e->getCode() !== '23000') {
                throw $e;
            }
            $pdo->rollBack();
            error_log('revert_email_change_submit.php: alte Adresse vergeben, user ' . $userId);
            $error = 'Die Änderung lässt sich nicht automatisch zurücknehmen. Bitte melde dich über das Kontaktformular bei uns.';
        }
    }

    if (!isset($error)) {
        invalidate_all_user_sessions($pdo, $userId);

        $pdo->prepare("DELETE FROM email_change_tokens WHERE user_id = ?")->execute([$userId]);

        // Nach invalidate_all_user_sessions(), das offene Reset-Links löscht
        $resetUrl = create_password_reset_url($pdo, $userId);

        $pdo->prepare("INSERT INTO audit_logs (user_id, action, ip_address) VALUES (?, 'EMAIL_CHANGE_REVERTED', ?)")
            ->execute([$userId, client_ip()]);

        $pdo->commit();

        // Gehörte die laufende Session zu diesem Konto, ist sie jetzt ungültig
        drop_stale_session($pdo);

        // Weiter zum Passwort-Reset (nur Pfad + Query: funktioniert auch lokal)
        $parts = parse_url($resetUrl);
        header('Location: ' . ($parts['path'] ?? '/reset_password.php') . '?' . ($parts['query'] ?? ''));
        exit;
    }
} catch (PDOException | RuntimeException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('revert_email_change_submit.php error: ' . $e->getMessage());
    $error = 'Fehler beim Speichern. Bitte versuche es erneut.';
}

drop_stale_session($pdo);

$csrfToken  = $_SESSION['csrf_token'];
$isLoggedIn = isset($_SESSION['user_id']);
$username   = htmlspecialchars($_SESSION['username'] ?? '', ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>E-Mail-Änderung rückgängig machen – FPV Spots Germany</title>
    <meta name="robots" content="noindex, nofollow">
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/head_assets.php'; ?>
    <link rel="stylesheet" href="<?= asset('/public/css/dashboard.css') ?>">
</head>
<body class="text-light">

<?php include __DIR__ . '/../../../public/includes/header.php'; ?>

    <main class="container mt-5">
        <div class="fsg-card" style="max-width: 440px; margin: auto;">
            <div class="alert alert-danger"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
            <a href="/kontakt.php" class="btn btn-primary w-100 mb-2">Kontakt</a>
            <a href="/" class="btn btn-outline-secondary w-100">Zur Startseite</a>
        </div>
    </main>

<?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/foot_assets.php'; ?>
</body>
</html>

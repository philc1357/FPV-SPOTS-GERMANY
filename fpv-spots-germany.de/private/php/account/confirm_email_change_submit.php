<?php
declare(strict_types=1);
// =============================================================
// Neue E-Mail-Adresse bestätigen – Form-Submit
//
// Alles in EINER Transaktion:
//  1. Token sperren und prüfen (FOR UPDATE: doppeltes Einlösen
//     läuft nacheinander, das zweite findet nichts mehr)
//  2. Nutzerzeile sperren; die Adresse muss noch die sein, von der
//     aus die Änderung angefordert wurde
//  3. Adresse setzen, ALLE Anmeldungen beenden (auch diese)
//  4. Revert-Token (7 Tage) für die alte Adresse anlegen
// Danach Hinweismail mit Rückgängig-Link an die alte Adresse.
// =============================================================
require_once __DIR__ . "/../core/session_init.php";

require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/session_guard.php';
require_once __DIR__ . '/../core/account_mails.php';
require_once __DIR__ . '/../core/email_change.php';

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
// Token einlösen + Adresse ändern
// =============================================================
try {
    $pdo->beginTransaction();

    $token = email_change_find_token($pdo, $selector, $validator, 'confirm', true);
    if ($token === null) {
        $pdo->rollBack();
        $error = 'Dieser Link ist ungültig, abgelaufen oder wurde bereits verwendet.';
    }

    if (!isset($error)) {
        $userId = (int)$token['user_id'];

        $stmt = $pdo->prepare("SELECT email, username FROM users WHERE id = ? FOR UPDATE");
        $stmt->execute([$userId]);
        $user = $stmt->fetch();

        // Adresse inzwischen anderweitig geändert -> Anfrage ist veraltet
        if (!$user || strcasecmp((string)$user['email'], (string)$token['old_email']) !== 0) {
            $pdo->prepare("DELETE FROM email_change_tokens WHERE id = ?")->execute([$token['id']]);
            $pdo->commit();
            $error = 'Diese Anfrage ist veraltet. Bitte fordere die Änderung erneut an.';
        }
    }

    if (!isset($error)) {
        try {
            $pdo->prepare("UPDATE users SET email = ? WHERE id = ?")
                ->execute([$token['new_email'], $userId]);
        } catch (PDOException $e) {
            // 23000 = UNIQUE verletzt: Adresse wurde seit der Anfrage registriert
            if ($e->getCode() !== '23000') {
                throw $e;
            }
            $pdo->rollBack();
            $error = 'Diese E-Mail-Adresse ist inzwischen vergeben.';
        }
    }

    if (!isset($error)) {
        // Löscht auch alle confirm-Tokens dieses Users
        revoke_user_sessions($pdo, $userId);

        [$revSelector, $revValidator] = email_change_create_token(
            $pdo, $userId, 'revert', (string)$token['old_email'], (string)$token['new_email']
        );

        $pdo->prepare("INSERT INTO audit_logs (user_id, action, ip_address) VALUES (?, 'EMAIL_CHANGED', ?)")
            ->execute([$userId, client_ip()]);

        $pdo->commit();

        // Inhaber unter der ALTEN Adresse warnen – mit Rückgängig-Link
        send_email_changed_mail(
            (string)$token['old_email'],
            (string)$user['username'],
            (string)$token['new_email'],
            email_change_url('revert', $revSelector, $revValidator)
        );

        $success = true;
    }
} catch (PDOException | RuntimeException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('confirm_email_change_submit.php error: ' . $e->getMessage());
    $error = 'Fehler beim Speichern. Bitte versuche es erneut.';
}

// Gehörte die laufende Session zu diesem Konto, ist sie jetzt ungültig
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
    <title>E-Mail-Adresse bestätigen – FPV Spots Germany</title>
    <meta name="robots" content="noindex, nofollow">
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/head_assets.php'; ?>
    <link rel="stylesheet" href="<?= asset('/public/css/dashboard.css') ?>">
</head>
<body class="text-light">

<?php include __DIR__ . '/../../../public/includes/header.php'; ?>

    <main class="container mt-5">
        <div class="fsg-card" style="max-width: 440px; margin: auto;">
            <?php if (isset($success)): ?>
                <div class="alert alert-success">
                    E-Mail-Adresse geändert. Aus Sicherheitsgründen wurdest du auf allen Geräten abgemeldet.
                    Bitte melde dich erneut an.
                </div>
                <a href="/?showLogin=1" class="btn btn-primary w-100">Zum Login</a>
            <?php else: ?>
                <div class="alert alert-danger"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
                <a href="/" class="btn btn-outline-secondary w-100">Zur Startseite</a>
            <?php endif; ?>
        </div>
    </main>

<?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/foot_assets.php'; ?>
</body>
</html>

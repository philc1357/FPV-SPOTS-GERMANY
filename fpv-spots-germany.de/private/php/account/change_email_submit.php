<?php
declare(strict_types=1);
    // 1. Session starten & Authentifizierung prüfen
    require_once __DIR__ . "/../core/session_init.php";
    require_once __DIR__ . "/../core/auth_check.php"; // Remember-Me, Session-Freshness, Admin-Status, ToS-Wall

    //Datenbankverbindungsdatei holen
    require_once __DIR__ . '/../core/db.php';
    require_once __DIR__ . '/../core/session_guard.php';
    require_once __DIR__ . '/../core/reauth.php';
    require_once __DIR__ . '/../core/account_mails.php';
    require_once __DIR__ . '/../core/email_change.php';

    if (!isset($_SESSION['user_id'])) {
        header("Location: /");
        exit;
    }

    // Ungültige Sessions hier abweisen
    enforce_session_freshness($pdo);

    // 2. Nur POST akzeptieren
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header("Location: /change_email.php");
        exit;
    }

    // 3. Eingabe holen & bereinigen
    $userId    = $_SESSION['user_id'];
    $newEmail  = trim(post_str('new_email'));
    $currentPw = post_str('current_password');

    // 4. Server-seitige Validierung
    if (!csrf_valid(post_str('csrf_token'))) {
        die("CSRF-Fehler");
    }

    // 4a. Re-Authentifizierung: aktuelles Passwort prüfen (Defense-in-Depth gegen
    //     Session-Hijacking; Angreifer mit gestohlenem Session-Cookie kann ohne
    //     Passwort die Mail nicht auf eine Adresse unter eigener Kontrolle ändern).
    if ($currentPw === '') {
        $error = "Bitte aktuelles Passwort eingeben.";
    }
    if (!isset($error)) {
        $stmt = $pdo->prepare("SELECT password_hash, email, username FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        $error = $row
            ? reauth_check($pdo, (int)$userId, $currentPw, (string)$row['password_hash'], 'EMAIL_CHANGE_REAUTH_FAILED')
            : "Benutzer nicht gefunden.";
    }

    if (!isset($error) && empty($newEmail)) {
        $error = "Bitte eine E-Mail-Adresse eingeben.";
    }

    // PHP-native E-Mail-Validierung (RFC-konform)
    if (!isset($error) && !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
        $error = "Bitte eine gültige E-Mail-Adresse eingeben.";
    }

    // Maximale Länge prüfen (DB-Feld-Schutz)
    if (!isset($error) && strlen($newEmail) > 255) {
        $error = "Die E-Mail-Adresse ist zu lang.";
    }

    if (!isset($error) && strcasecmp($newEmail, (string)$row['email']) === 0) {
        $error = "Das ist bereits deine E-Mail-Adresse.";
    }

    // 5. Rate-Limit pro Konto (erst nach erfolgreicher Re-Auth und
    //    gültiger Eingabe – Tippfehler verbrauchen keinen Versuch)
    if (!isset($error) && !email_change_reserve_request($pdo, (int)$userId)) {
        $error = "Zu viele Änderungsanfragen. Bitte versuche es später erneut.";
    }

    // 6. Anfrage anlegen und Bestätigungslink an die NEUE Adresse schicken.
    //    Die Adresse gilt erst nach Klick auf den Link (confirm_email_change.php).
    //
    //    Ist die Adresse schon vergeben, passiert stillschweigend nichts –
    //    die Antwort ist identisch. Sonst ließe sich hier (nach einmaliger
    //    Passworteingabe beliebig oft) abfragen, wer registriert ist.
    if (!isset($error)) {
        try {
            $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ? LIMIT 1");
            $stmt->execute([$newEmail, $userId]);
            $taken = $stmt->fetch() !== false;

            if (!$taken) {
                $pdo->beginTransaction();

                // Zeile sperren: Nach einer parallelen Passwortänderung darf
                // eine inzwischen ungültige Session keine Anfrage mehr anlegen.
                $stmt = $pdo->prepare("SELECT session_version FROM users WHERE id = ? FOR UPDATE");
                $stmt->execute([$userId]);
                if ((int)$stmt->fetchColumn() !== (int)$_SESSION['session_version']) {
                    throw new RuntimeException('Session inzwischen ungültig');
                }

                [$selector, $validator] = email_change_create_token(
                    $pdo, (int)$userId, 'confirm', (string)$row['email'], $newEmail
                );
                $pdo->commit();

                send_email_change_confirm_mail(
                    $newEmail,
                    (string)$row['username'],
                    email_change_url('confirm', $selector, $validator)
                );
            }

            $success = "Fast geschafft: Falls die Adresse verfügbar ist, haben wir dir einen "
                     . "Bestätigungslink an " . mask_email($newEmail) . " geschickt. "
                     . "Erst nach dem Klick darauf (innerhalb von 24 Stunden) wird sie übernommen.";

        } catch (PDOException | RuntimeException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('change_email_submit.php error: ' . $e->getMessage());
            $error = "Fehler beim Speichern. Bitte versuche es erneut.";
        }
    }
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>E-Mail ändern – FPV Spots Germany</title>
    <meta name="robots" content="noindex, nofollow">
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/head_assets.php'; ?>
</head>
<body class="bg-dark text-light">
    <div class="container mt-5">
        <div class="card bg-secondary text-white p-4" style="max-width: 400px; margin: auto;">

            <?php if (isset($success)): ?>
                <div class="alert alert-success"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div>
            <?php else: ?>
                <div class="alert alert-danger"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>

            <a href="/dashboard.php" class="btn btn-primary mt-2">Zum Dashboard</a>
        </div>
    </div>
</body>
</html>
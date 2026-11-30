<?php
declare(strict_types=1);
    // 1. Session starten & Authentifizierung prüfen
    require_once __DIR__ . "/../core/session_init.php";
    require_once __DIR__ . "/../core/auth_check.php"; // Remember-Me, Session-Freshness, Admin-Status, ToS-Wall

    //Datenbankverbindungsdatei holen
    require_once __DIR__ . '/../core/db.php';
    require_once __DIR__ . '/../core/session_guard.php';

    if (!isset($_SESSION['user_id'])) {
        header("Location: /");
        exit;
    }

    // Sessions, die älter als die letzte Passwortänderung sind, hier abweisen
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
    if (empty($currentPw)) {
        $error = "Bitte aktuelles Passwort eingeben.";
    }
    if (!isset($error)) {
        $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!$row || !password_verify($currentPw, $row['password_hash'])) {
            $logSql = "INSERT INTO audit_logs (user_id, action, ip_address) VALUES (?, 'EMAIL_CHANGE_REAUTH_FAILED', ?)";
            $pdo->prepare($logSql)->execute([$userId, client_ip()]);
            $error = "Das aktuelle Passwort ist falsch.";
        }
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

    // 6. Prüfen ob die neue E-Mail bereits vergeben ist
    //    (AND id != ? → User kann seine eigene aktuelle Mail nicht als "vergeben" geblockt bekommen)
    if (!isset($error)) {
        $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ? LIMIT 1");
        $stmt->execute([$newEmail, $userId]);

        if ($stmt->fetch()) {
            $error = "Diese E-Mail-Adresse ist bereits vergeben.";
        }
    }

    // 7. Update durchführen
    if (!isset($error)) {
        try {
            // Adresse und offene Reset-Links gemeinsam ändern: Ein Link im
            // alten Postfach darf danach nicht mehr einlösbar sein.
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("UPDATE users SET email = ? WHERE id = ?");
            $stmt->execute([$newEmail, $userId]);
            $pdo->prepare("DELETE FROM password_reset_tokens WHERE user_id = ?")
                ->execute([$userId]);
            $pdo->commit();

            // Audit-Log schreiben
            $logSql = "INSERT INTO audit_logs (user_id, action, ip_address) VALUES (?, 'EMAIL_CHANGED', ?)";
            $pdo->prepare($logSql)->execute([$userId, client_ip()]);

            $success = "E-Mail-Adresse erfolgreich geändert.";

        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = "Fehler beim Speichern. Bitte versuche es erneut.";
        }
    }
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login System</title>
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/head_assets.php'; ?>
</head>
<body class="bg-dark text-light">
    <div class="container mt-5">
        <div class="card bg-secondary text-white p-4" style="max-width: 400px; margin: auto;">

            <?php if (isset($success)): ?>
                <div class="alert alert-success"><?= htmlspecialchars($success) ?></div>
            <?php else: ?>
                <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <a href="/dashboard.php" class="btn btn-primary mt-2">Zum Dashboard</a>
        </div>
    </div>
</body>
</html>
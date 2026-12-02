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
    require_once __DIR__ . '/../core/username_rules.php';

    // Abklingzeit zwischen zwei Namensänderungen (Admins ausgenommen).
    // Bremst Identitätswechsel im Minutentakt (Spam, Verwirrung, Imitation).
    const USERNAME_CHANGE_COOLDOWN_DAYS = 30;

    if (!isset($_SESSION['user_id'])) {
        header("Location: /");
        exit;
    }

    // Ungültige Sessions hier abweisen
    enforce_session_freshness($pdo);

    // 2. Nur POST akzeptieren
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header("Location: /change_username.php");
        exit;
    }

    // 3. Eingabe holen & bereinigen
    $userId      = $_SESSION['user_id'];
    $newUsername = trim(post_str('new_username'));
    $currentPw   = post_str('current_password');

    // 4. Server-seitige Validierung
    if (!csrf_valid(post_str('csrf_token'))) {
        die("CSRF-Fehler");
    }

    // 4a. Re-Authentifizierung: aktuelles Passwort prüfen (Defense-in-Depth gegen
    //     Session-Hijacking; verhindert, dass ein Angreifer die Account-Identität
    //     übernimmt, ohne das Passwort zu kennen).
    if ($currentPw === '') {
        $error = "Bitte aktuelles Passwort eingeben.";
    }
    if (!isset($error)) {
        $stmt = $pdo->prepare("SELECT password_hash, username, email FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        $error = $row
            ? reauth_check($pdo, (int)$userId, $currentPw, (string)$row['password_hash'], 'USERNAME_CHANGE_REAUTH_FAILED')
            : "Benutzer nicht gefunden.";
    }

    //    (minlength="5" im HTML ist kein Schutz – client-side validation ist bypassbar)
    if (!isset($error) && (strlen($newUsername) < 5 || strlen($newUsername) > 50)) {
        $error = "Der Benutzername muss zwischen 5 und 50 Zeichen lang sein.";
    }

    // Nur erlaubte Zeichen: Buchstaben, Ziffern, Unterstriche, Bindestriche
    if (!isset($error) && !preg_match('/^[a-zA-Z0-9_\-]+$/', $newUsername)) {
        $error = "Der Benutzername darf nur Buchstaben, Zahlen, _ und - enthalten.";
    }

    if (!isset($error) && $newUsername === (string)$row['username']) {
        $error = "Das ist bereits dein Benutzername.";
    }

    // Geschützte Namen (admin, support, fpv-spots …) – siehe username_rules.php
    if (!isset($error) && username_is_reserved($newUsername)) {
        $error = "Dieser Benutzername ist reserviert. Bitte wähle einen anderen.";
    }

    // 6. Prüfen ob der neue Benutzername bereits vergeben ist
    //    (Vorabprüfung für eine klare Meldung; maßgeblich ist der UNIQUE-Index)
    if (!isset($error)) {
        $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ? AND id != ? LIMIT 1");
        $stmt->execute([$newUsername, $userId]);

        if ($stmt->fetch()) {
            $error = "Dieser Benutzername ist bereits vergeben.";
        }
    }

    // 7. Update durchführen – Abklingzeit unter Zeilensperre prüfen, damit
    //    zwei parallele Requests nicht beide durchrutschen
    if (!isset($error)) {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("SELECT session_version FROM users WHERE id = ? FOR UPDATE");
            $stmt->execute([$userId]);
            if ((int)$stmt->fetchColumn() !== (int)$_SESSION['session_version']) {
                throw new RuntimeException('Session inzwischen ungültig');
            }

            if (empty($_SESSION['is_admin'])) {
                $stmt = $pdo->prepare(
                    "SELECT COUNT(*) FROM audit_logs
                     WHERE action = 'USERNAME_CHANGED' AND user_id = ?
                       AND created_at > DATE_SUB(NOW(), INTERVAL " . USERNAME_CHANGE_COOLDOWN_DAYS . " DAY)"
                );
                $stmt->execute([$userId]);
                if ((int)$stmt->fetchColumn() > 0) {
                    $error = "Du kannst deinen Benutzernamen nur einmal in "
                           . USERNAME_CHANGE_COOLDOWN_DAYS . " Tagen ändern.";
                }
            }

            if (!isset($error)) {
                try {
                    $pdo->prepare("UPDATE users SET username = ? WHERE id = ?")
                        ->execute([$newUsername, $userId]);
                } catch (PDOException $e) {
                    // 23000 = UNIQUE verletzt: Name wurde parallel vergeben
                    if ($e->getCode() !== '23000') {
                        throw $e;
                    }
                    $error = "Dieser Benutzername ist bereits vergeben.";
                }
            }

            if (!isset($error)) {
                $pdo->prepare("INSERT INTO audit_logs (user_id, action, ip_address) VALUES (?, 'USERNAME_CHANGED', ?)")
                    ->execute([$userId, client_ip()]);
                $pdo->commit();

                // Session-Wert aktualisieren
                $_SESSION['username'] = $newUsername;

                // Inhaber informieren: der Name ist auch Login-Name
                send_username_changed_mail((string)$row['email'], (string)$row['username'], $newUsername);

                $success = "Benutzername erfolgreich geändert.";
            } else {
                $pdo->rollBack();
            }

        } catch (PDOException | RuntimeException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('change_username_submit.php error: ' . $e->getMessage());
            $error = "Fehler beim Speichern. Bitte versuche es erneut.";
        }
    }
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Benutzername ändern – FPV Spots Germany</title>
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
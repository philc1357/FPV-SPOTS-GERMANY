<?php
declare(strict_types=1);
    require_once __DIR__ . "/../core/session_init.php";

    //Datenbankverbindungsdatei holen
    require_once __DIR__ . '/../core/db.php';
    require_once __DIR__ . '/../core/redirect.php';
    require_once __DIR__ . '/../core/login_devices.php';
    require_once __DIR__ . '/../core/rate_limit.php';
    require_once __DIR__ . '/../core/session_guard.php';
    require_once __DIR__ . '/../core/analytics.php';   // PRG-Marker fuer die Reichweitenmessung

    // =========================================================
    // Redirect-Ziel + Fehler-Rückweg
    // Erfolg und Fehler führen auf die Seite zurück, von der aus
    // eingeloggt wurde; Fehler öffnen dort das Login-Banner.
    // =========================================================
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Location: /');
        exit;
    }
    $redirect = strip_login_params(safe_redirect_target(post_str('redirect')));

    function login_fail(string $msg, string $redirect): void {
        $_SESSION['login_flash'] = ['type' => 'danger', 'msg' => $msg];
        $hash = '';
        if (($pos = strpos($redirect, '#')) !== false) {
            $hash = substr($redirect, $pos);
            $redirect = substr($redirect, 0, $pos);
        }
        $sep = str_contains($redirect, '?') ? '&' : '?';
        header('Location: ' . $redirect . $sep . 'showLogin=1' . $hash);
        exit;
    }

    // =========================================================
    // Eingaben holen + Grundprüfung
    // Das Login-Feld akzeptiert Benutzername ODER E-Mail-Adresse.
    // Benutzernamen dürfen kein "@" enthalten (siehe register_submit),
    // daher ist die Unterscheidung eindeutig.
    // =========================================================
    $loginInput    = trim(post_str('username'));
    $passwordInput = post_str('password');

    if (!csrf_valid(post_str('csrf_token'))) {
        login_fail('Sicherheits-Token ungültig. Bitte Seite neu laden.', $redirect);
    }

    if ($loginInput === '' || $passwordInput === '' || strlen($loginInput) > 255) {
        login_fail('Bitte Benutzername bzw. E-Mail und Passwort eingeben.', $redirect);
    }

    $ip = client_ip();

    // Fester Dummy-Hash: wird geprüft, wenn das Konto nicht existiert,
    // damit die Antwortzeit nicht verrät, ob ein Konto existiert.
    // Echter bcrypt-Hash (Kosten 10 = PASSWORD_DEFAULT bis PHP 8.3) eines
    // Zufallswerts – ein ungültiger Hash würde sofort abbrechen.
    const LOGIN_DUMMY_HASH = '$2y$10$Qnd0BcC3Wo0fKQnjw3WNsuNWXupbThgWlxL63iLxPkq0GytaPl8zy';

    try {
        // =====================================================
        // User suchen (per E-Mail, falls "@" enthalten)
        // =====================================================
        $column = str_contains($loginInput, '@') ? 'email' : 'username';
        $sql = "SELECT id, username, password_hash, admin, terms_accepted_at, session_version
                FROM users WHERE $column = ? LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$loginInput]);
        $user = $stmt->fetch();

        // =====================================================
        // Brute-Force-Schutz: zählen und Versuch verbuchen
        //
        // IP (IPv6: /64): 5 Fehlversuche in 5 Minuten.
        // Konto: 10 Fehlversuche in 15 Minuten sperren IP-übergreifend
        // (Schutz gegen Password-Spraying via Botnetz). Browser mit
        // gültigem Geräte-Cookie für dieses Konto sind ausgenommen –
        // sonst könnte jeder ein fremdes Konto dauerhaft aussperren.
        // Die Sperre meldet sich bewusst NICHT eigens: Eine eigene
        // Meldung gäbe es nur bei existierenden Konten und würde so
        // verraten, ob eine E-Mail/ein Benutzername registriert ist.
        // Gesperrte Versuche laufen deshalb durch den normalen
        // Fehlerzweig (gleiche Meldung, gleiche Laufzeit).
        //
        // Der Versuch wird VOR dem bcrypt als Fehlversuch eingetragen
        // und bei Erfolg wieder gelöscht: parallele Requests sehen so
        // nicht alle denselben alten Zählerstand. Die Sperren werden
        // auch für unbekannte Konten genommen (gleiche Laufzeit) und
        // nicht während der Passwortprüfung gehalten.
        // =====================================================
        [$ipSql, $ipParam] = rate_limit_ip_condition($ip);
        $ipLock   = 'login-ip|' . $ipParam;
        $acctLock = 'login-acct|' . ($user ? $user['id'] : 'x' . strtolower($loginInput));

        if (!rate_limit_lock($pdo, $ipLock)) {
            login_fail('Zu viele Fehlversuche. Bitte warte 5 Minuten.', $redirect);
        }

        $attemptId = null;
        $accountLocked = false;
        $acctLockHeld  = false;
        try {
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) FROM audit_logs
                 WHERE action = 'LOGIN_FAILED'
                   AND $ipSql
                   AND created_at > DATE_SUB(NOW(), INTERVAL 5 MINUTE)"
            );
            $stmt->execute([$ipParam]);

            if ((int)$stmt->fetchColumn() < 5) {
                $acctLockHeld = rate_limit_lock($pdo, $acctLock);
            }
            if ($acctLockHeld) {
                if ($user && !consume_device_attempt($pdo, (int)$user['id'])) {
                    $acctStmt = $pdo->prepare(
                        "SELECT COUNT(*) FROM audit_logs
                         WHERE action = 'LOGIN_FAILED'
                           AND user_id = ?
                           AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
                    );
                    $acctStmt->execute([$user['id']]);
                    $accountLocked = (int)$acctStmt->fetchColumn() >= 10;
                }
                $pdo->prepare("INSERT INTO audit_logs (user_id, action, ip_address) VALUES (?, 'LOGIN_FAILED', ?)")
                    ->execute([$user ? $user['id'] : null, $ip]);
                $attemptId = (int)$pdo->lastInsertId();
            }
        } finally {
            if ($acctLockHeld) {
                rate_limit_unlock($pdo, $acctLock);
            }
            rate_limit_unlock($pdo, $ipLock);
        }

        if ($attemptId === null) {
            login_fail('Zu viele Fehlversuche. Bitte warte 5 Minuten.', $redirect);
        }

        // =====================================================
        // Passwort-Check (bei unbekanntem oder gesperrtem Konto
        // gegen Dummy-Hash, damit die Antwortzeit gleich bleibt)
        // =====================================================
        $passwordOk = password_verify(
            $passwordInput,
            ($user && !$accountLocked) ? $user['password_hash'] : LOGIN_DUMMY_HASH
        );

        if ($user && !$accountLocked && $passwordOk) {
            $userId = (int)$user['id'];

            // LOGIN ERFOLGREICH – der vorab verbuchte Fehlversuch entfällt
            $pdo->prepare("DELETE FROM audit_logs WHERE id = ?")->execute([$attemptId]);
            reset_device_attempts($pdo, $userId);
            $sessionVersion = (int)$user['session_version'];

            // Vorherige Anmeldung dieses Browsers vollständig beenden,
            // auch die eines anderen Kontos (Token-Familie + Cookie)
            if (isset($_SESSION['remember_family'])) {
                revoke_remember_family($pdo, (string)$_SESSION['remember_family']);
            }
            forget_remember_cookie($pdo);
            if (isset($_SESSION['user_id'])) {
                $_SESSION = [];
            }

            session_regenerate_id(true); // Schutz gegen Session-Fixation
            $_SESSION['user_id']  = $userId;
            $_SESSION['username'] = $user['username'];
            $_SESSION['is_admin'] = (int)$user['admin'] === 1;
            $_SESSION['terms_ok'] = !empty($user['terms_accepted_at']);
            // Version aus demselben SELECT wie der geprüfte Hash: Wurde das
            // Passwort inzwischen geändert, ist die Session sofort ungültig
            $_SESSION['session_version'] = $sessionVersion;
            // Neuer CSRF-Token für die eingeloggte Session
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

            // Hash auf aktuelle Algorithmus-/Kosten-Einstellung anheben.
            // Nur wenn noch der geprüfte Hash gespeichert ist – sonst würde ein
            // gleichzeitiger Reset mit dem alten Passwort überschrieben.
            if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ? AND password_hash = ?")
                    ->execute([
                        password_hash($passwordInput, PASSWORD_DEFAULT),
                        $userId,
                        $user['password_hash'],
                    ]);
            }

            // Remember-Me-Familie gründen, wenn die Checkbox aktiv ist
            if (post_str('remember_me') === '1') {
                $family = issue_remember_token($pdo, $userId, $sessionVersion);
                if ($family !== null) {
                    $_SESSION['remember_family'] = $family;
                }
            }

            // Dieses Gerät als bekannt markieren (Ausnahme von der Kontosperre)
            if (!has_valid_device_cookie($pdo, $userId)) {
                issue_device_cookie($pdo, $userId, $sessionVersion);
            }

            // Audit Log schreiben
            $logSql = "INSERT INTO audit_logs (user_id, action, ip_address) VALUES (?, 'LOGIN_SUCCESS', ?)";
            $pdo->prepare($logSql)->execute([$userId, $ip]);

            $pdo->prepare("UPDATE users SET last_seen = NOW() WHERE id = ?")->execute([$userId]);

            header('Location: ' . umami_prg_marker($redirect, 'login'));
            exit;

        } else {
            // LOGIN FEHLGESCHLAGEN – der Fehlversuch steht bereits im Audit-Log
            login_fail('Benutzername/E-Mail oder Passwort falsch.', $redirect);
        }

    } catch (PDOException $e) {
        error_log($e->getMessage()); // intern loggen, sonst wird evtl Datenbankstruktur direkt im Browser ausgegeben.
        login_fail('Ein interner Fehler ist aufgetreten. Bitte später erneut versuchen.', $redirect);
    }

<?php
declare(strict_types=1);
// =============================================================
// Session-Guard
//
// Zentrale Helfer rund um das Beenden und Pruefen von Sessions.
//
// Hintergrund: PHP-Sessions liegen als Dateien auf dem Server und
// koennen nicht gezielt fuer einen bestimmten Benutzer geloescht
// werden. Deshalb traegt jede Session die Versionsnummer des Kontos
// (users.session_version) vom Zeitpunkt der Passwortpruefung. Wird
// die Nummer erhoeht, sind alle aelteren Sessions beim naechsten
// Request ungueltig. Ein Zaehler statt eines Zeitvergleichs, weil
// Zeitstempel nur sekundengenau sind und ein Login, der parallel zur
// Passwortaenderung laeuft, sonst danach noch gueltig waere.
//
// Voraussetzung: session_start() wurde bereits aufgerufen
// (private/php/core/session_init.php).
// =============================================================

require_once __DIR__ . '/remember_me.php'; // clear_remember_cookie() u. a.

// -------------------------------------------------------------
// Erwartet der Aufrufer JSON statt eines Redirects?
// API-Endpunkte unter /api/ und AJAX-Uploads (Feld ajax=1)
// bekommen Fehler als JSON, damit das Frontend sie anzeigen kann.
// -------------------------------------------------------------
if (!function_exists('wants_json_response')) {
    function wants_json_response(): bool
    {
        return str_contains($_SERVER['REQUEST_URI'] ?? '', '/api/')
            || ($_POST['ajax'] ?? '') === '1';
    }
}

// -------------------------------------------------------------
// Aktuelle Session sauber beenden
// 1. Session-Daten leeren
// 2. Session-Cookie im Browser loeschen (macht session_destroy nicht)
// 3. Session serverseitig zerstoeren
// -------------------------------------------------------------
if (!function_exists('destroy_current_session')) {
    function destroy_current_session(): void
    {
        $_SESSION = [];

        if (ini_get('session.use_cookies') && !headers_sent()) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires'  => 1,
                'path'     => $params['path'] ?: '/',
                'domain'   => $params['domain'] ?? '',
                'secure'   => (bool)($params['secure'] ?? true),
                'httponly' => (bool)($params['httponly'] ?? true),
                'samesite' => $params['samesite'] ?: 'Lax',
            ]);
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }
}

// -------------------------------------------------------------
// Alle Anmeldungen eines Benutzers beenden
//
//  - session_version erhoehen -> alle bestehenden Sessions ungueltig
//  - Remember-Me-Tokens, Geraete-Cookies, offene Reset-Links und
//    offene E-Mail-Bestaetigungslinks weg
//
// Bewusst ohne Ausnahme fuer das aktuelle Geraet: Eine gestohlene
// Kopie seiner Cookies wuerde sonst mit ueberleben. Soll es angemeldet
// bleiben, stellt der Aufrufer danach frische Cookies aus.
// Rueckgabe: neue Versionsnummer.
// -------------------------------------------------------------
if (!function_exists('revoke_user_sessions')) {
    function revoke_user_sessions(PDO $pdo, int $userId): int
    {
        // Zeile zuerst sperren: gleiche Reihenfolge wie bei der Rotation
        $pdo->prepare("UPDATE users SET session_version = session_version + 1 WHERE id = ?")
            ->execute([$userId]);
        $stmt = $pdo->prepare("SELECT session_version FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $version = (int)$stmt->fetchColumn();

        $pdo->prepare("DELETE FROM remember_tokens WHERE user_id = ?")->execute([$userId]);
        $pdo->prepare("DELETE FROM login_devices WHERE user_id = ?")->execute([$userId]);

        $pdo->prepare("DELETE FROM password_reset_tokens WHERE user_id = ?")
            ->execute([$userId]);

        // Offene E-Mail-Änderungen verfallen. Revert-Links (an die ALTE
        // Adresse) bleiben bewusst bestehen: Sie müssen eine spätere
        // Passwortänderung durch einen Angreifer überleben.
        $pdo->prepare("DELETE FROM email_change_tokens WHERE user_id = ? AND purpose = 'confirm'")
            ->execute([$userId]);

        return $version;
    }
}

// -------------------------------------------------------------
// Nach einer Passwortaenderung (im Konto oder per Mail-Reset):
// ausnahmslos alles entwerten. Rueckgabe: neue Versionsnummer.
// -------------------------------------------------------------
if (!function_exists('invalidate_all_user_sessions')) {
    function invalidate_all_user_sessions(PDO $pdo, int $userId): int
    {
        $pdo->prepare("UPDATE users SET password_changed_at = NOW() WHERE id = ?")
            ->execute([$userId]);

        return revoke_user_sessions($pdo, $userId);
    }
}

// -------------------------------------------------------------
// Ist die Session noch gueltig?
//
//  - das Konto existiert,
//  - ihre Versionsnummer entspricht der des Kontos und
//  - ihre Remember-Me-Familie (falls vorhanden) existiert noch.
//
// Der Admin-Status wird in derselben Abfrage frisch gelesen:
// entzogene Rechte wirken so beim naechsten Request.
// -------------------------------------------------------------
if (!function_exists('session_is_fresh')) {
    function session_is_fresh(PDO $pdo): bool
    {
        $family = $_SESSION['remember_family'] ?? null;
        $stmt = $pdo->prepare(
            "SELECT session_version, admin,
                    EXISTS(SELECT 1 FROM remember_tokens
                           WHERE family_id = ? AND user_id = users.id
                             AND absolute_expires_at > NOW()) AS family_alive
             FROM users WHERE id = ? LIMIT 1"
        );
        $stmt->execute([$family ?? '', (int)$_SESSION['user_id']]);
        $row = $stmt->fetch();

        if ($row === false
            || !isset($_SESSION['session_version'])
            || (int)$_SESSION['session_version'] !== (int)$row['session_version']
            || ($family !== null && (int)$row['family_alive'] !== 1)) {
            return false;
        }

        $_SESSION['is_admin'] = (int)$row['admin'] === 1;
        return true;
    }
}

// -------------------------------------------------------------
// Session leeren, aber weiterbenutzen (anonym, neue ID, neues
// CSRF-Token) – fuer Seiten, die danach noch etwas anzeigen.
// -------------------------------------------------------------
if (!function_exists('reset_session_to_guest')) {
    function reset_session_to_guest(): void
    {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}

// -------------------------------------------------------------
// Fuer Seiten ohne auth_check.php (Reset-Link, Kontakt, GitHub …):
// eine ungueltige Session still auf "Gast" setzen statt umzuleiten –
// sonst ginge z. B. der Passwort-Reset-Link verloren.
// -------------------------------------------------------------
if (!function_exists('drop_stale_session')) {
    function drop_stale_session(PDO $pdo): void
    {
        if (isset($_SESSION['user_id']) && !session_is_fresh($pdo)) {
            reset_session_to_guest();
        }
    }
}

// -------------------------------------------------------------
// Wachtposten: ungueltige Sessions aussperren
//
// Die Session wird beendet und der Benutzer zum Login geschickt.
// API-Endpunkte bekommen eine JSON-Antwort mit Status 401.
// -------------------------------------------------------------
if (!function_exists('enforce_session_freshness')) {
    function enforce_session_freshness(PDO $pdo): void
    {
        if (!isset($_SESSION['user_id']) || session_is_fresh($pdo)) {
            return;
        }

        clear_remember_cookie();
        destroy_current_session();

        if (wants_json_response()) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(401);
            echo json_encode(['error' => 'session_expired', 'redirect' => '/?showLogin=1']);
            exit;
        }

        require_once __DIR__ . '/redirect.php';
        $isGet = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET';
        header('Location: ' . login_required_url($isGet ? ($_SERVER['REQUEST_URI'] ?? null) : null));
        exit;
    }
}

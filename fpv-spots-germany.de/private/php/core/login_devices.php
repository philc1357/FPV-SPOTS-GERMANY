<?php
declare(strict_types=1);
// =============================================================
// Geräte-Cookie (bekannte Geräte)
//
// Schutz gegen Missbrauch der Kontosperre: Benutzernamen sind
// öffentlich sichtbar, ohne Ausnahme könnte jeder mit wenigen
// Fehlversuchen ein fremdes Konto dauerhaft sperren. Browser, die
// sich schon einmal erfolgreich eingeloggt haben, erhalten deshalb
// ein Geräte-Cookie und sind von der Kontosperre ausgenommen
// (OWASP "Device Cookies"). Das IP-Limit gilt weiterhin für alle.
//
// Das Cookie authentifiziert NICHT – es ersetzt kein Passwort.
// Format wie bei Remember-Me: "selector:validator", in der DB liegt
// nur der SHA-256-Hash des Validators (Tabelle login_devices).
//
// Ein gestohlenes Cookie hebt die Kontosperre nicht unbegrenzt auf:
// Nach DEVICE_MAX_FAILS Fehlversuchen gilt es als unbekanntes Gerät,
// bis ein Login gelingt (dann wird ein neues ausgestellt).
// =============================================================

const DEVICE_COOKIE_NAME = '__Host-fpv_device';
const DEVICE_COOKIE_DAYS = 180;
const DEVICE_MAX_FAILS   = 10; // Fehlversuche pro Geräte-Cookie

// -------------------------------------------------------------
// Cookie-Wert in Selector + Validator zerlegen (Format prüfen)
// -------------------------------------------------------------
if (!function_exists('parse_device_cookie')) {
    function parse_device_cookie(): ?array
    {
        $raw = $_COOKIE[DEVICE_COOKIE_NAME] ?? null;
        if (!is_string($raw) || !preg_match('/^([a-f0-9]{32}):([a-f0-9]{64})$/D', $raw, $m)) {
            return null;
        }
        return [$m[1], $m[2]];
    }
}

// -------------------------------------------------------------
// Geräte-Cookie im Browser löschen (Attribute wie beim Setzen)
// -------------------------------------------------------------
if (!function_exists('clear_device_cookie')) {
    function clear_device_cookie(): void
    {
        setcookie(DEVICE_COOKIE_NAME, '', [
            'expires'  => 1,
            'path'     => '/',
            'httponly' => true,
            'secure'   => true,
            'samesite' => 'Lax',
        ]);
        unset($_COOKIE[DEVICE_COOKIE_NAME]);
    }
}

// -------------------------------------------------------------
// Gehört das vorhandene Geräte-Cookie gültig zu diesem Konto?
// -------------------------------------------------------------
if (!function_exists('has_valid_device_cookie')) {
    function has_valid_device_cookie(PDO $pdo, int $userId): bool
    {
        $parts = parse_device_cookie();
        if ($parts === null) {
            return false;
        }
        [$selector, $validator] = $parts;

        $stmt = $pdo->prepare(
            "SELECT validator_hash FROM login_devices
             WHERE selector = ? AND user_id = ? AND expires_at > NOW()
             LIMIT 1"
        );
        $stmt->execute([$selector, $userId]);
        $hash = $stmt->fetchColumn();

        return is_string($hash) && hash_equals($hash, hash('sha256', $validator));
    }
}

// -------------------------------------------------------------
// Login-Versuch auf dem Geräte-Cookie verbuchen
//
// Zählt VOR der Passwortprüfung hoch (bedingtes UPDATE, dadurch auch
// bei parallelen Requests exakt). true = bekanntes Gerät mit noch
// freien Versuchen, die Kontosperre gilt dann nicht.
// -------------------------------------------------------------
if (!function_exists('consume_device_attempt')) {
    function consume_device_attempt(PDO $pdo, int $userId): bool
    {
        if (!has_valid_device_cookie($pdo, $userId)) {
            return false;
        }
        $stmt = $pdo->prepare(
            "UPDATE login_devices SET failed_count = failed_count + 1
             WHERE selector = ? AND user_id = ? AND failed_count < ?"
        );
        $stmt->execute([parse_device_cookie()[0], $userId, DEVICE_MAX_FAILS]);
        return $stmt->rowCount() === 1;
    }
}

// -------------------------------------------------------------
// Nach erfolgreichem Login: Fehlversuche des Geräts zurücksetzen
// -------------------------------------------------------------
if (!function_exists('reset_device_attempts')) {
    function reset_device_attempts(PDO $pdo, int $userId): void
    {
        $parts = parse_device_cookie();
        if ($parts !== null) {
            $pdo->prepare("UPDATE login_devices SET failed_count = 0 WHERE selector = ? AND user_id = ?")
                ->execute([$parts[0], $userId]);
        }
    }
}

// -------------------------------------------------------------
// Neues Geräte-Cookie für ein Konto ausstellen.
// Ein evtl. vorhandenes (fremdes/abgelaufenes) Cookie dieses
// Browsers wird dabei ersetzt und sein DB-Eintrag entfernt.
// -------------------------------------------------------------
if (!function_exists('issue_device_cookie')) {
    function issue_device_cookie(PDO $pdo, int $userId, int $sessionVersion): void
    {
        $old = parse_device_cookie();
        if ($old !== null) {
            $pdo->prepare("DELETE FROM login_devices WHERE selector = ?")->execute([$old[0]]);
        }

        $selector  = bin2hex(random_bytes(16));
        $validator = bin2hex(random_bytes(32));
        $expiresTs = time() + DEVICE_COOKIE_DAYS * 86400;

        // Ablaufzeit in SQL berechnen: DB läuft in UTC, PHP in
        // Europe/Berlin – ein PHP-date() wäre gegen NOW() verschoben.
        // Bedingt auf session_version: läuft parallel eine Passwort-
        // änderung, darf danach kein altes Gerät als bekannt gelten.
        $stmt = $pdo->prepare(
            "INSERT INTO login_devices (selector, validator_hash, user_id, expires_at)
             SELECT ?, ?, u.id, DATE_ADD(NOW(), INTERVAL ? DAY)
             FROM users u WHERE u.id = ? AND u.session_version = ?"
        );
        $stmt->execute([
            $selector,
            hash('sha256', $validator),
            DEVICE_COOKIE_DAYS,
            $userId,
            $sessionVersion,
        ]);
        if ($stmt->rowCount() !== 1) {
            return;
        }

        setcookie(DEVICE_COOKIE_NAME, "$selector:$validator", [
            'expires'  => $expiresTs,
            'path'     => '/',
            'httponly' => true,
            'secure'   => true,
            'samesite' => 'Lax',
        ]);
    }
}

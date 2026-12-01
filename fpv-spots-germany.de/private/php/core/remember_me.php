<?php
declare(strict_types=1);
// =============================================================
// Remember-Me ("Angemeldet bleiben")
//
// Cookie: "selector:validator", in der DB liegt nur der SHA-256-
// Hash des Validators. Jede Anmeldung mit Häkchen gründet eine
// Token-FAMILIE (family_id). Bei jeder Nutzung wird der Token
// rotiert, der Nachfolger bleibt in derselben Familie.
//
// Diebstahl-Erkennung: Ein rotierter Token bleibt bis zum Ende der
// Familie in der DB stehen. Taucht er nach dem Kulanzfenster wieder
// auf, gibt es zwei Besitzer – die ganze Familie wird widerrufen.
// Sessions aus Remember-Me hängen an ihrer Familie und enden damit
// ebenfalls (enforce_session_freshness).
//
// Obergrenze: gleitend 30 Tage, insgesamt höchstens 90 Tage
// (absolute_expires_at wird bei der Rotation unverändert vererbt).
// Ablaufzeiten werden in SQL berechnet (DB = UTC, PHP = Berlin).
// =============================================================

const REMEMBER_COOKIE_NAME   = '__Host-fpv_remember';
const REMEMBER_DAYS          = 30;
const REMEMBER_MAX_DAYS      = 90;
const REMEMBER_GRACE_SECONDS = 60;

// -------------------------------------------------------------
// Cookie lesen: nur das exakte Format wird akzeptiert
// -------------------------------------------------------------
if (!function_exists('parse_remember_cookie')) {
    /** @return array{0: string, 1: string}|null */
    function parse_remember_cookie(): ?array
    {
        $raw = $_COOKIE[REMEMBER_COOKIE_NAME] ?? null;
        if (!is_string($raw) || !preg_match('/^([a-f0-9]{32}):([a-f0-9]{64})$/D', $raw, $m)) {
            return null;
        }
        return [$m[1], $m[2]];
    }
}

if (!function_exists('has_remember_cookie')) {
    function has_remember_cookie(): bool
    {
        return !empty($_COOKIE[REMEMBER_COOKIE_NAME]);
    }
}

// -------------------------------------------------------------
// Cookie setzen und löschen
// Attribute müssen identisch sein, sonst ignoriert der Browser das
// Löschen. __Host- verlangt Secure, Path=/ und keine Domain.
// -------------------------------------------------------------
if (!function_exists('set_remember_cookie')) {
    function set_remember_cookie(string $value, int $expires): void
    {
        setcookie(REMEMBER_COOKIE_NAME, $value, [
            'expires'  => $expires,
            'path'     => '/',
            'httponly' => true,
            'secure'   => true,
            'samesite' => 'Lax',
        ]);
    }
}

if (!function_exists('clear_remember_cookie')) {
    function clear_remember_cookie(): void
    {
        set_remember_cookie('', 1);
        unset($_COOKIE[REMEMBER_COOKIE_NAME]);
    }
}

// -------------------------------------------------------------
// Token nachschlagen und Validator zeitkonstant vergleichen
// Rückgabe enthält 'valid' (Validator stimmt); null = unbekannt
// oder abgelaufen.
// -------------------------------------------------------------
if (!function_exists('find_remember_token')) {
    function find_remember_token(PDO $pdo): ?array
    {
        $parts = parse_remember_cookie();
        if ($parts === null) {
            return null;
        }

        $stmt = $pdo->prepare(
            "SELECT rt.id, rt.validator_hash, rt.user_id, rt.family_id,
                    (rt.session_version = u.session_version) AS version_ok,
                    (rt.rotated_at IS NOT NULL
                     AND rt.rotated_at <= DATE_SUB(NOW(), INTERVAL ? SECOND)) AS reused,
                    u.username, u.admin, u.terms_accepted_at, u.session_version
             FROM remember_tokens rt
             JOIN users u ON u.id = rt.user_id
             WHERE rt.selector = ?
               AND rt.expires_at > NOW()
               AND rt.absolute_expires_at > NOW()
               AND rt.family_id IS NOT NULL
             LIMIT 1"
        );
        $stmt->execute([REMEMBER_GRACE_SECONDS, $parts[0]]);
        $token = $stmt->fetch();
        if ($token === false) {
            return null;
        }

        $token['valid'] = hash_equals($token['validator_hash'], hash('sha256', $parts[1]));
        return $token;
    }
}

// -------------------------------------------------------------
// Familie widerrufen: alle Tokens weg, zugehörige Sessions enden
// beim nächsten Request
// -------------------------------------------------------------
if (!function_exists('revoke_remember_family')) {
    function revoke_remember_family(PDO $pdo, string $familyId): void
    {
        $pdo->prepare("DELETE FROM remember_tokens WHERE family_id = ?")->execute([$familyId]);
    }
}

// -------------------------------------------------------------
// Neue Familie gründen (Login mit Häkchen)
//
// INSERT … SELECT mit session_version: Wurde das Passwort zwischen
// Passwortprüfung und hier geändert, passt die Version nicht mehr
// und es entsteht kein Token. Rückgabe: family_id oder null.
// -------------------------------------------------------------
if (!function_exists('issue_remember_token')) {
    function issue_remember_token(PDO $pdo, int $userId, int $sessionVersion): ?string
    {
        $selector  = bin2hex(random_bytes(16));
        $validator = bin2hex(random_bytes(32));
        $familyId  = bin2hex(random_bytes(16));

        $stmt = $pdo->prepare(
            "INSERT INTO remember_tokens
                (selector, validator_hash, user_id, expires_at, family_id, absolute_expires_at, session_version)
             SELECT ?, ?, u.id, DATE_ADD(NOW(), INTERVAL ? DAY), ?, DATE_ADD(NOW(), INTERVAL ? DAY), u.session_version
             FROM users u
             WHERE u.id = ? AND u.session_version = ?"
        );
        $stmt->execute([
            $selector, hash('sha256', $validator), REMEMBER_DAYS, $familyId,
            REMEMBER_MAX_DAYS, $userId, $sessionVersion,
        ]);
        if ($stmt->rowCount() !== 1) {
            return null;
        }

        set_remember_cookie("$selector:$validator", time() + REMEMBER_DAYS * 86400);
        return $familyId;
    }
}

// -------------------------------------------------------------
// Token rotieren
//
// Nur der Request, der rotated_at setzt, stellt den Nachfolger aus.
// Parallele Requests mit demselben Cookie (mehrere Tabs, PWA) finden
// den Token im Kulanzfenster und loggen sich ohne neuen Token ein.
//
// Die users-Zeile wird zuerst gesperrt – gleiche Reihenfolge wie bei
// der Passwortänderung, sonst drohen Deadlocks.
// -------------------------------------------------------------
if (!function_exists('rotate_remember_token')) {
    function rotate_remember_token(PDO $pdo, array $token): void
    {
        $selector  = bin2hex(random_bytes(16));
        $validator = bin2hex(random_bytes(32));
        $expires   = null;

        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare("SELECT session_version FROM users WHERE id = ? FOR UPDATE");
            $lock->execute([$token['user_id']]);

            if ((int)$lock->fetchColumn() === (int)$token['session_version']) {
                $claim = $pdo->prepare(
                    "UPDATE remember_tokens
                     SET rotated_at = NOW(), expires_at = absolute_expires_at
                     WHERE id = ? AND rotated_at IS NULL"
                );
                $claim->execute([$token['id']]);

                if ($claim->rowCount() === 1) {
                    $pdo->prepare(
                        "INSERT INTO remember_tokens
                            (selector, validator_hash, user_id, expires_at, family_id, absolute_expires_at, session_version)
                         SELECT ?, ?, user_id, LEAST(DATE_ADD(NOW(), INTERVAL ? DAY), absolute_expires_at),
                                family_id, absolute_expires_at, session_version
                         FROM remember_tokens WHERE id = ?"
                    )->execute([$selector, hash('sha256', $validator), REMEMBER_DAYS, $token['id']]);

                    $ttl = $pdo->prepare(
                        "SELECT TIMESTAMPDIFF(SECOND, NOW(), expires_at) FROM remember_tokens WHERE selector = ?"
                    );
                    $ttl->execute([$selector]);
                    $expires = time() + max(1, (int)$ttl->fetchColumn());
                }
            }
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Alter Token bleibt gültig, nächster Request versucht es erneut
            error_log('remember_me token rotation failed: ' . $e->getMessage());
            return;
        }

        // Cookie erst nach erfolgreichem Commit setzen
        if ($expires !== null) {
            set_remember_cookie("$selector:$validator", $expires);
        }
    }
}

// -------------------------------------------------------------
// Remember-Me dieses Browsers vollständig beenden (Logout, Login
// mit anderem Konto): Familie widerrufen und Cookie löschen.
// Rückgabe: Konto, dem der Token gehörte (fürs Audit-Log).
// -------------------------------------------------------------
if (!function_exists('forget_remember_cookie')) {
    function forget_remember_cookie(PDO $pdo): ?int
    {
        $userId = null;
        $token  = find_remember_token($pdo);
        if ($token !== null && $token['valid']) {
            revoke_remember_family($pdo, (string)$token['family_id']);
            $userId = (int)$token['user_id'];
        }
        if (has_remember_cookie()) {
            clear_remember_cookie();
        }
        return $userId;
    }
}

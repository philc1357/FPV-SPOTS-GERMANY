<?php
declare(strict_types=1);
// =============================================================
// E-Mail-Änderung mit Bestätigung und Rückgängig-Link
//
// Ablauf:
//  1. Anfrage (Passwort nötig)  -> confirm-Token, Link an NEUE Adresse
//  2. Bestätigung per Link      -> Adresse geändert, alle Sessions weg,
//                                  revert-Token, Link an ALTE Adresse
//  3. Rückgängig (optional)     -> alte Adresse zurück, alle Sessions
//                                  weg, direkt weiter zum Passwort-Reset
//
// Warum: Wer das Passwort kennt, könnte sonst die Adresse sofort auf
// sich umbiegen und danach das Passwort ändern – die Warnmail dazu
// ginge dann schon an ihn. Der Revert-Link im alten Postfach bleibt
// 7 Tage gültig und überlebt bewusst eine spätere Passwortänderung
// (revoke_user_sessions() löscht nur confirm-Tokens).
//
// Tokens: Selector/Validator wie beim Passwort-Reset, Validator nur
// als SHA-256 in der DB, Ablaufzeiten in SQL (DB läuft in UTC).
// =============================================================
require_once __DIR__ . '/client_ip.php';
require_once __DIR__ . '/rate_limit.php';

const EMAIL_CHANGE_CONFIRM_HOURS = 24;
const EMAIL_CHANGE_REVERT_DAYS   = 7;
const EMAIL_CHANGE_MAX_PER_HOUR  = 3;
const EMAIL_CHANGE_MAX_PER_DAY   = 5;
const EMAIL_CHANGE_BASE_URL      = 'https://fpv-spots-germany.de';

// -------------------------------------------------------------
// Rate-Limit für Änderungsanfragen (pro Konto)
//
// Bremst Mail-Flut an fremde Adressen und das Abfragen, welche
// Adressen registriert sind. Prüfen und Verbuchen unter Sperre,
// damit parallele Requests das Limit nicht umgehen.
// Rückgabe: true = Anfrage verbucht, false = Limit erreicht.
// -------------------------------------------------------------
if (!function_exists('email_change_reserve_request')) {
    function email_change_reserve_request(PDO $pdo, int $userId): bool
    {
        $lockKey = 'email-change|' . $userId;
        if (!rate_limit_lock($pdo, $lockKey)) {
            return false;
        }

        try {
            $stmt = $pdo->prepare(
                "SELECT
                    SUM(created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)),
                    COUNT(*)
                 FROM audit_logs
                 WHERE action = 'EMAIL_CHANGE_REQUESTED' AND user_id = ?
                   AND created_at > DATE_SUB(NOW(), INTERVAL 24 HOUR)"
            );
            $stmt->execute([$userId]);
            [$lastHour, $lastDay] = $stmt->fetch(PDO::FETCH_NUM);

            if ((int)$lastHour >= EMAIL_CHANGE_MAX_PER_HOUR || (int)$lastDay >= EMAIL_CHANGE_MAX_PER_DAY) {
                return false;
            }

            $pdo->prepare("INSERT INTO audit_logs (user_id, action, ip_address) VALUES (?, 'EMAIL_CHANGE_REQUESTED', ?)")
                ->execute([$userId, client_ip()]);
            return true;
        } finally {
            rate_limit_unlock($pdo, $lockKey);
        }
    }
}

// -------------------------------------------------------------
// Token anlegen. $purpose: 'confirm' oder 'revert'.
// Bei 'confirm' verfallen frühere offene Anfragen des Users –
// es gilt immer nur der zuletzt angeforderte Link.
// Rückgabe: [selector, validator] (validator nur hier im Klartext)
// -------------------------------------------------------------
if (!function_exists('email_change_create_token')) {
    /** @return array{0: string, 1: string} */
    function email_change_create_token(PDO $pdo, int $userId, string $purpose, string $oldEmail, string $newEmail): array
    {
        $interval = $purpose === 'confirm'
            ? 'INTERVAL ' . EMAIL_CHANGE_CONFIRM_HOURS . ' HOUR'
            : 'INTERVAL ' . EMAIL_CHANGE_REVERT_DAYS . ' DAY';

        $pdo->exec("DELETE FROM email_change_tokens WHERE expires_at < NOW()");

        if ($purpose === 'confirm') {
            $pdo->prepare("DELETE FROM email_change_tokens WHERE user_id = ? AND purpose = 'confirm'")
                ->execute([$userId]);
        }

        $selector  = bin2hex(random_bytes(16));
        $validator = bin2hex(random_bytes(32));

        $pdo->prepare(
            "INSERT INTO email_change_tokens
                (user_id, purpose, selector, validator_hash, old_email, new_email, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), $interval))"
        )->execute([$userId, $purpose, $selector, hash('sha256', $validator), $oldEmail, $newEmail]);

        return [$selector, $validator];
    }
}

// -------------------------------------------------------------
// Token nachschlagen und Validator zeitkonstant prüfen.
// $forUpdate = true sperrt die Zeile (nur innerhalb Transaktion):
// zwei parallele Einlösungen laufen so nacheinander, die zweite
// findet den Token nicht mehr.
// Rückgabe: Token-Zeile oder null.
// -------------------------------------------------------------
if (!function_exists('email_change_find_token')) {
    function email_change_find_token(PDO $pdo, string $selector, string $validator, string $purpose, bool $forUpdate = false): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $selector) || !preg_match('/^[a-f0-9]{64}$/D', $validator)) {
            return null;
        }

        $stmt = $pdo->prepare(
            "SELECT id, user_id, validator_hash, old_email, new_email
             FROM email_change_tokens
             WHERE selector = ? AND purpose = ? AND expires_at > NOW()
             LIMIT 1" . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$selector, $purpose]);
        $row = $stmt->fetch();

        if (!$row || !hash_equals((string)$row['validator_hash'], hash('sha256', $validator))) {
            return null;
        }
        return $row;
    }
}

// -------------------------------------------------------------
// Link für Mails: confirm_email_change.php / revert_email_change.php
// -------------------------------------------------------------
if (!function_exists('email_change_url')) {
    function email_change_url(string $purpose, string $selector, string $validator): string
    {
        $page = $purpose === 'confirm' ? 'confirm_email_change.php' : 'revert_email_change.php';
        return EMAIL_CHANGE_BASE_URL . '/' . $page
             . '?selector=' . urlencode($selector) . '&validator=' . urlencode($validator);
    }
}

// -------------------------------------------------------------
// Adresse für die Anzeige maskieren: max@example.de -> m***@example.de
// -------------------------------------------------------------
if (!function_exists('mask_email')) {
    function mask_email(string $email): string
    {
        return preg_replace('/^(.)[^@]*(@.*)$/u', '$1***$2', $email) ?? '***';
    }
}

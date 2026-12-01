<?php
declare(strict_types=1);
// =============================================================
// Passwort-Abfrage vor sensiblen Konto-Änderungen
//
// Mit einer gekaperten Session ließe sich das Passwort sonst
// beliebig oft raten. Limit: 5 Fehlversuche pro Konto in 15 Minuten,
// GEMEINSAM über Passwort-, E-Mail- und Namensänderung gezählt.
//
// Der Fehlversuch wird VOR dem (langsamen) bcrypt eingetragen und
// bei Erfolg wieder gelöscht: parallele Requests können so nicht
// alle denselben alten Zählerstand sehen.
// =============================================================
require_once __DIR__ . '/client_ip.php';
require_once __DIR__ . '/rate_limit.php';

const REAUTH_MAX_FAILS = 5;

// -------------------------------------------------------------
// Passwort prüfen. Rückgabe: null = korrekt, sonst Fehlertext.
// $action: PASSWORD_… / EMAIL_… / USERNAME_CHANGE_REAUTH_FAILED
// -------------------------------------------------------------
if (!function_exists('reauth_check')) {
    function reauth_check(PDO $pdo, int $userId, string $password, string $hash, string $action): ?string
    {
        $limitMsg = 'Zu viele Fehlversuche. Bitte warte 15 Minuten.';
        $lockKey  = 'reauth|' . $userId;

        if (!rate_limit_lock($pdo, $lockKey)) {
            return $limitMsg;
        }

        // Zählen und Versuch verbuchen – unter Sperre, ohne bcrypt
        $attemptId = null;
        try {
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) FROM audit_logs
                 WHERE action IN ('PASSWORD_CHANGE_REAUTH_FAILED',
                                  'EMAIL_CHANGE_REAUTH_FAILED',
                                  'USERNAME_CHANGE_REAUTH_FAILED')
                   AND user_id = ?
                   AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
            );
            $stmt->execute([$userId]);
            if ((int)$stmt->fetchColumn() < REAUTH_MAX_FAILS) {
                $pdo->prepare("INSERT INTO audit_logs (user_id, action, ip_address) VALUES (?, ?, ?)")
                    ->execute([$userId, $action, client_ip()]);
                $attemptId = (int)$pdo->lastInsertId();
            }
        } finally {
            rate_limit_unlock($pdo, $lockKey);
        }

        if ($attemptId === null) {
            return $limitMsg;
        }
        if (!password_verify($password, $hash)) {
            return 'Das aktuelle Passwort ist falsch.';
        }

        $pdo->prepare("DELETE FROM audit_logs WHERE id = ?")->execute([$attemptId]);
        return null;
    }
}

<?php
declare(strict_types=1);
// =============================================================
// Passwort-Reset-Token anlegen (Selector/Validator-Pattern)
//
// Gemeinsam genutzt von "Passwort vergessen" und vom Rückgängig-
// machen einer E-Mail-Änderung. Der Aufrufer hält die Transaktion
// und hat die Nutzerzeile bereits gesperrt.
//
//  - selector:  öffentlich, zum Nachschlagen
//  - validator: geheim, in der DB nur als SHA-256
//  - Gültigkeit 1 Stunde – in SQL berechnet, da die DB in UTC und
//    PHP in Europe/Berlin läuft (PHP-date() wäre um 1–2 h verschoben)
//
// Rückgabe: vollständige Reset-URL.
// =============================================================
if (!function_exists('create_password_reset_url')) {
    function create_password_reset_url(PDO $pdo, int $userId): string
    {
        // Abgelaufene Tokens aller User bereinigen
        $pdo->exec("DELETE FROM password_reset_tokens WHERE expires_at < NOW()");

        $selector  = bin2hex(random_bytes(16));
        $validator = bin2hex(random_bytes(32));

        // Pro User immer nur ein offener Link
        $pdo->prepare("DELETE FROM password_reset_tokens WHERE user_id = ?")->execute([$userId]);

        $pdo->prepare(
            "INSERT INTO password_reset_tokens (selector, validator_hash, user_id, expires_at)
             VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))"
        )->execute([$selector, hash('sha256', $validator), $userId]);

        return "https://fpv-spots-germany.de/reset_password.php?selector="
             . urlencode($selector) . "&validator=" . urlencode($validator);
    }
}

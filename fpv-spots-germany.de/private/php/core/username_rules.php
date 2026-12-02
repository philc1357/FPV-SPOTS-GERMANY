<?php
declare(strict_types=1);
// =============================================================
// Benutzernamen: geschützte Namen
//
// Verhindert, dass sich jemand als Betreiber, Admin oder Support
// ausgibt (Phishing per Direktnachricht, Forum, Kommentare).
// Verglichen wird ohne Groß-/Kleinschreibung und ohne _ und -,
// sonst wären "Ad_min" oder "fpv-spots" schlupflöcher.
// Bestehende Namen bleiben unberührt – geprüft wird nur bei
// Registrierung und Namensänderung.
// =============================================================

// Exakt gesperrte Namen (normalisiert)
const USERNAME_RESERVED_EXACT = [
    'admin', 'administrator', 'root', 'system', 'support', 'moderator',
    'mod', 'team', 'staff', 'official', 'offiziell', 'webmaster',
    'postmaster', 'hostmaster', 'info', 'kontakt', 'security', 'sicherheit',
    'fpvspotsgermany', 'fpvspots', 'fpvspotsde',
];

// Gesperrt, sobald der Name diese Teile enthält (normalisiert)
const USERNAME_RESERVED_PARTS = ['admin', 'moderator', 'fpvspots'];

if (!function_exists('username_is_reserved')) {
    function username_is_reserved(string $username): bool
    {
        $norm = str_replace(['_', '-'], '', strtolower($username));

        if (in_array($norm, USERNAME_RESERVED_EXACT, true)) {
            return true;
        }
        foreach (USERNAME_RESERVED_PARTS as $part) {
            if (str_contains($norm, $part)) {
                return true;
            }
        }
        return false;
    }
}

<?php
declare(strict_types=1);
// =============================================================
// Rate-Limit-Helfer: IP-Zählung und Sperren
//
// Gezählt wird weiterhin über audit_logs, gespeichert wird weiterhin
// die volle IP (client_ip()). Hier liegt nur, WIE gezählt wird und
// wie Prüfen + Verbuchen ohne Lücke zusammenbleiben.
// =============================================================

// -------------------------------------------------------------
// IP-Bedingung für audit_logs
//
// IPv4: exakte Adresse.
// IPv6: das ganze /64. Ein einzelner Anschluss bekommt mindestens
//       ein /64 und könnte sonst für jede Anfrage eine neue Adresse
//       nehmen – das Limit würde nie greifen.
// IPv4-mapped (::ffff:a.b.c.d): exakt. Alle gemappten Adressen
//       liegen im selben /64 und würden sich sonst ein Limit teilen.
//
// Rückgabe: [SQL-Fragment mit genau einem Platzhalter, Parameter]
// -------------------------------------------------------------
if (!function_exists('rate_limit_ip_condition')) {
    /** @return array{0: string, 1: string} */
    function rate_limit_ip_condition(string $ip): array
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? inet_pton($ip) : false;
        $mappedPrefix = str_repeat("\0", 10) . "\xff\xff";

        if ($packed === false || str_starts_with($packed, $mappedPrefix)) {
            return ['ip_address = ?', $ip];
        }

        // HEX() großgeschrieben; IPv4-Zeilen ergeben nur 8 Zeichen und treffen nie
        return [
            'HEX(LEFT(INET6_ATON(ip_address), 8)) = ?',
            strtoupper(bin2hex(substr($packed, 0, 8))),
        ];
    }
}

// -------------------------------------------------------------
// Benannte Sperren (GET_LOCK)
//
// Zwischen "Limit prüfen" und "Versuch verbuchen" darf keine
// parallele Anfrage durchrutschen. Namen gelten serverweit – auf
// Shared Hosting teilen sich viele Kunden den Server –, deshalb
// geht der DB-Name mit in den Hash ein.
//
// Keine Sperre erhalten = wie "Limit erreicht" behandeln.
// Die Sperre gehört zur DB-Verbindung und verfällt spätestens mit ihr.
// -------------------------------------------------------------
if (!function_exists('rate_limit_lock_name')) {
    function rate_limit_lock_name(string $key): string
    {
        return 'fsg_' . sha1(($_ENV['DB_NAME'] ?? '') . '|' . $key);
    }
}

if (!function_exists('rate_limit_lock')) {
    function rate_limit_lock(PDO $pdo, string $key, int $timeout = 2): bool
    {
        $stmt = $pdo->prepare('SELECT GET_LOCK(?, ?)');
        $stmt->execute([rate_limit_lock_name($key), $timeout]);
        return (int)$stmt->fetchColumn() === 1;
    }
}

if (!function_exists('rate_limit_unlock')) {
    function rate_limit_unlock(PDO $pdo, string $key): void
    {
        $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $stmt->execute([rate_limit_lock_name($key)]);
        $stmt->fetchColumn();
    }
}

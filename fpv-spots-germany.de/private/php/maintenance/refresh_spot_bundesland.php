<?php
declare(strict_types=1);
// =============================================================
// Wartung: Bundesland fuer Spots nachtragen
//
// Holt alle Spots, bei denen bundesland_checked_at NULL ist:
//   1. Spots aus der Zeit vor diesem Feature
//   2. Spots, bei denen Nominatim beim Anlegen nicht erreichbar war
//
// Bewusst KEIN Cron-Job – anders als bei den DIPUL-Zonen, die sich
// aendern koennen (neue Naturschutzgebiete, neue Kontrollzonen),
// wechselt ein Spot nie das Bundesland. Einmal ermittelt ist der
// Wert endgueltig; das Skript ist ein Nachtrag, keine Auffrischung.
//
// Gedrosselt auf eine Anfrage pro 1,1 s, weil Nominatims Nutzungs-
// richtlinie hoechstens 1 req/s erlaubt (NOMINATIM_MIN_INTERVAL_US
// in core/bundesland.php).
//
// Aufruf:
//   php fpv-spots-germany.de/private/php/maintenance/refresh_spot_bundesland.php
//   php fpv-spots-germany.de/private/php/maintenance/refresh_spot_bundesland.php --limit=5
// =============================================================

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Nur per CLI ausfuehrbar.');
}

require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/bundesland.php';

// Hoeher als beim Zonencheck (dort 20): ein Spot kostet hier genau
// einen Request, der Bestand ist damit in einem Lauf durch.
const BATCH_SIZE = 100;

// Optionales --limit=N (nur nach oben begrenzt, damit ein Tippfehler
// nicht versehentlich hunderte Fremdanfragen ausloest)
$limit = BATCH_SIZE;
foreach ($argv as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = max(1, min(200, (int) $m[1]));
    }
}

// Schleife inkl. Drosselung liegt in core/bundesland.php, damit die
// Admin-Wartungsseite (/wartung.php) dieselbe Logik nutzt.
if (count_spots_without_bundesland($pdo) === 0) {
    echo "Nichts zu tun – bei allen Spots ist das Bundesland ermittelt.\n";
    exit(0);
}

echo "Pruefe bis zu $limit Spot(s) ...\n\n";

$ok = 0;
$leer = 0;
$failed = 0;

foreach (backfill_spot_bundesland($pdo, $limit) as $r) {
    printf('  #%-5d %-40s ', $r['id'], mb_substr($r['name'], 0, 40));
    if ($r['status'] === 'ok') {
        $ok++;
        printf("OK  %s (%d ms)\n", $r['bundesland'], $r['ms']);
    } elseif ($r['status'] === 'leer') {
        $leer++;
        printf("OK  ausserhalb Deutschlands (%d ms)\n", $r['ms']);
    } else {
        $failed++;
        printf("FEHLER (%d ms) – bleibt ungeprueft\n", $r['ms']);
    }
}

echo "\nZugeordnet: $ok   Ohne Bundesland: $leer   Fehlgeschlagen: $failed\n";
exit($failed > 0 ? 1 : 0);

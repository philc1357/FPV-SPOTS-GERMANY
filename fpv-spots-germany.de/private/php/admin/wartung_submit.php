<?php
declare(strict_types=1);
// =============================================================
// FPV Spots Germany – Wartung ausführen (Admin only)
//
// POST-Ziel von /wartung.php. Zwei Aktionen (Whitelist):
//   bundesland  – bis zu 10 Spots ohne Bundesland nachtragen
//   discord     – ausgewählte Spots (max. 10) im Discord ankündigen
// Ergebnis als Session-Flash, danach Redirect (PRG).
// =============================================================
require_once __DIR__ . '/../core/session_init.php';
require_once __DIR__ . '/../core/auth_check.php'; // Remember-Me, Session-Freshness, Admin-Status, ToS-Wall

require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/bundesland.php';
require_once __DIR__ . '/../core/discord.php';

const WARTUNG_MAX_PRO_LAUF = 10;
const WARTUNG_TAGE         = 14;     // wie in wartung.php – nur diese Spots dürfen gepostet werden
const DISCORD_PAUSE_US     = 500000; // Discord-Webhooks: ca. 30 Posts/min

/** Ergebnis ablegen und zurück zur Wartungsseite. */
function wartung_redirect(string $type, string $message, array $lines = []): never
{
    $_SESSION['wartung_flash'] = ['type' => $type, 'message' => $message, 'lines' => $lines];
    header('Location: /wartung.php');
    exit;
}

// -------------------------------------------------------------
// Methode, Login, Admin, CSRF
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /');
    exit;
}

if (!isset($_SESSION['user_id']) || empty($_SESSION['is_admin'])) {
    header('Location: /');
    exit;
}

if (!csrf_valid(post_str('csrf_token'))) {
    die('CSRF-Fehler');
}

$adminId = (int)$_SESSION['user_id'];
$action  = post_str('action');

// Laufzeit großzügiger als der Standard: 10 Nominatim-Abrufe à 1,1 s
// Pause + Antwortzeit. Auf manchem Shared Hosting wirkungslos – dann
// greift das Limit von 10 pro Lauf.
@set_time_limit(60);

// =============================================================
// Aktion 1: Bundesländer nachtragen
// =============================================================
if ($action === 'bundesland') {
    try {
        $results = backfill_spot_bundesland($pdo, WARTUNG_MAX_PRO_LAUF);
        $pdo->prepare("INSERT INTO audit_logs (user_id, action, ip_address) VALUES (?, 'ADMIN_BUNDESLAND_BACKFILL', ?)")
            ->execute([$adminId, client_ip()]);
    } catch (PDOException $e) {
        error_log('wartung_submit.php bundesland: ' . $e->getMessage());
        wartung_redirect('error', 'Datenbankfehler beim Nachtragen.');
    }

    if (!$results) {
        wartung_redirect('success', 'Nichts zu tun – bei allen Spots ist das Bundesland ermittelt.');
    }

    $lines  = [];
    $failed = 0;
    foreach ($results as $r) {
        $text = match ($r['status']) {
            'ok'    => (string)$r['bundesland'],
            'leer'  => 'außerhalb Deutschlands',
            default => 'FEHLER – bleibt offen',
        };
        if ($r['status'] === 'fehler') {
            $failed++;
        }
        $lines[] = '#' . $r['id'] . ' ' . mb_substr($r['name'], 0, 60) . ': ' . $text;
    }

    wartung_redirect(
        $failed === 0 ? 'success' : 'error',
        count($results) . ' Spot(s) geprüft, ' . $failed . ' fehlgeschlagen.',
        $lines
    );
}

// =============================================================
// Aktion 2: Spots im Discord nachmelden
// =============================================================
if ($action === 'discord') {
    if (discord_webhook_url() === '') {
        wartung_redirect('error', 'DISCORD_WEBHOOK_URL fehlt oder ist ungültig.');
    }

    // spot_ids[] – nur ein Array aus Ziffern-Strings akzeptieren
    $raw = $_POST['spot_ids'] ?? [];
    if (!is_array($raw)) {
        wartung_redirect('error', 'Ungültige Auswahl.');
    }
    $ids = [];
    foreach ($raw as $v) {
        if (!is_string($v) || !ctype_digit($v) || strlen($v) > 10) {
            wartung_redirect('error', 'Ungültige Auswahl.');
        }
        $ids[(int)$v] = true;
    }
    $ids = array_keys($ids);

    if (!$ids) {
        wartung_redirect('error', 'Kein Spot ausgewählt.');
    }
    if (count($ids) > WARTUNG_MAX_PRO_LAUF) {
        wartung_redirect('error', 'Höchstens ' . WARTUNG_MAX_PRO_LAUF . ' Spots pro Absenden.');
    }

    // Nur existierende Spots aus dem angezeigten Zeitraum
    try {
        $in   = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare(
            "SELECT id, name FROM spots
              WHERE id IN ($in)
                AND created_at >= DATE_SUB(NOW(), INTERVAL " . WARTUNG_TAGE . " DAY)
              ORDER BY created_at ASC"
        );
        $stmt->execute($ids);
        $spots = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('wartung_submit.php discord: ' . $e->getMessage());
        wartung_redirect('error', 'Datenbankfehler.');
    }

    if (!$spots) {
        wartung_redirect('error', 'Keiner der ausgewählten Spots wurde gefunden.');
    }

    $lines   = [];
    $failed  = 0;
    $letzter = array_key_last($spots);
    foreach ($spots as $i => $spot) {
        $ok = discord_notify_new_spot($pdo, (int)$spot['id']);
        if (!$ok) {
            $failed++;
        }
        $lines[] = '#' . (int)$spot['id'] . ' ' . mb_substr((string)$spot['name'], 0, 60) . ': '
            . ($ok ? 'gepostet' : 'FEHLER (siehe error_log)');

        if ($i !== $letzter) {
            usleep(DISCORD_PAUSE_US);
        }
    }

    try {
        $pdo->prepare("INSERT INTO audit_logs (user_id, action, ip_address) VALUES (?, 'ADMIN_DISCORD_RESEND', ?)")
            ->execute([$adminId, client_ip()]);
    } catch (PDOException $e) {
        error_log('wartung_submit.php audit: ' . $e->getMessage());
    }

    wartung_redirect(
        $failed === 0 ? 'success' : 'error',
        count($spots) . ' Spot(s) verarbeitet, ' . $failed . ' fehlgeschlagen.',
        $lines
    );
}

// Unbekannte Aktion
wartung_redirect('error', 'Unbekannte Aktion.');

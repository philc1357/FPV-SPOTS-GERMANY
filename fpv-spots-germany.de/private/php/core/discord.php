<?php
declare(strict_types=1);
// =============================================================
// Discord-Webhook – neue Spots im Community-Discord ankündigen
//
// Ablauf: Spot wird angelegt (spot_submit.php oder POST /api/spots.php)
// -> Bundesland wird dort synchron ermittelt (refresh_spot_bundesland)
// -> discord_notify_new_spot() schickt ein Embed an den Webhook.
//
// Bewusst SYNCHRON vor dem Redirect: Die frühere Variante lief erst
// nach dem Request-Ende (register_shutdown_function +
// fastcgi_finish_request). Auf dem Shared Hosting wurde dieser Teil
// nicht ausgeführt – weder Bundesland noch Discord kamen an (Nov. 2026).
// Die knappen Timeouts unten halten die Wartezeit für den Nutzer klein.
//
// Die Admin-Wartungsseite (/wartung.php) nutzt discord_notify_new_spot()
// außerdem zum Nachmelden einzelner Spots.
//
// Sichtbarkeit (Regel seit 06.12.2026):
//   - Angekündigt werden öffentliche UND "Nur Mitglieder"-Spots, beim
//     Anlegen und beim späteren Umstellen.
//   - Foto: Öffentliche Spots verlinken das Titelbild, Discord lädt es
//     über den Bild-Torwächter (api/spot_image.php). Bei Mitglieder-Spots
//     gibt der Torwächter Discord als Gast eine 404. Deshalb lädt unser
//     Server das Thumbnail (Original als Rückfall) selbst als Anhang mit
//     hoch (multipart/form-data, Embed verweist auf attachment://).
//   - Mitglieder-Spots sehen anders aus: eigene Embed-Farbe, Titel
//     "🔒 Neuer Mitglieder-Spot" und der Hinweis direkt als erstes Feld.
//   - "Nur ich"-Spots werden nie angekündigt. Wird ein angekündigter
//     Spot auf "Nur ich" gestellt, wird die Nachricht gelöscht und die
//     Ankündigung zurückgesetzt. Wird er später wieder Mitglieder oder
//     öffentlich, wird neu gepostet.
//   - Öffentlich <-> Mitglieder lässt die bestehende Nachricht stehen.
// Nach einem erfolgreichen Post stehen spots.discord_announced_at und
// spots.discord_message_id (Antwort von ?wait=true). Anlegen ruft
// discord_announce_if_due() auf, Bearbeiten discord_sync_visibility().
//
// "Best effort" wie push.php: fehlt die Konfiguration oder ist
// Discord nicht erreichbar, wird nur geloggt – die Spot-Anlage
// selbst schlägt dadurch nie fehl.
//
// Konfiguration (.env):
//   DISCORD_WEBHOOK_URL  Webhook-URL aus den Discord-Kanaleinstellungen
//   APP_BASE_URL         eigene Origin für Links und Bild-URLs
//
// Außerdem liegt hier der öffentliche Einladungslink der Seite
// (Menü in header.php und Hinweis in discord_banner.php).
// =============================================================

require_once __DIR__ . '/spot_types.php';
require_once __DIR__ . '/image_utils.php';

// -------------------------------------------------------------
// Einladungslink – in Discord ohne Ablauf und ohne Nutzungslimit
// -------------------------------------------------------------
const DISCORD_INVITE_URL = 'https://discord.gg/7HbfYM7PXF';

// -------------------------------------------------------------
// Darstellung
// -------------------------------------------------------------
const DISCORD_BOT_NAME       = 'FPV Spots Germany';
const DISCORD_EMBED_COLOR    = 0xCA710F;   // Akzentfarbe der Seite
const DISCORD_MEMBERS_COLOR  = 0x3B82F6;   // Blau: Mitglieder-Spots
const DISCORD_UPLOAD_DIR     = __DIR__ . '/../../../public/uploads/imgs';
const DISCORD_ATTACH_NAME    = 'spot.jpg'; // Name des Anhangs (attachment://)
const DISCORD_ATTACH_MAX     = 8 * 1024 * 1024; // unter dem Discord-Limit von 10 MB
const DISCORD_LOGO_PATH      = '/public/imgs/logo.png';
const DISCORD_UPLOAD_PATH    = '/public/uploads/imgs/';
const DISCORD_DESC_MAX       = 4000;       // Discord-Limit 4096
const DISCORD_FIELD_MAX      = 1024;       // Discord-Limit je Feldwert
const DISCORD_TITLE_MAX      = 256;        // Discord-Limit Titel

// Unsichtbarer Wert für Platzhalterfelder (Zero Width Space)
const DISCORD_SPACER = "\u{200B}";


// =============================================================
// Konfiguration
// =============================================================

/**
 * Webhook-URL aus der .env. Nur echte Discord-Webhook-URLs werden
 * akzeptiert – eine fehlerhafte Konfiguration darf keine Daten an
 * beliebige Hosts schicken. Leer = Webhook ist abgeschaltet.
 */
function discord_webhook_url(): string
{
    $url = trim((string)($_ENV['DISCORD_WEBHOOK_URL'] ?? ''));
    if ($url === '') {
        // Sonst bricht der Versand still ab und niemand merkt es
        error_log('discord.php: DISCORD_WEBHOOK_URL nicht gesetzt');
        return '';
    }
    if (!preg_match('#^https://(discord\.com|discordapp\.com)/api/webhooks/\d{1,25}/[A-Za-z0-9_-]{1,100}$#', $url)) {
        error_log('discord.php: ungueltige DISCORD_WEBHOOK_URL');
        return '';
    }
    return $url;
}

/**
 * Eigene Origin für Links und Bild-URLs im Embed.
 * Bewusst aus der .env und nicht aus HTTP_HOST (Nutzereingabe).
 */
function discord_base_url(): string
{
    $url = rtrim(trim((string)($_ENV['APP_BASE_URL'] ?? '')), '/');
    if (!preg_match('#^https://[a-z0-9.-]{1,253}(:\d{1,5})?$#i', $url)) {
        if ($url !== '') {
            error_log('discord.php: ungueltige APP_BASE_URL');
        }
        return '';
    }
    return $url;
}

/** Kürzt auf $max Zeichen (multibyte-sicher) mit Auslassungszeichen. */
function discord_cut(string $text, int $max): string
{
    $text = trim($text);
    if (mb_strlen($text, 'UTF-8') <= $max) {
        return $text;
    }
    return rtrim(mb_substr($text, 0, $max - 1, 'UTF-8')) . '…';
}


// =============================================================
// Embed bauen
// =============================================================

/**
 * Baut den Webhook-Payload für einen neuen Spot.
 * $spot: name, description, spot_type, difficulty, bundesland, username,
 *        optional features + Zugang-Spalten (access_permission, access_location, best_time)
 * $imageFile: Dateiname des Titelbilds oder null
 * $attached:  true, wenn das Foto als Anhang DISCORD_ATTACH_NAME
 *             mitgeschickt wird (Mitglieder-Spots, siehe Kopf)
 */
function discord_build_spot_payload(int $spotId, array $spot, ?string $imageFile, string $baseUrl, bool $attached = false): array
{
    $membersOnly = ($spot['visibility'] ?? 'public') === 'members';

    $field = static fn(string $name, string $value): array => [
        'name'   => $name,
        'value'  => $value !== '' ? discord_cut($value, DISCORD_FIELD_MAX) : '–',
        'inline' => true,
    ];
    $spacer = ['name' => DISCORD_SPACER, 'value' => DISCORD_SPACER, 'inline' => true];

    $region = trim((string)($spot['bundesland'] ?? ''));

    $titlePrefix = $membersOnly ? '🔒 Neuer Mitglieder-Spot: ' : '📍 Neuer Spot angelegt: ';

    $embed = [
        'title'       => discord_cut($titlePrefix . (string)$spot['name'], DISCORD_TITLE_MAX),
        'description' => discord_cut((string)$spot['description'], DISCORD_DESC_MAX),
        'color'       => $membersOnly ? DISCORD_MEMBERS_COLOR : DISCORD_EMBED_COLOR,
        'fields'      => [],
    ];

    // Mitglieder-Hinweis ganz oben, direkt unter der Beschreibung
    if ($membersOnly) {
        $embed['fields'][] = [
            'name'   => '🔒 Nur für Mitglieder',
            'value'  => 'Zum Ansehen auf der Seite einloggen',
            'inline' => false,
        ];
    }

    // Drei inline-Felder je Zeile, das dritte leer -> zwei Spalten wie gewünscht
    array_push(
        $embed['fields'],
        $field('🏷️ Kategorie', (string)$spot['spot_type']),
        $field('⚡ Schwierigkeit', (string)$spot['difficulty']),
        $spacer,
        $field('📍 Region', $region !== '' ? $region : 'Unbekannt'),
        $field('👤 Ersteller', (string)$spot['username']),
        $spacer
    );

    // Spot-Infos: je Merkmal-Gruppe und Zugang ein ganzzeiliges Feld,
    // nur wenn etwas gesetzt ist (Definition in spot_types.php)
    foreach (spot_features_grouped($spot['features'] ?? '') as $fgKey => $fgFeats) {
        $fgDef = SPOT_FEATURE_GROUPS[$fgKey];
        $embed['fields'][] = [
            'name'   => $fgDef['emoji'] . ' ' . $fgDef['title'],
            'value'  => discord_cut(implode(' · ', $fgFeats), DISCORD_FIELD_MAX),
            'inline' => false,
        ];
    }
    $accessLines = [];
    foreach (SPOT_ACCESS as $accField => $accDef) {
        $accVal = spot_access_valid($accField, $spot[$accField] ?? null);
        if ($accVal !== null) {
            $accessLines[] = $accDef['label'] . ': ' . $accVal;
        }
    }
    if ($accessLines) {
        $embed['fields'][] = [
            'name'   => SPOT_ACCESS_EMOJI . ' ' . SPOT_ACCESS_TITLE,
            'value'  => discord_cut(implode("\n", $accessLines), DISCORD_FIELD_MAX),
            'inline' => false,
        ];
    }

    $payload = [
        'username'         => DISCORD_BOT_NAME,
        // Kein @everyone/@here/Rollen-Ping über Nutzertexte
        'allowed_mentions' => ['parse' => []],
        'embeds'           => [],
    ];

    if ($baseUrl !== '') {
        $embed['url']          = $baseUrl . '/spot_detail.php?id=' . $spotId;
        $embed['thumbnail']    = ['url' => $baseUrl . DISCORD_LOGO_PATH];
        $payload['avatar_url'] = $baseUrl . DISCORD_LOGO_PATH;

        // Öffentlich: Discord holt das Foto selbst über den Torwächter
        if (!$membersOnly && $imageFile !== null && $imageFile !== '') {
            $embed['image'] = ['url' => $baseUrl . DISCORD_UPLOAD_PATH . rawurlencode(basename($imageFile))];
        }
    }

    // Mitglieder: Foto liegt als Anhang im selben Request (siehe Kopf)
    if ($attached) {
        $embed['image']         = ['url' => 'attachment://' . DISCORD_ATTACH_NAME];
        $payload['attachments'] = [['id' => 0, 'filename' => DISCORD_ATTACH_NAME]];
    }

    $payload['embeds'][] = $embed;
    return $payload;
}


// =============================================================
// Versand
// =============================================================

/**
 * HTTP-Aufruf an den Webhook. Liefert [Statuscode, Body].
 * Eigene Funktion, damit Tests einen Ersatz definieren können, bevor
 * diese Datei geladen wird (function_exists-Guard). Statuscode 0
 * bedeutet: keine Antwort (Timeout, DNS, ...).
 * $filePath gesetzt: multipart/form-data mit payload_json + files[0].
 */
if (!function_exists('discord_http')) {
    function discord_http(string $method, string $url, ?string $json, ?string $filePath = null): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return [0, ''];
        }
        $opts = [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            // Mit Foto-Anhang etwas mehr Zeit für den Upload
            CURLOPT_TIMEOUT        => $filePath !== null ? 8 : 4,
            CURLOPT_FOLLOWLOCATION => false,
        ];
        if ($json !== null && $filePath !== null) {
            // Array -> cURL setzt multipart/form-data samt Boundary selbst
            $opts[CURLOPT_POSTFIELDS] = [
                'payload_json' => $json,
                'files[0]'     => new CURLFile($filePath, 'image/jpeg', DISCORD_ATTACH_NAME),
            ];
        } elseif ($json !== null) {
            $opts[CURLOPT_POSTFIELDS] = $json;
            $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/json'];
        }
        curl_setopt_array($ch, $opts);

        $body   = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err    = curl_error($ch);
        curl_close($ch);

        if ($err !== '') {
            error_log('discord.php: cURL-Fehler: ' . $err);
        }
        return [$status, is_string($body) ? $body : ''];
    }
}

/**
 * Schickt den Payload per POST an den Webhook.
 * ?wait=true: Discord antwortet mit der erzeugten Nachricht. Deren ID
 * wird gebraucht, um sie beim Umstellen auf "Nur ich" zu löschen.
 * $filePath: optionaler Foto-Anhang (attachment://DISCORD_ATTACH_NAME)
 *
 * @return string|null Message-ID ('' wenn die Antwort keine brauchbare
 *                     ID enthält), null bei Fehlschlag
 */
function discord_send(string $webhookUrl, array $payload, ?string $filePath = null): ?string
{
    try {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        error_log('discord.php: JSON-Fehler: ' . $e->getMessage());
        return null;
    }

    [$status, $body] = discord_http('POST', $webhookUrl . '?wait=true', $json, $filePath);

    if ($status < 200 || $status >= 300) {
        // Webhook-URL enthält das Token -> nie mitloggen
        error_log('discord.php: Versand fehlgeschlagen (HTTP ' . $status . ') '
            . mb_substr($body, 0, 200, 'UTF-8'));
        return null;
    }

    $msg = json_decode($body, true);
    $id  = is_array($msg) && isset($msg['id']) ? (string)$msg['id'] : '';
    return preg_match('/^\d{1,25}$/', $id) ? $id : '';
}

/**
 * Löscht eine per Webhook gepostete Nachricht.
 * 404 gilt als Erfolg: Die Nachricht ist schon weg (z. B. von Hand gelöscht).
 */
function discord_delete_message(string $webhookUrl, string $messageId): bool
{
    if (!preg_match('/^\d{1,25}$/', $messageId)) {
        return false;
    }
    [$status, $body] = discord_http('DELETE', $webhookUrl . '/messages/' . $messageId, null);
    if (($status >= 200 && $status < 300) || $status === 404) {
        return true;
    }
    error_log('discord.php: Löschen fehlgeschlagen (HTTP ' . $status . ') '
        . mb_substr($body, 0, 200, 'UTF-8'));
    return false;
}

/**
 * Lokale Datei für den Foto-Anhang eines Mitglieder-Spots:
 * Thumbnail (JPEG, ohne EXIF), sonst das Original, falls es ein JPEG
 * ist (der Anhang heißt immer spot.jpg). Zu große oder fehlende
 * Dateien -> null, die Nachricht geht dann ohne Foto raus.
 */
function discord_attachment_path(string $imageFile): ?string
{
    $name = basename($imageFile);
    if (!preg_match('/^[a-f0-9]{32}\.(jpe?g|png|webp|gif)$/', $name, $m)) {
        return null;
    }
    $original   = DISCORD_UPLOAD_DIR . '/' . $name;
    $candidates = [thumb_path($original)];
    if ($m[1] === 'jpg' || $m[1] === 'jpeg') {
        $candidates[] = $original;
    }
    foreach ($candidates as $path) {
        $size = @filesize($path);
        if (is_file($path) && $size !== false && $size > 0 && $size <= DISCORD_ATTACH_MAX) {
            return $path;
        }
    }
    error_log('discord.php: kein Foto-Anhang für ' . $name . ' (Thumbnail fehlt oder zu groß)');
    return null;
}

/**
 * Kündigt einen Spot im Discord an. Wirft nie.
 * Das Bundesland wird nur gelesen – ermittelt wird es beim Anlegen
 * bzw. über den Backfill, nicht hier (Nominatim: max. 1 req/s).
 *
 * @return bool true, wenn Discord den Post angenommen hat
 */
function discord_notify_new_spot(PDO $pdo, int $spotId): bool
{
    $webhookUrl = discord_webhook_url();
    if ($webhookUrl === '' || $spotId <= 0) {
        return false;
    }

    try {
        // Öffentliche und Mitglieder-Spots – "Nur ich" nie in Discord
        $stmt = $pdo->prepare(
            "SELECT s.name, s.description, s.spot_type, s.difficulty,
                    s.features, s.access_permission, s.access_location, s.best_time,
                    s.bundesland, s.visibility, u.username
               FROM spots s
               JOIN users u ON u.id = s.user_id
              WHERE s.id = ? AND s.visibility IN ('public','members')"
        );
        $stmt->execute([$spotId]);
        $spot = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$spot) {
            return false;
        }

        // Titelbild: Highlight Platz 1, sonst das neueste Foto
        $img = $pdo->prepare(
            'SELECT filename FROM spot_images
              WHERE spot_id = ?
              ORDER BY highlight_pos IS NULL, highlight_pos, created_at DESC, id DESC
              LIMIT 1'
        );
        $img->execute([$spotId]);
        $imageFile = $img->fetchColumn();
        $imageFile = is_string($imageFile) ? $imageFile : null;

        // Mitglieder-Spot: Foto als Anhang hochladen (siehe Kopf)
        $attachPath = null;
        if ($spot['visibility'] === 'members' && $imageFile !== null) {
            $attachPath = discord_attachment_path($imageFile);
        }

        $payload   = discord_build_spot_payload($spotId, $spot, $imageFile, discord_base_url(), $attachPath !== null);
        $messageId = discord_send($webhookUrl, $payload, $attachPath);
        if ($messageId === null) {
            return false;
        }
        $pdo->prepare('UPDATE spots SET discord_announced_at = NOW(), discord_message_id = ? WHERE id = ?')
            ->execute([$messageId !== '' ? $messageId : null, $spotId]);
        return true;
    } catch (Throwable $e) {
        error_log('discord.php: ' . $e->getMessage());
        return false;
    }
}

/**
 * Kündigt einen Spot nur an, wenn er öffentlich oder "Nur Mitglieder"
 * ist und (noch) nicht angekündigt wurde. Gilt beim Anlegen und beim
 * Umstellen, auch nach einem Rückzug durch discord_retract_if_private().
 * Wirft nie.
 */
function discord_announce_if_due(PDO $pdo, int $spotId): bool
{
    try {
        $stmt = $pdo->prepare(
            "SELECT 1 FROM spots
              WHERE id = ? AND visibility IN ('public','members') AND discord_announced_at IS NULL"
        );
        $stmt->execute([$spotId]);
        if (!$stmt->fetchColumn()) {
            return false;
        }
    } catch (Throwable $e) {
        error_log('discord.php: ' . $e->getMessage());
        return false;
    }
    return discord_notify_new_spot($pdo, $spotId);
}

/**
 * Zieht die Ankündigung eines Spots zurück, der jetzt "Nur ich" ist:
 * Discord-Nachricht löschen, discord_announced_at und
 * discord_message_id leeren. Ein späteres Umstellen auf Mitglieder
 * oder öffentlich postet dann neu. Wirft nie.
 *
 * Altbestand ohne gespeicherte Message-ID: Die Nachricht lässt sich
 * nicht automatisch löschen. Es wird nur geloggt, damit ein Admin sie
 * von Hand entfernt. Die Ankündigung wird trotzdem zurückgesetzt.
 * Fehlt die Webhook-Konfiguration oder schlägt das Löschen fehl, bleibt
 * alles stehen. Beim nächsten Speichern wird es erneut versucht.
 */
function discord_retract_if_private(PDO $pdo, int $spotId): bool
{
    try {
        $stmt = $pdo->prepare(
            "SELECT discord_message_id FROM spots
              WHERE id = ? AND visibility = 'private' AND discord_announced_at IS NOT NULL"
        );
        $stmt->execute([$spotId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }

        $messageId = (string)($row['discord_message_id'] ?? '');
        if ($messageId !== '') {
            $webhookUrl = discord_webhook_url();
            if ($webhookUrl === '' || !discord_delete_message($webhookUrl, $messageId)) {
                return false;
            }
        } else {
            error_log('discord.php: Spot ' . $spotId . ' ist jetzt privat, die alte Discord-Nachricht'
                . ' hat keine gespeicherte ID – bitte im Discord von Hand löschen');
        }

        $pdo->prepare('UPDATE spots SET discord_announced_at = NULL, discord_message_id = NULL WHERE id = ?')
            ->execute([$spotId]);
        return true;
    } catch (Throwable $e) {
        error_log('discord.php: ' . $e->getMessage());
        return false;
    }
}

/**
 * Nach dem Bearbeiten: Discord an die aktuelle Sichtbarkeit anpassen.
 * "Nur ich" -> Nachricht zurückziehen; öffentlich/Mitglieder und nicht
 * angekündigt -> posten. Wirft nie.
 */
function discord_sync_visibility(PDO $pdo, int $spotId): void
{
    discord_retract_if_private($pdo, $spotId);
    discord_announce_if_due($pdo, $spotId);
}

<?php
declare(strict_types=1);
// =============================================================
// Torwächter für Spot-Fotos: /public/uploads/imgs/<datei>
//                            /public/uploads/imgs/thumbs/<name>.jpg
//
// Die Bild-URLs bleiben unverändert. public/uploads/imgs/.htaccess
// leitet jede Anfrage dorthin intern hierher um (?f=<datei>&t=thumbs/).
// Apache liefert die Dateien also nie mehr direkt aus.
//
// Regel: Ein Foto bekommt nur, wer den Spot sehen darf
// (spot_can_view() aus spot_visibility.php). In allen anderen Fällen
// antwortet der Torwächter 404, genau wie bei unbekannten Dateien.
// Das gilt für ungültige Namen, fehlende Dateien und Fotos fremder
// privater Spots. So lässt sich nicht herausfinden, welche Fotos
// existieren.
//
// Caching:
//   öffentlich  -> public, max-age=86400 + ETag/304. Wird der Spot
//                  privat, sind Kopien spätestens nach einem Tag weg.
//   sonst       -> private, no-store (weder Browser noch Proxy
//                  speichern das Bild)
//
// Session: Nur bei nicht öffentlichen Spots, und nur lesend
// (read_and_close). Eine Kartenansicht lädt viele Bilder parallel,
// ein Session-Lock würde sie hintereinander abarbeiten. Es wird
// kein Cookie gesetzt und keine Session angelegt.
// =============================================================

require_once __DIR__ . '/../../../private/php/core/db.php';
require_once __DIR__ . '/../../../private/php/core/session_guard.php';
require_once __DIR__ . '/../../../private/php/core/spot_visibility.php';

const SPOT_IMAGE_DIR     = __DIR__ . '/../../uploads/imgs';
const SPOT_IMAGE_COOKIE  = '__Host-fpv_session';   // wie SESSION_COOKIE_NAME in session_init.php
const SPOT_IMAGE_MAX_AGE = 86400;                  // 1 Tag für Fotos öffentlicher Spots
const SPOT_IMAGE_TYPES   = [
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'webp' => 'image/webp',
    'gif'  => 'image/gif',
];

/** Einheitliche Absage: 404 ohne Inhalt, nicht cachebar. */
function spot_image_not_found(): never
{
    http_response_code(404);
    header('Cache-Control: no-store');
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Nicht gefunden';
    exit;
}

// -------------------------------------------------------------
// 1. Eingabe prüfen: 32 Hex-Zeichen + erlaubte Endung
//    (Thumbnails sind immer JPEG)
// -------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
    spot_image_not_found();
}

$file    = is_string($_GET['f'] ?? null) ? $_GET['f'] : '';
$isThumb = ($_GET['t'] ?? '') === 'thumbs/';

if (!preg_match('/^([a-f0-9]{32})\.(jpe?g|png|webp|gif)$/', $file, $m)) {
    spot_image_not_found();
}
[, $base, $ext] = $m;
if ($isThumb && $ext !== 'jpg') {
    spot_image_not_found();
}

// -------------------------------------------------------------
// 2. Zugehörigen Spot ermitteln
//    Original: exakter Dateiname. Thumbnail: <name>.jpg gehört zum
//    Original mit gleichem Basisnamen und beliebiger Endung.
//    $base ist reines Hex, das LIKE-Muster also unkritisch.
// -------------------------------------------------------------
try {
    $stmt = $pdo->prepare(
        "SELECT s.user_id, s.visibility
           FROM spot_images si
           JOIN spots s ON s.id = si.spot_id
          WHERE " . ($isThumb ? "si.filename LIKE ?" : "si.filename = ?") . "
          LIMIT 1"
    );
    $stmt->execute([$isThumb ? $base . '.%' : $file]);
    $spot = $stmt->fetch();
} catch (PDOException $e) {
    error_log('spot_image.php: ' . $e->getMessage());
    spot_image_not_found();
}
if (!$spot) {
    spot_image_not_found();
}

$isPublic = $spot['visibility'] === 'public';

// -------------------------------------------------------------
// 3. Sichtbarkeit prüfen (nur bei nicht öffentlichen Spots)
//    Die Session-ID kommt aus dem Cookie. use_cookies=0 verhindert,
//    dass PHP ein Cookie setzt. Bei einer unbekannten ID erzeugt
//    use_strict_mode eine leere Session, der Aufrufer gilt dann als Gast.
//    Eine entwertete Session (Passwortwechsel, Logout überall)
//    zählt ebenfalls als Gast, wie drop_stale_session() es macht.
// -------------------------------------------------------------
if (!$isPublic) {
    $viewerId = 0;
    $isAdmin  = false;

    $sid = $_COOKIE[SPOT_IMAGE_COOKIE] ?? '';
    if (is_string($sid) && preg_match('/^[A-Za-z0-9,-]{22,256}$/', $sid)) {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_cookies', '0');
        ini_set('session.use_only_cookies', '0');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cache_limiter', '');
        session_name(SPOT_IMAGE_COOKIE);
        session_id($sid);
        if (@session_start(['read_and_close' => true])
            && isset($_SESSION['user_id'])
            && session_is_fresh($pdo)) {
            $viewerId = (int)$_SESSION['user_id'];
            $isAdmin  = !empty($_SESSION['is_admin']);
        }
    }

    if (!spot_can_view($spot, $viewerId, $isAdmin)) {
        spot_image_not_found();
    }
}

// -------------------------------------------------------------
// 4. Datei auflösen und auf den Upload-Ordner begrenzen
// -------------------------------------------------------------
$dir  = realpath(SPOT_IMAGE_DIR . ($isThumb ? '/thumbs' : ''));
$path = $dir !== false ? realpath($dir . '/' . $file) : false;
if ($path === false || !str_starts_with($path, $dir . DIRECTORY_SEPARATOR) || !is_file($path)) {
    spot_image_not_found();
}

// -------------------------------------------------------------
// 5. Ausliefern mit passenden Cache-Headern
// -------------------------------------------------------------
$size  = (int)filesize($path);
$mtime = (int)filemtime($path);

header('Content-Type: ' . SPOT_IMAGE_TYPES[$ext]);
header('X-Content-Type-Options: nosniff');

if ($isPublic) {
    $etag = '"' . dechex($mtime) . '-' . dechex($size) . '"';
    header('Cache-Control: public, max-age=' . SPOT_IMAGE_MAX_AGE);
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');

    $inm = (string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
    if ($inm !== '' && in_array($etag, array_map('trim', explode(',', $inm)), true)) {
        http_response_code(304);
        exit;
    }
} else {
    header('Cache-Control: private, no-store');
}

header('Content-Length: ' . $size);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
    exit;
}
readfile($path);

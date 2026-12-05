<?php
declare(strict_types=1);
// =============================================================
// API: Legende-Filterauswahl in Cookie speichern
// =============================================================
require_once __DIR__ . "/../../../private/php/core/session_init.php";
require_once __DIR__ . "/../../../private/php/core/spot_types.php";
require_once __DIR__ . "/../../../private/php/core/spot_visibility.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);

// hidden_types = ABGEWAEHLTE Kategorien (Negativliste: neue Kategorien sind so
// automatisch sichtbar), feat_req = Flug-Merkmale "muss haben",
// feat_hide = Warn-Merkmale "meiden"
if (!is_array($input) || !isset($input['hidden_types']) || !isset($input['diffs'])) {
    http_response_code(400);
    exit;
}

$allowedTypes = spot_type_names();
$allowedDiffs = ['Anfänger', 'Mittel', 'Fortgeschritten', 'Profi'];
$allowedSizes = ['Tinywhoop', '2-3 Zoll', '3-5 Zoll', '5+ Zoll'];

$hiddenTypes = array_values(array_intersect((array)$input['hidden_types'], $allowedTypes));
$featReq     = array_values(array_intersect((array)($input['feat_req'] ?? []), spot_features_of('flight')));
$featHide    = array_values(array_intersect((array)($input['feat_hide'] ?? []), spot_features_of('warn')));
$diffs = array_values(array_intersect((array)$input['diffs'], $allowedDiffs));
$sizes = array_values(array_intersect((array)($input['sizes'] ?? []), $allowedSizes));

// Cookie-Laufzeit: 30 Tage wenn "eingeloggt bleiben" aktiv, sonst Session-Cookie
$expires = has_remember_cookie() ? time() + 30 * 86400 : 0;

$cookieOpts = [
    'expires'  => $expires,
    'path'     => '/',
    'httponly'  => true,
    'secure'   => true,
    'samesite' => 'Lax',
];

setcookie('legend_types_hidden', implode(',', $hiddenTypes), $cookieOpts);
setcookie('legend_feat_req', implode(',', $featReq), $cookieOpts);
setcookie('legend_feat_hide', implode(',', $featHide), $cookieOpts);
// Altes Cookie (Positivliste bis 12/2026) entfernen
if (isset($_COOKIE['legend_types'])) {
    setcookie('legend_types', '', ['expires' => 1] + $cookieOpts);
}
setcookie('legend_diffs', implode(',', $diffs), $cookieOpts);
setcookie('legend_sizes', implode(',', $sizes), $cookieOpts);
// Sichtbarkeit (Positivliste) – nur wenn mitgeschickt (Abschnitt gibt es nur eingeloggt)
if (isset($input['vis'])) {
    $vis = array_values(array_intersect(LEGEND_VIS_KEYS, (array)$input['vis']));
    setcookie('legend_vis', implode(',', $vis), $cookieOpts);
}

http_response_code(204);

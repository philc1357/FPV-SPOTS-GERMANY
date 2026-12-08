<?php
declare(strict_types=1);
// =============================================================
// Spot-Kategorien und Merkmale – zentrale Definition
//
// Einzige Quelle fuer Typnamen, Markerfarben und Merkmale. Die
// Werte sind 1:1 die Werte der DB-Spalten spots.spot_type (ENUM)
// und spots.features (SET). Wer hier etwas aendert, braucht auch
// ein ALTER TABLE (siehe migration_2026-12-06_spot_merkmale.sql).
//
// Das JS bekommt Farben, Merkmale und Zugang-Felder ueber
// spot_types_json() (Meta-Tag app-spot-types bzw. data-spot-types).
// =============================================================

// -------------------------------------------------------------
// a) Kategorien: Reihenfolge = Legende und Dropdowns
//    color = Markerfarbe, text = Schriftfarbe auf dem Badge
// -------------------------------------------------------------
const SPOT_TYPES = [
    'Bando'              => ['color' => '#4b4e5a', 'text' => '#ffffff'],
    'Bauwerk'            => ['color' => '#9b5de5', 'text' => '#ffffff'],
    'Steinbruch/Tagebau' => ['color' => '#d4a373', 'text' => '#000000'],
    'Feld'               => ['color' => '#ffe224', 'text' => '#000000'],
    'Park & Spielplatz'  => ['color' => '#4ab52c', 'text' => '#ffffff'],
    'Wald'               => ['color' => '#2d6a4f', 'text' => '#ffffff'],
    'Windpark'           => ['color' => '#74c2e0', 'text' => '#000000'],
    'Berge & Aussicht'   => ['color' => '#b1602d', 'text' => '#ffffff'],
    'Sonstige'           => ['color' => '#ffffff', 'text' => '#000000'],
];

/** Fallback fuer unbekannte Typen (z. B. veraltete Werte im Cache) */
const SPOT_TYPE_FALLBACK_COLOR = '#fd7e14';

// -------------------------------------------------------------
// b) Merkmal-Gruppen (Mehrfachauswahl, alle in spots.features)
//    filter = Logik des Legendenfilters:
//      any  = Spot braucht mind. eines der angehakten Merkmale
//      all  = Spot braucht alle angehakten Merkmale
//      none = Spots mit einem angehakten Merkmal werden ausgeblendet
//    cookie = Name des Legenden-Cookies
// -------------------------------------------------------------
const SPOT_FEATURE_GROUPS = [
    'suited' => [
        'title'  => 'Geeignet für',
        'emoji'  => '🚁',
        'filter' => 'any',
        'hint'   => 'Zeigt Spots mit mindestens einem davon',
        'cookie' => 'legend_feat_suited',
    ],
    'onsite' => [
        'title'  => 'Am Spot',
        'emoji'  => '🌳',
        'filter' => 'all',
        'hint'   => 'Spot muss alles Angehakte haben',
        'cookie' => 'legend_feat_onsite',
    ],
    'warn' => [
        'title'  => 'Vorsicht',
        'emoji'  => '⚠️',
        'filter' => 'none',
        'hint'   => 'Spots damit werden ausgeblendet',
        'cookie' => 'legend_feat_warn',
    ],
];

// Merkmal => Gruppe. Reihenfolge = SET-Definition in der DB.
const SPOT_FEATURES = [
    'Freestyle'       => 'suited',
    'Cinematic'       => 'suited',
    'Long Range'      => 'suited',
    'Racing'          => 'suited',
    'Dive-Objekte'    => 'onsite',
    'Enge Gaps'       => 'onsite',
    'Bäume'           => 'onsite',
    'Gebäude/Ruine'   => 'onsite',
    'Freifläche'      => 'onsite',
    'Indoor'          => 'onsite',
    'Wasser'          => 'warn',
    'viele Menschen'  => 'warn',
    'Straße/Bahn nah' => 'warn',
    'Kamera/Security' => 'warn',
];

// -------------------------------------------------------------
// c) Zugang (Einzelauswahl, je eine ENUM-Spalte, NULL = keine Angabe)
//    Schluessel = Spaltenname = Formularfeld
//    warn = Werte, die in der Anzeige als Hinweis markiert werden
// -------------------------------------------------------------
const SPOT_ACCESS_TITLE = 'Zugang';
const SPOT_ACCESS_EMOJI = '📍';
const SPOT_ACCESS_COOKIE = 'legend_access_hide';

const SPOT_ACCESS = [
    'access_permission' => [
        'label'  => 'Erlaubnis:',
        'icon'   => 'bi-key',
        'values' => ['frei', 'nötig', 'unklar'],
        'warn'   => ['nötig'],
    ],
    'access_location' => [
        'label'  => 'Lage:',
        'icon'   => 'bi-signpost-split',
        'values' => ['gut erreichbar', 'abgelegen'],
        'warn'   => [],
    ],
    'best_time' => [
        'label'  => 'Beste Zeit:',
        'icon'   => 'bi-clock',
        'values' => ['jederzeit', 'nur Wochenende', 'nur sonntags'],
        'warn'   => [],
    ],
];

// -------------------------------------------------------------
// d) Helfer
// -------------------------------------------------------------

/** @return string[] alle gueltigen Typnamen (Whitelist) */
function spot_type_names(): array
{
    return array_keys(SPOT_TYPES);
}

/** Markerfarbe eines Typs */
function spot_type_color(?string $type): string
{
    return SPOT_TYPES[$type ?? '']['color'] ?? SPOT_TYPE_FALLBACK_COLOR;
}

/** Schriftfarbe fuer ein Badge in Typfarbe */
function spot_type_text_color(?string $type): string
{
    return SPOT_TYPES[$type ?? '']['text'] ?? '#ffffff';
}

/** @return string[] Merkmale einer Gruppe ('suited', 'onsite' oder 'warn') */
function spot_features_of(string $group): array
{
    return array_keys(array_filter(SPOT_FEATURES, static fn($g) => $g === $group));
}

/**
 * Filtert eine Liste gegen die Merkmal-Whitelist (Reihenfolge wie SPOT_FEATURES).
 * @param mixed $raw z. B. $_POST['features'] oder explode(',', $cookie)
 * @return string[]
 */
function spot_features_valid($raw): array
{
    if (!is_array($raw)) {
        return [];
    }
    $raw = array_filter($raw, 'is_string');
    return array_values(array_intersect(array_keys(SPOT_FEATURES), $raw));
}

/** Zerlegt den SET-Wert aus der DB in eine Liste */
function spot_features_split(?string $set): array
{
    return spot_features_valid(explode(',', (string)$set));
}

/**
 * SET-Wert nach Gruppen sortiert, leere Gruppen fehlen.
 * @return array<string, string[]> z. B. ['suited' => ['Freestyle'], 'warn' => ['Wasser']]
 */
function spot_features_grouped(?string $set): array
{
    $feats = spot_features_split($set);
    $out   = [];
    foreach (array_keys(SPOT_FEATURE_GROUPS) as $group) {
        $inGroup = array_values(array_intersect($feats, spot_features_of($group)));
        if ($inGroup) {
            $out[$group] = $inGroup;
        }
    }
    return $out;
}

/**
 * Prueft einen Zugang-Wert gegen die Whitelist seines Felds.
 * Leer oder ungueltig -> null (= keine Angabe).
 */
function spot_access_valid(string $field, $raw): ?string
{
    if (!is_string($raw) || !isset(SPOT_ACCESS[$field])) {
        return null;
    }
    return in_array($raw, SPOT_ACCESS[$field]['values'], true) ? $raw : null;
}

/**
 * Liest alle Zugang-Felder aus $_POST (Reihenfolge wie SPOT_ACCESS).
 * @return array<string, ?string> Spalte => Wert oder null
 */
function spot_access_from_post(): array
{
    $out = [];
    foreach (array_keys(SPOT_ACCESS) as $field) {
        $out[$field] = spot_access_valid($field, $_POST[$field] ?? null);
    }
    return $out;
}

/**
 * Alle gueltigen Eintraege fuer den Zugang-Legendenfilter ("feld:wert").
 * @return string[]
 */
function spot_access_cookie_keys(): array
{
    $keys = [];
    foreach (SPOT_ACCESS as $field => $def) {
        foreach ($def['values'] as $value) {
            $keys[] = $field . ':' . $value;
        }
    }
    return $keys;
}

/**
 * Gesetzte Zugang-Werte eines Spots als "feld:wert" (fuer Cookie-Abgleich).
 * @param array $spot Zeile mit den Zugang-Spalten
 * @return string[]
 */
function spot_access_keys_of(array $spot): array
{
    $keys = [];
    foreach (array_keys(SPOT_ACCESS) as $field) {
        if (!empty($spot[$field])) {
            $keys[] = $field . ':' . $spot[$field];
        }
    }
    return $keys;
}

/**
 * Liest ein Komma-Listen-Cookie der Legende und filtert es gegen eine Whitelist.
 * Nicht gesetzt oder kein String (z. B. name[]=…) -> leere Liste.
 * @param string[] $allowed
 * @return string[]
 */
function legend_cookie_list(string $name, array $allowed): array
{
    $raw = $_COOKIE[$name] ?? null;
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    return array_values(array_intersect(explode(',', $raw), $allowed));
}

/**
 * Gewaehlte Schwierigkeiten der Legende. Nicht gesetzt -> alle.
 * Uebersetzt die Namen von vor der Umbenennung (12/2026), damit
 * gespeicherte Filter erhalten bleiben.
 * @param string[] $all
 * @return string[]
 */
function legend_diffs_selected(array $all): array
{
    $raw = $_COOKIE['legend_diffs'] ?? null;
    if (!is_string($raw)) {
        return $all;
    }
    $renamed = ['Anfänger' => 'Leicht', 'Fortgeschritten' => 'Schwer', 'Profi' => 'Extrem'];
    return array_values(array_intersect($all, array_map(
        static fn (string $d): string => $renamed[$d] ?? $d,
        explode(',', $raw)
    )));
}

/**
 * JSON fuer das Frontend – fuer ein Attribut noch escapen:
 * {"types": {typ: {color, text}}, "features": {merkmal: gruppe},
 *  "groups": {gruppe: {title, emoji, ...}},
 *  "access": {title, emoji, fields: {spalte: {label, icon, values, warn}}}}
 */
function spot_types_json(): string
{
    return json_encode(
        [
            'types'    => SPOT_TYPES,
            'features' => SPOT_FEATURES,
            'groups'   => SPOT_FEATURE_GROUPS,
            'access'   => ['title' => SPOT_ACCESS_TITLE, 'emoji' => SPOT_ACCESS_EMOJI, 'fields' => SPOT_ACCESS],
        ],
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    );
}

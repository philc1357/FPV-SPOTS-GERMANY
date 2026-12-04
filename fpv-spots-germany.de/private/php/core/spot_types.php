<?php
declare(strict_types=1);
// =============================================================
// Spot-Kategorien und Merkmale – zentrale Definition
//
// Einzige Quelle fuer Typnamen, Markerfarben und Merkmale. Die
// Werte sind 1:1 die Werte der DB-Spalten spots.spot_type (ENUM)
// und spots.features (SET). Wer hier etwas aendert, braucht auch
// ein ALTER TABLE (siehe migration_2026-12-04_spot_kategorien.sql).
//
// Das JS bekommt die Farben ueber spot_types_json() (Meta-Tag
// app-spot-types bzw. data-spot-types am Script-Tag).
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
// b) Merkmale (Mehrfachauswahl)
//    flight = Flug-Merkmal: Filter "muss haben" (UND)
//    warn   = Warn-Merkmal: Filter "meiden" (Spot ausblenden)
// -------------------------------------------------------------
const SPOT_FEATURES = [
    'Dives'               => 'flight',
    'enge Gaps'           => 'flight',
    'Full-Send'           => 'flight',
    'Cinematic'           => 'flight',
    'Indoor'              => 'flight',
    'Wasser'              => 'warn',
    'abgelegen'           => 'warn',
    'viele Menschen'      => 'warn',
    'Kamera/Security'     => 'warn',
    'Straße/Autobahn nah' => 'warn',
    'nur sonntags'        => 'warn',
];

// -------------------------------------------------------------
// c) Helfer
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

/** @return string[] Merkmale einer Gruppe ('flight' oder 'warn') */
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
 * JSON fuer das Frontend – fuer ein Attribut noch escapen:
 * {"types": {typ: {color, text}}, "features": {merkmal: "flight"|"warn"}}
 */
function spot_types_json(): string
{
    return json_encode(
        ['types' => SPOT_TYPES, 'features' => SPOT_FEATURES],
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    );
}

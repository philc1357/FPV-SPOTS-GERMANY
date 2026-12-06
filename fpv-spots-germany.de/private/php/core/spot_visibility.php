<?php
declare(strict_types=1);
// =============================================================
// Spot-Sichtbarkeit – zentrale Regel
//
// spots.visibility (ENUM):
//   public  = jeder Besucher
//   members = alle eingeloggten Nutzer
//   private = nur der Ersteller
// Admins sehen immer alle Spots.
//
// Jede Stelle, die Spots liest oder auf einen Spot schreibt
// (Kommentar, Bewertung, Upload …), geht ueber diese Datei – die
// Regel steht nirgends sonst von Hand im SQL.
// =============================================================

// -------------------------------------------------------------
// a) Stufen: Reihenfolge = Buttongruppe im Formular
//    label = Anzeige, icon = Bootstrap-Icon, hint = Hilfetext
//    label_other = Badge-Text fuer fremde Betrachter (Admin);
//    "Nur ich" waere aus deren Sicht falsch
// -------------------------------------------------------------
const SPOT_VISIBILITY = [
    'public'  => ['label' => 'Öffentlich',     'icon' => 'bi-globe2',      'hint' => 'Jeder Besucher sieht den Spot.'],
    'members' => ['label' => 'Nur Mitglieder', 'icon' => 'bi-people-fill', 'hint' => 'Nur eingeloggte Nutzer sehen den Spot.'],
    'private' => ['label' => 'Nur ich',        'icon' => 'bi-lock-fill',   'hint' => 'Nur du (und die Admins) sehen den Spot.', 'label_other' => 'Privat'],
];

const SPOT_VISIBILITY_DEFAULT = 'public';

// -------------------------------------------------------------
// b) Legenden-Filter (Cookie legend_vis, Positivliste)
//    own = eigene private Spots, others = fremde private (nur Admin)
// -------------------------------------------------------------
const LEGEND_VIS_KEYS    = ['public', 'members', 'own', 'others'];
const LEGEND_VIS_DEFAULT = ['public', 'members', 'own'];

// -------------------------------------------------------------
// c) Validierung
// -------------------------------------------------------------

/** Gueltiger Sichtbarkeitswert? */
function spot_visibility_valid(mixed $v): bool
{
    return is_string($v) && isset(SPOT_VISIBILITY[$v]);
}

/** Eingabe -> gueltiger Wert, sonst Standard (oeffentlich) */
function spot_visibility_from_input(mixed $v): string
{
    return spot_visibility_valid($v) ? $v : SPOT_VISIBILITY_DEFAULT;
}

// -------------------------------------------------------------
// d) SQL-Bedingung fuer Listen
//    Rueckgabe [sql, params] – sql ohne fuehrendes AND/WHERE.
//    $alias = Tabellenalias von spots (z. B. 's'), wird nicht
//    aus Nutzereingaben befuellt.
// -------------------------------------------------------------

/** @return array{0: string, 1: list<int>} */
function spot_visibility_where(string $alias, int $viewerId, bool $isAdmin): array
{
    if (!preg_match('/^[a-z_]+$/', $alias)) {
        throw new InvalidArgumentException('Ungültiger Tabellenalias');
    }
    if ($isAdmin) {
        return ['1=1', []];
    }
    if ($viewerId <= 0) {
        return ["$alias.visibility = 'public'", []];
    }
    return ["($alias.visibility IN ('public','members') OR $alias.user_id = ?)", [$viewerId]];
}

// -------------------------------------------------------------
// e) Pruefung einzelner Spots
// -------------------------------------------------------------

/** Darf der Betrachter einen bereits geladenen Spot (visibility, user_id) sehen? */
function spot_can_view(array $spot, int $viewerId, bool $isAdmin): bool
{
    if ($isAdmin) {
        return true;
    }
    $vis = (string)($spot['visibility'] ?? 'private');
    if ($vis === 'public') {
        return true;
    }
    if ($viewerId <= 0) {
        return false;
    }
    return $vis === 'members' || (int)($spot['user_id'] ?? 0) === $viewerId;
}

/**
 * Laedt id, user_id, visibility eines Spots, wenn der Betrachter ihn
 * sehen darf – sonst null (auch bei nicht existierenden Spots).
 * Fuer Submit-Handler: nicht sichtbar = wie unbekannter Spot behandeln.
 */
function spot_check_access(PDO $pdo, int $spotId, int $viewerId, bool $isAdmin): ?array
{
    if ($spotId <= 0) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT id, user_id, visibility FROM spots WHERE id = ?');
    $stmt->execute([$spotId]);
    $spot = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$spot || !spot_can_view($spot, $viewerId, $isAdmin)) {
        return null;
    }
    return $spot;
}

/**
 * Entfernt fremde Favoriten, wenn der Spot (jetzt) "Nur ich" ist.
 * Andere Nutzer sehen ihn dann nicht mehr und koennten den Favoriten
 * auch nicht mehr entfernen (favorite_submit.php prueft die
 * Sichtbarkeit). Der Favorit des Erstellers bleibt. Bei "Nur
 * Mitglieder" passiert nichts, denn Mitglieder sehen den Spot weiter.
 * In derselben Transaktion wie das UPDATE der Sichtbarkeit aufrufen.
 */
function spot_drop_foreign_favorites_if_private(PDO $pdo, int $spotId): void
{
    $pdo->prepare(
        "DELETE f FROM spot_favorites f
           JOIN spots s ON s.id = f.spot_id
          WHERE f.spot_id = ? AND s.visibility = 'private' AND f.user_id <> s.user_id"
    )->execute([$spotId]);
}

// -------------------------------------------------------------
// f) Anzeige
// -------------------------------------------------------------

/**
 * Badge fuer nicht-oeffentliche Spots (bei public leerer String).
 * $own = false: Betrachter ist nicht der Ersteller (Admin) – dann
 * "Privat" statt "Nur ich".
 */
function spot_visibility_badge(?string $vis, bool $own = true): string
{
    if ($vis === null || $vis === 'public' || !isset(SPOT_VISIBILITY[$vis])) {
        return '';
    }
    $v = SPOT_VISIBILITY[$vis];
    $label = (!$own && isset($v['label_other'])) ? $v['label_other'] : $v['label'];
    return '<span class="badge text-bg-dark border border-secondary spot-vis-badge">'
         . '<i class="bi ' . htmlspecialchars($v['icon'], ENT_QUOTES, 'UTF-8') . '" aria-hidden="true"></i> '
         . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
}

/**
 * Legenden-Filter aus dem Cookie legend_vis. Fehlt das Cookie,
 * gilt der Standard (fremde private Spots aus).
 * @return string[]
 */
function legend_vis_selected(): array
{
    $raw = $_COOKIE['legend_vis'] ?? null;
    if (!is_string($raw)) {
        return LEGEND_VIS_DEFAULT;
    }
    return array_values(array_intersect(LEGEND_VIS_KEYS, explode(',', $raw)));
}

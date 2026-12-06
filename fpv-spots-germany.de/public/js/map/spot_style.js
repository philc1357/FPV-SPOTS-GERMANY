// =============================================================
// Spot-Typ → Marker-Farbe und Marker-Icon (ES-Modul)
// =============================================================

// -------------------------------------------------------------
// Kategorien und Merkmale kommen vom Server (private/php/core/
// spot_types.php) ueber den Meta-Tag app-spot-types – hier keine
// eigene Liste pflegen.
// -------------------------------------------------------------
const SPOT_META = (() => {
    try {
        return JSON.parse(document.querySelector('meta[name="app-spot-types"]')?.content || '{}');
    } catch (e) {
        return {};
    }
})();

export const TYPE_COLORS = Object.fromEntries(
    Object.entries(SPOT_META.types || {}).map(([t, v]) => [t, v.color])
);

export const TYPE_TEXT_COLORS = Object.fromEntries(
    Object.entries(SPOT_META.types || {}).map(([t, v]) => [t, v.text])
);

/** Merkmal -> Gruppe ('suited' | 'onsite' | 'warn') */
export const FEATURE_GROUPS = SPOT_META.features || {};

/** Gruppe -> { title, emoji, filter: 'any'|'all'|'none', ... } (Reihenfolge = Anzeige) */
export const FEATURE_GROUP_META = SPOT_META.groups || {};

/** Zugang: { title, emoji, fields: { spalte: { label, icon, values, warn } } } */
export const ACCESS_META = SPOT_META.access || { title: 'Zugang', emoji: '', fields: {} };

/** Zerlegt den SET-Wert aus der API in eine Liste */
export function splitFeatures(set) {
    return (set || '').split(',').map(s => s.trim()).filter(Boolean);
}

export const DIFF_COLORS = {
    'Anfänger':        '#54846c',
    'Mittel':          '#fcc03c',
    'Fortgeschritten': '#d83c48',
    'Profi':           '#242430',
};

// -------------------------------------------------------------
// Sichtbarkeit: Label + Icon (wie SPOT_VISIBILITY in
// private/php/core/spot_visibility.php). Feste Liste, damit nie ein
// Wert aus der API ungeprueft ins HTML gelangt.
// -------------------------------------------------------------
export const VISIBILITY_META = {
    public:  { label: 'Öffentlich',     icon: 'bi-globe2' },
    members: { label: 'Nur Mitglieder', icon: 'bi-people-fill' },
    // labelOther: Badge fuer fremde Betrachter (Admin)
    private: { label: 'Nur ich',        icon: 'bi-lock-fill', labelOther: 'Privat' },
};

/** Kleines Eck-Badge fuer nicht-oeffentliche Spots (sonst leer) */
export function visibilityMarkerBadge(visibility) {
    if (visibility !== 'members' && visibility !== 'private') return '';
    return `<span class="spot-marker-vis spot-marker-vis--${visibility}"><i class="bi ${VISIBILITY_META[visibility].icon}"></i></span>`;
}

/** Erstellt ein farbiges, kreisförmiges Leaflet-Icon für Spot-Typ, Schwierigkeit und Sichtbarkeit */
export function buildIcon(spotType, difficulty, visibility = 'public') {
    const color       = TYPE_COLORS[spotType] || '#fd7e14';
    const borderColor = DIFF_COLORS[difficulty] || '#fff';
    return L.divIcon({
        className: '',
        html: `<div class="spot-marker" style="
                    background:${color};
                    width:20px; height:20px;
                    border-radius:50%;
                    border:3px solid ${borderColor};
                    box-shadow:0 2px 6px rgba(0,0,0,.45);
               ">${visibilityMarkerBadge(visibility)}</div>`,
        iconSize:   [26, 26],
        iconAnchor: [13, 13],
        popupAnchor:[0, -14],
    });
}

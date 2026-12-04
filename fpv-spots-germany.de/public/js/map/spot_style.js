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

/** Merkmal -> Gruppe ('flight' | 'warn') */
export const FEATURE_GROUPS = SPOT_META.features || {};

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

/** Erstellt ein farbiges, kreisförmiges Leaflet-Icon für einen Spot-Typ und Schwierigkeitsgrad */
export function buildIcon(spotType, difficulty) {
    const color       = TYPE_COLORS[spotType] || '#fd7e14';
    const borderColor = DIFF_COLORS[difficulty] || '#fff';
    return L.divIcon({
        className: '',
        html: `<div style="
                    background:${color};
                    width:20px; height:20px;
                    border-radius:50%;
                    border:3px solid ${borderColor};
                    box-shadow:0 2px 6px rgba(0,0,0,.45);
               "></div>`,
        iconSize:   [26, 26],
        iconAnchor: [13, 13],
        popupAnchor:[0, -14],
    });
}

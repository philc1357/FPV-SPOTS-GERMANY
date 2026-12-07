// =============================================================
// Legende: Filter, Auf-/Zuklappen, Speichern der Auswahl (ES-Modul)
// =============================================================
import { state } from '../state.js';
import { filterMarkersByType } from '../layers/spots.js';
import { FEATURE_GROUP_META } from '../spot_style.js';
import { track } from '../util.js';

// Wird bei jedem einzelnen Checkbox-Klick ausgeloest. Mehrere schnell
// hintereinander gesendete Requests koennen in unbestimmter Reihenfolge
// beim Server ankommen; ein AbortController hilft hier NICHT, weil Chrome
// eine bereits als keepalive markierte Anfrage trotz abort() weiter an den
// Server sendet und deren Set-Cookie trotzdem uebernimmt. Deshalb wird
// stattdessen debounct: waehrend eines Bursts wird nur EIN Request nach
// kurzer Ruhezeit verschickt. Damit ein Klick direkt vor dem Verlassen der
// Seite nicht verloren geht, wird ein noch ausstehender Request beim
// Verstecken der Seite sofort (mit keepalive) nachgeholt.
let _legendSaveTimer = null;
let _legendSavePending = false;

function saveLegendToSession() {
    _legendSavePending = true;
    clearTimeout(_legendSaveTimer);
    _legendSaveTimer = setTimeout(sendLegendToSession, 300);
}

function sendLegendToSession() {
    clearTimeout(_legendSaveTimer);
    _legendSavePending = false;
    const values = (sel) => Array.from(document.querySelectorAll(sel)).map(cb => cb.value);
    // Kategorien als Negativliste: neue Kategorien sind damit automatisch sichtbar
    const hidden_types = values('.legend-cb[data-filter="type"]:not(:checked)');
    const diffs     = values('.legend-cb[data-filter="diff"]:checked');
    const sizes     = values('.legend-cb[data-filter="size"]:checked');
    // Merkmal-Gruppen (suited/onsite/warn) + Zugang ("feld:wert")
    const feats = {};
    for (const group of Object.keys(FEATURE_GROUP_META)) {
        feats[group] = values(`.legend-cb[data-filter="feat-${group}"]:checked`);
    }
    const access_hide = values('.legend-cb[data-filter="access-hide"]:checked');
    const payload   = { hidden_types, diffs, sizes, feats, access_hide };
    // Sichtbarkeit nur, wenn der Abschnitt existiert (eingeloggt) – sonst
    // bliebe beim Gast ein leeres Cookie stehen und blendete spaeter alles aus
    if (document.querySelector('.legend-cb[data-filter="vis"]')) {
        payload.vis = values('.legend-cb[data-filter="vis"]:checked');
    }
    fetch('/api/save_legend.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
        keepalive: true,
    }).catch(() => {});
}

// ---------------------------------------------------------------
// Reichweitenmessung: Filter
//
// Beim Durchklicken der Legende kommen viele Aenderungen kurz
// hintereinander. Ein Ereignis pro Haken wuerde das Monatskontingent
// belasten und nur Zwischenstaende messen – deshalb erst melden, wenn
// eine Sekunde lang nichts mehr passiert ist. Nur Anzahlen, keine Werte.
// ---------------------------------------------------------------
let _filterTrackTimer = null;

function trackFilterChange() {
    clearTimeout(_filterTrackTimer);
    _filterTrackTimer = setTimeout(() => {
        const zahl = (dim) =>
            document.querySelectorAll(`.legend-cb[data-filter="${dim}"]:checked`).length;
        track('karte:filter', { typen: zahl('type'), schwierigkeit: zahl('diff'), groessen: zahl('size') });
    }, 1000);
}

// ---------------------------------------------------------------
// Legende auf-/zuklappen
//
// closeLegend() ist die eine Stelle, die den Zustand zurueckdreht –
// sie wird aus mehreren Richtungen gerufen (Header-Dropdown,
// Platzierungs-Modus, Karten-Klick).
// ---------------------------------------------------------------
export function closeLegend() {
    const content = document.getElementById('legendContent');
    if (content.hidden) return;
    content.hidden = true;
    document.getElementById('legendToggle').setAttribute('aria-expanded', 'false');
    document.getElementById('legendArrow').innerHTML = '<i class="bi bi-chevron-down"></i>';
    updateMoreHint();
}

// Zaehler an den eingeklappten Merkmal-/Zugang-Abschnitten ("Vorsicht 2")
function updateFeatureCounts() {
    document.querySelectorAll('[data-count-for]').forEach(el => {
        const n = document.querySelectorAll(`.legend-cb[data-filter="${el.dataset.countFor}"]:checked`).length;
        el.textContent = n ? String(n) : '';
    });
}

// ---------------------------------------------------------------
// Scroll-Hinweis "Mehr Filter"
//
// Sichtbar, solange unter dem sichtbaren Bereich der Legende noch
// Inhalt liegt. Neu geprueft bei Scrollen, Aufklappen der Legende,
// Auf-/Zuklappen der Merkmal-Abschnitte und Fenstergroesse.
// ---------------------------------------------------------------
function updateMoreHint() {
    const content = document.getElementById('legendContent');
    const more    = document.getElementById('legendMore');
    if (!content || !more) return;
    const rest = content.scrollHeight - content.scrollTop - content.clientHeight;
    more.classList.toggle('is-visible', !content.hidden && rest > 8);
}

function initMoreHint() {
    const content = document.getElementById('legendContent');
    const btn     = document.getElementById('legendMoreBtn');
    if (!content || !btn) return;

    content.addEventListener('scroll', updateMoreHint, { passive: true });
    window.addEventListener('resize', updateMoreHint);
    content.addEventListener('shown.bs.collapse', updateMoreHint);
    content.addEventListener('hidden.bs.collapse', updateMoreHint);

    // Klick blaettert um gut eine Bildschirmhoehe der Legende weiter
    btn.addEventListener('click', () => {
        const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        content.scrollBy({ top: content.clientHeight * 0.8, behavior: reduce ? 'auto' : 'smooth' });
    });
}

/** Haengt die Legenden-Handler ein (einmal beim Start) */
export function initLegend() {
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden' && _legendSavePending) {
            sendLegendToSession();
        }
    });

    document.querySelectorAll('.legend-cb').forEach(cb => {
        cb.addEventListener('change', () => {
            filterMarkersByType();
            updateFeatureCounts();
            saveLegendToSession();
            trackFilterChange();
        });
    });

    document.getElementById('legendToggle').addEventListener('click', () => {
        const content = document.getElementById('legendContent');
        const arrow   = document.getElementById('legendArrow');
        const btn     = document.getElementById('legendToggle');
        const open    = content.hidden;
        content.hidden = !open;
        btn.setAttribute('aria-expanded', open);
        arrow.innerHTML = open ? '<i class="bi bi-chevron-up"></i>' : '<i class="bi bi-chevron-down"></i>';
        updateMoreHint();
    });

    initMoreHint();

    // Legende schließen, wenn das Header-Dropdown aufgeht
    document.addEventListener('show.bs.dropdown', closeLegend);

    // Legende schließen, sobald in die Karte geklickt wird. Die Legende
    // und die Kartenkontrollen liegen ausserhalb des Karten-Containers
    // bzw. sind von Leaflet abgeschirmt – ihre Klicks landen hier nicht.
    state.map.on('click', closeLegend);
}

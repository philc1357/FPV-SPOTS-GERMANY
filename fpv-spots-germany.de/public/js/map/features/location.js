// =============================================================
// Standort: Einwilligungs-Modal, Standort-Marker mit
// Genauigkeitskreis und Fehlerhinweise (ES-Modul)
// =============================================================
import { state } from '../state.js';
import { track } from '../util.js';

const LOCATION_KEY = 'location_consent';
const LOCATION_COOKIE_DAYS = 365;

// Ab diesem Radius gilt die Position als grobe Schätzung (typisch
// für IP-Ortung am PC ohne GPS/WLAN).
const ROUGH_ACCURACY_M = 5000;
// Genau genug: Nachbessern beenden, um Akku zu sparen.
const GOOD_ACCURACY_M  = 100;
// Spätestens nach dieser Zeit wird das Nachbessern beendet.
const WATCH_MAX_MS     = 30000;
// Ein ungenauerer Treffer ersetzt den alten nur, wenn dieser so alt ist.
const STALE_MS         = 30000;

const GEO_OPTIONS = { enableHighAccuracy: true, timeout: 15000, maximumAge: 60000 };

// Zustand des Moduls
let marker         = null;
let accuracyCircle = null;
let lastPos        = null;   // { lat, lng, accuracy, time }
let watchId        = null;
let stopTimer      = null;
let centerOnFix    = false;  // Karte beim nächsten Treffer zentrieren?
let userTriggered  = false;  // Abfrage per Klick ausgelöst → Fehler immer melden

// =============================================================
// Cookie für die Einwilligung
// =============================================================
function getLocationCookie() {
    const match = document.cookie.split('; ').find(row => row.startsWith(LOCATION_KEY + '='));
    return match ? match.split('=')[1] : null;
}

function setLocationCookie(value) {
    const expires = new Date(Date.now() + LOCATION_COOKIE_DAYS * 864e5).toUTCString();
    document.cookie = `${LOCATION_KEY}=${value}; expires=${expires}; path=/; SameSite=Lax; Secure`;
}

// =============================================================
// Hinweis-Toast (Text nur per textContent)
// =============================================================
function showLocationToast(message) {
    const el = document.getElementById('locationToast');
    if (!el) return;
    el.querySelector('.toast-body').textContent = message;
    bootstrap.Toast.getOrCreateInstance(el, { delay: 8000 }).show();
}

function errorMessage(code) {
    switch (code) {
        case 1: // PERMISSION_DENIED
            return 'Standortzugriff ist im Browser blockiert. Erlaube ihn in den Website-Einstellungen (Schloss-Symbol in der Adressleiste).';
        case 2: // POSITION_UNAVAILABLE
            return 'Standort nicht verfügbar. Sind die Ortungsdienste am Gerät aktiv?';
        case 3: // TIMEOUT
            return 'Die Standortabfrage hat zu lange gedauert. Tippe erneut auf den Button.';
        default:
            return 'Standort konnte nicht ermittelt werden.';
    }
}

// =============================================================
// Anzeige: Marker, Genauigkeitskreis, Popup-Text
// =============================================================
function formatAccuracy(m) {
    return m >= 1000
        ? (m / 1000).toLocaleString('de-DE', { maximumFractionDigits: 1 }) + ' km'
        : Math.round(m) + ' m';
}

function popupContent(accuracy) {
    const wrap  = document.createElement('div');
    const title = document.createElement('strong');
    if (accuracy > ROUGH_ACCURACY_M) {
        title.textContent = `Ungefährer Standort (± ${formatAccuracy(accuracy)})`;
        const hint = document.createElement('div');
        hint.className = 'small text-muted mt-1';
        hint.textContent = 'Vermutlich über deine Internetverbindung geschätzt. Am Handy mit GPS ist er genauer.';
        wrap.append(title, hint);
    } else {
        title.textContent = `Dein Standort (± ${formatAccuracy(accuracy)})`;
        wrap.append(title);
    }
    return wrap;
}

function renderPosition() {
    const latlng = [lastPos.lat, lastPos.lng];

    if (!marker) {
        const userIcon = L.divIcon({
            className: '',
            html: '<div class="user-location-marker"></div>',
            iconSize:   [20, 20],
            iconAnchor: [10, 10],
        });
        accuracyCircle = L.circle(latlng, {
            radius: lastPos.accuracy,
            color: '#2F80ED',
            weight: 1,
            fillOpacity: 0.12,
            interactive: false,
        }).addTo(state.map);
        marker = L.marker(latlng, { icon: userIcon, zIndexOffset: 1000 })
            .addTo(state.map)
            .bindPopup(popupContent(lastPos.accuracy));
    } else {
        marker.setLatLng(latlng);
        marker.setPopupContent(popupContent(lastPos.accuracy));
        accuracyCircle.setLatLng(latlng);
        accuracyCircle.setRadius(lastPos.accuracy);
    }

    // Aktiv-Zustand wie beim gewählten Kartenlayer: blau, sobald
    // ein Standort vorliegt und der Button etwas tut.
    document.getElementById('locateMeBtn').classList.add('active');
}

function focusPosition() {
    if (!lastPos) return;
    if (lastPos.accuracy > 1000) {
        state.map.fitBounds(accuracyCircle.getBounds());
    } else {
        state.map.setView([lastPos.lat, lastPos.lng], 13);
    }
    marker.openPopup();
}

// =============================================================
// Ortung: watchPosition mit Nachbessern bis genau genug
// =============================================================
function stopLocating() {
    if (watchId !== null) navigator.geolocation.clearWatch(watchId);
    watchId = null;
    clearTimeout(stopTimer);
    stopTimer = null;
}

function onPosition(position) {
    const { latitude, longitude, accuracy } = position.coords;
    const now = Date.now();

    const better = !lastPos
        || accuracy <= lastPos.accuracy
        || now - lastPos.time > STALE_MS;
    if (better) {
        lastPos = { lat: latitude, lng: longitude, accuracy, time: now };
        renderPosition();
        if (centerOnFix) {
            centerOnFix = false;
            focusPosition();
        } else if (marker.isPopupOpen()) {
            marker.openPopup(); // Popup an neue Position mitziehen
        }
    }

    if (accuracy <= GOOD_ACCURACY_M) stopLocating();
}

function onError(error) {
    // Liegt schon eine Position vor, Fehler beim Nachbessern ignorieren.
    if (lastPos) { stopLocating(); return; }
    stopLocating();
    // Beim automatischen Start keine Dauer-Meldung, wenn der
    // Nutzer den Zugriff im Browser bewusst blockiert hat.
    if (!userTriggered && error.code === 1) return;
    showLocationToast(errorMessage(error.code));
}

function startLocating(byClick) {
    if (!navigator.geolocation) {
        if (byClick) showLocationToast('Dein Browser unterstützt keine Standortabfrage.');
        return;
    }
    if (!window.isSecureContext) {
        if (byClick) showLocationToast('Die Standortabfrage funktioniert nur über eine sichere Verbindung (HTTPS).');
        return;
    }
    if (watchId !== null) return; // läuft bereits

    userTriggered = byClick;
    centerOnFix   = byClick;
    watchId   = navigator.geolocation.watchPosition(onPosition, onError, GEO_OPTIONS);
    stopTimer = setTimeout(stopLocating, WATCH_MAX_MS);
}

// =============================================================
// Einstieg: Button, Einwilligungs-Modal, Auto-Start
// =============================================================
export function initLocationRequest() {
    const btn     = document.getElementById('locateMeBtn');
    const modalEl = document.getElementById('locationModal');
    if (!btn || !modalEl) return;
    const modal = new bootstrap.Modal(modalEl, { backdrop: 'static' });

    // Modal-Buttons einmalig binden (sammeln sich so nicht an)
    document.getElementById('locationAllowBtn').addEventListener('click', () => {
        setLocationCookie('granted');
        modal.hide();
        track('karte:standort', { entscheidung: 'erlaubt' });
        startLocating(true);
    });
    document.getElementById('locationDenyBtn').addEventListener('click', () => {
        setLocationCookie('denied');
        modal.hide();
        track('karte:standort', { entscheidung: 'abgelehnt' });
    });

    // Ein einziger Button-Listener für alle Zustände
    btn.addEventListener('click', () => {
        if (lastPos) {
            focusPosition();
            // Ältere Position im Hintergrund auffrischen
            if (Date.now() - lastPos.time > STALE_MS) startLocating(false);
            return;
        }
        if (getLocationCookie() === 'granted') {
            startLocating(true);
            return;
        }
        modal.show();
    });

    const consent = getLocationCookie();
    if (consent === 'granted') {
        startLocating(false);
    } else if (!consent) {
        // Erstbesuch (kein Cookie): Modal nach 800 ms automatisch zeigen
        setTimeout(() => modal.show(), 800);
    }
}

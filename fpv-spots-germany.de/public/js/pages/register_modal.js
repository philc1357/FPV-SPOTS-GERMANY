// =============================================================
// Registrierungs-Modal
// Ausgelagert aus public/includes/register_modal.php (CSP: keine Inline-Skripte).
// Wird an derselben Stelle wie zuvor synchron geladen, d. h. das
// darüberliegende HTML ist beim Ausführen bereits vorhanden.
// =============================================================
(function () {
    var params = new URLSearchParams(window.location.search);
    if (params.get('showRegister') === '1') {
        document.addEventListener('DOMContentLoaded', function () {
            var el = document.getElementById('registerModal');
            if (el && window.bootstrap) {
                new bootstrap.Modal(el).show();
            }
            params.delete('showRegister');
            var qs = params.toString();
            var url = window.location.pathname + (qs ? '?' + qs : '') + window.location.hash;
            window.history.replaceState({}, '', url);
        });
    }

    // ── Reichweitenmessung ──────────────────────────────────
    // Meldet das Oeffnen des Modals (Anfang des Registrierungs-
    // Trichters, Ende: PRG-Marker ?ok=registrierung). Das Skript
    // laeuft synchron nach dem Modal-HTML, das Element existiert.
    var modalEl = document.getElementById('registerModal');
    if (modalEl) {
        modalEl.addEventListener('show.bs.modal', function () {
            if (typeof window.fpvTrack === 'function') window.fpvTrack('konto:registrierung_start');
        });
    }
})();

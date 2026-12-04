// =============================================================
// Spot bearbeiten
// Ausgelagert aus public/php/spots/edit_spot.php (CSP: keine Inline-Skripte).
// Wird an derselben Stelle wie zuvor synchron geladen, d. h. das
// darüberliegende HTML ist beim Ausführen bereits vorhanden.
// =============================================================
// -------------------------------------------------------------
// Mehrfachauswahl-Dropdowns (Coptergröße, Merkmale)
//
// Button-Text = gewählte Werte, sonst data-placeholder. Nach einem
// form.reset() wird der Text ebenfalls zurückgesetzt (das reset-Event
// feuert vor dem Zurücksetzen, daher setTimeout).
// -------------------------------------------------------------
(function () {
    document.querySelectorAll('[data-multi-select]').forEach(function (dd) {
        var btn    = dd.querySelector('[data-placeholder]');
        var checks = dd.querySelectorAll('input[type="checkbox"]');
        if (!btn) return;
        function update() {
            var selected = Array.from(checks).filter(function (c) { return c.checked; }).map(function (c) { return c.value; });
            btn.textContent = selected.length ? selected.join(', ') : btn.dataset.placeholder;
        }
        checks.forEach(function (cb) { cb.addEventListener('change', update); });
        var form = dd.closest('form');
        if (form) form.addEventListener('reset', function () { setTimeout(update, 0); });
    });
})();
// =============================================================
// Dynamisches Hinzufügen/Entfernen von YouTube-Video-Zeilen
// =============================================================
(function () {
    var container = document.getElementById('videoLinksContainer');
    var addBtn    = document.getElementById('addVideoLinkBtn');
    if (!container || !addBtn) return;
    // Limit kommt vom Server: Gesamtlimit minus Videos anderer Nutzer
    var MAX_VIDEOS = parseInt(container.dataset.maxVideos || '10', 10);
    if (isNaN(MAX_VIDEOS) || MAX_VIDEOS < 0) MAX_VIDEOS = 0;

    function rowCount() {
        return container.querySelectorAll('.video-link-row').length;
    }
    function updateAddBtn() {
        addBtn.disabled = rowCount() >= MAX_VIDEOS;
    }
    addBtn.addEventListener('click', function () {
        if (rowCount() >= MAX_VIDEOS) return;
        var template = container.querySelector('.video-link-row');
        var clone = template.cloneNode(true);
        clone.querySelectorAll('input').forEach(function (inp) { inp.value = ''; });
        container.appendChild(clone);
        updateAddBtn();
    });
    container.addEventListener('click', function (e) {
        var btn = e.target.closest('.video-remove');
        if (!btn) return;
        var row = btn.closest('.video-link-row');
        if (!row) return;
        if (rowCount() > 1) {
            row.remove();
        } else {
            row.querySelectorAll('input').forEach(function (inp) { inp.value = ''; });
        }
        updateAddBtn();
    });
    updateAddBtn();
})();

document.getElementById('editParkingUnknown').addEventListener('change', function () {
    var ta = document.getElementById('editParkingInfo');
    if (this.checked) {
        ta.disabled = true;
        ta.value = '';
    } else {
        ta.disabled = false;
        ta.focus();
    }
});

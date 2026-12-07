// =============================================================
// FPV Spots Germany – PWA: Service Worker + Install-Prompt
// =============================================================
(function () {
    'use strict';

    // ── Service Worker registrieren ─────────────────────────
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('/sw.js', { scope: '/' })
            .then(handleSWRegistration)
            .catch(function (err) {
                console.error('SW Registrierung fehlgeschlagen:', err);
            });

        // sw.js ruft skipWaiting() bereits automatisch beim Install auf,
        // uebernimmt die Seite also ohne Klick auf den Update-Banner. Ohne
        // Reload liefe die schon offene Seite aber weiter mit den alten,
        // bereits geladenen Assets – deshalb hier neu laden, sobald der
        // neue SW tatsaechlich die Kontrolle uebernimmt. Guard verhindert
        // eine Reload-Schleife, falls das Event mehrfach feuert.
        var swRefreshing = false;
        navigator.serviceWorker.addEventListener('controllerchange', function () {
            if (swRefreshing) return;
            swRefreshing = true;
            location.reload();
        });
    }

    // ── Kontowechsel erkennen ───────────────────────────────
    // Der Service Worker leert seinen API-Cache (Kartendaten inkl.
    // Mitglieder- und privater Spots) nur bei Login-/Logout-Formularen.
    // Laeuft eine Session einfach ab oder wechselt das Konto auf anderem
    // Weg, merkt das nur die Seite: app-user-id weicht vom zuletzt
    // gesehenen Wert ab (auch beim ersten Besuch) -> Cache leeren lassen.
    (function () {
        var uidMeta = document.querySelector('meta[name="app-user-id"]');
        if (!uidMeta || !('serviceWorker' in navigator)) return;
        var uid = uidMeta.getAttribute('content') || '0';
        var last = null;
        try { last = localStorage.getItem('fpv-sw-uid'); } catch (e) { /* Privatmodus */ }
        if (last === uid) return;
        navigator.serviceWorker.ready.then(function (reg) {
            if (reg.active) reg.active.postMessage({ type: 'CLEAR_USER_CACHES' });
            try { localStorage.setItem('fpv-sw-uid', uid); } catch (e) { /* Privatmodus */ }
        });
    })();

    // ── SW Update-Erkennung ─────────────────────────────────
    function handleSWRegistration(reg) {
        reg.addEventListener('updatefound', function () {
            var newWorker = reg.installing;
            newWorker.addEventListener('statechange', function () {
                if (newWorker.state === 'installed' && navigator.serviceWorker.controller) {
                    showUpdateBanner();
                }
            });
        });
    }

    // ── iOS-Hinweis (Safari erkennen, noch nicht installiert) ──
    var isIos = /iphone|ipad|ipod/i.test(navigator.userAgent);
    var isInStandaloneMode = ('standalone' in navigator) && navigator.standalone;

    if (isIos && !isInStandaloneMode) {
        var iosDismissed = localStorage.getItem('pwa-ios-dismissed');
        if (!iosDismissed || Date.now() - parseInt(iosDismissed, 10) > 30 * 24 * 60 * 60 * 1000) {
            setTimeout(showIosBanner, 3000);
        }
    }

    function showIosBanner() {
        var banner = document.getElementById('pwaIosBanner');
        if (banner) banner.classList.remove('d-none');
    }

    document.addEventListener('click', function (e) {
        if (e.target.closest('#pwaIosDismiss')) {
            localStorage.setItem('pwa-ios-dismissed', Date.now().toString());
            var banner = document.getElementById('pwaIosBanner');
            if (banner) banner.classList.add('d-none');
        }
    });

    // ── Install-Prompt ──────────────────────────────────────
    var deferredPrompt = null;

    window.addEventListener('beforeinstallprompt', function (e) {
        e.preventDefault();
        deferredPrompt = e;

        // Nicht anzeigen, wenn innerhalb der letzten 30 Tage abgelehnt
        var dismissed = localStorage.getItem('pwa-install-dismissed');
        if (dismissed && Date.now() - parseInt(dismissed, 10) < 30 * 24 * 60 * 60 * 1000) {
            return;
        }

        showInstallBanner();
    });

    window.addEventListener('appinstalled', function () {
        // Reichweitenmessung; fpvTrack fehlt, wenn nicht gemessen wird
        if (typeof window.fpvTrack === 'function') window.fpvTrack('pwa:installiert');
        hideInstallBanner();
        deferredPrompt = null;
    });

    // ── Install-Banner ──────────────────────────────────────
    function showInstallBanner() {
        var banner = document.getElementById('pwaInstallBanner');
        if (banner) banner.classList.remove('d-none');
    }

    function hideInstallBanner() {
        var banner = document.getElementById('pwaInstallBanner');
        if (banner) banner.classList.add('d-none');
    }

    // Install-Button
    document.addEventListener('click', function (e) {
        if (e.target.closest('#pwaInstallBtn')) {
            if (!deferredPrompt) return;
            deferredPrompt.prompt();
            deferredPrompt.userChoice.then(function (result) {
                if (result.outcome === 'dismissed') {
                    localStorage.setItem('pwa-install-dismissed', Date.now().toString());
                }
                deferredPrompt = null;
                hideInstallBanner();
            });
        }

        if (e.target.closest('#pwaInstallDismiss')) {
            localStorage.setItem('pwa-install-dismissed', Date.now().toString());
            hideInstallBanner();
        }

        if (e.target.closest('#pwaUpdateBtn')) {
            if (navigator.serviceWorker.controller) {
                navigator.serviceWorker.controller.postMessage('SKIP_WAITING');
            }
            location.reload();
        }
    });

    // ── Update-Banner ───────────────────────────────────────
    function showUpdateBanner() {
        var banner = document.getElementById('pwaUpdateBanner');
        if (banner) banner.classList.remove('d-none');
    }
})();

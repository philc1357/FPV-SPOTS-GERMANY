# FPV Spots Germany

Community-Plattform zum Teilen und Bewerten von FPV-Drohnen-Flugspots in Deutschland. Nutzer können Spots auf einer interaktiven Karte eintragen, bewerten, kommentieren, Fotos hochladen und sich per Direktnachricht austauschen.

## Tech-Stack

| Komponente | Technologie |
|------------|-------------|
| Backend | PHP 8.2 mit PDO (MySQL/MariaDB) |
| Frontend | Bootstrap 5.3, Leaflet 1.9 |
| Kartenkacheln | OpenStreetMap (Standard), Esri World Imagery (Satellit) |
| Abhängigkeiten | Composer (`vlucas/phpdotenv`) |
| E-Mail | PHPMailer 6 via SMTP/SSL |
| PWA | Service Worker, Web App Manifest |
| Webserver | Apache 2.4 mit mod_rewrite + mod_headers |

## Systemanforderungen

- PHP 7.4 oder neuer (empfohlen: 8.1+)
- MySQL 5.7+ oder MariaDB 10.3+
- Apache 2.4 mit aktivierten Modulen: `mod_rewrite`, `mod_headers`
- Composer (für `vlucas/phpdotenv`)
- HTTPS-Zertifikat (HTTPS-Redirect ist in `.htaccess` aktiv)

## Setup

### 1. Repository klonen

```bash
git clone https://github.com/philc1357/fpv-spots-germany.git
cd fpv-spots-germany
```

### 2. Composer-Abhängigkeiten installieren

```bash
composer install
```

### 3. `.env`-Datei anlegen

Im Projekt-Root (neben `composer.json`) eine `.env`-Datei mit folgenden Werten anlegen:

```env
DB_HOST=localhost
DB_NAME=fpv_spots
DB_USER=dbuser
DB_PASS=dbpassword
SMTP_HOST=mail.example.com
SMTP_USER=noreply@example.com
SMTP_PASS=smtppassword

# Reichweitenmessung (siehe Abschnitt "Reichweitenmessung (Umami)")
APP_BASE_URL=https://fpv-spots-germany.de
UMAMI_ENABLED=1
UMAMI_WEBSITE_ID=00000000-0000-0000-0000-000000000000
UMAMI_SCRIPT_URL=https://cloud.umami.is/script.js
UMAMI_COLLECT_HOST=https://gateway.umami.is
UMAMI_IP_MODE=truncate

# Discord-Webhook für "Neuer Spot angelegt" (leer = abgeschaltet)
DISCORD_WEBHOOK_URL=https://discord.com/api/webhooks/<id>/<token>
```

`DISCORD_WEBHOOK_URL` kündigt neue **öffentliche** und **Mitglieder**-Spots (Formular und
`POST /api/spots.php`) als Embed im Community-Discord an (`private/php/core/discord.php`).
Öffentliche Spots verlinken das Titelbild, Discord holt es über den Bild-Torwächter. Der
gibt Discord bei Mitglieder-Spots eine 404, deshalb lädt der Server dort das Thumbnail
(Rückfall: JPEG-Original bis 8 MB) als Anhang mit hoch (`multipart/form-data`,
`attachment://spot.jpg`). Mitglieder-Spots erscheinen blau, mit dem Titel
„🔒 Neuer Mitglieder-Spot“ und dem Feld „🔒 Nur für Mitglieder“ als erstem Feld.
Private Spots („Nur ich“) werden nie gepostet.

Gepostet wird mit `?wait=true`. Nach einem erfolgreichen Post stehen
`spots.discord_announced_at` und `spots.discord_message_id`. Beim Bearbeiten (Formular und
`PUT /api/spot.php`) gleicht `discord_sync_visibility()` ab:

| Wechsel | Discord |
|---|---|
| → „Nur ich“ | Nachricht per `DELETE …/messages/<id>` löschen, beide Spalten leeren |
| „Nur ich“ → Mitglieder/öffentlich | neu posten |
| öffentlich ↔ Mitglieder | Nachricht bleibt |

Ältere Ankündigungen ohne gespeicherte ID lassen sich nicht automatisch löschen; das
`error_log` nennt dann den Spot, die Nachricht muss von Hand weg. Der Versand ist "best
effort": Fehler landen nur im `error_log`. Links und Bilder nutzen `APP_BASE_URL`.

`APP_BASE_URL` ist die eigene Origin ohne Pfad. Sie wird bewusst **nicht** aus
`$_SERVER['HTTP_HOST']` abgeleitet: der Host-Header ist Nutzereingabe, und der
Sammel-Endpunkt vergleicht ihn gegen den Hostnamen im Messdatensatz.

### 4. Datenbank einrichten

```bash
mysql -u root -p fpv_spots < database_full.sql
```

### 5. Apache-Webroot

Den Apache-Webroot auf den Unterordner `fpv-spots-germany.de/` zeigen lassen:

```apache
DocumentRoot /pfad/zum/projekt/fpv-spots-germany.de
```

`AllowOverride All` muss für das Verzeichnis aktiv sein, damit `.htaccess` greift.

---

## Features

### Karte & Spots
- Interaktive Vollbild-Karte mit Spot-Markern (Leaflet + OpenStreetMap / Esri Satellit)
- Spot-Kategorien: Bando, Bauwerk, Steinbruch/Tagebau, Feld, Park & Spielplatz, Wald, Windpark, Berge & Aussicht, Sonstige (zentral in `private/php/core/spot_types.php`)
- Spot-Merkmale (optional, mehrere je Spot, Chips im Formular): 🚁 Geeignet für (Freestyle, Cinematic, Long Range, Racing), 🌳 Am Spot (Dive-Objekte, Enge Gaps, Bäume, Gebäude/Ruine, Freifläche, Indoor), ⚠️ Vorsicht (Wasser, viele Menschen, Straße/Bahn nah, Kamera/Security)
- 📍 Zugang (optional, je eine Einzelauswahl): Erlaubnis (frei/nötig/unklar), Lage (gut erreichbar/abgelegen), Beste Zeit (jederzeit/nur Wochenende/nur sonntags). Anzeige als Block „Spot-Infos“ im Karten-Panel, auf der Detailseite und im Discord-Embed
- Schwierigkeitsgrade: Anfänger, Mittel, Fortgeschritten, Profi
- Sichtbarkeit je Spot: Öffentlich, Nur Mitglieder (eingeloggte Nutzer) oder Nur ich (Ersteller); Admins sehen alle Spots. Zentrale Regel in `private/php/core/spot_visibility.php`, Marker-Symbol und Badge für nicht öffentliche Spots
- Coptergröße je Spot: Tinywhoop, 2–3 Zoll, 4–5 Zoll, 5+ Zoll
- Filterbare Kartenlegende (Typ, Schwierigkeit, Coptergröße, Sichtbarkeit für Eingeloggte, Merkmale – „Geeignet für“ = mind. eines, „Am Spot“ = alle, „Vorsicht“ = ausblenden – und Zugang – angehakte Werte ausblenden, ohne Angabe bleibt sichtbar; persistiert per Cookie)
- Standortanzeige (nur lokal im Browser, nicht gespeichert)
- Spot-Favoriten: Spots merken und im Dashboard abrufen

### Geozonen (DIPUL)
- Amtliche Drohnen-Geozonen der DFS als Karten-Overlay in 5 Gruppen: Luftverkehr, Naturschutz, Siedlung & Behörden, Infrastruktur, Temporäre Sperrungen
- Betriebsklassen-Umschalter (`u250` / `c1c2` / `a3`) steuert Rechtstexte, Pflichten-Checkliste und den 150-Meter-Abstandskreis der EU-Unterkategorie A3
- Serverseitiger Zonencheck je Spot über den DIPUL-WFS; Ergebnis auf der Detailseite unter „Darf ich hier fliegen?"
- Bewusst ohne grüne Freigabe: die günstigste Aussage lautet „keine Zone in unseren Daten gefunden"

### Spot-Detailseite
- Spot-Detailansicht mit Fotos, Bewertungen und Kommentaren
- Spot-Bearbeitung und -Löschung durch Eigentümer oder Admin
- Sternebewertungen (1–5) und Kommentarsystem (bearbeiten/löschen)
- Foto-Upload (JPG/PNG, max. 10 MB pro Bild, bis zu 10 Bilder auf einmal; ungültige Dateien werden einzeln übersprungen) — EXIF-Metadaten werden serverseitig entfernt
- Einzel-Foto-Löschen/-Drehen nur durch Uploader oder Admin (Spot-Eigentümer dürfen fremde Fotos nicht löschen)
- YouTube-Videos per Link (keine Uploads): jeder angemeldete Nutzer kann auf der Detailseite Videos ergänzen (max. 20 pro Spot, 10 pro Nutzer/Stunde); Entfernen nur durch den Hinzufügenden oder Admin. Im Bearbeiten-Formular verwaltet der Ersteller nur seine eigenen Videos
- Community-pflegbare Parkinformationen je Spot (jeder angemeldete Nutzer kann bearbeiten)
- Spot-Meldungen (Inhaltsverstöße an Admins melden: Kommentar, Foto, Spot-Info, Spot-Allgemein)

### Benutzer & Profil
- Benutzerverwaltung (Registrierung, Login, Profil)
- Benutzerdaten ändern: Benutzername, E-Mail-Adresse und Passwort mit Passwort-Bestätigung; Bio direkt im Dashboard (leer = löschen)
- E-Mail-Wechsel mit Bestätigungslink an die neue Adresse (24 h) und Rückgängig-Link an die alte (7 Tage)
- Benutzername: höchstens eine Änderung in 30 Tagen, geschützte Namen gesperrt, Hinweismail an die Kontoadresse
- Öffentliche Nutzerprofile mit optionaler Bio, Spot-Übersicht und `last_seen`-Anzeige
- Profilbild: Upload im Dashboard (JPG/PNG, max. 10 MB), Platzierung im Kreis per Ziehen/Zoomen; serverseitig zugeschnitten und als 256×256-JPEG neu kodiert. Anzeige im Dashboard, auf dem öffentlichen Profil und an Kommentaren (ohne Bild: Initialen), nicht vergrößerbar
- Privates Profil (Profil für andere Nutzer verbergen)
- „Angemeldet bleiben" via sicherem Remember-Me-Token (30 Tage gleitend, höchstens 90 Tage)
- Passwort-Reset per E-Mail (zeitlich begrenzte Tokens, 1 Stunde)
- Dashboard mit eigenen Spots und gemerkten Favoriten
- Direktnachrichten zwischen registrierten Nutzern (inkl. Benachrichtigungen)

### Community & Sonstiges
- Forum mit Beiträgen (Titel, Text, bis zu 4 Bilder), Kommentaren und einer Antwort-Ebene; Admin-Moderation
- Verbesserungsvorschläge mit Community-Voting (1 Vote pro Nutzer)
- Admin kann Vorschläge kommentieren – Autor erhält E-Mail- und In-App-Benachrichtigung
- Benachrichtigungs-System (neue Direktnachrichten, Vorschlag-Kommentare)
- Öffentlicher Changelog / Update-Feed (nur Admin kann Einträge erstellen)
- Community-Aktivitätsfeed („Neuigkeiten") – chronologische Übersicht der letzten 50 Ereignisse (neue Spots, Kommentare, Bewertungen) mit Tagesgruppierung (Heute/Gestern/Datum) und „Neu"-Hinweis im Header
- Open-Source-Hinweisseite mit Link zum GitHub-Repository
- Kontaktformular
- Nutzungsbedingungen mit Acceptance-Wall (neue Nutzer müssen aktiv zustimmen)
- Impressum und Datenschutzerklärung
- Progressive Web App (installierbar, offline-fähig)
- Cookiefreie Reichweitenmessung über einen First-Party-Proxy, mit Opt-out in der Datenschutzerklärung

---

## Projektstruktur

```
fpv-spots-germany.de/           ← Webroot (Apache DocumentRoot)
├── index.php                   ← Hauptseite (Vollbild-Karte)
├── manifest.json               ← PWA-Manifest
├── sw.js                       ← Service Worker
├── sitemap.xml
├── robots.txt
├── favicon.ico
├── offline.html                ← PWA-Offline-Fallback
│
├── public/
│   ├── css/
│   │   ├── map.css
│   │   ├── dashboard.css
│   │   ├── messages.css
│   │   ├── spot_detail.css
│   │   ├── updates.css
│   │   ├── kritik.css
│   │   ├── neuigkeiten.css
│   │   └── forum.css
│   ├── js/
│   │   ├── map.js              ← Karten- und AJAX-Logik
│   │   ├── pwa.js              ← PWA Install-Banner, Update-Trigger
│   │   ├── ui_actions.js       ← data-confirm / data-action / Bildfehler (Ersatz für Inline-Handler)
│   │   └── pages/              ← Seiten-JS (früher Inline-<script>, CSP ohne 'unsafe-inline')
│   ├── imgs/
│   │   ├── icons/              ← PWA-Icons (72px–512px)
│   │   └── logo.png
│   ├── html/errors/            ← Statische Fehlerseiten (login_empty, login_failed)
│   ├── uploads/imgs/           ← Spot-Uploads (randomisierte Dateinamen, EXIF entfernt)
│   ├── uploads/forum/          ← Forum-Uploads (randomisierte Dateinamen, EXIF entfernt)
│   ├── uploads/avatars/        ← Profilbilder (256×256-JPEG, randomisierte Dateinamen)
│   ├── includes/
│   │   ├── header.php
│   │   ├── login_modal.php
│   │   ├── register_modal.php
│   │   └── cookie_banner.php
│   └── php/
│       ├── api/
│       │   ├── spots.php       ← GET alle / POST neuen Spot
│       │   ├── spot.php        ← GET/PUT/DELETE Einzelspot
│       │   ├── messages.php    ← Direktnachrichten-API
│       │   ├── update_bio.php  ← Bio-Aktualisierung
│       │   ├── avatar.php      ← Profilbild hochladen/entfernen
│       │   └── save_legend.php ← Legende-Filter per Cookie speichern
│       ├── auth/
│       │   ├── login.php
│       │   ├── register.php
│       │   ├── forgot_password.php
│       │   └── reset_password.php
│       ├── account/
│       │   ├── dashboard.php
│       │   ├── profile.php
│       │   ├── messages.php
│       │   ├── change_username.php
│       │   ├── change_email.php
│       │   ├── confirm_email_change.php ← Link aus Bestätigungsmail (neue Adresse)
│       │   ├── revert_email_change.php  ← Rückgängig-Link (alte Adresse)
│       │   └── change_password.php
│       ├── spots/
│       │   ├── spot_detail.php
│       │   └── edit_spot.php
│       ├── community/
│       │   ├── kritik.php      ← Verbesserungsvorschläge mit Voting
│       │   ├── updates.php     ← Changelog
│       │   ├── neuigkeiten.php ← Community-Aktivitätsfeed (Spots, Kommentare, Bewertungen)
│       │   ├── forum.php       ← Forum-Übersicht und Beitragsdetail
│       │   ├── forum_edit.php  ← Forum-Beitrag bearbeiten
│       │   └── github.php      ← Open-Source-Hinweisseite (Link zum GitHub-Repo)
│       ├── contact/
│       │   ├── kontakt.php
│       │   ├── kontakt_erfolg.php
│       │   └── kontakt_error.php
│       └── legal/
│           ├── impressum.php
│           ├── datenschutz.php
│           ├── nutzungsbedingungen.php
│           └── terms_accept.php
│
└── private/
    ├── data/
    │   └── best1050.txt        ← Top-1050 Passwort-Blacklist
    ├── js/
    │   └── password_confirm.js ← Client-seitige Passwortbestätigung
    └── php/
        ├── core/
        │   ├── db.php          ← PDO-Verbindung via .env
        │   ├── session_init.php← Session-Cookie-Härtung
        │   ├── auth_check.php  ← Remember-Me Auto-Login, ToS-Wall
        │   ├── client_ip.php   ← Trusted-Proxy-fähige IP-Erkennung
        │   ├── spot_visibility.php ← Sichtbarkeitsregel für Spots (öffentlich/Mitglieder/privat)
        │   ├── password_blacklist.php ← Blacklist-Prüfung
        │   ├── mailer.php      ← Kontaktformular-Mailer
        │   ├── mailer_info.php ← Transaktionale Mailer (Passwort-Reset)
        │   └── image_utils.php ← EXIF-Stripping beim Bild-Upload (GD)
        ├── auth/
        │   ├── login_submit.php
        │   ├── logout_submit.php
        │   ├── register_submit.php
        │   ├── forgot_password_submit.php
        │   └── reset_password_submit.php
        ├── account/
        │   ├── change_username_submit.php
        │   ├── change_email_submit.php
        │   ├── confirm_email_change_submit.php
        │   ├── revert_email_change_submit.php
        │   └── change_password_submit.php
        ├── spots/
        │   ├── spot_submit.php
        │   ├── edit_spot_submit.php
        │   ├── delete_spot_submit.php
        │   ├── parking_info_submit.php
        │   ├── rate_submit.php
        │   ├── upload_submit.php
        │   ├── photo_delete_submit.php
        │   ├── video_add_submit.php
        │   ├── video_delete_submit.php
        │   └── favorite_submit.php
        ├── comments/
        │   ├── comment_submit.php
        │   ├── comment_edit_submit.php
        │   └── comment_delete_submit.php
        ├── contact/
        │   ├── kontakt_submit.php
        │   └── report_submit.php
        ├── suggestions/
        │   ├── suggestion_submit.php
        │   ├── suggestion_vote_submit.php
        │   ├── suggestion_delete_submit.php
        │   ├── suggestion_comment_submit.php
        │   └── suggestion_comment_delete_submit.php
        ├── forum/
        │   ├── forum_post_submit.php
        │   ├── forum_post_update_submit.php
        │   ├── forum_post_delete_submit.php
        │   ├── forum_comment_submit.php
        │   └── forum_comment_delete_submit.php
        ├── legal/
        │   └── terms_accept_submit.php
        ├── maintenance/
        │   ├── cleanup_orphan_images.php ← CLI-Wartungsskript
        │   └── refresh_spot_zones.php    ← CLI: DIPUL-Zonencheck nachholen (Cron)
        └── admin/
            └── update_submit.php
```

---

## URL-Routing (.htaccess)

Apache mod_rewrite mappt saubere URLs intern auf `public/php/` – Unterordner nach Bereich:

| Öffentliche URL | Interner Pfad |
|---|---|
| `/` | `index.php` |
| `/login.php` | `public/php/auth/login.php` |
| `/register.php` | `public/php/auth/register.php` |
| `/forgot_password.php` | `public/php/auth/forgot_password.php` |
| `/reset_password.php` | `public/php/auth/reset_password.php` |
| `/dashboard.php` | `public/php/account/dashboard.php` |
| `/profile.php` | `public/php/account/profile.php` |
| `/messages.php` | `public/php/account/messages.php` |
| `/change_username.php` | `public/php/account/change_username.php` |
| `/change_email.php` | `public/php/account/change_email.php` |
| `/confirm_email_change.php` | `public/php/account/confirm_email_change.php` |
| `/revert_email_change.php` | `public/php/account/revert_email_change.php` |
| `/change_password.php` | `public/php/account/change_password.php` |
| `/spot_detail.php` | `public/php/spots/spot_detail.php` |
| `/edit_spot.php` | `public/php/spots/edit_spot.php` |
| `/kritik.php` | `public/php/community/kritik.php` |
| `/updates.php` | `public/php/community/updates.php` |
| `/neuigkeiten.php` | `public/php/community/neuigkeiten.php` |
| `/forum.php` | `public/php/community/forum.php` |
| `/forum_edit.php` | `public/php/community/forum_edit.php` |
| `/github.php` | `public/php/community/github.php` |
| `/kontakt.php` | `public/php/contact/kontakt.php` |
| `/impressum.php` | `public/php/legal/impressum.php` |
| `/datenschutz.php` | `public/php/legal/datenschutz.php` |
| `/nutzungsbedingungen.php` | `public/php/legal/nutzungsbedingungen.php` |
| `/terms_accept.php` | `public/php/legal/terms_accept.php` |
| `/api/spots.php` | `public/php/api/spots.php` |
| `/api/spot.php` | `public/php/api/spot.php` |
| `/api/messages.php` | `public/php/api/messages.php` |
| `/api/update_bio.php` | `public/php/api/update_bio.php` |
| `/api/avatar.php` | `public/php/api/avatar.php` |

Direkte Aufrufe der internen Pfade (z. B. `/public/php/auth/login.php`) werden per 301 auf die saubere URL umgeleitet. HTTPS wird ebenfalls erzwungen.

---

## Datenbankschema

Das Schema (`database_raw.sql`, mit Daten `database_full.sql`) enthält folgende Tabellen:

| Tabelle | Beschreibung |
|---------|-------------|
| `users` | Benutzerkonten (username, email, password_hash, bio, avatar (Dateiname), admin-Flag, private-Flag, last_seen, terms_accepted_at, session_version) |
| `spots` | FPV-Spots mit Koordinaten, Typ, Schwierigkeit, Coptergröße, Merkmalen (`features`, SET), Zugang (`access_permission`, `access_location`, `best_time`, je ENUM, NULL = keine Angabe), Parkinformationen, Sichtbarkeit (`visibility`: public/members/private), `discord_announced_at`, `discord_message_id` und automatisch ermitteltem `bundesland` |
| `comments` | Kommentare zu Spots |
| `ratings` | Sternebewertungen (1 Bewertung pro Nutzer pro Spot) |
| `spot_images` | Hochgeladene Bilder, verknüpft mit Spot und Nutzer |
| `spot_reports` | Meldungen zu Spots (Inhaltsverstöße: Kommentar, Foto, Spot-Info, Spot-Allgemein) |
| `spot_favorites` | Gemerkte Spots je Nutzer (n:m, Composite PK) |
| `spot_zones` | Ergebnis des DIPUL-Zonenchecks je Spot (Layername + Zonenbezeichnung); `spots.zones_checked_at` trennt „keine Zone gefunden" von „nie geprüft" |
| `conversations` | Konversationen zwischen je zwei Nutzern (soft-delete per Nutzer) |
| `messages` | Einzelne Nachrichten einer Konversation (read_at-Timestamp) |
| `user_notifications` | Interne Benachrichtigungen (neue Nachricht, Vorschlag-Kommentar) |
| `remember_tokens` | Selector/Validator-Paare für „Angemeldet bleiben" |
| `password_reset_tokens` | Zeitlich begrenzte Tokens für Passwort-Reset per E-Mail (1 Stunde) |
| `email_change_tokens` | Selector/Validator-Tokens für den E-Mail-Wechsel: `confirm` (neue Adresse bestätigen, 24 h) und `revert` (alte Adresse wiederherstellen, 7 Tage) |
| `suggestions` | Verbesserungsvorschläge der Community |
| `suggestion_votes` | Votes auf Vorschläge (1 Vote pro Nutzer pro Vorschlag, Composite PK) |
| `forum_posts` | Forenbeiträge (Titel, Text, Autor, Erstellungszeitpunkt) |
| `forum_post_images` | Bilder zu Forenbeiträgen (max. 4 pro Beitrag) |
| `forum_comments` | Forenkommentare und -antworten (parent_id für Reply-Ebene) |
| `contact_requests` | Eingehende Kontaktformular-Nachrichten |
| `audit_logs` | Sicherheitsrelevante Aktionen mit User-ID und IP |
| `updates` | Changelog-Einträge (nur Admin kann erstellen) |

Alle Fremdschlüsselbeziehungen sind mit `ON DELETE CASCADE` bzw. `ON DELETE SET NULL` definiert. Koordinaten werden als `DECIMAL(10,7)` gespeichert. Alle Tabellen: `ENGINE=InnoDB`, `CHARSET=utf8mb4`, `COLLATE=utf8mb4_unicode_ci`.

---

## API-Endpunkte

Alle API-Endpunkte liegen unter `public/php/api/` und antworten mit `Content-Type: application/json`.

| Methode | Endpunkt | Auth | Beschreibung |
|---------|----------|------|-------------|
| `GET` | `/api/spots.php` | nein | Alle für den Aufrufer sichtbaren Spots laden |
| `POST` | `/api/spots.php` | ja + CSRF | Neuen Spot erstellen |
| `GET` | `/api/spot.php?id=X` | nein | Einzelnen Spot laden (nur wenn sichtbar, sonst 404) |
| `POST` + `_method=PUT` | `/api/spot.php?id=X` | ja + CSRF | Spot bearbeiten (Eigentümer/Admin) |
| `POST` + `_method=DELETE` | `/api/spot.php?id=X` | ja + CSRF | Spot löschen (Eigentümer/Admin) |
| `GET` | `/api/messages.php` | ja | Konversationen / Nachrichten abrufen, Polling |
| `POST` | `/api/messages.php` | ja + CSRF | Nachricht senden, Konversation löschen |
| `POST` | `/api/update_bio.php` | ja + CSRF | Profil-Bio aktualisieren |
| `POST` | `/api/avatar.php` | ja + CSRF | Profilbild hochladen (Datei + Ausschnitt) bzw. mit `_method=DELETE` entfernen; max. 10 Uploads/Stunde |
| `POST` | `/api/save_legend.php` | nein | Legendenfilter als Cookie speichern |
| `POST` | `/api/save_pilot_class.php` | nein | Betriebsklasse als Cookie speichern (JSON oder Form-POST) |
| `GET` | `/api/dipul_wms.php` | nein | Proxy für die DIPUL-Kacheln (WMS 1.3.0), liefert `image/png` |
| `POST` | `/api/send` | nein | Sammel-Proxy der Reichweitenmessung (`public/php/api/umami_send.php`) |

Da HTML-Formulare kein `PUT`/`DELETE` senden können, wird das `_method`-Override-Muster über `POST` verwendet.

---

## Geozonen (DIPUL)

Amtliche geografische Gebiete für unbemannte Luftfahrtsysteme, bezogen von der DFS
Deutsche Flugsicherung über die dipul-Geodienste.

| Datei | Rolle |
|-------|-------|
| `private/php/core/geozones.php` | **Einzige Quelle der Wahrheit**: Bündelzuordnung, Bewertungsmatrix, Pflichten-Checkliste, WFS-Abfrage, Persistenz |
| `public/php/api/dipul_wms.php` | Kachel-Proxy (WMS 1.3.0) mit Whitelist, Dateicache und Rate-Limit |
| `private/php/maintenance/refresh_spot_zones.php` | CLI: Zonencheck nachholen/auffrischen |

### Endpunkte

- WMS: `https://uas-betrieb.dfs.de/geoservices/dipul/wms` (34 Layer)
- WFS: `https://uas-betrieb.dfs.de/geoservices/dipul/wfs` (31 Feature-Typen)

Der WFS kennt `haengegleiter` und `modellflugplaetze` **nicht** – sie sind in `ZONE_RULES`
mit `'nur_karte' => true` markiert und werden vom Spot-Check übersprungen. Ohne diese
Markierung endet jede Abfrage im `ows:ExceptionReport` und der gesamte Check scheitert.

Der WFS lehnt BBOX-Abfragen über mehrere `typeNames` ab („Extracted invalid join sub-filter"),
deshalb ein Request pro Layer, parallel über `curl_multi`. Ein vollständiger Check dauert
rund 1–3 Sekunden.

### Kartenbündel

| Bündel | Inhalt | Cache-TTL |
|--------|--------|-----------|
| `luftverkehr` | Flughäfen, Flugplätze, Kontrollzonen, Flugbeschränkungsgebiete, Hängegleiter, Modellflugplätze | 24 h |
| `naturschutz` | Naturschutzgebiete, Nationalparks, Vogelschutzgebiete, FFH-Gebiete | 24 h |
| `siedlung` | Wohngrundstücke, Freibäder, Krankenhäuser, JVA, Behörden, Polizei, Militär u. a. | 24 h |
| `infrastruktur` | Autobahnen, Bundesstraßen, Bahn, Wasserstraßen, Strom, Kraftwerke, Industrie, Windkraft | 24 h |
| `temporaer` | Temporäre Betriebseinschränkungen | **10 min** |

`temporaer` ist bewusst ein eigenes Bündel: temporäre Einschränkungen ändern sich täglich.
Im großen Luftverkehrsbündel wären sie entweder veraltet oder würden das ganze Bündel
kurzlebig machen. Aus demselben Grund ist `/api/dipul_wms.php` im Service Worker
**network-only** – eine gecachte, nicht mehr gültige Sperrzone wäre ein Sicherheitsproblem.

### Overlay auf der Karte

Die fünf Bündel hängen in der Leaflet-Layer-Kontrolle (unten links). Sie haben
`minZoom: 9` – darunter deckt eine Kachel halbe Bundesländer ab, das ist weder lesbar
noch cachebar (die Zahl möglicher BBOXen explodiert bei jedem Schwenk). Leaflet graut
Einträge unterhalb ihres `minZoom` automatisch aus; damit das nicht nach einem Fehler
aussieht, trägt jeder Eintrag einen Tooltip und beim Aufklappen der Kontrolle erscheint
unten rechts der Hinweis „Geozonen erst ab Zoomstufe 9 – näher heranzoomen". Die Auswahl
überlebt Seitenwechsel in `sessionStorage` (`fpv_map_overlays`), analog `fpv_map_layer`.

Bei Betriebsklasse `a3` zeichnet die Karte zusätzlich den 150-m-Kreis um den geöffneten
Spot – sowohl beim Öffnen des Detail-Offcanvas als auch beim Aufruf über `/?spot=<id>`,
worauf der A3-Hinweis der Spot-Detailseite verlinkt (die Detailseite selbst hat keine
Karte).

### Betriebsklassen

| Schlüssel | Bedeutung | EU-Kategorie |
|-----------|-----------|--------------|
| `u250` | unter 250 g (Tinywhoop, 2–3 Zoll) | C0 bzw. Eigenbau < 250 g – A1 |
| `c1c2` | klassifiziert C1/C2 (Avata, Neo, Cinewhoop mit C-Label) | A1 bzw. A2 |
| `a3` | ab 250 g Eigenbau (5 Zoll, Freestyle, Cinelifter) | A3 – **Standard** |

Der Default ist bewusst `a3`, die strengste Annahme. Gespeichert im Cookie `pilot_class`.

**Wichtig – die 250-g-Grenze greift kürzer als erwartet:** Als Geozonen-Ausnahme taucht sie
nur in § 21h Abs. 3 Nr. 7 LuftVO (Wohngrundstücke) auf, und dort zusätzlich unter der
Bedingung, dass das Gerät keine optischen, akustischen oder Funksignale empfangen, übertragen
oder aufzeichnen kann. Ein FPV-Copter mit Kamera und VTX erfüllt das nie. Wo die 250 g
wirklich beißen, steht in keiner amtlichen Karte: die Unterkategorie **A3** verlangt 150 m
Abstand zu Wohn-, Gewerbe-, Industrie- und Erholungsgebieten. Deshalb der Radius-Kreis auf
der Karte statt eingefärbter Zonen.

### Geltungsbereich: nur Deutschland

DIPUL kennt ausschließlich deutsche Geozonen. Für einen Spot jenseits der Grenze
antwortet der WFS korrekt mit „nichts gefunden" – dort heißt das aber **keine Daten**,
nicht **keine Zone**. Genau diese Verwechslung wäre eine Fehlentwarnung, das einzige
echte Haftungsrisiko dieses Features. `point_in_dipul_area()` prüft deshalb vorab gegen
eine grobe Bounding-Box (`DIPUL_BBOX_DE`, lat 47,2–55,1 / lon 5,8–15,1):

- `refresh_spot_zones()` überspringt den WFS-Call, markiert den Spot aber als geprüft,
  damit der Cron ihn nicht endlos erneut anfasst
- `spot_detail.php` zeigt den eigenen Zustand **„Außerhalb Deutschlands"** statt
  „Keine Zone gefunden"

Die Box grenzt die Nachbarländer bewusst nicht sauber ab: ein grenznaher Spot soll
lieber geprüft werden, als fälschlich als „keine Daten" zu gelten.

Damit kennt die Detailseite vier Zustände – **kein** davon ist eine grüne Freigabe:

| Zustand | Bedeutung |
|---|---|
| Außerhalb Deutschlands | DIPUL deckt den Spot nicht ab, keine Aussage möglich |
| Noch nicht geprüft (`zones_checked_at IS NULL`) | Check steht aus oder ist fehlgeschlagen – ausdrücklich keine Entwarnung |
| Keine Zone gefunden | Im 150-m-Umkreis liegt keine der geprüften Zonen, Stand mit Datum |
| n Zone(n) | Liste mit Ampel, Rechtsgrundlage und dipul.de-Link |

### Kachel-Cache

Verzeichnis `private/data/dipul_cache/` (gitignored, wird zur Laufzeit angelegt),
zweistufig geshardet, Größenlimit 500 MB, probabilistische Bereinigung. Rate-Limit
800 Cache-Misses pro Stunde und IP über Dateizähler unter `_rate/` – bewusst **nicht**
über `audit_logs`: eine einzige Kartenansicht erzeugt dutzende Kachel-Requests und
würde die DSGVO-relevante Audit-Tabelle fluten und forensisch entwerten.

Zwei Arten von Fehlerantworten:

| Fall | Antwort | Warum |
|---|---|---|
| Betriebsstörung – DFS-Timeout, 5xx, Rate-Limit, Zoom < 8 | transparentes 1×1-PNG, **HTTP 200** | Ein 5xx ließe Leaflet kaputte Kacheln zeichnen oder endlos nachladen; die Karte muss auch ohne Geozonen benutzbar bleiben |
| Ungültige Anfrage – unbekanntes Bündel, kaputte BBOX, fremdes CRS, falsche Kachelgröße | **HTTP 400**, `text/plain` | Solche Requests kann Leaflet gar nicht erzeugen, sie stammen immer von Hand. Der Grund steht nur im `error_log`, nie in der Antwort |

Die Validierung läuft vollständig **vor** dem Upstream-Call – eine ungültige Anfrage
erreicht die DFS nie.

### Wartung

```bash
# Zonencheck nachholen (nie geprüft) bzw. auffrischen (älter als 30 Tage)
php fpv-spots-germany.de/private/php/maintenance/refresh_spot_zones.php
php fpv-spots-germany.de/private/php/maintenance/refresh_spot_zones.php --limit=50

# Cron, täglich 04:20
20 4 * * * php /pfad/zu/fpv-spots-germany.de/private/php/maintenance/refresh_spot_zones.php
```

Pro Lauf werden standardmäßig 20 Spots geprüft (max. 200 per `--limit`), mit 0,5 s Pause
dazwischen, um die Behördenschnittstelle nicht zu belasten.

### Schema-Migration

```sql
ALTER TABLE `spots` ADD COLUMN `zones_checked_at` datetime DEFAULT NULL;

CREATE TABLE `spot_zones` (
  `id`         int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `spot_id`    int(10) UNSIGNED NOT NULL,
  `zone_type`  varchar(64)  NOT NULL,
  `zone_name`  varchar(255) NOT NULL DEFAULT '',
  `checked_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `spot_zone` (`spot_id`,`zone_type`,`zone_name`),
  CONSTRAINT `fk_spot_zones_spot` FOREIGN KEY (`spot_id`) REFERENCES `spots` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
```

### Lizenz und Haftung

Lizenz der Geodaten: **CC BY-ND 4.0**. Die Kacheln werden byteweise unverändert
durchgereicht – kein Umrendern, kein Umfärben. Das ist Lizenzbedingung, nicht Bequemlichkeit.
Pflichtangabe: **„Quelle Geodaten: DFS, BKG"**.

Es gibt bewusst **keine grüne Freigabe**. Die günstigste Aussage lautet „keine Zone in
unseren Daten gefunden – bitte trotzdem auf dipul.de und im NOTAM prüfen". `zones_checked_at
IS NULL` wird als „noch nicht geprüft" angezeigt, niemals als Entwarnung: eine
Fehlentwarnung ist das einzige echte Haftungsrisiko dieses Features.

---

## Bundesland je Spot

Jeder Spot bekommt beim Anlegen automatisch sein Bundesland zugeordnet – Grundlage für
Landingpages je Bundesland. Reverse-Geocoding über **Nominatim** (OpenStreetMap, ODbL),
dieselbe Datenbasis wie die Kartenkacheln, kein API-Key nötig.

Modul: `private/php/core/bundesland.php`. Eingehängt in beide Wege, auf denen ein Spot
entsteht: `private/php/spots/spot_submit.php` (Formular) und `public/php/api/spots.php`
(`POST /api/spots.php`).

**Warum der ISO-Code und nicht `address.state`:** Für die Stadtstaaten **Berlin und
Hamburg** liefert Nominatim kein `state`-Feld, nur `city`. Ausgewertet wird deshalb
`ISO3166-2-lvl4` (`DE-BE`, `DE-HH`, …) gegen eine feste 16er-Whitelist; `address.state`
ist nur noch Rückfallebene. Vor jedem Request filtert die Deutschland-Bounding-Box aus
`geozones.php` Auslandskoordinaten heraus.

Drei Zustände, analog zum Zonencheck:

| Zustand | Bedeutung |
|---|---|
| `bundesland` gesetzt | Zugeordnet |
| `bundesland IS NULL`, `bundesland_checked_at` gesetzt | Geprüft, liegt außerhalb Deutschlands |
| beide `NULL` | Nie geprüft – Nominatim war beim Anlegen nicht erreichbar |

### Wartung

```bash
# Bundesland für Spots nachtragen, bei denen es noch fehlt
docker compose exec web php fpv-spots-germany.de/private/php/maintenance/refresh_spot_bundesland.php
docker compose exec web php fpv-spots-germany.de/private/php/maintenance/refresh_spot_bundesland.php --limit=5
```

Bewusst **kein Cron**: Anders als DIPUL-Zonen wechselt ein Spot nie das Bundesland – das
Skript ist ein Nachtrag, keine Auffrischung. Pro Lauf 100 Spots (max. 200 per `--limit`),
mit 1,1 s Pause dazwischen, weil Nominatims Nutzungsrichtlinie höchstens 1 Anfrage pro
Sekunde erlaubt und einen identifizierenden User-Agent mit Kontakt verlangt.

### Schema-Migration

```sql
ALTER TABLE `spots`
  ADD COLUMN `bundesland` varchar(30) DEFAULT NULL AFTER `zones_checked_at`,
  ADD COLUMN `bundesland_checked_at` datetime DEFAULT NULL AFTER `bundesland`,
  ADD KEY `idx_spots_bundesland` (`bundesland`,`visibility`);
```

---

## Spot-Merkmale

Zentral definiert in `private/php/core/spot_types.php`: `SPOT_FEATURE_GROUPS` (Titel, Emoji,
Filterlogik `any`/`all`/`none`, Cookie-Name), `SPOT_FEATURES` (Merkmal → Gruppe) und
`SPOT_ACCESS` (Zugang-Spalten mit Werten). Das JS bekommt alles über `spot_types_json()`
(Meta-Tag `app-spot-types`) und pflegt keine eigenen Listen.

Alle Merkmale liegen in einer SET-Spalte `features`, die Gruppe ergibt sich aus
`SPOT_FEATURES`. Die drei Zugang-Felder sind eigene ENUM-Spalten, weil sie Einzelauswahl sind.

### Schema-Migration (06.12.2026, Merkmale v2)

Skript `migration_2026-12-06_spot_merkmale.sql` im Repo-Root (gitignored). Ablauf auf
Produktion: **Teil A → Code hochladen → sofort Teil B.**

- **Teil A** erweitert das SET um die neuen Werte (ohne `Enge Gaps` – die Collation
  `utf8mb4_general_ci` ist case-insensitiv, das wäre ein Duplikat von `enge Gaps`) und legt
  `access_permission`, `access_location`, `best_time` an.
- **Teil B** überträgt `abgelegen` → Lage, `nur sonntags` → Beste Zeit, benennt `Dives` →
  `Dive-Objekte` und `Straße/Autobahn nah` → `Straße/Bahn nah` um, streicht `Full-Send` und
  setzt danach die Endmenge des SET (dabei wird `enge Gaps` zu `Enge Gaps`).

Die Legenden-Cookies `legend_feat_req`/`legend_feat_hide` werden von `save_legend.php`
gelöscht und durch `legend_feat_suited`, `legend_feat_onsite`, `legend_feat_warn` und
`legend_access_hide` ersetzt.

---

## Progressive Web App (PWA)

Die App ist vollständig als PWA ausgebaut:

- **Installierbar** auf Android, iOS (via „Zum Startbildschirm") und Desktop
- **Offline-fähig** dank Service Worker (`sw.js`) mit vier Caching-Strategien:
  - **Cache-first** – statische Assets und CDN-Ressourcen (Bootstrap, Leaflet)
  - **Network-first mit Cache-Fallback** – API-Aufrufe
  - **Stale-while-revalidate** – OpenStreetMap-Kartenkacheln (max. 200 Einträge)
  - **Navigation mit Offline-Fallback** – PHP-Seiten → `offline.html`
- **Automatische Update-Erkennung** mit Hinweis-Banner und `SKIP_WAITING`-Trigger
- **Icons** in 8 Größen (72px bis 512px), inkl. maskable Icons
- **Service Worker** wird mit `Cache-Control: no-cache` ausgeliefert, sodass Updates sofort greifen

---

## Reichweitenmessung (Umami)

Gemessen wird mit **Umami Cloud** (EU-Region), eingebunden als **First-Party-Proxy**:
Skript und Datenendpunkt liegen auf der eigenen Domain, der Browser des Besuchers
baut nie eine Verbindung zum Anbieter auf.

```
Browser  ->  /public/js/umami.js      gepinnte Kopie des Trackers
Browser  ->  /api/send                eigener Sammel-Proxy
Proxy    ->  UMAMI_COLLECT_HOST       gateway.umami.is
```

Gründe – dieselben wie beim DIPUL-Kachelproxy:

1. Die CSP bleibt bei `default-src 'self'`; ein Skript von `cloud.umami.is` würde
   an `script-src` scheitern und sein `POST` zusätzlich an `connect-src`.
2. Die Besucher-IP erreicht den Anbieter nie unverkürzt.
3. Filterlisten kennen `cloud.umami.is` und `gateway.umami.is`, aber nicht
   `/public/js/umami.js` – die Zahlen bleiben vollständiger.

### Beteiligte Dateien

| Datei | Zweck |
|---|---|
| `public/includes/head_assets.php` | Bindet die Tags ein (`umami_script_tag()`, `umami_event_tag()`) – fehlt dieser Block, zählt Umami 0 Besucher |
| `private/php/core/analytics.php` | Konfiguration, Abschaltlogik, Script-Tags, PRG-Marker |
| `public/php/api/umami_send.php` | Sammel-Proxy mit Missbrauchsschutz |
| `public/js/umami.js` | Gepinnte Kopie des Trackers (nicht selbst bearbeiten) |
| `public/js/analytics.js` | Ereignis-Wrapper `window.fpvTrack`, PRG-Marker, Offline-Erkennung |
| `private/php/legal/analytics_optout.php` | Setzt bzw. löscht das Opt-out-Cookie (Formular: Datenschutz 16e) |
| `public/js/map/util.js` | `track()` für die Karten-Module (ruft `window.fpvTrack`) |
| `private/php/maintenance/update_umami_script.php` | Holt eine neue Version des Trackers |

### Abschaltgründe

`umami_enabled()` liefert `false` – und damit wird **serverseitig gar kein
Script-Tag gerendert** – bei: CLI-Aufruf, `UMAMI_ENABLED != 1`, ungültiger
Konfiguration, gesetztem Cookie `analytics_optout`, `DNT: 1` bzw. `Sec-GPC: 1`,
Admin-Session und auf der Admin-Subdomain `x.`.

### Ereignisse

Namensschema `bereich:aktion`. Einfache Klicks kann der Tracker selbst über
`data-umami-event="name"` im Markup erfassen; `analytics.js` deckt ab, was ein
Attribut nicht abbildet.

| Gruppe | Ereignisse |
|---|---|
| Spot | `spot:erstellt`, `spot:detail`, `spot:bewertet`, `spot:kommentiert`, `spot:bild` |
| Karte | `karte:layer`, `karte:filter`, `karte:geozonen`, `karte:standort`, `karte:wetter` |
| Konto | `konto:registrierung_start`, `konto:registrierung_ok`, `konto:login`, `konto:tos_ok`, `vorschlag:abgeschickt`, `kontakt:abgeschickt` |
| PWA | `pwa:installiert`, `pwa:offline` |

**Grenze:** keine personenbezogenen Ereignisdaten – keine Benutzernamen, keine
Nutzer-IDs, kein `umami.identify()`, keine Spot-Koordinaten. Öffentliche
Spot-IDs und Kategorien sind zulässig.

Serverseitige Erfolge (Registrierung, Spot-Anlage, Kommentar …) enden im
PRG-Muster mit einem Redirect – dort läuft kein JavaScript. Das Redirect-Ziel
bekommt deshalb über `umami_prg_marker()` ein `?ok=<marker>`; `analytics.js`
übersetzt den Marker gegen eine Whitelist in ein Ereignis und entfernt ihn per
`history.replaceState()`. Weil das Tracker-Tag mit `data-exclude-search` läuft,
landet der Marker nicht in den erfassten URLs.

`data-performance` (Core Web Vitals) ist bewusst **nicht** gesetzt: es erzeugt
mehrere Ereignisse pro Seitenaufruf und würde das Monatskontingent aufzehren.

### Wartung

Der Tracker wird als Datei mitausgeliefert, nicht zur Laufzeit geholt. Umami hat
seine Endpunkte bereits unangekündigt verschoben (`analytics.eu.umami.is`
antwortet heute mit 404), deshalb halbjährlich prüfen:

```bash
php private/php/maintenance/update_umami_script.php          # nur prüfen (Hash/Diff)
php private/php/maintenance/update_umami_script.php --apply  # herunterladen und ersetzen
```

Nach einem Update: `ASSET_VERSION` und `CACHE_VERSION` anheben (siehe
`CLAUDE.md`) und im Umami-Dashboard prüfen, ob Echtzeitdaten ankommen.

> **`data-host-url` ist zwingend.** Im Tracker steht der Zielhost fest
> verdrahtet (`(x || "https://gateway.umami.is") + "/api/send"`). Ohne das
> Attribut sendet er *nicht* an den Origin, von dem er geladen wurde – der Proxy
> wäre wirkungslos und die CSP würde den Request blocken.

---

## Architektur

Die Anwendung folgt einem klassischen PHP-MVC-nahen Muster ohne Framework:

- **Rendering:** Server-Side Rendering (SSR) für alle HTML-Seiten
- **Karte:** Die Hauptseite rendert eine Vollbild-Leaflet-Karte. Spot-Daten werden beim Seitenload asynchron per `Fetch API` aus `/api/spots.php` geladen und als Marker eingetragen
- **Interaktion:** Karten-Klick öffnet ein Bootstrap-Offcanvas zum Spot erstellen. Marker-Klick öffnet ein weiteres Offcanvas mit der Spot-Vorschau
- **Direktnachrichten:** Polling-basiert via `/api/messages.php`; Gelesen-Status und Benachrichtigungen werden serverseitig verwaltet
- **Authentifizierungszustand:** Wird per `<meta name="app-logged-in">` und weiteren Meta-Tags sicher an JavaScript übergeben – kein direktes JavaScript-Cookie-Parsing
- **Legende:** Filtereinstellungen werden serverseitig aus einem Cookie gelesen und per AJAX-Aufruf an `save_legend.php` persistiert
- **Flash Messages:** Statusmeldungen nach Formular-Submissions werden als Session-Variable gesetzt und nach dem Redirect einmalig angezeigt (Post-Redirect-Get-Pattern)

### Seiten-Rendering-Muster

```
public/php/{bereich}/X.php
  └─ session_start()
  └─ require core/auth_check.php      (Remember-Me Auto-Login, ToS-Wall)
  └─ Daten via PDO laden
  └─ include header.php
  └─ HTML ausgeben mit htmlspecialchars()
```

### Formular-Submission-Muster

```
HTML-Formular (public/php/{bereich}/X.php)
  └─ POST an private/php/{bereich}/X_submit.php
      └─ CSRF prüfen → Auth prüfen → Input validieren
      └─ DB-Operation
      └─ Redirect mit Statuscode in URL
```

---

## Sicherheitskonzept

### HTTP Security Headers

Alle Antworten enthalten folgende Sicherheitsheader (gesetzt via `.htaccess`):

| Header | Wert |
|--------|------|
| `Strict-Transport-Security` | `max-age=31536000; includeSubDomains` (HSTS, 1 Jahr) |
| `Content-Security-Policy` | `default-src 'self'`; `script-src 'self'` **ohne** `'unsafe-inline'` (keine Inline-Skripte/-Handler); `object-src 'none'`, `base-uri 'self'`; Styles `'self'` + inline; Bilder von OSM, Esri und YouTube-Thumbnails |
| `X-Content-Type-Options` | `nosniff` |
| `X-Frame-Options` | `SAMEORIGIN` |
| `Referrer-Policy` | `strict-origin-when-cross-origin` |
| `Permissions-Policy` | `camera=(), microphone=(), geolocation=(self), payment=()` |

**Keine Inline-Skripte:** Seitenspezifisches JS liegt unter `public/js/pages/` und wird an derselben Stelle wie früher der Inline-Block per `<script src="<?= asset(...) ?>">` geladen. Statt `onclick=`/`onsubmit=`/`onerror=` gibt es data-Attribute, die `public/js/ui_actions.js` (über `foot_assets.php` auf jeder Seite) auswertet:

| Attribut | Wirkung |
|---|---|
| `data-confirm="Text"` | Formular/Button/Link erst nach Bestätigung |
| `data-action="name"` | ruft eine per `UiActions.register('name', fn)` angemeldete Funktion auf |
| `data-fallback-src="url"` | Bild lädt nicht → einmalig auf diese URL ausweichen |
| `data-hide-on-error="self\|.selektor"` | Bild bzw. Container bei Ladefehler ausblenden |

PHP-Werte für Seiten-JS kommen als data-Attribut am `<script>`-Tag (z. B. `data-profile-id`, gelesen über `document.currentScript`).

Bootstrap und Leaflet liegen lokal unter `public/vendor/` – bewusst nicht über ein CDN: Der Service Worker unterliegt der Direktive `connect-src 'self'`, wodurch CDN-Ressourcen stumm blockiert wurden. Auch die DIPUL-Kacheln kommen deshalb über den eigenen Proxy `/api/dipul_wms.php` statt direkt von der DFS.

### Zugriffssperren für `private/`

`private/` liegt im Webroot. Ordner, die nie direkt per URL aufgerufen werden, sperrt je eine `.htaccess` mit `Require all denied`: `private/data/` (Caches, Passwortliste), `private/php/core/`, `private/php/cli/`, `private/php/maintenance/`. `require_once` über das Dateisystem ist davon nicht betroffen. Offen bleiben `private/js/` (per `<script src>` geladen) und die Bereichsordner mit Submit-Handlern (POST-Ziele).

### Session-Härtung

Session-Cookies werden via `session_init.php` und ergänzend per `.htaccess` gehärtet:

- `HttpOnly: true` – kein JavaScript-Zugriff auf Session-Cookie
- `Secure: true` – Cookie nur über HTTPS übertragen
- `SameSite: Lax` – CSRF-Mitigation auf Cookie-Ebene
- `session.use_strict_mode = On` – lehnt uninitalisierte Session-IDs ab
- `session.use_only_cookies = On` – keine Session-ID in URLs

### CSRF-Schutz

Jede Session erhält ein kryptografisch sicheres Token (`bin2hex(random_bytes(32))`), das in allen Formularen als Hidden-Field eingebettet und serverseitig mit `hash_equals()` geprüft wird. Betroffen sind sämtliche schreibenden Endpunkte: Login, Registrierung, Spot-Erstellung, Kommentare, Bewertungen, Uploads, Nachrichten und Profiländerungen.

### SQL-Injection-Schutz

Ausschließlich Prepared Statements mit Parameterbindung (PDO) — an keiner Stelle wird Benutzereingabe per String-Konkatenation in Queries eingebaut.

```php
$stmt = $pdo->prepare("SELECT * FROM spots WHERE id = ?");
$stmt->execute([$id]);
```

### XSS-Prävention

- **Serverseitig:** Alle Benutzerdaten werden vor der Ausgabe mit `htmlspecialchars($var, ENT_QUOTES, 'UTF-8')` escaped.
- **Clientseitig:** Eine eigene `esc()`-Funktion in `map.js` erzeugt Textknoten statt `innerHTML`, um DOM-basiertes XSS zu verhindern.
- **CSP als Zweitschutz:** Ohne `'unsafe-inline'` führt der Browser eingeschleuste Skripte und Event-Attribute nicht aus, selbst wenn irgendwo ein Escaping fehlen sollte.

### Authentifizierung und Sitzungsverwaltung

- Passwort-Hashing mit `password_hash()` / `password_verify()` (Argon2id)
- Session-ID-Regeneration nach erfolgreichem Login (`session_regenerate_id()`)
- `users.session_version` steht in jeder Session und wird bei jedem Request verglichen (`session_is_fresh()` in `session_guard.php`). Passwortänderung, Reset und „Überall abmelden“ erhöhen sie und beenden damit **alle** Sessions, Remember-Me-Tokens und Reset-Links; das Bestätigen einer neuen E-Mail-Adresse beendet ebenfalls **alle** Sessions (auch die aktuelle) und offene Bestätigungslinks. Die Version stammt immer aus demselben SELECT wie der geprüfte Passwort-Hash bzw. das Token
- Remember-Me (`remember_me.php`): Selector/Validator, Rotation innerhalb einer Token-Familie. Wiederverwendung eines rotierten Tokens nach 60 s oder ein falscher Validator widerruft die Familie (`REMEMBER_TOKEN_REUSE`). 30 Tage gleitend, höchstens 90 Tage
- Session-, Remember- und Geräte-Cookie tragen das `__Host-`-Präfix (kein Unterschieben von Subdomains)
- Passwortabfrage vor Konto-Änderungen (`reauth.php`): 5 Fehlversuche pro Konto in 15 Minuten, gemeinsam über Passwort, E-Mail und Benutzername. Login- und Re-Auth-Limits verbuchen den Versuch unter `GET_LOCK` **vor** dem bcrypt und löschen ihn bei Erfolg
- Geräte-Cookie (`login_devices.php`): befreit bekannte Browser von der Kontosperre, gilt nach 10 Fehlversuchen nicht mehr
- Service Worker: nur `spots`, `spot` und `weather` dürfen in den API-Cache; er wird bei Login, Logout, Passwortänderung und Reset geleert
- `auth_check.php` läuft in **jeder** Seite, jedem Submit-Handler und jeder API mit Login-Bezug (Remember-Me, Session-Freshness, ToS-Wall). Dabei wird der Admin-Status bei jedem Request frisch aus der DB gelesen – entzogene Rechte und gelöschte Konten wirken sofort
- API- und AJAX-Aufrufe (`/api/…` bzw. Feld `ajax=1`) bekommen bei abgelaufener Session `401`-JSON statt eines Redirects
- Passwortanforderungen: mindestens 8 Zeichen, höchstens 72 Bytes (Obergrenze verhindert BCrypt-Trunkierung); Passwortfelder der Re-Auth-Formulare erlauben ebenfalls 72
- „Angemeldet bleiben": Selector/Validator-Token-Paar, Validator nur als SHA-256-Hash gespeichert, Token-Rotation bei jeder Verwendung (atomar via Transaktion)

### Passwort-Blacklist

Beim Registrieren, beim Passwort-Reset und beim Passwort-Ändern wird das gewählte Passwort gegen eine Liste der 1050 häufigsten Passwörter geprüft (`private/data/best1050.txt`). Die Prüfung ist case-insensitiv.

### Re-Authentifizierung bei sensitiven Kontoänderungen

Änderungen von E-Mail-Adresse, Benutzername und Passwort erfordern die Eingabe des aktuellen Passworts. Fehlgeschlagene Re-Auth-Versuche werden im Audit-Log protokolliert.

### Schutz vor Kontoübernahme per E-Mail-Wechsel

Ohne Bestätigung könnte ein Angreifer mit erbeutetem Passwort erst die Adresse und dann das Passwort ändern – die Warnmail zur Passwortänderung ginge dann schon an ihn. Deshalb (`private/php/core/email_change.php`):

1. **Anfrage** (`change_email_submit.php`): Passwortabfrage, dann nur ein `confirm`-Token und eine Mail an die **neue** Adresse. Die Antwort ist immer gleich – auch wenn die Adresse vergeben ist (dann wird nichts verschickt). Höchstens 3 Anfragen pro Stunde und 5 pro Tag je Konto.
2. **Bestätigen** (`/confirm_email_change.php`): GET zeigt nur an, geändert wird per POST-Button – Link-Scanner der Mailanbieter lösen so nichts aus. In einer Transaktion: Adresse muss noch die alte sein, UNIQUE-Kollision wird abgefangen, alle Sessions enden, ein `revert`-Token (7 Tage) entsteht. Die **alte** Adresse bekommt eine Hinweismail mit Rückgängig-Link.
3. **Rückgängig** (`/revert_email_change.php`): setzt die alte Adresse zurück, beendet alle Sessions, löscht alle E-Mail-Tokens des Kontos und leitet direkt zu „Neues Passwort setzen“ weiter.

`revoke_user_sessions()` löscht nur `confirm`-Tokens: Der Rückgängig-Link überlebt bewusst eine spätere Passwortänderung durch den Angreifer.

### Benutzernamen

`private/php/core/username_rules.php` sperrt bei Registrierung und Namensänderung Namen wie `admin`, `support`, `team` sowie alles, was `admin`, `moderator` oder `fpvspots` enthält (Vergleich ohne Groß-/Kleinschreibung, `_` und `-`). Der Benutzername ist zugleich Login-Name; er lässt sich einmal in 30 Tagen ändern (Admins frei), die Kontoadresse bekommt eine Hinweismail. Ein freigegebener alter Name kann sofort von anderen registriert werden.

### Autorisierung

- Spot-Bearbeitung/-Löschung: nur Eigentümer oder Admin
- Kommentar-Bearbeitung: nur Eigentümer
- Kommentar-Löschung: Eigentümer oder Admin
- Verbesserungsvorschlag-Löschung/-Kommentierung: nur Admin
- Changelog-Einträge erstellen: nur Admin
- Dashboard/Profilseiten: Login erforderlich
- Direktnachrichten: nur Gesprächsteilnehmer dürfen Konversation lesen

### Datei-Upload-Sicherheit

| Prüfung | Methode |
|---------|---------|
| MIME-Type | `finfo()` (liest tatsächlichen Dateiinhalt / Magic Bytes) |
| Dateiendung | Whitelist: jpg, jpeg, png |
| Bildvalidierung | `getimagesize()` |
| Auflösung | Max. 12 000 px Kantenlänge und 40 Megapixel (`image_dimensions_ok()`, Schutz vor Decompression-Bombs) |
| Dateigröße | Max. 10 MB pro Bild |
| Dateiname | Randomisiert: `bin2hex(random_bytes(16))` |
| EXIF-Metadaten | Werden via GD beim Upload entfernt (`image_utils.php`) |
| Upload-Rate | Max. 10 Bilder pro Auswahl, 50 Uploads pro Nutzer pro Stunde (Admins ohne Zähl-Limits) |
| Auslieferung Spot-Fotos | Nie direkt durch Apache: `uploads/imgs/.htaccess` leitet Originale und `thumbs/` auf `api/spot_image.php` um. Der prüft `spot_can_view()` und antwortet sonst 404. Öffentliche Spots `public, max-age=86400` + ETag, sonst `private, no-store`. Der Service Worker cacht Uploads nicht |
| Bilder pro Forenbeitrag | Hard-Cap: 4 Bilder |

### Eingabevalidierung

- Enum-Validierung für Spot-Typen, Schwierigkeitsgrade und Coptergröße (Allowlist, `in_array` strict)
- Koordinaten-Prüfung: Latitude −90 bis 90, Longitude −180 bis 180
- Längenprüfung auf Strings (Name, Beschreibung, Kommentare, Vorschläge, Bio, Nachrichten)
- Bio (`/api/update_bio.php`): nur `POST`, JSON-Felder müssen Strings sein (sonst 400), 0–1000 Zeichen; Steuer- und Formatzeichen wie Bidi-Overrides (U+202E) und Zero-Width-Spaces werden entfernt, `\n` und der Emoji-Joiner U+200D bleiben
- Username-Regex: `/^[a-zA-Z0-9_\-]+$/`, 5–50 Zeichen
- E-Mail-Validierung via `FILTER_VALIDATE_EMAIL`
- Serverseitige Validierung auf allen Endpunkten (Client-Validierung wird nicht vertraut)
- String-Felder werden über `post_str('feld')` gelesen (`private/php/core/input.php`, geladen von `session_init.php`): Arrays wie `feld[]=x` gelten als leer, statt unter `strict_types` einen `TypeError`/500 auszulösen

### Redirect-Validierung

Post-Login-Redirects werden gegen eine Whitelist-Regex geprüft; protokoll-relative Ziele (`//host/…`) werden zusätzlich verworfen, um Open-Redirect-Angriffe zu verhindern:

```php
!str_starts_with($redirect, '//')
    && preg_match('#^/[a-zA-Z0-9_/]+\.php(\?[a-zA-Z0-9_=&]+)?$#', $redirect)
```

### Rate-Limiting

Alle Rate-Limits werden über Abfragen in der `audit_logs`- bzw. Aktions-Tabelle implementiert und antworten bei Überschreitung mit HTTP `429 Too Many Requests`.

| Aktion | Limit | Zeitfenster | Basis |
|--------|-------|-------------|-------|
| Login fehlgeschlagen | 5 Versuche | 5 Minuten | IP |
| Login fehlgeschlagen | 10 Versuche | 15 Minuten | Konto |
| Login mit Geräte-Cookie fehlgeschlagen | 10 Versuche | bis zum nächsten Login | Geräte-Cookie |
| Passwortabfrage vor Konto-Änderung | 5 Versuche | 15 Minuten | Konto (über alle drei Formulare) |
| E-Mail-Änderungsanfrage | 3 Anfragen | 1 Stunde | Konto |
| E-Mail-Änderungsanfrage | 5 Anfragen | 24 Stunden | Konto |
| Benutzername ändern | 1 Änderung (Admins frei) | 30 Tage | Konto |
| Bio speichern | 30 Änderungen (Admins frei) | 1 Stunde | Nutzer |
| Registrierung | 5 Versuche | 15 Minuten | IP |
| Registrierung | 10 Versuche | 24 Stunden | IP |
| Passwort-Reset-Anfrage | 3 Anfragen | 5 Minuten | IP |
| Passwort-Reset-Mail | 1 Mail | 10 Minuten | Konto |
| Kontaktformular | 5 Einreichungen | 1 Stunde | E-Mail bzw. Nutzer |
| Kontaktformular | 5 Einreichungen | 1 Stunde | IP (`CONTACT_SUBMITTED`) |
| Foto-Upload | 50 Uploads (Admins frei) | 1 Stunde | Nutzer |
| Nachrichten senden | 30 Nachrichten | 1 Minute | Nutzer |
| Spot-Meldungen | 10 Meldungen | 1 Stunde | Nutzer |
| Spot-Meldungen (Duplikat) | 1 Meldung | 1 Tag | Nutzer + Spot + Typ |
| Forenbeiträge | 10 Beiträge | 1 Stunde | Nutzer |
| Forenkommentare | 30 Kommentare | 1 Stunde | Nutzer |
| DIPUL-Kachelabrufe (Cache-Miss) | 800 Kacheln | 1 Stunde | IP (gehasht, Dateizähler) |

Login, Registrierung und Passwort-Reset zählen IPv6-Adressen je /64-Netz (`private/php/core/rate_limit.php`); gespeichert wird weiterhin die volle IP. Login, Passwortabfragen, Registrierung und Passwort-Reset prüfen und verbuchen unter einer DB-Sperre (`GET_LOCK`), damit parallele Anfragen das Limit nicht umgehen.

### User-Enumerierungs-Schutz

Beim Passwort-Reset antwortet der Server immer mit derselben Erfolgsmeldung, unabhängig davon ob die angegebene E-Mail-Adresse existiert. Jede verbuchte Anfrage dauert mindestens 4 Sekunden (`RESET_MIN_SECONDS`), damit auch die Antwortzeit nichts verrät. Wird die Mindestdauer überschritten, steht das im Error-Log – dann die Konstante anheben.

Die E-Mail-Änderung antwortet bei freier und vergebener Adresse identisch und schickt nur im ersten Fall eine Mail; die Anfragen sind je Konto begrenzt.

Die Registrierung meldet vergebene Adressen weiterhin („bereits vergeben“); das Durchprobieren ist dort nur über die IP-Limits gebremst.

### Soft-Delete bei Direktnachrichten

Konversationen werden nicht physisch gelöscht, sondern per Nutzer als gelöscht markiert (`deleted_by_user1/user2`). Trifft eine neue Nachricht ein, wird die Konversation wieder sichtbar.

### Audit-Logging

Sicherheitsrelevante Aktionen werden mit User-ID, IP-Adresse und Zeitstempel protokolliert:

| Aktion | Auslöser |
|--------|---------|
| `REGISTER_ATTEMPT` | Registrierungsversuch mit gültigen Eingaben (Zähler für das IP-Rate-Limit) |
| `REGISTER_SUCCESS` | Neue Registrierung |
| `REGISTER_FAILED` | Fehlgeschlagener Registrierungsversuch |
| `LOGIN_SUCCESS` | Erfolgreiche Anmeldung |
| `LOGIN_FAILED` | Fehlgeschlagener Anmeldeversuch (IP + Konto-Rate-Limit) |
| `LOGOUT` | Abmeldung auf diesem Gerät |
| `LOGOUT_ALL` | „Überall abmelden“ |
| `REMEMBER_TOKEN_REUSE` | Remember-Me-Token wiederverwendet (Diebstahlverdacht), Familie widerrufen |
| `PASSWORD_RESET_REQUESTED` | Passwort-Reset angefordert |
| `PASSWORD_RESET_COMPLETED` | Passwort erfolgreich zurückgesetzt |
| `EMAIL_CHANGE_REQUESTED` | E-Mail-Wechsel angefordert (Zähler für das Konto-Rate-Limit) |
| `EMAIL_CHANGED` | Neue E-Mail-Adresse per Link bestätigt |
| `EMAIL_CHANGE_REVERTED` | E-Mail-Wechsel über den Rückgängig-Link zurückgenommen |
| `EMAIL_CHANGE_REAUTH_FAILED` | Re-Auth beim E-Mail-Ändern fehlgeschlagen |
| `USERNAME_CHANGED` | Benutzername geändert |
| `USERNAME_CHANGE_REAUTH_FAILED` | Re-Auth beim Benutzernamen-Ändern fehlgeschlagen |
| `PASSWORD_CHANGED` | Passwort geändert |
| `PASSWORD_CHANGE_REAUTH_FAILED` | Re-Auth beim Passwort-Ändern fehlgeschlagen |
| `BIO_UPDATED` | Bio gespeichert (Rate-Limit 30/Stunde) |
| `SPOT_CREATED` | Neuer Spot erstellt |
| `CONTACT_SUBMITTED` | Kontaktformular abgeschickt (IP-Rate-Limit) |
| `SPOT_EDITED` | Spot bearbeitet |
| `IMAGE_UPLOADED` | Bild hochgeladen |
| `IMAGE_DELETED` | Spot-Bild durch Uploader oder Admin gelöscht |
| `VIDEO_ADDED` | YouTube-Video auf der Spot-Detailseite verlinkt (Rate-Limit 10/Stunde) |
| `VIDEO_DELETED` | YouTube-Video durch Hinzufügenden oder Admin entfernt |
| `IMAGE_ORPHAN_CLEANED` | Verwaiste Bilddatei durch Wartungsskript gelöscht |
| `FORUM_POST_CREATED` | Forenbeitrag erstellt |
| `FORUM_POST_UPDATED` | Forenbeitrag bearbeitet |
| `FORUM_POST_DELETED` | Forenbeitrag durch Admin gelöscht |
| `FORUM_COMMENT_CREATED` | Forenkommentar oder -antwort erstellt |
| `FORUM_COMMENT_DELETED` | Forenkommentar durch Admin gelöscht |
| `TERMS_ACCEPTED` | Nutzungsbedingungen akzeptiert |

### API-Sicherheit

- **GET:** Öffentlich, nur lesender Zugriff
- **POST/PUT/DELETE:** Authentifizierung und CSRF-Token erforderlich
- Korrekte HTTP-Statuscodes (400, 401, 403, 404, 405, 429, 500)
- Generische Fehlermeldungen nach außen, Details nur intern geloggt (kein Stack-Trace an den Client)

### Client-IP-Erkennung

`client_ip.php` extrahiert die echte Client-IP auch hinter Reverse-Proxies und CDNs (Cloudflare-ready). `X-Forwarded-For` wird nur von konfigurierten Vertrauens-IPs ausgewertet, um IP-Spoofing in Rate-Limits und Audit-Logs zu verhindern.
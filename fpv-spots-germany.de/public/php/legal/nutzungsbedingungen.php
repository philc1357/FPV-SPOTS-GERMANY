<?php
declare(strict_types=1);
require_once __DIR__ . "/../../../private/php/core/session_init.php";
require_once __DIR__ . '/../../../private/php/core/auth_check.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$isLoggedIn = isset($_SESSION['user_id']);
$username   = htmlspecialchars($_SESSION['username'] ?? '', ENT_QUOTES, 'UTF-8');
$csrfToken  = $_SESSION['csrf_token'];
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nutzungsbedingungen – FPV Spots Germany</title>
    <meta name="description" content="Nutzungsbedingungen und Haftungsausschluss von FPV Spots Germany.">
    <meta name="robots" content="index, follow">
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/head_assets.php'; ?>
    
    <link rel="stylesheet" href="<?= asset('/public/css/dashboard.css') ?>">
</head>
<body class="text-light">

<?php include __DIR__ . '/../../includes/header.php'; ?>
<?php include __DIR__ . '/../../includes/login_modal.php'; ?>
<?php include __DIR__ . '/../../includes/register_modal.php'; ?>

<main class="container my-5">
    <?php
        $pageTitle  = 'Nutzungsbedingungen & Haftungsausschluss';
        $pageKicker = 'Rechtliches · Stand: Mai 2026';
        $pageIcon   = 'bi-file-earmark-text';
        $pageNarrow = true;
        include __DIR__ . '/../../includes/page_head.php';
    ?>
    <article class="fsg-card fsg-card--prose">

        <!-- Inhaltsverzeichnis: Sprungmarken zu allen Abschnitten -->
        <nav aria-label="Inhaltsverzeichnis" class="mb-4">
            <p class="fw-bold mb-2">Inhaltsverzeichnis</p>
            <ol class="ps-3">
                <li><a href="#zweck">Zweck der Plattform</a></li>
                <li><a href="#eigenverantwortung">Eigenverantwortung der Nutzer</a></li>
                <li><a href="#haftung-inhalte">Haftungsausschluss für Inhalte</a></li>
                <li>
                    <a href="#verhaltensregeln">Verhaltensregeln für Spot-Einreicher</a>
                    <ol type="a" class="ps-3">
                        <li value="2"><a href="#forum-regeln">Verhaltensregeln im Forum</a></li>
                    </ol>
                </li>
                <li><a href="#oeffentliche-inhalte">Öffentliche Sichtbarkeit von Beiträgen</a></li>
                <li><a href="#open-source">Open Source</a></li>
                <li><a href="#haftung-links">Haftung für externe Links</a></li>
                <li><a href="#aenderungen">Änderungsvorbehalt</a></li>
            </ol>
        </nav>

        <section aria-labelledby="zweck" class="mb-4">
            <h2 id="zweck" class="h5">1. Zweck der Plattform</h2>
            <p>
                FPV Spots Germany ist eine Community-Plattform zur Sammlung und Veröffentlichung von
                Informationen über potenzielle FPV-Drohnen-Spots in Deutschland. Die Plattform stellt
                ausschließlich von Nutzern eingereichte Informationen bereit und dient der Information
                der Community.
            </p>
            <p>
                <strong>Diese Plattform stellt keine Aufforderung dar, Orte zu betreten oder dort
                zu fliegen.</strong> Insbesondere wird niemand zu illegalen Aktivitäten animiert oder
                aufgefordert.
            </p>
        </section>

        <section aria-labelledby="eigenverantwortung" class="mb-4">
            <h2 id="eigenverantwortung" class="h5">2. Eigenverantwortung der Nutzer</h2>
            <p>
                Jede Person, die auf Basis der hier veröffentlichten Informationen handelt, tut dies
                auf eigene Verantwortung und eigenes Risiko. Vor dem Besuch eines Spots und vor jedem
                Flug bist du verpflichtet, dich selbst über folgende rechtliche Grundlagen zu informieren:
            </p>
            <ul>
                <li>
                    <strong>Luftrecht:</strong> Einhaltung der Luftverkehrs-Ordnung (LuftVO), insbesondere
                    § 21a ff. LuftVO (Betrieb von Drohnen), gültige EU-Drohnenführerscheine (A1/A3 oder A2),
                    Verbotszonen (z. B. Kontrollzonen, Naturschutz-Luftsperren) sowie die
                    <a href="https://www.dipul.de" target="_blank" rel="noopener noreferrer">
                        DIPUL-Karte (Digitale Plattform Unbemannte Luftfahrt)
                    </a>.
                </li>
                <li>
                    <strong>Betretungsrechte:</strong> Privatgelände darf nur mit ausdrücklicher Genehmigung
                    des Eigentümers betreten werden. Das Hausrecht liegt beim Grundstückseigentümer.
                    Industriebrachen, verlassene Gebäude und ähnliche Orte sind oft Privateigentum –
                    das Betreten kann Hausfriedensbruch (§ 123 StGB) darstellen.
                </li>
                <li>
                    <strong>Naturschutz:</strong> In Naturschutzgebieten, Nationalparks und Vogelschutzgebieten
                    gelten oft besondere oder vollständige Flugverbote. Informiere dich über lokale
                    Schutzgebietsverordnungen.
                </li>
                <li>
                    <strong>Lokale Verordnungen:</strong> Gemeinden und Landkreise können eigene
                    Regelungen für den Betrieb von Drohnen erlassen.
                </li>
            </ul>
        </section>

        <section aria-labelledby="haftung-inhalte" class="mb-4">
            <h2 id="haftung-inhalte" class="h5">3. Haftungsausschluss für Inhalte</h2>
            <p>
                Alle Spot-Informationen auf dieser Plattform sind nutzergenierte Inhalte. Der Betreiber
                prüft diese Inhalte nicht redaktionell und übernimmt keinerlei Gewähr für deren
                Richtigkeit, Vollständigkeit oder Aktualität.
            </p>
            <p>
                Der Betreiber haftet nicht für Schäden, die aus der Nutzung oder dem Vertrauen auf
                die hier bereitgestellten Informationen entstehen. Dies gilt insbesondere für:
            </p>
            <ul>
                <li>Unfälle, Verletzungen oder Sachschäden beim Besuch eines Spots</li>
                <li>Bußgelder oder rechtliche Konsequenzen wegen Verstößen gegen Luftrecht oder Betretungsverbote</li>
                <li>Falsche oder veraltete Angaben zu Parkmöglichkeiten, Zugangswegen oder Flugerlaubnissen</li>
            </ul>
        </section>

        <section aria-labelledby="verhaltensregeln" class="mb-4">
            <h2 id="verhaltensregeln" class="h5">4. Verhaltensregeln für Spot-Einreicher</h2>
            <p>Wer einen Spot einreicht, bestätigt folgendes:</p>
            <ul>
                <li>Die Angaben sind nach bestem Wissen korrekt.</li>
                <li>Es werden keine Spots eingetragen, die explizit zum illegalen Betreten von Privateigentum oder zum Fliegen in gesperrten Zonen auffordern.</li>
                <li>Foto-Uploads zeigen keine Personen ohne deren Einverständnis.</li>
                <li>Inhalte verstoßen nicht gegen geltendes Recht.</li>
                <li>
                    Verlinkte YouTube-Videos (max. 20 pro Spot, hinzufügbar durch alle registrierten Nutzer) stehen inhaltlich in Bezug
                    zum jeweiligen Spot und verletzen keine Urheber-, Persönlichkeits- oder
                    sonstigen Rechte Dritter. Es dürfen ausschließlich Links zu YouTube
                    (youtube.com, youtu.be) eingereicht werden; andere Video-Plattformen sind
                    nicht zulässig.
                </li>
            </ul>
            <p>
                Der Betreiber behält sich vor, Spots und Inhalte zu entfernen, die gegen diese
                Regeln verstoßen oder die Sicherheit anderer gefährden.
            </p>
        </section>

        <section aria-labelledby="forum-regeln" class="mb-4">
            <h2 id="forum-regeln" class="h5">4b. Verhaltensregeln im Forum</h2>
            <p>Im Community-Forum gelten zusätzlich folgende Regeln:</p>
            <ul>
                <li>Beiträge und Kommentare sind sachlich und respektvoll zu verfassen.</li>
                <li>Keine illegalen Inhalte, keine Beleidigungen, kein Spam und kein Verstoß gegen Urheberrechte Dritter.</li>
                <li>Hochgeladene Bilder dürfen keine Personen ohne deren Einverständnis zeigen und keine geschützten Werke ohne entsprechende Rechte enthalten.</li>
                <li>Zur Spam-Prävention gelten technische Limits: maximal 10 Beiträge und 30 Kommentare pro Nutzer und Stunde.</li>
            </ul>
            <p>
                Der Betreiber behält sich vor, Forenbeiträge und Kommentare jederzeit ohne Vorankündigung zu
                entfernen, sofern sie gegen diese Regeln, geltendes Recht oder die Interessen der Community
                verstoßen.
            </p>
        </section>

        <section aria-labelledby="oeffentliche-inhalte" class="mb-4">
            <h2 id="oeffentliche-inhalte" class="h5">5. Öffentliche Sichtbarkeit von Beiträgen</h2>
            <p>
                Spots, Kommentare, Bewertungen, Verbesserungsvorschläge sowie Forenbeiträge und Forenkommentare,
                die du auf der Plattform einreichst, sind grundsätzlich öffentlich einsehbar – auch ohne
                Anmeldung. Spot-Aktivitäten erscheinen zusätzlich in chronologischer Reihenfolge im
                Community-Aktivitätsfeed („Neuigkeiten") zusammen mit deinem Benutzernamen.
            </p>
            <p>
                Lade keine Inhalte hoch, die du nicht öffentlich sichtbar machen möchtest. Persönliche
                Daten Dritter, vertrauliche Informationen oder urheberrechtlich geschützte Werke ohne
                entsprechende Rechte gehören nicht in die Plattform.
            </p>
            <p>
                Spots, die als „privat" markiert sind, werden weder im Aktivitätsfeed noch auf der
                öffentlichen Karte angezeigt.
            </p>
        </section>

        <section aria-labelledby="open-source" class="mb-4">
            <h2 id="open-source" class="h5">6. Open Source</h2>
            <p>
                Der Quellcode dieser Plattform ist unter
                <a href="https://github.com/philc1357/FPV-SPOTS-GERMANY"
                   target="_blank" rel="noopener noreferrer">
                    github.com/philc1357/FPV-SPOTS-GERMANY
                </a>
                öffentlich einsehbar. Die Veröffentlichung des Codes stellt keine Lizenz zur
                Nutzung der Marke „FPV Spots Germany", der Inhalte oder der Datenbank dar.
                Nutzergenerierte Inhalte (Spots, Kommentare, Fotos, Bewertungen) sind nicht
                Bestandteil des Repositories.
            </p>
        </section>

        <section aria-labelledby="haftung-links" class="mb-4">
            <h2 id="haftung-links" class="h5">7. Haftung für externe Links</h2>
            <p>
                Diese Website enthält Links zu externen Webseiten Dritter, insbesondere zu
                Videos auf YouTube, die von Nutzern den jeweiligen Spots zugeordnet werden.
                Für deren Inhalte übernimmt der Betreiber keine Haftung. Die Inhalte
                verlinkter Seiten liegen ausschließlich in der Verantwortung der jeweiligen
                Anbieter. Bei Bekanntwerden von Rechtsverletzungen werden entsprechende
                Links unverzüglich entfernt.
            </p>
        </section>

        <section aria-labelledby="aenderungen" class="mb-4">
            <h2 id="aenderungen" class="h5">8. Änderungsvorbehalt</h2>
            <p>
                Der Betreiber behält sich vor, diese Nutzungsbedingungen jederzeit anzupassen.
                Die Weiternutzung der Plattform nach einer Änderung gilt als Zustimmung zu den
                aktualisierten Bedingungen.
            </p>
        </section>

        <a href="/" class="btn btn-outline-secondary w-100 mb-2">Zur Karte</a>
    </article>
</main>

<?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/foot_assets.php'; ?>
</body>
</html>

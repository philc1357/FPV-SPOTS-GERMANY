<?php
declare(strict_types=1);
// =============================================================
// FPV Spots Germany – Wartung (nur Admin)
//
// Ersatz für die CLI-Wartungsskripte, weil das Shared Hosting
// weder SSH noch Cron bietet:
//   1. Bundesland für Spots ohne bundesland_checked_at nachtragen
//   2. Spots nachträglich im Discord ankündigen
// Ausgeführt wird alles in private/php/admin/wartung_submit.php (PRG),
// das Ergebnis kommt als Session-Flash zurück.
// =============================================================
require_once __DIR__ . "/../../../private/php/core/session_init.php";
require_once __DIR__ . '/../../../private/php/core/auth_check.php';

require_once __DIR__ . '/../../../private/php/core/db.php';
require_once __DIR__ . '/../../../private/php/core/bundesland.php';
require_once __DIR__ . '/../../../private/php/core/discord.php';
require_once __DIR__ . '/../../../private/php/core/spot_visibility.php';

// -------------------------------------------------------------
// Zugriff: nur eingeloggte Admins – alle anderen sehen eine 404,
// damit die Seite nach außen nicht als Admin-Bereich auffällt.
// -------------------------------------------------------------
if (!isset($_SESSION['user_id']) || empty($_SESSION['is_admin'])) {
    http_response_code(404);
    exit('Seite nicht gefunden.');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$isLoggedIn = true;
$username   = htmlspecialchars($_SESSION['username'] ?? '', ENT_QUOTES, 'UTF-8');
$csrfToken  = $_SESSION['csrf_token'];

$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

// Wie viele Spots pro Absenden – muss zu wartung_submit.php passen
const WARTUNG_MAX_PRO_LAUF = 10;
const WARTUNG_TAGE         = 14;

// -------------------------------------------------------------
// Flash-Ergebnis des letzten Laufs (einmalig anzeigen)
// -------------------------------------------------------------
$flash = is_array($_SESSION['wartung_flash'] ?? null) ? $_SESSION['wartung_flash'] : null;
unset($_SESSION['wartung_flash']);

// -------------------------------------------------------------
// Daten: offene Bundesländer, Spots der letzten Tage, Konfiguration
// -------------------------------------------------------------
$offen       = 0;
$recentSpots = [];
try {
    $offen = count_spots_without_bundesland($pdo);

    $stmt = $pdo->prepare(
        'SELECT s.id, s.user_id, s.name, s.bundesland, s.visibility, s.created_at, u.username
           FROM spots s
           JOIN users u ON u.id = s.user_id
          WHERE s.created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
          ORDER BY s.created_at DESC
          LIMIT 100'
    );
    $stmt->bindValue(1, WARTUNG_TAGE, PDO::PARAM_INT);
    $stmt->execute();
    $recentSpots = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('wartung.php: ' . $ex->getMessage());
}

$webhookOk = discord_webhook_url() !== '';
$baseUrlOk = discord_base_url() !== '';
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Wartung – FPV Spots Germany</title>
    <meta name="description" content="Interne Wartungswerkzeuge für Administratoren.">
    <meta name="robots" content="noindex, nofollow">
    <link rel="canonical" href="https://fpv-spots-germany.de/wartung.php">
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/head_assets.php'; ?>
</head>
<body class="text-light">

<?php include __DIR__ . '/../../includes/header.php'; ?>

<main class="container py-4">
    <div class="row justify-content-center">
        <div class="col-12 col-lg-9">

            <?php
                $pageTitle  = 'Wartung';
                $pageKicker = 'Admin';
                $pageIcon   = 'bi-tools';
                $pageLead   = 'Bundesländer nachtragen und Spots im Discord nachmelden – Ersatz für die CLI-Skripte.';
                include __DIR__ . '/../../includes/page_head.php';
            ?>

            <!-- ====================================================
                 Ergebnis des letzten Laufs
            ==================================================== -->
            <?php if ($flash !== null): ?>
                <div class="alert alert-<?= ($flash['type'] ?? '') === 'success' ? 'success' : 'warning' ?>" role="status">
                    <p class="mb-<?= empty($flash['lines']) ? '0' : '2' ?>"><?= $e($flash['message'] ?? '') ?></p>
                    <?php if (!empty($flash['lines']) && is_array($flash['lines'])): ?>
                        <ul class="mb-0 small">
                            <?php foreach ($flash['lines'] as $line): ?>
                                <li><?= $e($line) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <!-- ====================================================
                 Konfiguration (.env) – ohne Werte, nur gesetzt ja/nein
            ==================================================== -->
            <section class="card card-dark text-light p-4 mb-4" aria-labelledby="cfg-heading">
                <h2 id="cfg-heading" class="h5 mb-3"><i class="bi bi-gear me-1"></i> Konfiguration</h2>
                <ul class="list-unstyled mb-0">
                    <li>
                        <i class="bi <?= $webhookOk ? 'bi-check-circle-fill text-success' : 'bi-x-circle-fill text-danger' ?> me-1"></i>
                        <code>DISCORD_WEBHOOK_URL</code> <?= $webhookOk ? 'gesetzt und gültig' : 'fehlt oder ungültig' ?>
                    </li>
                    <li>
                        <i class="bi <?= $baseUrlOk ? 'bi-check-circle-fill text-success' : 'bi-exclamation-circle-fill text-warning' ?> me-1"></i>
                        <code>APP_BASE_URL</code> <?= $baseUrlOk ? 'gesetzt' : 'fehlt – Posts ohne Link und Bild' ?>
                    </li>
                </ul>
            </section>

            <!-- ====================================================
                 1. Bundesländer nachtragen
            ==================================================== -->
            <section class="card card-dark text-light p-4 mb-4" aria-labelledby="bl-heading">
                <h2 id="bl-heading" class="h5 mb-2"><i class="bi bi-geo-alt me-1"></i> Bundesländer nachtragen</h2>
                <p class="text-secondary mb-3">
                    Offen: <strong class="text-light"><?= $offen ?></strong> Spot(s) ohne ermitteltes Bundesland.
                    Pro Lauf höchstens <?= WARTUNG_MAX_PRO_LAUF ?> (Nominatim erlaubt 1 Anfrage/s, ca. 15 s pro Lauf).
                </p>
                <form method="POST" action="/private/php/admin/wartung_submit.php">
                    <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">
                    <input type="hidden" name="action" value="bundesland">
                    <button type="submit" class="btn btn-primary" <?= $offen === 0 ? 'disabled' : '' ?>>
                        <?= WARTUNG_MAX_PRO_LAUF ?> nachtragen
                    </button>
                </form>
            </section>

            <!-- ====================================================
                 2. Spots im Discord nachmelden
            ==================================================== -->
            <section class="card card-dark text-light p-4 mb-4" aria-labelledby="dc-heading">
                <h2 id="dc-heading" class="h5 mb-2"><i class="bi bi-discord me-1"></i> Im Discord nachmelden</h2>
                <p class="text-secondary mb-3">
                    Spots der letzten <?= WARTUNG_TAGE ?> Tage. Höchstens <?= WARTUNG_MAX_PRO_LAUF ?> pro Absenden.
                    <strong class="text-warning">Achtung:</strong> Es wird nicht gespeichert, was schon gepostet wurde –
                    erneutes Absenden postet doppelt. Am besten vorher das Bundesland nachtragen, sonst steht „Unbekannt“ als Region.
                </p>

                <?php if (empty($recentSpots)): ?>
                    <p class="text-secondary mb-0">Keine Spots in diesem Zeitraum.</p>
                <?php else: ?>
                <form method="POST" action="/private/php/admin/wartung_submit.php">
                    <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">
                    <input type="hidden" name="action" value="discord">
                    <div class="table-responsive mb-3">
                        <table class="table table-dark table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th scope="col"><span class="visually-hidden">Auswahl</span></th>
                                    <th scope="col">ID</th>
                                    <th scope="col">Name</th>
                                    <th scope="col">Ersteller</th>
                                    <th scope="col">Angelegt</th>
                                    <th scope="col">Bundesland</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($recentSpots as $s): $sid = (int)$s['id'];
                                // "Nur ich"-Spots postet discord_notify_new_spot() nicht
                                $sPostbar = $s['visibility'] !== 'private'; ?>
                                <tr>
                                    <td>
                                        <input class="form-check-input" type="checkbox" name="spot_ids[]"
                                               value="<?= $sid ?>" id="spot-<?= $sid ?>"<?= $sPostbar ? '' : ' disabled title="Privat – wird nicht gepostet"' ?>>
                                    </td>
                                    <td><?= $sid ?></td>
                                    <td>
                                        <label for="spot-<?= $sid ?>" class="mb-0"><?= $e($s['name']) ?></label>
                                        <?= spot_visibility_badge($s['visibility'], (int)$s['user_id'] === (int)$_SESSION['user_id']) ?>
                                        <a href="/spot_detail.php?id=<?= $sid ?>" class="ms-1 small" target="_blank" rel="noopener">
                                            <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i><span class="visually-hidden">Spot öffnen</span>
                                        </a>
                                    </td>
                                    <td><?= $e($s['username']) ?></td>
                                    <td><time datetime="<?= $e(date('c', strtotime((string)$s['created_at']))) ?>"><?= $e(date('d.m.Y H:i', strtotime((string)$s['created_at']))) ?></time></td>
                                    <td><?= $s['bundesland'] !== null && $s['bundesland'] !== '' ? $e($s['bundesland']) : '<span class="text-secondary">–</span>' ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <button type="submit" class="btn btn-primary" <?= $webhookOk ? '' : 'disabled' ?>>
                        Ausgewählte im Discord posten
                    </button>
                </form>
                <?php endif; ?>
            </section>

        </div>
    </div>
</main>

<?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/foot_assets.php'; ?>
</body>
</html>

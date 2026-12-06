<?php
declare(strict_types=1);
// =============================================================
// FPV Spots Germany – Spot bearbeiten
// =============================================================
require_once __DIR__ . "/../../../private/php/core/session_init.php";
require_once __DIR__ . '/../../../private/php/core/auth_check.php';
require_once __DIR__ . '/../../../private/php/core/spot_types.php';
require_once __DIR__ . '/../../../private/php/core/spot_visibility.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: /');
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

require_once __DIR__ . '/../../../private/php/core/db.php';
require_once __DIR__ . '/../../../private/php/core/image_utils.php';
require_once __DIR__ . '/../../../private/php/spots/youtube_helper.php'; // SPOT_VIDEOS_MAX
require_once __DIR__ . '/../../../private/php/spots/highlight_helper.php';

// Header-Variablen (header.php braucht $isLoggedIn, $username, $csrfToken).
// Nicht eingeloggte Besucher wurden oben bereits umgeleitet.
$isLoggedIn = true;
$userId     = (int)$_SESSION['user_id'];
$username   = htmlspecialchars($_SESSION['username'] ?? '', ENT_QUOTES, 'UTF-8');
$csrfToken  = $_SESSION['csrf_token'];
$isAdmin    = !empty($_SESSION['is_admin']);

// Spot-ID aus URL
$spotId = (int)($_GET['id'] ?? 0);
if ($spotId <= 0) {
    header('Location: /dashboard.php');
    exit;
}

// Spot laden
$stmt = $pdo->prepare("SELECT id, user_id, name, description, spot_type, difficulty, parking_info, copter_size, features, access_permission, access_location, best_time, visibility FROM spots WHERE id = ?");
$stmt->execute([$spotId]);
$spot = $stmt->fetch();

if (!$spot || ((int)$spot['user_id'] !== $userId && !$isAdmin)) {
    header('Location: /dashboard.php');
    exit;
}

$success      = isset($_GET['success']);
$photoDeleted = isset($_GET['photo_deleted']);

// Fotos des Spots laden (inkl. Highlight-Platz)
$stmt = $pdo->prepare(
    "SELECT si.id, si.user_id, si.filename, si.highlight_pos, si.created_at, u.username
     FROM spot_images si
     JOIN users u ON si.user_id = u.id
     WHERE si.spot_id = ? ORDER BY si.created_at DESC, si.id DESC"
);
$stmt->execute([$spotId]);
$images = $stmt->fetchAll();

$uploadDir = __DIR__ . '/../../uploads/imgs/';
$images = array_values(array_filter(
    $images,
    fn($img) => is_file($uploadDir . $img['filename'])
));

// Fehler beim Festlegen der Highlights – nur für diesen Spot, einmalig anzeigen
$highlightError = null;
if (is_array($_SESSION['highlight_error'] ?? null)) {
    if ((int)($_SESSION['highlight_error']['spot_id'] ?? 0) === $spotId) {
        $highlightError = (string)($_SESSION['highlight_error']['message'] ?? '');
    }
    unset($_SESSION['highlight_error']);
}

// -------------------------------------------------------------
// Bestehende YouTube-Videos laden und nach Besitz aufteilen:
// Im Formular bearbeitbar sind nur die Videos des Spot-Erstellers.
// Videos anderer Nutzer bleiben unangetastet (Entfernen nur durch
// die Person selbst oder Admins auf der Spot-Detailseite).
// -------------------------------------------------------------
$spotOwnerId = (int)$spot['user_id'];
$stmt = $pdo->prepare(
    "SELECT v.user_id, v.title, v.youtube_id, u.username
     FROM spot_videos v
     JOIN users u ON v.user_id = u.id
     WHERE v.spot_id = ?
     ORDER BY v.position ASC, v.id ASC"
);
$stmt->execute([$spotId]);
$videos          = [];
$communityVideos = [];
foreach ($stmt->fetchAll() as $row) {
    if ((int)$row['user_id'] === $spotOwnerId) {
        $videos[] = $row;
    } else {
        $communityVideos[] = $row;
    }
}
$maxOwnerVideos = max(0, SPOT_VIDEOS_MAX - count($communityVideos));

$videoError = isset($_GET['video_error']);
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Spot bearbeiten – FPV Spots Germany</title>
    <meta name="description" content="Bearbeite deinen FPV-Spot.">
    <meta name="robots" content="noindex, nofollow">
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/head_assets.php'; ?>
    
    <link rel="stylesheet" href="<?= asset('/public/css/dashboard.css') ?>">
</head>
<body class="text-light">

<?php include __DIR__ . '/../../includes/header.php'; ?>

<main class="container py-4">
    <div class="row justify-content-center">
        <div class="col-12 col-md-8 col-lg-6">
            <?php
                $pageTitle  = 'Spot bearbeiten';
                $pageKicker = 'Deine Spots';
                $pageIcon   = 'bi-pencil-square';
                $pageAction = ['href' => '/spot_detail.php?id=' . (int)$spot['id'], 'label' => 'Zum Spot', 'icon' => 'bi-arrow-left'];
                include __DIR__ . '/../../includes/page_head.php';
            ?>
            <div class="card card-dark p-4">

                <?php if ($success): ?>
                    <div class="alert alert-success" role="alert">Spot erfolgreich aktualisiert!</div>
                <?php endif; ?>

                <form method="POST" action="/private/php/spots/edit_spot_submit.php">
                    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                    <input type="hidden" name="spot_id" value="<?= (int)$spot['id'] ?>">

                    <div class="mb-3">
                        <label for="editName" class="form-label small fw-semibold">Spot-Name *</label>
                        <input type="text" id="editName" name="name"
                               class="form-control"
                               value="<?= htmlspecialchars($spot['name'], ENT_QUOTES, 'UTF-8') ?>"
                               maxlength="100" required>
                    </div>

                    <div class="mb-3">
                        <label for="editDesc" class="form-label small fw-semibold">Beschreibung *</label>
                        <textarea id="editDesc" name="description"
                                  class="form-control"
                                  rows="3" maxlength="2000"><?= htmlspecialchars($spot['description'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label for="editType" class="form-label small fw-semibold">Typ *</label>
                            <select id="editType" name="spot_type"
                                    class="form-select" required>
                                <?php foreach (spot_type_names() as $t): $tH = htmlspecialchars($t, ENT_QUOTES, 'UTF-8'); ?>
                                    <option value="<?= $tH ?>" <?= $spot['spot_type'] === $t ? 'selected' : '' ?>><?= $tH ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6">
                            <label for="editDiff" class="form-label small fw-semibold">Schwierigkeit *</label>
                            <select id="editDiff" name="difficulty"
                                    class="form-select" required>
                                <?php foreach (['Anfänger','Mittel','Fortgeschritten','Profi'] as $d): ?>
                                    <option value="<?= $d ?>" <?= $spot['difficulty'] === $d ? 'selected' : '' ?>><?= $d ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="mb-3">
                        <?php
                            $selectedSizes = !empty($spot['copter_size'])
                                ? explode(',', $spot['copter_size'])
                                : [];
                        ?>
                        <label class="form-label small fw-semibold">Coptergröße <span class="text-secondary fw-normal">(Mehrfachauswahl)</span></label>
                        <div class="dropdown" data-multi-select>
                            <button class="btn btn-outline-secondary dropdown-toggle w-100 text-start"
                                    type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside"
                                    aria-expanded="false" id="editCopterBtn" data-placeholder="Alle Größen wählen…">
                                <?= !empty($selectedSizes) ? htmlspecialchars(implode(', ', $selectedSizes), ENT_QUOTES, 'UTF-8') : 'Alle Größen wählen…' ?>
                            </button>
                            <ul class="dropdown-menu bg-secondary w-100 px-4 py-1" aria-labelledby="editCopterBtn">
                                <?php foreach (['Tinywhoop', '2-3 Zoll', '3-5 Zoll', '5+ Zoll'] as $cs):
                                    $csId = 'cs_edit_' . preg_replace('/[^a-z0-9]/i', '_', $cs);
                                ?>
                                <li class="form-check px-2 py-1">
                                    <input class="form-check-input edit-copter-check" type="checkbox"
                                           name="copter_size[]"
                                           value="<?= htmlspecialchars($cs, ENT_QUOTES, 'UTF-8') ?>"
                                           id="<?= $csId ?>"
                                           <?= in_array($cs, $selectedSizes, true) ? 'checked' : '' ?>>
                                    <label class="form-check-label text-light" for="<?= $csId ?>"><?= htmlspecialchars($cs, ENT_QUOTES, 'UTF-8') ?></label>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>

                    <div class="mb-3">
                        <?php $featIdPrefix = 'edit'; $featSelected = spot_features_split($spot['features'] ?? ''); $accessSelected = $spot; include __DIR__ . '/../../includes/spot_features_select.php'; ?>
                    </div>

                    <div class="mb-3">
                        <?php $visIdPrefix = 'edit'; $visSelected = $spot['visibility']; include __DIR__ . '/../../includes/spot_visibility_select.php'; ?>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Parkmöglichkeit</label>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" id="editParkingUnknown"
                                   <?= ($spot['parking_info'] ?? 'Unbekannt') === 'Unbekannt' ? 'checked' : '' ?>>
                            <label class="form-check-label small" for="editParkingUnknown">Unbekannt</label>
                        </div>
                        <textarea id="editParkingInfo" name="parking_info"
                                  class="form-control"
                                  placeholder="z. B. Kostenloser Parkplatz direkt am Feld…"
                                  rows="2" maxlength="500"
                                  <?= ($spot['parking_info'] ?? 'Unbekannt') === 'Unbekannt' ? 'disabled' : '' ?>><?= ($spot['parking_info'] ?? 'Unbekannt') !== 'Unbekannt' ? htmlspecialchars($spot['parking_info'], ENT_QUOTES, 'UTF-8') : '' ?></textarea>
                    </div>


                    <!-- ============================================================
                         YouTube-Video-Links (optional, max. 10)
                    ============================================================ -->
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">
                            YouTube-Videos <span class="text-secondary fw-normal">(optional, max. <?= (int)$maxOwnerVideos ?>)</span>
                        </label>
                        <?php if ($videoError): ?>
                            <div class="alert alert-danger py-2 small mb-2" role="alert">
                                Mindestens ein Video war ungültig. Jeder Eintrag braucht Titel und eine gültige YouTube-URL.
                            </div>
                        <?php endif; ?>
                        <div id="videoLinksContainer" data-max-videos="<?= (int)$maxOwnerVideos ?>">
                            <?php
                            // Mindestens eine leere Zeile rendern
                            $rowsToRender = !empty($videos) ? $videos : [['title' => '', 'youtube_id' => '']];
                            foreach ($rowsToRender as $vIdx => $v):
                                $vTitle = htmlspecialchars((string)($v['title'] ?? ''), ENT_QUOTES, 'UTF-8');
                                $vUrl   = !empty($v['youtube_id'])
                                    ? 'https://www.youtube.com/watch?v=' . htmlspecialchars($v['youtube_id'], ENT_QUOTES, 'UTF-8')
                                    : '';
                            ?>
                                <div class="video-link-row mb-2">
                                    <div class="d-flex gap-2">
                                        <input type="url" name="video_url[]"
                                               value="<?= $vUrl ?>"
                                               class="form-control"
                                               placeholder="https://youtube.com/watch?v=...">
                                        <button type="button" class="btn btn-outline-danger btn-sm video-remove flex-shrink-0"
                                                aria-label="Link entfernen">
                                            <i class="bi bi-x-lg"></i>
                                        </button>
                                    </div>
                                    <?php if ($vTitle !== ''): ?>
                                        <small class="text-secondary d-block mt-1 ms-1">
                                            <i class="bi bi-youtube"></i> <?= $vTitle ?>
                                        </small>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <small class="text-secondary d-block mb-2">Titel wird automatisch beim Speichern geholt.</small>
                        <?php if (!empty($communityVideos)): ?>
                            <div class="small text-secondary mb-2">
                                <span class="fw-semibold">Von der Community hinzugefügt (<?= count($communityVideos) ?>):</span>
                                <ul class="mb-1 ps-3">
                                    <?php foreach ($communityVideos as $cv): ?>
                                        <li><i class="bi bi-youtube"></i> <?= htmlspecialchars((string)$cv['title'], ENT_QUOTES, 'UTF-8') ?>
                                            – <?= htmlspecialchars((string)$cv['username'], ENT_QUOTES, 'UTF-8') ?></li>
                                    <?php endforeach; ?>
                                </ul>
                                Diese Videos kann nur die Person, die sie hinzugefügt hat, oder ein Admin entfernen.
                            </div>
                        <?php endif; ?>
                        <button type="button" id="addVideoLinkBtn" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-plus-lg"></i> Weiterer Link
                        </button>
                    </div>

                    <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold">
                        Änderungen speichern
                    </button>
                </form>

                <!-- ====================================================
                     Fotos verwalten
                ==================================================== -->
                <section id="photos" class="card card-dark text-light p-3 mt-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h2 class="h5 mb-0">Fotos <span class="badge bg-primary align-middle ms-1"><?= count($images) ?></span></h2>
                        <?php if (!empty($images)): ?>
                            <button type="button" class="btn btn-outline-light btn-sm"
                                    data-bs-toggle="modal" data-bs-target="#highlightModal">
                                <i class="bi bi-stars me-1" aria-hidden="true"></i>Highlights festlegen
                            </button>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($images)): ?>
                        <p class="small text-secondary">
                            Die bis zu 3 Highlights erscheinen oben auf der Spot-Seite, Platz 1 ist das Titelbild.
                            Ohne Auswahl werden die neuesten Fotos gezeigt.
                        </p>
                    <?php endif; ?>

                    <?php if (isset($_GET['highlights_saved'])): ?>
                        <div class="alert alert-success py-2" role="status">Highlights gespeichert.</div>
                    <?php endif; ?>
                    <?php if ($highlightError): ?>
                        <div class="alert alert-danger py-2" role="alert"><?= htmlspecialchars($highlightError, ENT_QUOTES, 'UTF-8') ?></div>
                    <?php endif; ?>

                    <?php if ($photoDeleted): ?>
                        <div class="alert alert-success py-2" role="alert">Foto erfolgreich gelöscht.</div>
                    <?php endif; ?>

                    <?php if (isset($_GET['photo_rotated'])): ?>
                        <div class="alert alert-success py-2" role="alert">Foto gedreht.</div>
                    <?php endif; ?>

                    <?php if (empty($images)): ?>
                        <p class="text-secondary mb-0">Noch keine Fotos vorhanden.</p>
                    <?php else: ?>
                        <div class="row g-2">
                            <?php foreach ($images as $img):
                                $imgFile = '/public/uploads/imgs/' . basename((string)$img['filename']);
                                $imgSrc  = htmlspecialchars(thumb_url($imgFile), ENT_QUOTES, 'UTF-8');
                                $imgAlt = 'Foto von ' . htmlspecialchars($spot['name'], ENT_QUOTES, 'UTF-8');
                                // Drehen/Löschen: nur Uploader oder Admin (nicht der Spot-Ersteller)
                                $canManageImg = (int)$img['user_id'] === $userId || $isAdmin;
                            ?>
                                <div class="col-6 col-md-4">
                                    <img src="<?= $imgSrc ?>"
                                         alt="<?= $imgAlt ?>"
                                         class="img-fluid rounded"
                                         loading="lazy"
                                         style="width:100%; height:140px; object-fit:cover;"
                                         data-hide-on-error=".col-6">
                                    <small class="text-secondary d-block mt-1">
                                        <?php if ((int)($img['highlight_pos'] ?? 0) > 0): ?>
                                            <span class="badge bg-warning text-dark me-1" title="Highlight Platz <?= (int)$img['highlight_pos'] ?>">
                                                <i class="bi bi-star-fill" aria-hidden="true"></i><span class="visually-hidden">Highlight Platz </span> <?= (int)$img['highlight_pos'] ?>
                                            </span>
                                        <?php endif; ?>
                                        <?= $img['created_at'] ? date('d.m.Y', strtotime((string)$img['created_at'])) : 'Unbekannt' ?>
                                    </small>
                                    <?php if ($canManageImg): ?>
                                    <div class="d-flex gap-1 mt-1">
                                        <?php foreach (['left' => ['counterclockwise', 'Foto nach links drehen'], 'right' => ['clockwise', 'Foto nach rechts drehen']] as $dir => [$icon, $label]): ?>
                                            <form method="POST" action="/private/php/spots/photo_rotate_submit.php">
                                                <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                                                <input type="hidden" name="spot_id" value="<?= (int)$spot['id'] ?>">
                                                <input type="hidden" name="image_id" value="<?= (int)$img['id'] ?>">
                                                <input type="hidden" name="direction" value="<?= $dir ?>">
                                                <button type="submit" class="btn btn-outline-secondary btn-sm"
                                                        title="<?= $label ?>" aria-label="<?= $label ?>">
                                                    <i class="bi bi-arrow-<?= $icon ?>"></i>
                                                </button>
                                            </form>
                                        <?php endforeach; ?>
                                        <form method="POST" action="/private/php/spots/photo_delete_submit.php"
                                              class="flex-grow-1"
                                              data-confirm="Foto wirklich löschen?">
                                            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                                            <input type="hidden" name="spot_id" value="<?= (int)$spot['id'] ?>">
                                            <input type="hidden" name="image_id" value="<?= (int)$img['id'] ?>">
                                            <button type="submit" class="btn btn-outline-danger btn-sm w-100">
                                                <i class="bi bi-trash3"></i> Löschen
                                            </button>
                                        </form>
                                    </div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>

                <a href="/spot_detail.php?id=<?= (int)$spot['id'] ?>" class="btn btn-outline-secondary w-100 mt-3">Zur Spot-Detailseite</a>
                <a href="/dashboard.php" class="btn btn-outline-secondary w-100 mt-2">Zum Dashboard</a>
            </div>
        </div>
    </div>
</main>

<?php if (!empty($images)): ?>
<!-- ============================================================
     Highlight-Auswahl (Spot-Ersteller und Admins – Seite ist bereits
     auf diese beiden beschränkt)
============================================================ -->
<?php
    $hlRedirect = 'edit';
    include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/highlight_picker.php';
?>
<?php endif; ?>

<?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/foot_assets.php'; ?>
<script src="<?= asset('/public/js/pages/edit_spot.js') ?>"></script>
<?php if (!empty($images)): ?>
<script src="<?= asset('/public/js/pages/highlight_picker.js') ?>"></script>
<?php endif; ?>

</body>
</html>

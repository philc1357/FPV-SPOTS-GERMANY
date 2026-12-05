<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../private/php/core/session_init.php';
require_once __DIR__ . '/../../../private/php/core/auth_check.php';
require_once __DIR__ . '/../../../private/php/core/db.php';
require_once __DIR__ . '/../../../private/php/core/spot_visibility.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$isLoggedIn = isset($_SESSION['user_id']);
$isAdmin    = !empty($_SESSION['is_admin']);
$username   = htmlspecialchars($_SESSION['username'] ?? '', ENT_QUOTES, 'UTF-8');
$csrfToken  = $_SESSION['csrf_token'];

// Sichtbarkeit: Gaeste nur oeffentliche, Eingeloggte auch Mitglieder- und
// eigene private Spots, Admins alles (spot_visibility.php)
$viewerId = (int)($_SESSION['user_id'] ?? 0);
[$visS,  $visSParams]  = spot_visibility_where('s',  $viewerId, $isAdmin);
[$visSp, $visSpParams] = spot_visibility_where('sp', $viewerId, $isAdmin);

$stmt = $pdo->prepare(
    "(SELECT 'spot_created' AS event_type,
             s.id          AS spot_id,
             s.name        AS spot_name,
             s.spot_type,
             s.created_at,
             u.id          AS user_id,
             u.username,
             NULL          AS comment_body
      FROM spots s
      JOIN users u ON s.user_id = u.id
      WHERE $visS)
     UNION ALL
     (SELECT 'comment_added' AS event_type,
             sp.id           AS spot_id,
             sp.name         AS spot_name,
             sp.spot_type,
             c.created_at,
             u.id            AS user_id,
             u.username,
             c.body          AS comment_body
      FROM comments c
      JOIN users u  ON c.user_id  = u.id
      JOIN spots sp ON c.spot_id  = sp.id
      WHERE $visSp)
     UNION ALL
     (SELECT 'rating_added' AS event_type,
             sp.id          AS spot_id,
             sp.name        AS spot_name,
             sp.spot_type,
             r.created_at,
             u.id           AS user_id,
             u.username,
             CAST(r.stars AS CHAR) AS comment_body
      FROM ratings r
      JOIN users u  ON r.user_id  = u.id
      JOIN spots sp ON r.spot_id  = sp.id
      WHERE $visSp)
     ORDER BY created_at DESC
     LIMIT 50"
);
$stmt->execute(array_merge($visSParams, $visSpParams, $visSpParams));
$events = $stmt->fetchAll();

?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Neuigkeiten – FPV Spots Germany</title>
    <meta name="description" content="Aktuelle Community-Aktivitäten: neue Spots und Kommentare auf FPV Spots Germany.">
    <meta name="robots" content="index, follow">
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/head_assets.php'; ?>
    
    <link rel="stylesheet" href="<?= asset('/public/css/neuigkeiten.css') ?>">
</head>
<body class="text-light">

<?php include __DIR__ . '/../../includes/header.php'; ?>
<?php include __DIR__ . '/../../includes/login_modal.php'; ?>
<?php include __DIR__ . '/../../includes/register_modal.php'; ?>

<main class="container py-4">
    <div class="row justify-content-center">
        <div class="col-12 col-lg-9">

            <?php
                $pageTitle  = 'Neuigkeiten';
                $pageKicker = 'Community';
                $pageIcon   = 'bi-activity';
                $pageLead   = 'Aktuelle Aktivitäten der FPV Spots Germany Community.';
                include __DIR__ . '/../../includes/page_head.php';
            ?>

            <!-- ====================================================
                 Aktivitaeten-Liste – jedes Ereignis als eigene Karte
            ==================================================== -->
            <section>
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="h5 mb-0">Letzte Aktivitäten</h2>
                    <span class="badge bg-primary"><?= count($events) ?></span>
                </div>

            <?php if (empty($events)): ?>
                <p class="text-secondary">Noch keine Aktivität vorhanden.</p>
            <?php else:
                $months    = ['Januar','Februar','März','April','Mai','Juni','Juli','August','September','Oktober','November','Dezember'];
                $today     = date('Y-m-d');
                $yesterday = date('Y-m-d', strtotime('-1 day'));
                $lastDate  = null;
            ?>
                <?php foreach ($events as $event):
                    $dateFormatted = date('d.m.Y H:i', strtotime($event['created_at']));
                    $dateIso       = date('c', strtotime($event['created_at']));
                    $spotName      = htmlspecialchars($event['spot_name'], ENT_QUOTES, 'UTF-8');
                    $spotType      = htmlspecialchars($event['spot_type'], ENT_QUOTES, 'UTF-8');
                    $spotUser      = htmlspecialchars($event['username'], ENT_QUOTES, 'UTF-8');
                    $spotUserId    = (int)$event['user_id'];
                    $spotId        = (int)$event['spot_id'];
                    $isComment     = $event['event_type'] === 'comment_added';
                    $isRating      = $event['event_type'] === 'rating_added';
                    $stars         = $isRating ? (int)$event['comment_body'] : 0;
                    $eventDate     = date('Y-m-d', strtotime($event['created_at']));
                    if ($eventDate !== $lastDate):
                        $lastDate = $eventDate;
                        if ($eventDate === $today) {
                            $dayLabel = 'Heute';
                        } elseif ($eventDate === $yesterday) {
                            $dayLabel = 'Gestern';
                        } else {
                            $ts = strtotime($event['created_at']);
                            $dayLabel = date('j', $ts) . '. ' . $months[(int)date('n', $ts) - 1] . ' ' . date('Y', $ts);
                        }
                ?>
                <div class="d-flex align-items-center my-3">
                    <hr class="flex-grow-1 opacity-25">
                    <span class="mx-3 text-secondary small fw-semibold"><?= htmlspecialchars($dayLabel, ENT_QUOTES, 'UTF-8') ?></span>
                    <hr class="flex-grow-1 opacity-25">
                </div>
                <?php endif; ?>
                <article class="card card-dark text-light p-4 mb-4 news-card">
                    <div class="d-flex justify-content-between align-items-start mb-2">
                        <div class="flex-grow-1 me-3 min-w-0">
                            <?php if ($isComment): ?>
                                <p class="mb-1 small text-info">
                                    <i class="bi bi-chat-fill me-1"></i>Neuer Kommentar
                                </p>
                                <p class="mb-1 fw-semibold">
                                    <?= $spotName ?>
                                    <span class="badge bg-secondary ms-2"><?= $spotType ?></span>
                                </p>
                                <p class="mb-1 text-light small fst-italic news-comment">
                                    „<?= htmlspecialchars($event['comment_body'], ENT_QUOTES, 'UTF-8') ?>"
                                </p>
                            <?php elseif ($isRating): ?>
                                <p class="mb-1 small text-warning">
                                    <i class="bi bi-star-fill me-1"></i>Neue Bewertung
                                </p>
                                <p class="mb-1 fw-semibold">
                                    <?= $spotName ?>
                                    <span class="badge bg-secondary ms-2"><?= $spotType ?></span>
                                </p>
                                <p class="mb-1 text-warning small">
                                    <?= str_repeat('★', $stars) ?><?= str_repeat('☆', 5 - $stars) ?>
                                </p>
                            <?php else: ?>
                                <p class="mb-1 small text-success">
                                    <i class="bi bi-plus-circle-fill me-1"></i>Neuer Spot
                                </p>
                                <p class="mb-1 fw-semibold">
                                    <?= $spotName ?>
                                    <span class="badge bg-secondary ms-2"><?= $spotType ?></span>
                                </p>
                            <?php endif; ?>
                            <p class="mb-0 small text-secondary">
                                von
                                <a href="/profile.php?id=<?= $spotUserId ?>"
                                   class="text-info text-decoration-none"
                                   title="Profil ansehen"><?= $spotUser ?></a>
                            </p>
                        </div>
                        <time datetime="<?= htmlspecialchars($dateIso, ENT_QUOTES, 'UTF-8') ?>"
                              class="text-secondary small text-nowrap">
                            <?= htmlspecialchars($dateFormatted, ENT_QUOTES, 'UTF-8') ?>
                        </time>
                    </div>
                    <div class="d-flex gap-2">
                        <?php if (!$isComment && !$isRating): ?>
                        <a href="/?spot=<?= $spotId ?>"
                           class="btn btn-outline-light btn-sm">
                            <i class="bi bi-map me-1"></i>Auf der Karte anzeigen
                        </a>
                        <?php endif; ?>
                        <a href="/spot_detail.php?id=<?= $spotId ?>"
                           class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-info-circle me-1"></i>Zur Detailseite
                        </a>
                    </div>
                </article>
                <?php endforeach; ?>
            <?php endif; ?>
            </section>

        </div>
    </div>
</main>

<?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/foot_assets.php'; ?>

</body>
</html>

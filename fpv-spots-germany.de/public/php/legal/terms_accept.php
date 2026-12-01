<?php
declare(strict_types=1);
require_once __DIR__ . "/../../../private/php/core/session_init.php";
require_once __DIR__ . '/../../../private/php/core/db.php';
require_once __DIR__ . '/../../../private/php/core/session_guard.php';

// Entwertete Session still auf Gast setzen (Seite läuft ohne auth_check.php)
drop_stale_session($pdo);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Nicht eingeloggte Nutzer brauchen diese Seite nicht
if (!isset($_SESSION['user_id'])) {
    header('Location: /');
    exit;
}

// Bereits akzeptiert → weiterleiten
if (!empty($_SESSION['terms_ok'])) {
    header('Location: /');
    exit;
}

$isLoggedIn = true;
$username   = htmlspecialchars($_SESSION['username'] ?? '', ENT_QUOTES, 'UTF-8');
$csrfToken  = $_SESSION['csrf_token'];
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nutzungsbedingungen akzeptieren – FPV Spots Germany</title>
    <meta name="robots" content="noindex, nofollow">
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/head_assets.php'; ?>
    
    <link rel="stylesheet" href="<?= asset('/public/css/dashboard.css') ?>">
</head>
<body class="text-light">

<?php include __DIR__ . '/../../includes/header.php'; ?>

<main class="container my-5">
    <?php
        $pageTitle  = 'Bitte bestätige unsere Nutzungsbedingungen';
        $pageKicker = 'Einmal kurz bestätigen';
        $pageIcon   = 'bi-shield-exclamation';
        $pageNarrow = true;
        include __DIR__ . '/../../includes/page_head.php';
    ?>
    <article class="fsg-card fsg-card--prose">

        <p>
            Hallo <strong><?= $username ?></strong>,
        </p>
        <p>
            wir haben Nutzungsbedingungen eingeführt, die dich und alle Community-Mitglieder
            rechtlich absichern. Da FPV-Spots rechtlich komplex sind – Betretungsrechte,
            Luftrecht, Naturschutz – ist es wichtig, dass alle Nutzer die Eigenverantwortung
            für ihr Handeln anerkennen.
        </p>
        <p>
            <strong>Die Kernpunkte:</strong>
        </p>
        <ul class="small">
            <li>FPV Spots Germany ist eine reine Informationssammlung – kein Aufruf zu illegalem Betreten oder Fliegen.</li>
            <li>Jeder Nutzer ist selbst für die Einhaltung von Luftrecht, Betretungsrechten und Naturschutzverordnungen verantwortlich.</li>
            <li>Der Betreiber haftet nicht für die Richtigkeit nutzergenerierter Spot-Informationen.</li>
        </ul>
        <p>
            <a href="/nutzungsbedingungen.php" target="_blank" class="fw-semibold">
                <i class="bi bi-box-arrow-up-right me-1"></i>Nutzungsbedingungen vollständig lesen
            </a>
        </p>

        <form action="/private/php/legal/terms_accept_submit.php" method="POST">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <div class="form-check mb-3">
                <input type="checkbox" class="form-check-input" id="terms" name="terms" value="1" required>
                <label class="form-check-label" for="terms">
                    Ich habe die Nutzungsbedingungen gelesen und akzeptiere sie.
                </label>
            </div>
            <button type="submit" class="btn btn-primary btn-lg w-100">
                <i class="bi bi-check-circle me-1"></i>Akzeptieren und weiter
            </button>
        </form>

        <hr class="my-3">

        <form method="POST" action="/private/php/auth/logout_submit.php" class="d-inline">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <button type="submit" class="btn btn-outline-secondary w-100 btn-sm">
                Nicht akzeptieren und ausloggen
            </button>
        </form>

    </article>
</main>

<?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/foot_assets.php'; ?>
</body>
</html>

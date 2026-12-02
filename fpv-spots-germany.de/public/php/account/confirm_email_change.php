<?php
declare(strict_types=1);
// =============================================================
// Neue E-Mail-Adresse bestätigen – Link aus der Bestätigungsmail
//
// GET zeigt nur an, was passieren wird. Geändert wird erst per
// POST (Button): Link-Scanner der Mailanbieter rufen Links in
// Mails automatisch auf und dürfen dabei nichts auslösen.
// Läuft ohne auth_check.php – der Token allein berechtigt.
// =============================================================
require_once __DIR__ . "/../../../private/php/core/session_init.php";

require_once __DIR__ . '/../../../private/php/core/db.php';
require_once __DIR__ . '/../../../private/php/core/session_guard.php';
require_once __DIR__ . '/../../../private/php/core/email_change.php';

// Entwertete Session still auf Gast setzen (Seite läuft ohne auth_check.php)
drop_stale_session($pdo);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken  = $_SESSION['csrf_token'];
$isLoggedIn = isset($_SESSION['user_id']);
$username   = htmlspecialchars($_SESSION['username'] ?? '', ENT_QUOTES, 'UTF-8');

// Token aus URL prüfen (nur lesen)
$selector  = is_string($_GET['selector'] ?? null) ? $_GET['selector'] : '';
$validator = is_string($_GET['validator'] ?? null) ? $_GET['validator'] : '';
$token     = email_change_find_token($pdo, $selector, $validator, 'confirm');
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>E-Mail-Adresse bestätigen – FPV Spots Germany</title>
    <meta name="description" content="Bestätige die neue E-Mail-Adresse deines Kontos bei FPV Spots Germany.">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <link rel="canonical" href="https://fpv-spots-germany.de/confirm_email_change.php">
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/head_assets.php'; ?>
    <link rel="stylesheet" href="<?= asset('/public/css/dashboard.css') ?>">
</head>
<body class="text-light">

<?php include __DIR__ . '/../../includes/header.php'; ?>

    <main class="container mt-5">
        <div class="fsg-card" style="max-width: 440px; margin: auto;">
            <h1 class="fsg-h2">Neue E-Mail-Adresse bestätigen</h1>
            <?php if ($token !== null): ?>
                <p>
                    Dein Konto soll künftig die Adresse
                    <b class="text-primary"><?= htmlspecialchars((string)$token['new_email'], ENT_QUOTES, 'UTF-8') ?></b>
                    verwenden.
                </p>
                <p class="small">
                    Nach der Bestätigung werden <strong>alle Geräte abgemeldet</strong>.
                    Die bisherige Adresse bekommt einen Hinweis mit Rückgängig-Link.
                </p>
                <form action="/private/php/account/confirm_email_change_submit.php" method="post">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="selector" value="<?= htmlspecialchars($selector, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="validator" value="<?= htmlspecialchars($validator, ENT_QUOTES, 'UTF-8') ?>">
                    <button type="submit" class="btn btn-primary w-100 mb-2">Adresse bestätigen</button>
                </form>
            <?php else: ?>
                <div class="alert alert-danger">
                    Dieser Link ist ungültig, abgelaufen oder wurde bereits verwendet.
                </div>
            <?php endif; ?>
            <a href="/" class="btn btn-outline-secondary w-100">Zur Startseite</a>
        </div>
    </main>

<?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/foot_assets.php'; ?>
</body>
</html>

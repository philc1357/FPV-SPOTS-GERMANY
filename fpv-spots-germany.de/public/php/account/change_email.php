<?php
declare(strict_types=1);
require_once __DIR__ . "/../../../private/php/core/session_init.php";
require_once __DIR__ . '/../../../private/php/core/auth_check.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if (!isset($_SESSION['user_id'])) {
    header('Location: /');
    exit;
}

$isLoggedIn = true;
$username   = htmlspecialchars($_SESSION['username'] ?? '', ENT_QUOTES, 'UTF-8');
$csrfToken  = $_SESSION['csrf_token'];
$userId     = (int)$_SESSION['user_id'];

require_once __DIR__ . '/../../../private/php/core/db.php';
$stmt = $pdo->prepare("SELECT email FROM users WHERE id = ?");
$stmt->execute([$userId]);
$userData = $stmt->fetch();
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>E-Mail ändern – FPV Spots Germany</title>
    <meta name="robots" content="noindex, nofollow">
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/head_assets.php'; ?>
    
    <link rel="stylesheet" href="<?= asset('/public/css/dashboard.css') ?>">
</head>
<body class="text-light">

<?php include __DIR__ . '/../../includes/header.php'; ?>

    <main class="container mt-5">
        <div class="fsg-card" style="max-width: 440px; margin: auto;">
        <h1 class="fsg-h2">E-Mail ändern</h1>
        <p>Aktuelle Email: <span><b class="text-primary"><?= htmlspecialchars($userData['email'] ?? '', ENT_QUOTES, 'UTF-8') ?></b></span></p>
        <form action="/private/php/account/change_email_submit.php" method="post">
            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
            <!-- Autofill unterbinden: Die Passwort-Bestätigung soll bewusst
                 eingetippt werden (Schutz bei offen gelassenem Rechner).
                 - Passwortfeld mit autocomplete="new-password": Browser füllen
                   dort kein gespeichertes Passwort ein ("off" ignorieren sie).
                 - Verstecktes Benutzername-Feld: ordnet das Formular dem Konto
                   zu, damit der Browser „Neue Email“ nicht als Login-Feld nutzt
                   und nach dem Absenden keinen Fremd-Eintrag speichern will.
                   Wird serverseitig nicht ausgewertet. -->
            <input type="text" name="pm_username" value="<?= $username ?>" autocomplete="username" class="d-none" tabindex="-1" aria-hidden="true">
            <label for="new_email" class="mb-2">Neue Email:</label>
            <input id="new_email" type="email" class="form-control mb-2" name="new_email" maxlength="255" required autocomplete="off">
            <label for="current_password" class="mb-2">Aktuelles Passwort zur Bestätigung:</label>
            <input id="current_password" type="password" class="form-control mb-2" name="current_password" maxlength="72" required autocomplete="new-password">
            <p class="small mb-3">
                Wir schicken dir einen Bestätigungslink an die neue Adresse. Erst nach dem Klick
                darauf wird sie übernommen. Danach wirst du auf allen Geräten abgemeldet.
            </p>
            <button type="submit" class="btn btn-primary">Bestätigen</button>
            <a href="/dashboard.php" class="btn btn-outline-secondary">Zurück</a>
        </form>
    </div>
    </main>

<?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/foot_assets.php'; ?>
</body>
</html>
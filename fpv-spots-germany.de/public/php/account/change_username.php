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
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Benutzername ändern – FPV Spots Germany</title>
    <meta name="robots" content="noindex, nofollow">
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/head_assets.php'; ?>
    
    <link rel="stylesheet" href="<?= asset('/public/css/dashboard.css') ?>">
</head>
<body class="text-light">

<?php include __DIR__ . '/../../includes/header.php'; ?>

    <main class="container mt-5">
        <div class="fsg-card" style="max-width: 440px; margin: auto;">
        <h1 class="fsg-h2">Benutzername ändern</h1>
        <p>Aktueller Benutzername: <span><b class="text-primary"><?= $username ?></b></span></p>
        <form action="/private/php/account/change_username_submit.php" method="post">
            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
            <!-- Autofill unterbinden: Die Passwort-Bestätigung soll bewusst
                 eingetippt werden (Schutz bei offen gelassenem Rechner).
                 - Passwortfeld mit autocomplete="new-password": Browser füllen
                   dort kein gespeichertes Passwort ein ("off" ignorieren sie).
                 - Verstecktes Benutzername-Feld: ordnet das Formular dem Konto
                   zu, damit der Browser kein sichtbares Feld als Login-Feld nutzt.
                   Wird serverseitig nicht ausgewertet. -->
            <input type="text" name="pm_username" value="<?= $username ?>" autocomplete="username" class="d-none" tabindex="-1" aria-hidden="true">
            <label for="new_username" class="mb-2">Neuer Benutzername:</label>
            <input id="new_username" type="text" class="form-control mb-2" name="new_username" autocomplete="off" minlength="5" maxlength="50" required>
            <label for="current_password" class="mb-2">Aktuelles Passwort zur Bestätigung:</label>
            <input id="current_password" type="password" class="form-control mb-2" name="current_password" maxlength="72" required autocomplete="new-password">
            <p class="small mb-3">
                Erlaubt: 5–50 Zeichen, Buchstaben, Zahlen, _ und -. Der Name lässt sich nur
                einmal in 30 Tagen ändern und gilt auch als Login-Name.
            </p>
            <button type="submit" class="btn btn-primary">Bestätigen</button>
            <a href="/dashboard.php" class="btn btn-outline-secondary">Zurück</a>
        </form>
    </div>
    </main>

<?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/foot_assets.php'; ?>
</body>
</html>
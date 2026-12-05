<?php
/* ============================================================
   Hinweisseite: Spot nur fuer Mitglieder (Gast-Ansicht)

   Wird von spot_detail.php eingebunden, wenn ein Gast einen Spot
   mit visibility = 'members' aufruft. Verraet bewusst weder Name
   noch Koordinaten des Spots. Status 403, nicht indexierbar.

   Erwartet (wie header.php): $isLoggedIn, $username, $csrfToken, $pdo
   ============================================================ */
http_response_code(403);
header('X-Robots-Tag: noindex, nofollow');
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nur für Mitglieder – FPV Spots Germany</title>
    <meta name="description" content="Dieser FPV Spot ist nur für eingeloggte Mitglieder sichtbar.">
    <meta name="robots" content="noindex, nofollow">
    <link rel="canonical" href="https://fpv-spots-germany.de/">
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/head_assets.php'; ?>
</head>
<body class="text-light">

<?php include __DIR__ . '/header.php'; ?>
<?php include __DIR__ . '/login_modal.php'; ?>
<?php include __DIR__ . '/register_modal.php'; ?>

<main class="container py-5">
    <section class="fsg-card text-center mx-auto spot-members-only" aria-labelledby="membersOnlyTitle">
        <div class="spot-members-only-icon" aria-hidden="true"><i class="bi bi-people-fill"></i></div>
        <h1 id="membersOnlyTitle" class="h3 mb-2">Nur für Mitglieder</h1>
        <p class="text-secondary mb-4">
            Dieser Spot wurde von seinem Ersteller nur für eingeloggte Mitglieder freigegeben.
            Melde dich an oder registriere dich kostenlos, um ihn zu sehen.
        </p>
        <div class="d-flex flex-wrap justify-content-center gap-2">
            <button type="button" class="fsg-btn fsg-btn--primary" data-bs-toggle="modal" data-bs-target="#loginModal">
                <i class="bi bi-box-arrow-in-right" aria-hidden="true"></i> Einloggen
            </button>
            <button type="button" class="fsg-btn" data-bs-toggle="modal" data-bs-target="#registerModal">
                <i class="bi bi-person-plus" aria-hidden="true"></i> Registrieren
            </button>
        </div>
        <p class="mt-4 mb-0 small"><a href="/">Zurück zur Karte</a></p>
    </section>
</main>

<?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/foot_assets.php'; ?>
</body>
</html>

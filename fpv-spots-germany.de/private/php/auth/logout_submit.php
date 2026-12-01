<?php
declare(strict_types=1);
// =============================================================
// Logout (dieses Gerät)
//
// Erlaubt mit gültigem CSRF-Token – oder, wenn die Session schon
// abgelaufen ist und das Token deshalb fehlt, bei nachweislich
// eigener Herkunft. Sonst bliebe nach Ablauf der Session das
// Remember-Me-Cookie stehen und die nächste Seite würde den Nutzer
// sofort wieder anmelden.
// Bewusst OHNE auth_check.php: kein Auto-Login vor dem Logout.
// =============================================================
require_once __DIR__ . "/../core/session_init.php";
require_once __DIR__ . "/../core/session_guard.php";
require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . "/../core/redirect.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /');
    exit;
}

$redirect = strip_login_params(safe_redirect_target(post_str('redirect')));
$allowed  = csrf_valid(post_str('csrf_token'))
    || (!isset($_SESSION['user_id']) && same_origin_request());

if ($allowed) {
    // ---------------------------------------------------------
    // Token-Familie widerrufen, protokollieren, Session beenden
    // ---------------------------------------------------------
    $userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;

    try {
        if (isset($_SESSION['remember_family'])) {
            revoke_remember_family($pdo, (string)$_SESSION['remember_family']);
        }
        $tokenOwner = forget_remember_cookie($pdo);
        $userId ??= $tokenOwner;

        if ($userId !== null) {
            $pdo->prepare(
                "INSERT INTO audit_logs (user_id, action, ip_address)
                 SELECT id, 'LOGOUT', ? FROM users WHERE id = ?"
            )->execute([client_ip(), $userId]);
        }
    } catch (PDOException $e) {
        error_log('logout_submit.php error: ' . $e->getMessage());
    }

    clear_remember_cookie();
    destroy_current_session();
    header('Location: ' . $redirect);
    exit;
}

// -------------------------------------------------------------
// Nicht zuordenbar (z. B. veralteter Tab): nie still abbrechen,
// sonst hält sich der Nutzer fälschlich für abgemeldet.
// -------------------------------------------------------------
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
http_response_code(403);
$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Abmelden bestätigen – FPV Spots Germany</title>
    <meta name="robots" content="noindex, nofollow">
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/head_assets.php'; ?>
</head>
<body class="bg-dark text-light">
    <main class="container mt-5">
        <div class="card bg-secondary text-white p-4" style="max-width: 400px; margin: auto;">
            <div class="alert alert-warning">
                Du bist noch <strong>nicht</strong> abgemeldet, weil die Seite veraltet war. Bitte bestätige die Abmeldung.
            </div>
            <form method="POST" action="/private/php/auth/logout_submit.php">
                <input type="hidden" name="csrf_token" value="<?= $e($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="redirect" value="<?= $e($redirect) ?>">
                <button type="submit" class="btn btn-danger w-100">Jetzt abmelden</button>
            </form>
            <a href="/" class="btn btn-outline-light w-100 mt-2">Abbrechen</a>
        </div>
    </main>
</body>
</html>

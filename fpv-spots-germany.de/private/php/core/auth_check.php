<?php
declare(strict_types=1);
// =============================================================
// Auto-Login über Remember-Me-Cookie
// Wird VOR session_start()-abhängiger Logik eingebunden.
// Voraussetzung: session_start() wurde bereits aufgerufen.
// =============================================================
require_once __DIR__ . '/session_guard.php';

// -------------------------------------------------------------
// Ablauf (Details zu Familien und Rotation: remember_me.php):
//  1. Token nachschlagen, Validator zeitkonstant vergleichen
//  2. Falscher Validator oder Wiederverwendung eines rotierten
//     Tokens nach dem Kulanzfenster -> Diebstahl: Familie widerrufen
//  3. Session aufbauen (inkl. neuem CSRF-Token, Audit-Log). Version
//     und Familie stammen aus demselben SELECT wie der Token – eine
//     gleichzeitige Passwortänderung kippt die Session sofort wieder.
//  4. Token rotieren
// -------------------------------------------------------------
if (!isset($_SESSION['user_id']) && has_remember_cookie()) {
    if (!isset($pdo)) {
        require_once __DIR__ . '/db.php';
    }

    $rmToken = find_remember_token($pdo);

    if ($rmToken === null) {
        // Unbekannt, abgelaufen oder falsches Format
        clear_remember_cookie();
    } elseif (!$rmToken['valid'] || (int)$rmToken['reused'] === 1 || (int)$rmToken['version_ok'] !== 1) {
        revoke_remember_family($pdo, (string)$rmToken['family_id']);
        clear_remember_cookie();
        $pdo->prepare("INSERT INTO audit_logs (user_id, action, ip_address) VALUES (?, 'REMEMBER_TOKEN_REUSE', ?)")
            ->execute([$rmToken['user_id'], client_ip()]);
    } else {
        session_regenerate_id(true);
        $_SESSION['user_id']         = (int)$rmToken['user_id'];
        $_SESSION['username']        = $rmToken['username'];
        $_SESSION['is_admin']        = (int)$rmToken['admin'] === 1;
        $_SESSION['terms_ok']        = !empty($rmToken['terms_accepted_at']);
        $_SESSION['session_version'] = (int)$rmToken['session_version'];
        $_SESSION['remember_family'] = (string)$rmToken['family_id'];
        $_SESSION['csrf_token']      = bin2hex(random_bytes(32));

        $pdo->prepare("UPDATE users SET last_seen = NOW() WHERE id = ?")->execute([$rmToken['user_id']]);
        $pdo->prepare("INSERT INTO audit_logs (user_id, action, ip_address) VALUES (?, 'LOGIN_REMEMBER_ME', ?)")
            ->execute([$rmToken['user_id'], client_ip()]);

        rotate_remember_token($pdo, $rmToken);
    }
    unset($rmToken);
}

// =============================================================
// Session-Freshness prüfen
// Sessions mit veralteter Kontoversion oder widerrufener Remember-Me-
// Familie werden hier beendet – so wirken Passwortänderung, Logout und
// "Überall abmelden" auf allen Geräten.
// =============================================================
if (isset($_SESSION['user_id'])) {
    if (!isset($pdo)) {
        require_once __DIR__ . '/db.php';
    }
    enforce_session_freshness($pdo);
}

// =============================================================
// Terms-of-Service-Wall
// Eingeloggte Nutzer ohne akzeptierte Nutzungsbedingungen werden
// auf die Akzeptanz-Seite weitergeleitet. Ergebnis wird in der
// Session gecacht, um wiederholte DB-Abfragen zu vermeiden.
// =============================================================
if (isset($_SESSION['user_id'])) {
    // Ausnahmen: Akzeptanz-Seite, Submit-Handler, Logout. Verglichen wird
    // die tatsächlich ausgeführte Datei – REQUEST_URI enthält die Query
    // und wäre mit "?x=/terms_accept" fälschbar.
    $isExempt = in_array(
        basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')),
        ['terms_accept.php', 'terms_accept_submit.php', 'logout_submit.php', 'logout_all_submit.php'],
        true
    );

    if (!$isExempt) {
        // terms_ok wurde noch nicht in dieser Session gesetzt → einmalig DB prüfen
        if (!isset($_SESSION['terms_ok'])) {
            if (!isset($pdo)) {
                require_once __DIR__ . '/db.php';
            }
            $tStmt = $pdo->prepare("SELECT terms_accepted_at FROM users WHERE id = ? LIMIT 1");
            $tStmt->execute([(int)$_SESSION['user_id']]);
            $tRow = $tStmt->fetchColumn();
            $_SESSION['terms_ok'] = !empty($tRow);
        }

        if ($_SESSION['terms_ok'] === false) {
            // API-Endpunkte: JSON-Fehler statt Redirect
            if (wants_json_response()) {
                header('Content-Type: application/json; charset=utf-8');
                http_response_code(403);
                echo json_encode(['error' => 'terms_not_accepted', 'redirect' => '/terms_accept.php']);
                exit;
            }
            header('Location: /terms_accept.php');
            exit;
        }
    }
}

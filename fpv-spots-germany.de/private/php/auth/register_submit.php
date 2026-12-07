<?php
declare(strict_types=1);
require_once __DIR__ . "/../core/session_init.php";

require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/password_blacklist.php';
require_once __DIR__ . '/../core/redirect.php';
require_once __DIR__ . '/../core/rate_limit.php';
require_once __DIR__ . '/../core/username_rules.php';
require_once __DIR__ . '/../core/analytics.php';   // PRG-Marker fuer die Reichweitenmessung

function register_flash_redirect(string $type, string $msg, string $redirect, bool $reopen): void {
    $_SESSION['register_flash'] = ['type' => $type, 'msg' => $msg];
    $target = safe_redirect_target($redirect);
    if ($reopen) {
        $sep = (strpos($target, '?') === false) ? '?' : '&';
        $target .= $sep . 'showRegister=1';
    }
    header('Location: ' . $target);
    exit;
}

function register_success_redirect(string $msg): void {
    $_SESSION['login_flash'] = ['type' => 'success', 'msg' => $msg];
    header('Location: ' . umami_prg_marker('/?showLogin=1', 'registrierung'));
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: /");
    exit;
}

// post_str(): ein Array als redirect würde unter strict_types sonst einen TypeError (500) auslösen
$redirectRaw = post_str('redirect', '/');

if (!csrf_valid(post_str('csrf_token'))) {
    register_flash_redirect('danger', 'Sicherheits-Token ungültig. Bitte Seite neu laden.', $redirectRaw, true);
}

$username = trim(post_str('username'));
$email    = trim(post_str('email'));
$pass1    = post_str('password_field1');
$pass2    = post_str('password');

$ip = client_ip();

if (empty($username) || empty($email) || empty($pass1) || empty($pass2)) {
    register_flash_redirect('danger', 'Bitte alle Felder ausfüllen.', $redirectRaw, true);
} elseif (strlen($username) < 5 || strlen($username) > 50
       || !preg_match('/^[a-zA-Z0-9_\-]+$/', $username)) {
    register_flash_redirect('danger', 'Benutzername: 5–50 Zeichen, nur Buchstaben, Zahlen, _ und -.', $redirectRaw, true);
} elseif (username_is_reserved($username)) {
    register_flash_redirect('danger', 'Dieser Benutzername ist reserviert. Bitte wähle einen anderen.', $redirectRaw, true);
} elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
    register_flash_redirect('danger', 'Bitte eine gültige E-Mail-Adresse eingeben.', $redirectRaw, true);
} elseif (!hash_equals($pass1, $pass2)) {
    register_flash_redirect('danger', 'Die Passwörter stimmen nicht überein.', $redirectRaw, true);
} elseif (strlen($pass1) < 8) {
    register_flash_redirect('danger', 'Das Passwort muss mindestens 8 Zeichen lang sein.', $redirectRaw, true);
} elseif (strlen($pass1) > 72) {
    register_flash_redirect('danger', 'Das Passwort darf maximal 72 Zeichen lang sein (Umlaute und Sonderzeichen zählen doppelt).', $redirectRaw, true);
} elseif (is_blacklisted_password($pass1)) {
    register_flash_redirect('danger', 'Dieses Passwort ist zu häufig verwendet. Bitte wähle ein sichereres.', $redirectRaw, true);
} elseif (post_str('terms') !== '1') {
    register_flash_redirect('danger', 'Bitte akzeptiere die Nutzungsbedingungen.', $redirectRaw, true);
}

// =============================================================
// Rate-Limit: max. 5 Versuche in 15 Minuten und 10 in 24 Stunden
// pro IP (IPv6: je /64)
//
// Die Meldung "bereits vergeben" verrät, ob eine E-Mail registriert
// ist – das Tageslimit bremst das Durchprobieren von Adressen.
// Prüfen und Verbuchen laufen unter Sperre und VOR dem INSERT, sonst
// umgehen parallele Anfragen das Limit. Gezählt wird nur
// REGISTER_ATTEMPT; Eingabefehler (oben) zählen nicht mit.
// =============================================================
function reserve_register_attempt(PDO $pdo, string $ip): bool
{
    [$ipSql, $ipParam] = rate_limit_ip_condition($ip);
    $lock = 'register-ip|' . $ipParam;

    if (!rate_limit_lock($pdo, $lock)) {
        return false;
    }

    try {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) AS per_day,
                    COALESCE(SUM(created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)), 0) AS per_quarter
             FROM audit_logs
             WHERE action = 'REGISTER_ATTEMPT'
               AND $ipSql
               AND created_at > DATE_SUB(NOW(), INTERVAL 24 HOUR)"
        );
        $stmt->execute([$ipParam]);
        $count = $stmt->fetch();

        if ((int)$count['per_quarter'] >= 5 || (int)$count['per_day'] >= 10) {
            return false;
        }

        $pdo->prepare("INSERT INTO audit_logs (action, ip_address) VALUES ('REGISTER_ATTEMPT', ?)")
            ->execute([$ip]);
        return true;
    } finally {
        rate_limit_unlock($pdo, $lock);
    }
}

try {
    $attemptAllowed = reserve_register_attempt($pdo, $ip);
} catch (PDOException $e) {
    error_log('register_submit.php rate limit: ' . $e->getMessage());
    register_flash_redirect('danger', 'Fehler beim Speichern.', $redirectRaw, true);
}
if (!$attemptAllowed) {
    http_response_code(429);
    register_flash_redirect('danger', 'Zu viele Registrierungsversuche. Bitte versuche es später erneut.', $redirectRaw, true);
}

$passwordHash = password_hash($pass1, PASSWORD_DEFAULT);

try {
    $sql = "INSERT INTO users (username, email, password_hash, terms_accepted_at) VALUES (?, ?, ?, NOW())";
    $stmt = $pdo->prepare($sql);

    if ($stmt->execute([$username, $email, $passwordHash])) {
        $userId = $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO audit_logs (user_id, action, ip_address) VALUES (?, 'REGISTER_SUCCESS', ?)")
            ->execute([$userId, $ip]);
        register_success_redirect('Registrierung erfolgreich! Du kannst dich jetzt einloggen.');
    }
    register_flash_redirect('danger', 'Fehler beim Speichern.', $redirectRaw, true);
} catch (PDOException $e) {
    error_log('register_submit.php: ' . $e->getMessage());
    $pdo->prepare("INSERT INTO audit_logs (action, ip_address) VALUES ('REGISTER_FAILED', ?)")
        ->execute([$ip]);
    if ($e->getCode() == 23000) {
        register_flash_redirect('danger', 'Benutzername oder E-Mail bereits vergeben.', $redirectRaw, true);
    }
    register_flash_redirect('danger', 'Fehler beim Speichern.', $redirectRaw, true);
}

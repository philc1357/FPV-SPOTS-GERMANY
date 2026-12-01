<?php
declare(strict_types=1);
// =============================================================
// Passwort vergessen – Form-Submit
// =============================================================
require_once __DIR__ . "/../core/session_init.php";

require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/session_guard.php';
require_once __DIR__ . '/../core/rate_limit.php';

// =============================================================
// Mindestdauer gegen Konto-Erkennung über die Antwortzeit
//
// Nur bei existierenden Konten wird eine Mail verschickt, und das
// dauert messbar länger. Jede angenommene Anfrage wird deshalb auf
// RESET_MIN_SECONDS aufgefüllt. Der SMTP-Timeout liegt knapp
// darunter; er gilt je SMTP-Schritt, nicht für die ganze Sitzung.
// Versand nach der Antwort scheidet aus: Das lief auf dem Shared
// Hosting nicht zuverlässig (siehe core/discord.php).
// =============================================================
const RESET_MIN_SECONDS  = 4.0;
const RESET_SMTP_TIMEOUT = 3;

$startedAt = hrtime(true);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /forgot_password.php');
    exit;
}

if (!csrf_valid(post_str('csrf_token'))) {
    die('CSRF-Fehler');
}

// =============================================================
// Limits prüfen und Anfrage SOFORT verbuchen
//
// Beides unter Sperre und vor dem Mailversand – sonst sehen
// parallele Anfragen noch den alten Zählerstand und umgehen das
// Limit (Mail-Flut). Reihenfolge immer IP vor Konto, damit sich
// zwei Anfragen nicht gegenseitig blockieren.
//
//  - IP:    max. 3 Anfragen in 5 Minuten (IPv6: je /64)
//  - Konto: max. 1 Reset-Mail in 10 Minuten. Gedrosselte Anfragen
//           werden separat geloggt, damit das Zeitfenster ab der
//           letzten verbuchten Mail zählt. Die Antwort bleibt
//           identisch (keine User-Enumeration).
//
// Rückgabe: 'limited' (IP-Limit), 'invalid' (keine gültige Adresse),
// 'send' (Mail verschicken) oder 'silent' (kein Konto bzw. gedrosselt)
// =============================================================
function reserve_reset_request(PDO $pdo, string $email, string $ip): string
{
    [$ipSql, $ipParam] = rate_limit_ip_condition($ip);
    $ipLock = 'reset-ip|' . $ipParam;

    if (!rate_limit_lock($pdo, $ipLock)) {
        return 'limited';
    }

    try {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM audit_logs
             WHERE action IN ('PASSWORD_RESET_REQUESTED', 'PASSWORD_RESET_THROTTLED')
               AND $ipSql
               AND created_at > DATE_SUB(NOW(), INTERVAL 5 MINUTE)"
        );
        $stmt->execute([$ipParam]);
        if ((int)$stmt->fetchColumn() >= 3) {
            return 'limited';
        }

        // Ungültige Eingaben werden nicht verbucht
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'invalid';
        }

        $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, ip_address) VALUES (?, ?, ?)");

        $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
        $stmt->execute([$email]);
        $userId = $stmt->fetchColumn();

        if ($userId === false) {
            // Auch bei nicht existierender E-Mail loggen (für das IP-Limit)
            $log->execute([null, 'PASSWORD_RESET_REQUESTED', $ip]);
            return 'silent';
        }

        $userId   = (int)$userId;
        $acctLock = 'reset-user|' . $userId;
        if (!rate_limit_lock($pdo, $acctLock)) {
            $log->execute([$userId, 'PASSWORD_RESET_THROTTLED', $ip]);
            return 'silent';
        }

        try {
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) FROM audit_logs
                 WHERE action = 'PASSWORD_RESET_REQUESTED'
                   AND user_id = ?
                   AND created_at > DATE_SUB(NOW(), INTERVAL 10 MINUTE)"
            );
            $stmt->execute([$userId]);
            $throttled = (int)$stmt->fetchColumn() >= 1;

            $log->execute([
                $userId,
                $throttled ? 'PASSWORD_RESET_THROTTLED' : 'PASSWORD_RESET_REQUESTED',
                $ip,
            ]);
            return $throttled ? 'silent' : 'send';
        } finally {
            rate_limit_unlock($pdo, $acctLock);
        }
    } finally {
        rate_limit_unlock($pdo, $ipLock);
    }
}

// =============================================================
// Token anlegen (Selector/Validator-Pattern)
//
// Die Nutzerzeile wird per E-Mail erneut und mit FOR UPDATE gelesen:
// Ändert der Inhaber gerade seine Adresse, entsteht kein Token mehr
// für das alte Postfach. Rückgabe: Reset-URL oder null.
// =============================================================
function create_reset_url(PDO $pdo, string $email): ?string
{
    // Abgelaufene Tokens aller User bereinigen
    $pdo->exec("DELETE FROM password_reset_tokens WHERE expires_at < NOW()");

    $selector  = bin2hex(random_bytes(16));
    $validator = bin2hex(random_bytes(32));

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1 FOR UPDATE");
        $stmt->execute([$email]);
        $userId = $stmt->fetchColumn();

        if ($userId === false) {
            $pdo->rollBack();
            return null;
        }

        // Alte Tokens löschen
        $pdo->prepare("DELETE FROM password_reset_tokens WHERE user_id = ?")->execute([$userId]);

        // Gültigkeit 1 Stunde – in SQL berechnet, da die DB in UTC und
        // PHP in Europe/Berlin läuft (PHP-date() wäre um 1–2 h verschoben)
        $pdo->prepare(
            "INSERT INTO password_reset_tokens (selector, validator_hash, user_id, expires_at)
             VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))"
        )->execute([$selector, hash('sha256', $validator), $userId]);

        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return "https://fpv-spots-germany.de/reset_password.php?selector="
         . urlencode($selector) . "&validator=" . urlencode($validator);
}

// =============================================================
// Ablauf: verbuchen -> Token -> Mail -> auf Mindestdauer auffüllen
// Fehler werden nur geloggt; die Antwort bleibt in jedem Fall gleich.
// =============================================================
$email = trim(post_str('email'));
$ip    = client_ip();

$decision = 'silent';

try {
    $decision = reserve_reset_request($pdo, $email, $ip);

    if ($decision === 'limited') {
        http_response_code(429);
        $rateLimited = true;
    } elseif ($decision === 'send') {
        $resetUrl = create_reset_url($pdo, $email);

        // E-Mail senden
        if ($resetUrl !== null) {
            require_once __DIR__ . '/../core/mailer_info.php';

            $mailer->addAddress($email);
            $mailer->Timeout = RESET_SMTP_TIMEOUT;
            $mailer->isHTML(true);
            $mailer->Subject = 'Passwort zurücksetzen – FPV Spots Germany';
            $mailer->Body = '
                <div style="font-family:Arial,sans-serif; max-width:500px; margin:auto; padding:20px;">
                    <h2 style="color:#198754;">FPV Spots Germany</h2>
                    <p>Du hast eine Anfrage zum Zurücksetzen deines Passworts gestellt.</p>
                    <p>Klicke auf den folgenden Button, um ein neues Passwort zu setzen:</p>
                    <p style="text-align:center; margin:30px 0;">
                        <a href="' . htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8') . '"
                           style="background:#198754; color:#fff; padding:12px 24px; text-decoration:none; border-radius:6px; font-weight:bold;">
                            Passwort zurücksetzen
                        </a>
                    </p>
                    <p style="color:#666; font-size:13px;">Dieser Link ist 1 Stunde gültig. Falls du diese Anfrage nicht gestellt hast, kannst du diese E-Mail ignorieren.</p>
                </div>';
            $mailer->AltBody = "Passwort zurücksetzen – FPV Spots Germany\n\n"
                             . "Klicke auf den folgenden Link, um dein Passwort zurückzusetzen:\n"
                             . $resetUrl . "\n\n"
                             . "Dieser Link ist 1 Stunde gültig.";

            $mailer->send();
        }
    }
} catch (\Throwable $e) {
    error_log('forgot_password_submit.php error: ' . $e->getMessage());
}

// Nur verbuchte Anfragen warten lassen. IP-Limit und ungültige Adressen
// hängen nicht vom Konto ab – und da sie nicht gezählt werden, ließen sich
// mit der Wartezeit sonst unbegrenzt PHP-Prozesse blockieren.
if ($decision === 'send' || $decision === 'silent') {
    $elapsed = (hrtime(true) - $startedAt) / 1e9;
    if ($elapsed < RESET_MIN_SECONDS) {
        usleep((int)round((RESET_MIN_SECONDS - $elapsed) * 1e6));
    } else {
        // Bewusst ohne E-Mail/User-ID – nur Hinweis, die Konstante anzuheben
        error_log(sprintf('forgot_password_submit.php: Mindestdauer ueberschritten (%.2f s)', $elapsed));
    }
}

// Entwertete Session still auf Gast setzen (nach der CSRF-Prüfung,
// denn das Token wird dabei erneuert)
drop_stale_session($pdo);

// Immer gleiche Erfolgsmeldung (kein User-Enumeration)
$csrfToken = $_SESSION['csrf_token'];
$isLoggedIn = isset($_SESSION['user_id']);
$username = htmlspecialchars($_SESSION['username'] ?? '', ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Passwort vergessen – FPV Spots Germany</title>
    <meta name="robots" content="noindex, nofollow">
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/head_assets.php'; ?>
    <link rel="stylesheet" href="<?= asset('/public/css/dashboard.css') ?>">
</head>
<body class="text-light">

<?php include __DIR__ . '/../../../public/includes/header.php'; ?>

    <main class="container mt-5">
        <div class="card bg-secondary text-white p-4" style="max-width: 400px; margin: auto;">
            <?php if (isset($rateLimited)): ?>
                <div class="alert alert-danger">Zu viele Anfragen. Bitte warte 5 Minuten.</div>
            <?php else: ?>
                <div class="alert alert-success">
                    Falls ein Konto mit dieser E-Mail-Adresse existiert, wurde ein Link zum Zurücksetzen gesendet.
                </div>
            <?php endif; ?>
            <a href="/" class="btn btn-primary w-100">Zur Startseite</a>
        </div>
    </main>

<?php include $_SERVER['DOCUMENT_ROOT'] . '/public/includes/foot_assets.php'; ?>
</body>
</html>

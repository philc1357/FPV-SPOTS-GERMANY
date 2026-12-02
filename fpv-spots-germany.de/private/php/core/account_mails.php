<?php
declare(strict_types=1);
// =============================================================
// Konto-Benachrichtigungen per E-Mail
//
// Sicherheitsrelevante Änderungen am Konto werden dem Inhaber
// per Mail gemeldet – so fällt eine Übernahme durch Dritte auf.
// Mailfehler werden nur geloggt und brechen den Ablauf nie ab.
// =============================================================

// -------------------------------------------------------------
// Hinweis-Mail "Dein Passwort wurde geändert"
// $via: 'change' (im Konto geändert) oder 'reset' (per Mail-Link)
// -------------------------------------------------------------
if (!function_exists('send_password_changed_mail')) {
    function send_password_changed_mail(string $email, string $username, string $via): void
    {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        try {
            // require statt require_once: liefert bei jedem Aufruf einen
            // frischen, funktionslokalen $mailer
            require __DIR__ . '/mailer_info.php';

            $name    = htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
            $wie     = $via === 'reset' ? 'über den „Passwort vergessen“-Link' : 'in deinen Kontoeinstellungen';
            $zeit    = date('d.m.Y \u\m H:i') . ' Uhr';
            $resetUrl = 'https://fpv-spots-germany.de/forgot_password.php';
            $kontaktUrl = 'https://fpv-spots-germany.de/kontakt.php';

            $mailer->addAddress($email);
            $mailer->isHTML(true);
            $mailer->Subject = 'Dein Passwort wurde geändert – FPV Spots Germany';
            $mailer->Body = '
                <div style="font-family:Arial,sans-serif; max-width:500px; margin:auto; padding:20px;">
                    <h2 style="color:#198754;">FPV Spots Germany</h2>
                    <p>Hallo ' . $name . ',</p>
                    <p>das Passwort deines Kontos wurde am ' . $zeit . ' ' . $wie . ' geändert.
                       Aus Sicherheitsgründen wurdest du auf allen Geräten abgemeldet.</p>
                    <p>Warst du das selbst, musst du nichts weiter tun.</p>
                    <p><strong>Warst du das nicht?</strong> Setze dein Passwort sofort zurück und melde dich bei uns:</p>
                    <p style="text-align:center; margin:30px 0;">
                        <a href="' . $resetUrl . '"
                           style="background:#198754; color:#fff; padding:12px 24px; text-decoration:none; border-radius:6px; font-weight:bold;">
                            Passwort zurücksetzen
                        </a>
                    </p>
                    <p style="color:#666; font-size:13px;">Kontakt: <a href="' . $kontaktUrl . '">' . $kontaktUrl . '</a></p>
                </div>';
            $mailer->AltBody = "Hallo $username,\n\n"
                             . "das Passwort deines Kontos wurde am $zeit $wie geändert. "
                             . "Aus Sicherheitsgründen wurdest du auf allen Geräten abgemeldet.\n\n"
                             . "Warst du das nicht? Setze dein Passwort sofort zurück:\n$resetUrl\n\n"
                             . "Kontakt: $kontaktUrl";

            $mailer->send();
        } catch (\Throwable $e) {
            error_log('send_password_changed_mail failed: ' . $e->getMessage());
        }
    }
}

// -------------------------------------------------------------
// Gemeinsamer Versand-Helfer für die Mails unten.
// $html ist bereits fertig escaptes Markup, $text die Klartextfassung.
// -------------------------------------------------------------
if (!function_exists('send_account_mail')) {
    function send_account_mail(string $to, string $subject, string $html, string $text, string $context): void
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        try {
            require __DIR__ . '/mailer_info.php';

            $mailer->addAddress($to);
            $mailer->isHTML(true);
            $mailer->Subject = $subject;
            $mailer->Body    = '
                <div style="font-family:Arial,sans-serif; max-width:500px; margin:auto; padding:20px;">
                    <h2 style="color:#198754;">FPV Spots Germany</h2>' . $html . '
                </div>';
            $mailer->AltBody = $text;

            $mailer->send();
        } catch (\Throwable $e) {
            error_log($context . ' failed: ' . $e->getMessage());
        }
    }
}

// -------------------------------------------------------------
// Bestätigungslink an die NEUE Adresse
// Erst wenn der Link geöffnet und bestätigt wird, gilt die Adresse.
// -------------------------------------------------------------
if (!function_exists('send_email_change_confirm_mail')) {
    function send_email_change_confirm_mail(string $newEmail, string $username, string $confirmUrl): void
    {
        $name    = htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
        $urlHtml = htmlspecialchars($confirmUrl, ENT_QUOTES, 'UTF-8');

        send_account_mail(
            $newEmail,
            'Bestätige deine neue E-Mail-Adresse – FPV Spots Germany',
            '<p>Hallo ' . $name . ',</p>
             <p>du möchtest diese Adresse für dein Konto bei FPV Spots Germany verwenden.
                Bestätige das bitte innerhalb von 24 Stunden:</p>
             <p style="text-align:center; margin:30px 0;">
                 <a href="' . $urlHtml . '"
                    style="background:#198754; color:#fff; padding:12px 24px; text-decoration:none; border-radius:6px; font-weight:bold;">
                     Neue Adresse bestätigen
                 </a>
             </p>
             <p style="color:#666; font-size:13px;">Hast du das nicht angefordert? Dann ignoriere diese Mail – es ändert sich nichts.</p>',
            "Hallo $username,\n\n"
            . "du möchtest diese Adresse für dein Konto bei FPV Spots Germany verwenden. "
            . "Bestätige das bitte innerhalb von 24 Stunden:\n$confirmUrl\n\n"
            . "Hast du das nicht angefordert? Dann ignoriere diese Mail – es ändert sich nichts.",
            'send_email_change_confirm_mail'
        );
    }
}

// -------------------------------------------------------------
// Hinweis-Mail "Deine E-Mail-Adresse wurde geändert"
// Geht an die ALTE Adresse, mit Rückgängig-Link (7 Tage gültig):
// Bei einer Kontoübernahme holt sich der Inhaber damit Adresse und
// Konto zurück. Die neue Adresse wird nur maskiert genannt.
// -------------------------------------------------------------
if (!function_exists('send_email_changed_mail')) {
    function send_email_changed_mail(string $oldEmail, string $username, string $newEmail, string $revertUrl): void
    {
        $name       = htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
        $masked     = preg_replace('/^(.)[^@]*(@.*)$/u', '$1***$2', $newEmail) ?? '***';
        $maskedHtml = htmlspecialchars($masked, ENT_QUOTES, 'UTF-8');
        $urlHtml    = htmlspecialchars($revertUrl, ENT_QUOTES, 'UTF-8');
        $zeit       = date('d.m.Y \u\m H:i') . ' Uhr';

        send_account_mail(
            $oldEmail,
            'Deine E-Mail-Adresse wurde geändert – FPV Spots Germany',
            '<p>Hallo ' . $name . ',</p>
             <p>die E-Mail-Adresse deines Kontos wurde am ' . $zeit . ' auf <strong>' . $maskedHtml . '</strong> geändert.
                Alle Geräte wurden dabei abgemeldet.</p>
             <p>Warst du das selbst, musst du nichts weiter tun.</p>
             <p><strong>Warst du das nicht?</strong> Dann mach die Änderung rückgängig. Dein Konto bekommt diese
                Adresse zurück, alle Anmeldungen werden beendet und du setzt direkt ein neues Passwort.
                Der Link ist 7 Tage gültig:</p>
             <p style="text-align:center; margin:30px 0;">
                 <a href="' . $urlHtml . '"
                    style="background:#dc3545; color:#fff; padding:12px 24px; text-decoration:none; border-radius:6px; font-weight:bold;">
                     Das war ich nicht – rückgängig machen
                 </a>
             </p>',
            "Hallo $username,\n\n"
            . "die E-Mail-Adresse deines Kontos wurde am $zeit auf $masked geändert. "
            . "Alle Geräte wurden dabei abgemeldet.\n\n"
            . "Warst du das nicht? Dann mach die Änderung rückgängig (7 Tage gültig). "
            . "Dein Konto bekommt diese Adresse zurück und du setzt direkt ein neues Passwort:\n$revertUrl",
            'send_email_changed_mail'
        );
    }
}

// -------------------------------------------------------------
// Hinweis-Mail "Dein Benutzername wurde geändert"
// Der Benutzername ist auch Login-Name – eine Änderung soll dem
// Inhaber auffallen.
// -------------------------------------------------------------
if (!function_exists('send_username_changed_mail')) {
    function send_username_changed_mail(string $email, string $oldName, string $newName): void
    {
        $oldHtml    = htmlspecialchars($oldName, ENT_QUOTES, 'UTF-8');
        $newHtml    = htmlspecialchars($newName, ENT_QUOTES, 'UTF-8');
        $zeit       = date('d.m.Y \u\m H:i') . ' Uhr';
        $resetUrl   = 'https://fpv-spots-germany.de/forgot_password.php';
        $kontaktUrl = 'https://fpv-spots-germany.de/kontakt.php';

        send_account_mail(
            $email,
            'Dein Benutzername wurde geändert – FPV Spots Germany',
            '<p>Hallo ' . $newHtml . ',</p>
             <p>der Benutzername deines Kontos wurde am ' . $zeit . ' von <strong>' . $oldHtml . '</strong>
                auf <strong>' . $newHtml . '</strong> geändert. Zum Anmelden gilt ab sofort der neue Name
                (oder weiterhin deine E-Mail-Adresse).</p>
             <p>Warst du das selbst, musst du nichts weiter tun.</p>
             <p><strong>Warst du das nicht?</strong> Dann kennt jemand dein Passwort. Setze es sofort zurück:
                <a href="' . $resetUrl . '">' . $resetUrl . '</a> und melde dich bei uns:
                <a href="' . $kontaktUrl . '">' . $kontaktUrl . '</a></p>',
            "Hallo $newName,\n\n"
            . "der Benutzername deines Kontos wurde am $zeit von $oldName auf $newName geändert.\n\n"
            . "Warst du das nicht? Dann kennt jemand dein Passwort. Setze es sofort zurück:\n$resetUrl\n\n"
            . "Kontakt: $kontaktUrl",
            'send_username_changed_mail'
        );
    }
}

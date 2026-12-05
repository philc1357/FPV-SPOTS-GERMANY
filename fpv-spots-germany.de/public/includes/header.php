<?php
declare(strict_types=1);
$isLoggedIn = $isLoggedIn ?? false;
$username = $username ?? '';
$csrfToken = $csrfToken ?? '';

// Besucherzählung für die Tagesstatistik im Admintool (still, fehlertolerant)
require_once __DIR__ . '/../../private/php/core/track_visit.php';
track_visit($pdo ?? null);

// Einladungslink zum Community-Discord (DISCORD_INVITE_URL)
require_once __DIR__ . '/../../private/php/core/discord.php';

// Verbesserungsvorschläge bleiben separat (eigenes Cookie + Symbol)
$hasUnseenSuggestions = false;
if ($isLoggedIn && isset($pdo)) {
    $latestSuggestion = $pdo->query("SELECT created_at FROM suggestions ORDER BY created_at DESC LIMIT 1")->fetch();
    if ($latestSuggestion) {
        $lastSeenSuggestion = $_COOKIE['last_seen_suggestion'] ?? '';
        $hasUnseenSuggestions = ($lastSeenSuggestion === '' || $latestSuggestion['created_at'] > $lastSeenSuggestion);
    }
}

// Persönliche In-App-Notifications für Verbesserungsvorschläge -> separates Symbol
$hasUnreadSuggestionComments = false;
if ($isLoggedIn && isset($pdo)) {
    try {
        $ncStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM user_notifications
              WHERE user_id = ? AND type = 'suggestion_comment' AND read_at IS NULL"
        );
        $ncStmt->execute([(int)$_SESSION['user_id']]);
        $hasUnreadSuggestionComments = (bool)$ncStmt->fetchColumn();
    } catch (PDOException $e) {
        // Tabelle existiert noch nicht – kein Fehler anzeigen
    }
}

$unreadMessageCount = 0;
if ($isLoggedIn && isset($pdo)) {
    try {
        $uid = (int)$_SESSION['user_id'];
        $msgStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM messages m
             JOIN conversations c ON m.conversation_id = c.id
             WHERE m.sender_id != ? AND m.read_at IS NULL
               AND ((c.user1_id = ? AND (c.deleted_by_user1 IS NULL OR m.created_at > c.deleted_by_user1))
                 OR (c.user2_id = ? AND (c.deleted_by_user2 IS NULL OR m.created_at > c.deleted_by_user2)))"
        );
        $msgStmt->execute([$uid, $uid, $uid]);
        $unreadMessageCount = (int)$msgStmt->fetchColumn();
    } catch (PDOException $e) {
        // Tabelle existiert noch nicht – kein Fehler anzeigen
    }
}
$hasUnreadMessages = $unreadMessageCount > 0;

// Einheitlicher Benachrichtigungs-Indikator (alles außer Direktnachrichten + Kritik)
// Quellen: spots, comments, ratings, updates, forum_posts + persönliche In-App-Events
$hasUnseenNotifications = false;
if ($isLoggedIn && isset($pdo)) {
    try {
        $lsnStmt = $pdo->prepare('SELECT last_seen_notifications FROM users WHERE id = ?');
        $lsnStmt->execute([(int)$_SESSION['user_id']]);
        $lastSeenNotif = $lsnStmt->fetchColumn() ?: '1970-01-01 00:00:00';
    } catch (PDOException $e) {
        $lastSeenNotif = '1970-01-01 00:00:00';
    }
    try {
        // Sichtbarkeit der Spots: zentrale Regel (spot_visibility.php)
        require_once __DIR__ . '/../../private/php/core/spot_visibility.php';
        [$hdrVisSql, $hdrVisParams] = spot_visibility_where('s', (int)$_SESSION['user_id'], !empty($_SESSION['is_admin']));
        $sql = "SELECT 1 FROM (
                    SELECT MAX(s.created_at) AS c FROM spots s WHERE $hdrVisSql
                    UNION ALL SELECT MAX(c.created_at) FROM comments c
                              JOIN spots s ON c.spot_id = s.id WHERE $hdrVisSql
                    UNION ALL SELECT MAX(r.created_at) FROM ratings r
                              JOIN spots s ON r.spot_id = s.id WHERE $hdrVisSql
                    UNION ALL SELECT MAX(created_at) FROM updates
                    UNION ALL SELECT MAX(created_at) FROM forum_posts
                    UNION ALL SELECT MAX(created_at) FROM user_notifications
                              WHERE user_id = ?
                                AND type IN ('new_spot_comment','new_spot_rating')
                                AND read_at IS NULL
                ) t WHERE t.c IS NOT NULL AND t.c > ? LIMIT 1";
        $nStmt = $pdo->prepare($sql);
        $nStmt->execute(array_merge($hdrVisParams, $hdrVisParams, $hdrVisParams,
                                    [(int)$_SESSION['user_id'], $lastSeenNotif]));
        $hasUnseenNotifications = (bool)$nStmt->fetchColumn();
    } catch (PDOException $e) {
        error_log('header notifications error: ' . $e->getMessage());
    }
}

$hasKritikNotification = $hasUnseenSuggestions || $hasUnreadSuggestionComments;
$hasAnyNotifications   = $hasUnseenNotifications || $hasKritikNotification || $hasUnreadMessages;
?>

<?php /* Favicon und banners.css stehen jetzt im <head> (head_assets.php) */ ?>
<!-- ============================================================
     Navbar
============================================================ -->
<header class="site-header sticky-top">
    <nav class="site-nav" aria-label="Hauptnavigation">
        <a class="site-brand" href="/" title="Startseite">
            <img src="/public/imgs/logo.png" alt="FPV Spots Germany Logo" width="49" height="40">
            <span class="site-brand-name">FPV Spots <span>Germany</span></span>
        </a>
        <div class="site-nav-links">
            <!-- Schnellzugriffe: nur ab Tablet, auf dem Handy reicht das Menü -->
            <a class="site-nav-link d-none d-md-inline-flex" href="/"><i class="bi bi-map" aria-hidden="true"></i>Karte</a>
            <?php if (!$isLoggedIn): ?>
                <button type="button" class="site-nav-link is-cta d-none d-sm-inline-flex"
                        data-bs-toggle="modal" data-bs-target="#loginModal">Einloggen</button>
            <?php endif; ?>
        <div class="dropdown">
            <button class="btn dropdown-toggle navbar-menu-btn" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                <?php if ($isLoggedIn): ?>
                    <i class="bi bi-person-fill"></i>
                <?php else: ?>
                    Menü
                <?php endif; ?>
                <?php if ($hasAnyNotifications): ?>
                    <span id="update-notify-btn" class="text-warning fw-bold" aria-label="Neue Benachrichtigungen vorhanden"><i class="bi bi-exclamation-circle-fill"></i></span>
                <?php endif; ?>
                <i class="bi bi-chevron-down navbar-menu-btn-arrow"></i>
            </button>
            <ul class="dropdown-menu dropdown-menu-end dropdown-menu-dark">
                <?php if ($isLoggedIn): ?>
                    <li><a class="dropdown-item" href="/dashboard.php"><i class="bi bi-person-fill me-1"></i> Profil</a></li>
                    <li>
                        <a class="dropdown-item" href="/messages.php">
                            <i class="bi bi-envelope-fill me-1"></i> Nachrichten
                            <span id="message-notify-badge"
                                  class="badge bg-warning text-dark ms-1<?= $unreadMessageCount === 0 ? ' d-none' : '' ?>"
                                  aria-label="Ungelesene Nachrichten">
                                <?= $unreadMessageCount ?>
                            </span>
                        </a>
                    </li>
                    <li>
                        <a class="dropdown-item" href="/benachrichtigungen.php">
                            <i class="bi bi-bell-fill me-1"></i> Benachrichtigungen
                            <?php if ($hasUnseenNotifications): ?>
                                <span id="notification-notify-link" class="text-warning fw-bold ms-1 d-none" aria-label="Neue Benachrichtigungen vorhanden"><i class="bi bi-exclamation-circle-fill"></i></span>
                            <?php endif; ?>
                        </a>
                    </li>
                    <li><hr class="dropdown-divider"></li>
                    <li>
                        <form method="POST" action="/private/php/auth/logout_submit.php" class="d-inline">
                            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                            <button type="submit" class="dropdown-item text-danger">Logout</button>
                        </form>
                    </li>
                <?php else: ?>
                    <li><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#loginModal">Login</a></li>
                    <li><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#registerModal">Registrieren</a></li>
                <?php endif; ?>
                <li><hr class="dropdown-divider"></li>
                <li><a class="dropdown-item" href="<?= htmlspecialchars(DISCORD_INVITE_URL, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer"><i class="bi bi-discord me-1"></i> Discord-Server</a></li>
                <li><a class="dropdown-item" href="/hilfe.php">Anleitung</a></li>
                <li><a class="dropdown-item" href="/forum.php">Forum</a></li>
                <li><a class="dropdown-item" href="/kritik.php">Verbesserungsvorschläge<?php if ($hasKritikNotification): ?> <span id="suggestion-notify-link" class="text-warning fw-bold d-none" aria-label="Neue Aktivität bei Verbesserungsvorschlägen"><i class="bi bi-exclamation-circle-fill"></i></span><?php endif; ?></a></li>
                <?php
                // Ausrüstungsseite nur verlinken, wenn Partnerprodukte konfiguriert sind
                require_once __DIR__ . '/../../private/php/core/affiliate.php';
                if (affiliate_enabled()): ?>
                    <li><a class="dropdown-item" href="/ausruestung.php">Ausrüstung <span class="badge text-bg-warning ms-1">Werbung</span></a></li>
                <?php endif; ?>
                <li><a class="dropdown-item" href="/neuigkeiten.php">Community Updates</a></li>
                <li><a class="dropdown-item" href="/updates.php">Website Updates</a></li>
                <?php if (!empty($_SESSION['is_admin'])): ?>
                    <li><a class="dropdown-item" href="/wartung.php"><i class="bi bi-tools me-1"></i> Wartung</a></li>
                <?php endif; ?>
                <li><hr class="dropdown-divider"></li>
                <li><a class="dropdown-item" href="/kontakt.php">Kontakt</a></li>
                <li><a class="dropdown-item" href="/nutzungsbedingungen.php">Nutzungsbedingungen</a></li>
                <li><a class="dropdown-item" href="/impressum.php">Impressum</a></li>
                <li><a class="dropdown-item" href="/datenschutz.php">Datenschutz</a></li>
                <li><a class="dropdown-item" href="/github.php"><i class="bi bi-github me-1"></i> GitHub</a></li>
            </ul>
        </div>
        </div>
    </nav>
</header>

<?php include __DIR__ . '/cookie_banner.php'; ?>
<?php include __DIR__ . '/discord_banner.php'; ?>
<script src="<?= asset('/public/js/banners.js') ?>" defer></script>

<?php
// Hinweis auf veralteten Service-Worker-Cache. Bewusst NACH banners.js und
// mit eigenem Inline-CSS/JS: bei Betroffenen kommen banners.css/.js aus dem
// alten Cache, nur serverseitig geliefertes HTML erreicht sie zuverlaessig.
include __DIR__ . '/stale_cache_banner.php';
?>

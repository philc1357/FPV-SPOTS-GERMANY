<?php
declare(strict_types=1);
// =============================================================
// API: GET  /api/spot.php?id=X  – Einzelnen Spot laden
//      POST /api/spot.php?id=X  – Spot bearbeiten (_method=PUT)
//      POST /api/spot.php?id=X  – Spot löschen  (_method=DELETE)
//
// Hinweis: HTML-Formulare und die Fetch-API senden kein PUT/DELETE.
// Wir nutzen das _method-Override-Muster über POST.
// =============================================================
require_once __DIR__ . "/../../../private/php/core/session_init.php";
require_once __DIR__ . "/../../../private/php/core/auth_check.php"; // Remember-Me, Session-Freshness, Admin-Status, ToS-Wall

require_once __DIR__ . '/../../../private/php/core/db.php';
require_once __DIR__ . '/../../../private/php/core/image_utils.php';
require_once __DIR__ . '/../../../private/php/core/spot_types.php';
require_once __DIR__ . '/../../../private/php/core/spot_visibility.php';
require_once __DIR__ . '/../../../private/php/core/discord.php';

header('Content-Type: application/json; charset=utf-8');

// Spot-ID aus Query-String holen und als Integer kasten
$spotId = (int)($_GET['id'] ?? 0);
if ($spotId <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'Gültige Spot-ID erforderlich.']);
    exit;
}

// ---------------------------------------------------------------
// Besitzer-/Admin-Prüfung für PUT und DELETE
//   unbekannt oder für den Nutzer nicht sichtbar -> 404
//   sichtbar, aber fremd                         -> 403
// Ein 403 für fremde private Spots würde verraten, dass es unter
// dieser ID einen versteckten Spot gibt (Existenz-Orakel).
// ---------------------------------------------------------------
function spot_api_require_owner(PDO $pdo, int $spotId, int $userId, bool $isAdmin): void
{
    $stmt = $pdo->prepare("SELECT user_id, visibility FROM spots WHERE id = ?");
    $stmt->execute([$spotId]);
    $row = $stmt->fetch();

    if (!$row || !spot_can_view($row, $userId, $isAdmin)) {
        http_response_code(404);
        echo json_encode(['error' => 'Spot nicht gefunden.']);
        exit;
    }
    if ((int)$row['user_id'] !== $userId && !$isAdmin) {
        http_response_code(403);
        echo json_encode(['error' => 'Keine Berechtigung.']);
        exit;
    }
}

$method = $_SERVER['REQUEST_METHOD'];

// ---------------------------------------------------------------
// GET – Einzelnen Spot zurückgeben
// ---------------------------------------------------------------
if ($method === 'GET') {
    // Sichtbarkeit: zentrale Regel aus spot_visibility.php
    [$visSql, $visParams] = spot_visibility_where('s', (int)($_SESSION['user_id'] ?? 0), !empty($_SESSION['is_admin']));
    $stmt = $pdo->prepare(
        "SELECT s.id, s.user_id, s.name, s.description,
                s.latitude, s.longitude, s.spot_type, s.difficulty,
                s.visibility, s.created_at, u.username
         FROM spots s
         JOIN users u ON s.user_id = u.id
         WHERE s.id = ?
           AND " . $visSql
    );
    $stmt->execute(array_merge([$spotId], $visParams));
    $spot = $stmt->fetch();

    if (!$spot) {
        http_response_code(404);
        echo json_encode(['error' => 'Spot nicht gefunden.']);
        exit;
    }

    $imgStmt = $pdo->prepare(
        // Highlights nach Platz zuerst, danach die neuesten Fotos
        "SELECT filename FROM spot_images
         WHERE spot_id = ?
         ORDER BY highlight_pos IS NULL, highlight_pos, created_at DESC, id DESC
         LIMIT 3"
    );
    $imgStmt->execute([$spotId]);
    $imgs = $imgStmt->fetchAll(PDO::FETCH_COLUMN);
    $spot['images']          = array_slice($imgs, 0, 2);
    $spot['has_more_images'] = count($imgs) > 2;

    echo json_encode($spot, JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------------------------------------------------------------
// POST mit _method-Override → PUT oder DELETE
// ---------------------------------------------------------------
if ($method === 'POST') {

    // Authentifizierung prüfen
    if (!isset($_SESSION['user_id'])) {
        http_response_code(401);
        echo json_encode(['error' => 'Nicht eingeloggt.']);
        exit;
    }

    // CSRF-Token prüfen
    $csrfToken = post_str('csrf_token');
    if (!csrf_valid($csrfToken)) {
        http_response_code(403);
        echo json_encode(['error' => 'Ungültiger CSRF-Token.']);
        exit;
    }

    $override = strtoupper(trim(post_str('_method')));

    $isAdmin = !empty($_SESSION['is_admin']);

    // -----------------------------------------------------------
    // PUT – Spot aktualisieren
    // -----------------------------------------------------------
    if ($override === 'PUT') {

        // Besitzer oder Admin prüfen (fremde unsichtbare Spots -> 404)
        spot_api_require_owner($pdo, $spotId, (int)$_SESSION['user_id'], $isAdmin);

        // Eingaben holen
        $name        = trim(post_str('name'));
        $description = trim(post_str('description'));
        $spotType    = trim(post_str('spot_type'));
        $difficulty  = trim(post_str('difficulty'));
        // Sichtbarkeit optional: fehlt sie, bleibt der bisherige Wert
        $visibility  = post_str('visibility');

        $allowedTypes = spot_type_names();
        $allowedDiff  = ['Anfänger', 'Mittel', 'Fortgeschritten', 'Profi'];

        if (empty($name) || strlen($name) > 100) {
            http_response_code(400);
            echo json_encode(['error' => 'Name ist erforderlich (max. 100 Zeichen).']);
            exit;
        }
        if ($visibility !== '' && !spot_visibility_valid($visibility)) {
            http_response_code(400);
            echo json_encode(['error' => 'Ungültige Sichtbarkeit.']);
            exit;
        }
        if (!in_array($spotType, $allowedTypes, true)) {
            http_response_code(400);
            echo json_encode(['error' => 'Ungültiger Spot-Typ.']);
            exit;
        }
        if (!in_array($difficulty, $allowedDiff, true)) {
            http_response_code(400);
            echo json_encode(['error' => 'Ungültige Schwierigkeit.']);
            exit;
        }

        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare(
                "UPDATE spots SET name = ?, description = ?, spot_type = ?, difficulty = ?,
                                  visibility = COALESCE(?, visibility)
                 WHERE id = ?"
            );
            $stmt->execute([$name, $description, $spotType, $difficulty,
                            $visibility === '' ? null : $visibility, $spotId]);

            // Jetzt "Nur ich" -> fremde Favoriten aufraeumen
            spot_drop_foreign_favorites_if_private($pdo, $spotId);
            $pdo->commit();

            // Discord an die Sichtbarkeit anpassen (privat -> loeschen,
            // oeffentlich/Mitglieder und nicht angekuendigt -> posten)
            discord_sync_visibility($pdo, $spotId);

            // Aktualisierter Spot zurückgeben
            $stmt = $pdo->prepare(
                "SELECT s.id, s.user_id, s.name, s.description,
                        s.latitude, s.longitude, s.spot_type, s.difficulty,
                        s.visibility, s.created_at, u.username
                 FROM spots s
                 JOIN users u ON s.user_id = u.id
                 WHERE s.id = ?"
            );
            $stmt->execute([$spotId]);
            echo json_encode($stmt->fetch(), JSON_UNESCAPED_UNICODE);

        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('spot.php PUT error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Datenbankfehler.']);
        }
        exit;
    }

    // -----------------------------------------------------------
    // DELETE – Spot löschen
    // -----------------------------------------------------------
    if ($override === 'DELETE') {

        // Besitzer oder Admin prüfen (fremde unsichtbare Spots -> 404)
        spot_api_require_owner($pdo, $spotId, (int)$_SESSION['user_id'], $isAdmin);

        try {
            // Bilder vom Dateisystem entfernen, bevor der DB-Cascade die
            // Referenzen löscht (sonst entstehen Orphan-Files in /uploads/imgs/).
            $imgStmt = $pdo->prepare("SELECT filename FROM spot_images WHERE spot_id = ?");
            $imgStmt->execute([$spotId]);
            $uploadDir = __DIR__ . '/../../uploads/imgs/';
            foreach ($imgStmt->fetchAll() as $img) {
                $path = $uploadDir . $img['filename'];
                if (is_file($path)) {
                    @unlink($path);
                    @unlink(thumb_path($path));
                }
            }

            $stmt = $pdo->prepare("DELETE FROM spots WHERE id = ?");
            $stmt->execute([$spotId]);
            echo json_encode(['success' => true]);

        } catch (PDOException $e) {
            error_log('spot.php DELETE error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Datenbankfehler.']);
        }
        exit;
    }

    // Unbekannter Override
    http_response_code(400);
    echo json_encode(['error' => 'Unbekannte Methode.']);
    exit;
}

// ---------------------------------------------------------------
// Andere Methoden ablehnen
// ---------------------------------------------------------------
http_response_code(405);
header('Allow: GET, POST');
echo json_encode(['error' => 'Methode nicht erlaubt.']);

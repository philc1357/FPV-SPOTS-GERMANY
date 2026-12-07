<?php
declare(strict_types=1);
// =============================================================
// API: GET /api/spots.php   – Alle Spots laden
//      POST /api/spots.php  – Neuen Spot erstellen
//
// GET-Parameter (optional):
//   user_id=N                         nur Spots eines Nutzers
//   bbox=minLon,minLat,maxLon,maxLat  nur Spots im Kartenausschnitt
//                                     (ungueltig → 400, max. 2000 Treffer)
// =============================================================
require_once __DIR__ . "/../../../private/php/core/session_init.php";
require_once __DIR__ . "/../../../private/php/core/auth_check.php"; // Remember-Me, Session-Freshness, Admin-Status, ToS-Wall

// Datenbankverbindung (von public/php/api/ → 3 Ebenen hoch → ressources/ → private/php/)
require_once __DIR__ . '/../../../private/php/core/db.php';
require_once __DIR__ . '/../../../private/php/core/geozones.php';
require_once __DIR__ . '/../../../private/php/core/bundesland.php';
require_once __DIR__ . '/../../../private/php/core/discord.php';
require_once __DIR__ . '/../../../private/php/core/spot_types.php';
require_once __DIR__ . '/../../../private/php/core/spot_visibility.php';

header('Content-Type: application/json; charset=utf-8');

// Nur GET und POST erlaubt
$method = $_SERVER['REQUEST_METHOD'];

// ---------------------------------------------------------------
// GET – Alle Spots als JSON zurückgeben
// ---------------------------------------------------------------
if ($method === 'GET') {
    $filterUserId = filter_input(INPUT_GET, 'user_id', FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);

    // Sichtbarkeit: zentrale Regel aus spot_visibility.php (Gast nur
    // oeffentliche, Mitglieder zusaetzlich members + eigene private,
    // Admin alles). Der Client filtert danach per Legende weiter.
    $viewerId = (int)($_SESSION['user_id'] ?? 0);
    [$visSql, $visParams] = spot_visibility_where('s', $viewerId, !empty($_SESSION['is_admin']));

    // ── Bounding-Box validieren (nie dem Client vertrauen) ──────
    $bboxSql    = '';
    $bboxParams = [];
    $limitSql   = '';
    if (isset($_GET['bbox'])) {
        $raw   = is_string($_GET['bbox']) ? $_GET['bbox'] : '';
        $parts = explode(',', $raw);
        $valid = count($parts) === 4;
        if ($valid) {
            foreach ($parts as $i => $part) {
                $valid = $valid && preg_match('/^-?\d{1,3}(\.\d{1,10})?$/', $part) === 1;
                $parts[$i] = (float)$part;
            }
        }
        if ($valid) {
            [$minLng, $minLat, $maxLng, $maxLat] = $parts;
            $valid = $minLat >= -90 && $maxLat <= 90 && $minLng >= -180 && $maxLng <= 180
                  && $minLat <= $maxLat && $minLng <= $maxLng;
        }
        if (!$valid) {
            http_response_code(400);
            echo json_encode(['error' => 'Ungültige bbox.']);
            exit;
        }
        $bboxSql    = ' AND s.latitude BETWEEN ? AND ? AND s.longitude BETWEEN ? AND ?';
        $bboxParams = [$minLat, $maxLat, $minLng, $maxLng];
        $limitSql   = ' LIMIT 2000';
    }

    if ($filterUserId) {
        $stmt = $pdo->prepare(
            "SELECT s.id, s.user_id, s.name, s.description,
                    s.latitude, s.longitude, s.spot_type, s.difficulty,
                    s.copter_size, s.features, s.access_permission, s.access_location, s.best_time,
                    s.parking_info, s.visibility, s.created_at, u.username
             FROM spots s
             JOIN users u ON s.user_id = u.id
             WHERE s.user_id = ?
               AND " . $visSql . $bboxSql . "
             ORDER BY s.created_at DESC" . $limitSql
        );
        $stmt->execute(array_merge([$filterUserId], $visParams, $bboxParams));
    } else {
        $stmt = $pdo->prepare(
            "SELECT s.id, s.user_id, s.name, s.description,
                    s.latitude, s.longitude, s.spot_type, s.difficulty,
                    s.copter_size, s.features, s.access_permission, s.access_location, s.best_time,
                    s.parking_info, s.visibility, s.created_at, u.username
             FROM spots s
             JOIN users u ON s.user_id = u.id
             WHERE " . $visSql . $bboxSql . "
             ORDER BY s.created_at DESC" . $limitSql
        );
        $stmt->execute(array_merge($visParams, $bboxParams));
    }

    echo json_encode($stmt->fetchAll(), JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------------------------------------------------------------
// POST – Neuen Spot erstellen (Login erforderlich)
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

    // Eingaben holen und bereinigen
    $name        = trim(post_str('name'));
    $description = trim(post_str('description'));
    $spotType    = trim(post_str('spot_type'));
    $difficulty  = trim(post_str('difficulty'));
    $latitude    = post_str('latitude');
    $longitude   = post_str('longitude');
    // Sichtbarkeit optional, fehlt sie -> oeffentlich
    $visibilityIn = post_str('visibility');
    $visibility   = $visibilityIn === '' ? SPOT_VISIBILITY_DEFAULT : $visibilityIn;

    // Erlaubte Enum-Werte (serverseitige Validierung – nie nur Client vertrauen!)
    $allowedTypes = spot_type_names();
    $allowedDiff  = ['Anfänger', 'Mittel', 'Fortgeschritten', 'Profi'];

    // Validierung
    if (empty($name) || strlen($name) > 100) {
        http_response_code(400);
        echo json_encode(['error' => 'Name ist erforderlich und darf maximal 100 Zeichen lang sein.']);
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
    if (!spot_visibility_valid($visibility)) {
        http_response_code(400);
        echo json_encode(['error' => 'Ungültige Sichtbarkeit.']);
        exit;
    }
    if (!is_numeric($latitude) || !is_numeric($longitude)) {
        http_response_code(400);
        echo json_encode(['error' => 'Ungültige Koordinaten.']);
        exit;
    }
    $lat = (float)$latitude;
    $lng = (float)$longitude;
    if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
        http_response_code(400);
        echo json_encode(['error' => 'Koordinaten ausserhalb des gültigen Bereichs.']);
        exit;
    }

    $userId = (int)$_SESSION['user_id'];

    try {
        // Spot einfügen
        $stmt = $pdo->prepare(
            "INSERT INTO spots (user_id, name, description, latitude, longitude, spot_type, difficulty, visibility)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([$userId, $name, $description, $lat, $lng, $spotType, $difficulty, $visibility]);

        $spotId = (int)$pdo->lastInsertId();

        // -------------------------------------------------------------
        // DIPUL-Zonencheck und Bundesland fuer den neuen Spot
        //
        // Derselbe Block wie in private/php/spots/spot_submit.php: dieser
        // Endpunkt ist der zweite Weg, auf dem ein Spot entsteht, und
        // muss dieselben Daten erzeugen. Sonst haetten ueber die API
        // angelegte Spots dauerhaft keine Zonen bzw. kein Bundesland.
        // Faellt ein Dienst aus, bleibt der jeweilige Zeitstempel NULL:
        // Zonen holt maintenance/refresh_spot_zones.php (Cron) nach,
        // das Bundesland /wartung.php. Beide fangen ihre Fehler selbst ab.
        // -------------------------------------------------------------
        if ($spotId > 0) {
            refresh_spot_zones($pdo, $spotId, $lat, $lng);
            refresh_spot_bundesland($pdo, $spotId, $lat, $lng, 3);
        }

        // Neu angelegten Spot mit Username zurückgeben
        $stmt = $pdo->prepare(
            "SELECT s.id, s.user_id, s.name, s.description,
                    s.latitude, s.longitude, s.spot_type, s.difficulty,
                    s.copter_size, s.features, s.access_permission, s.access_location, s.best_time,
                    s.parking_info, s.visibility, s.created_at, u.username
             FROM spots s
             JOIN users u ON s.user_id = u.id
             WHERE s.id = ?"
        );
        $stmt->execute([$spotId]);
        $spot = $stmt->fetch();

        // Neuen Spot im Discord ankündigen – nur wenn öffentlich (synchron, best effort)
        discord_announce_if_due($pdo, $spotId);

        http_response_code(201);
        echo json_encode($spot, JSON_UNESCAPED_UNICODE);

    } catch (PDOException $e) {
        error_log('spots.php POST error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Datenbankfehler. Bitte erneut versuchen.']);
    }
    exit;
}

// ---------------------------------------------------------------
// Andere Methoden ablehnen
// ---------------------------------------------------------------
http_response_code(405);
header('Allow: GET, POST');
echo json_encode(['error' => 'Methode nicht erlaubt.']);

<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../src/db_connection.php';
require_once __DIR__ . '/../../../src/http.php';

/**
 * POST /api/incidents/create.php
 *
 * Accepts application/json or multipart/form-data.
 * NOTE: This starter endpoint stores incident details only. It does not
 * persist uploaded photos; configure persistent file storage before enabling
 * photo uploads in production.
 */

handle_cors();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST, OPTIONS');
    json_response([
        'success' => false,
        'message' => 'Use POST to submit an emergency report.'
    ], 405);
}

try {
    $data = request_data();

    $allowedTypes = [
        'Flood',
        'Fire',
        'Landslide',
        'Road Accident',
        'Medical Emergency',
        'Storm/Typhoon',
        'Earthquake',
        'Other'
    ];

    $type = trim((string)($data['emergency_type'] ?? ''));
    $description = trim((string)($data['description'] ?? ''));
    $personsRaw = $data['persons_affected'] ?? null;
    $latitudeRaw = $data['latitude'] ?? null;
    $longitudeRaw = $data['longitude'] ?? null;
    $accuracyRaw = $data['gps_accuracy'] ?? null;

    if (!in_array($type, $allowedTypes, true)) {
        json_response([
            'success' => false,
            'message' => 'Please select a valid emergency type.'
        ], 422);
    }

    if ($description === '' || mb_strlen($description) > 5000) {
        json_response([
            'success' => false,
            'message' => 'Please provide an incident description of 1 to 5000 characters.'
        ], 422);
    }

    $persons = filter_var($personsRaw, FILTER_VALIDATE_INT);
    if ($persons === false || $persons < 0) {
        json_response([
            'success' => false,
            'message' => 'Persons affected must be a whole number of zero or more.'
        ], 422);
    }

    if (!is_numeric($latitudeRaw) || !is_numeric($longitudeRaw)) {
        json_response([
            'success' => false,
            'message' => 'A valid latitude and longitude are required.'
        ], 422);
    }

    $latitude = (float)$latitudeRaw;
    $longitude = (float)$longitudeRaw;

    if (!is_finite($latitude) || $latitude < -90 || $latitude > 90 ||
        !is_finite($longitude) || $longitude < -180 || $longitude > 180) {
        json_response([
            'success' => false,
            'message' => 'Latitude must be between -90 and 90 and longitude between -180 and 180.'
        ], 422);
    }

    if (!is_numeric($accuracyRaw) || !is_finite((float)$accuracyRaw) || (float)$accuracyRaw < 0) {
        json_response([
            'success' => false,
            'message' => 'GPS accuracy must be a valid non-negative number.'
        ], 422);
    }

    // Do not silently pretend that an uploaded image was saved.
    $photo = $_FILES['photo'] ?? null;
    if (is_array($photo) && ($photo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        json_response([
            'success' => false,
            'message' => 'The incident API is not configured for persistent photo storage yet. Submit the report without a photo or configure image storage first.'
        ], 501);
    }

    // This query matches database/schema.sql in this repository's TEST database.
    $pdo = db_connection();
    $sql = <<<'SQL'
        INSERT INTO incidents
            (emergency_type, description, persons_affected, latitude, longitude, gps_accuracy, location)
        VALUES
            (:type, :description, :persons, :latitude, :longitude, :accuracy,
             ST_SetSRID(ST_MakePoint(:point_longitude, :point_latitude), 4326)::geography)
        RETURNING id, created_at
    SQL;

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':type' => $type,
        ':description' => $description,
        ':persons' => $persons,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':accuracy' => (float)$accuracyRaw,
        ':point_longitude' => $longitude,
        ':point_latitude' => $latitude,
    ]);

    $incident = $stmt->fetch();

    json_response([
        'success' => true,
        'message' => 'Emergency report received.',
        'incident_id' => $incident['id'] ?? null,
        'incident' => $incident
    ], 201);
} catch (Throwable $e) {
    // Keep detailed errors in server logs, never in the public response.
    error_log('Incident create failed: ' . $e->getMessage());

    json_response([
        'success' => false,
        'message' => 'The report could not be saved. Please try again later.'
    ], 500);
}

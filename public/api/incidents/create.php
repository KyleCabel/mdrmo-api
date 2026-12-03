<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../src/db_connection.php';
require_once __DIR__ . '/../../../src/http.php';

/**
 * POST /api/incidents/create.php
 * Accepts multipart/form-data. Photos are stored persistently in Cloudinary.
 */

handle_cors();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST, OPTIONS');
    json_response(['success' => false, 'message' => 'Use POST to submit an emergency report.'], 405);
}

/**
 * Upload a validated image to Cloudinary using a server-side signature.
 * Cloudinary credentials must be configured as Render environment variables.
 */
function upload_incident_photo(array $photo): array
{
    $cloudName = trim((string)getenv('CLOUDINARY_CLOUD_NAME'));
    $apiKey = trim((string)getenv('CLOUDINARY_API_KEY'));
    $apiSecret = trim((string)getenv('CLOUDINARY_API_SECRET'));

    if ($cloudName === '' || $apiKey === '' || $apiSecret === '') {
        json_response([
            'success' => false,
            'message' => 'Photo storage is not configured yet. Add the Cloudinary environment variables in Render.'
        ], 503);
    }

    if (!extension_loaded('curl')) {
        json_response(['success' => false, 'message' => 'The API server is missing the PHP cURL extension.'], 500);
    }

    if (($photo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        json_response(['success' => false, 'message' => 'The photo upload failed. Please choose the photo again.'], 400);
    }

    if (!isset($photo['tmp_name']) || !is_uploaded_file($photo['tmp_name'])) {
        json_response(['success' => false, 'message' => 'The uploaded photo is invalid.'], 400);
    }

    if ((int)($photo['size'] ?? 0) > 5 * 1024 * 1024) {
        json_response(['success' => false, 'message' => 'The photo must be 5 MB or smaller.'], 413);
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($photo['tmp_name']);
    $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
    if (!in_array($mime, $allowedMimes, true)) {
        json_response(['success' => false, 'message' => 'Only JPEG, PNG, and WebP photos are accepted.'], 415);
    }

    $timestamp = time();
    $publicId = 'incident_' . bin2hex(random_bytes(12));
    $params = [
        'folder' => 'mdrrmo/incidents',
        'public_id' => $publicId,
        'timestamp' => (string)$timestamp,
    ];
    ksort($params);
    $signatureParts = [];
    foreach ($params as $key => $value) {
        $signatureParts[] = $key . '=' . $value;
    }
    $signatureBase = implode('&', $signatureParts);
    $signature = sha1($signatureBase . $apiSecret);

    $postFields = [
        'file' => new CURLFile($photo['tmp_name'], $mime, basename((string)($photo['name'] ?? 'incident-photo'))),
        'api_key' => $apiKey,
        'timestamp' => (string)$timestamp,
        'folder' => $params['folder'],
        'public_id' => $publicId,
        'signature' => $signature,
    ];

    $ch = curl_init('https://api.cloudinary.com/v1_1/' . rawurlencode($cloudName) . '/image/upload');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $postFields,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 60,
    ]);
    $raw = curl_exec($ch);
    $curlError = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false || $status < 200 || $status >= 300) {
        error_log('Cloudinary upload failed. HTTP ' . $status . '; ' . $curlError . '; response: ' . (string)$raw);
        json_response(['success' => false, 'message' => 'The photo could not be saved. Please try again.'], 502);
    }

    $result = json_decode((string)$raw, true);
    if (!is_array($result) || empty($result['secure_url']) || empty($result['public_id'])) {
        error_log('Cloudinary returned an invalid upload response.');
        json_response(['success' => false, 'message' => 'Photo storage returned an invalid response.'], 502);
    }

    return [
        'url' => (string)$result['secure_url'],
        'public_id' => (string)$result['public_id'],
    ];
}

try {
    $data = request_data();

    $allowedTypes = [
        'Flood', 'Fire', 'Landslide', 'Road Accident',
        'Medical Emergency', 'Storm/Typhoon', 'Earthquake', 'Other'
    ];

    $type = trim((string)($data['emergency_type'] ?? ''));
    $description = trim((string)($data['description'] ?? ''));
    $personsRaw = $data['persons_affected'] ?? null;
    $latitudeRaw = $data['latitude'] ?? null;
    $longitudeRaw = $data['longitude'] ?? null;
    $accuracyRaw = $data['gps_accuracy'] ?? null;

    if (!in_array($type, $allowedTypes, true)) {
        json_response(['success' => false, 'message' => 'Please select a valid emergency type.'], 422);
    }
    if ($description === '' || mb_strlen($description) > 5000) {
        json_response(['success' => false, 'message' => 'Please provide an incident description of 1 to 5000 characters.'], 422);
    }

    $persons = filter_var($personsRaw, FILTER_VALIDATE_INT);
    if ($persons === false || $persons < 0) {
        json_response(['success' => false, 'message' => 'Persons affected must be a whole number of zero or more.'], 422);
    }

    if (!is_numeric($latitudeRaw) || !is_numeric($longitudeRaw)) {
        json_response(['success' => false, 'message' => 'A valid latitude and longitude are required.'], 422);
    }
    $latitude = (float)$latitudeRaw;
    $longitude = (float)$longitudeRaw;
    if (!is_finite($latitude) || $latitude < -90 || $latitude > 90 ||
        !is_finite($longitude) || $longitude < -180 || $longitude > 180) {
        json_response(['success' => false, 'message' => 'Latitude or longitude is outside the valid range.'], 422);
    }
    if (!is_numeric($accuracyRaw) || !is_finite((float)$accuracyRaw) || (float)$accuracyRaw < 0) {
        json_response(['success' => false, 'message' => 'GPS accuracy must be a valid non-negative number.'], 422);
    }

    $photoUrl = null;
    $photoPublicId = null;
    $photo = $_FILES['photo'] ?? null;
    if (is_array($photo) && ($photo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $uploaded = upload_incident_photo($photo);
        $photoUrl = $uploaded['url'];
        $photoPublicId = $uploaded['public_id'];
    }

    $pdo = db_connection();

    // Add photo metadata columns safely for existing databases.
    $pdo->exec('ALTER TABLE incidents ADD COLUMN IF NOT EXISTS photo_url TEXT');
    $pdo->exec('ALTER TABLE incidents ADD COLUMN IF NOT EXISTS photo_public_id TEXT');

    $sql = <<<'SQL'
        INSERT INTO incidents
            (emergency_type, description, persons_affected, latitude, longitude,
             gps_accuracy, location, photo_url, photo_public_id)
        VALUES
            (:type, :description, :persons, :latitude, :longitude, :accuracy,
             ST_SetSRID(ST_MakePoint(:point_longitude, :point_latitude), 4326)::geography,
             :photo_url, :photo_public_id)
        RETURNING id, created_at, photo_url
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
        ':photo_url' => $photoUrl,
        ':photo_public_id' => $photoPublicId,
    ]);

    $incident = $stmt->fetch();
    json_response([
        'success' => true,
        'message' => 'Emergency report received.',
        'incident_id' => $incident['id'] ?? null,
        'incident' => $incident,
    ], 201);
} catch (Throwable $e) {
    error_log('Incident create failed: ' . $e->getMessage());
    json_response(['success' => false, 'message' => 'The report could not be saved. Please try again later.'], 500);
}

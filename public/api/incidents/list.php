<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/db_connection.php';
require_once __DIR__ . '/../../../src/http.php';
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowedOrigin = 'https://mdrrmo-command-2s5t.hatchable.site';
if ($origin === $allowedOrigin) {
    header('Access-Control-Allow-Origin: ' . $allowedOrigin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'GET') json_response(['success' => false, 'message' => 'Use GET to list incident reports.'], 405);
try {
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\\s+([a-f0-9]{64})$/i', $authorization, $matches)) {
        json_response(['success' => false, 'message' => 'Sign in to the Command Center to view incident reports.'], 401);
    }
    $tokenHash = hash('sha256', strtolower($matches[1]));
    $auth = db_connection()->prepare("SELECT u.user_id FROM mdrrmo_cc_tokens t JOIN mdrrmo_cc_users u ON u.user_id = t.user_id WHERE t.token_hash = :hash AND t.expires_at > NOW() AND u.is_active = TRUE");
    $auth->execute([':hash' => $tokenHash]);
    if (!$auth->fetchColumn()) {
        json_response(['success' => false, 'message' => 'Your Command Center session is invalid or expired.'], 401);
    }
    $limit = filter_var($_GET['limit'] ?? 50, FILTER_VALIDATE_INT);
    $limit = max(1, min($limit ?: 50, 100));
    $offset = filter_var($_GET['offset'] ?? 0, FILTER_VALIDATE_INT);
    $offset = max(0, $offset ?: 0);
    $pdo = db_connection();
    $stmt = $pdo->prepare('SELECT incident_id AS id, emergency_type, description, persons_affected, latitude, longitude, gps_accuracy, reported_at AS created_at, photo_path AS photo_url, status FROM emergency_incidents ORDER BY reported_at DESC LIMIT :limit OFFSET :offset');
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $incidents = $stmt->fetchAll();
    json_response(['success' => true, 'count' => count($incidents), 'incidents' => $incidents]);
} catch (Throwable $e) {
    error_log('Incident list failed: ' . $e->getMessage());
    json_response(['success' => false, 'message' => 'Unable to retrieve incident reports.'], 500);
}

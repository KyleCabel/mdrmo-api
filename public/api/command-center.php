<?php
declare(strict_types=1);

require_once __DIR__ . '/../../src/db_connection.php';
require_once __DIR__ . '/../../src/http.php';

$allowedOrigins = [
    'https://mdrrmo-command-2s5t.hatchable.site',
    'https://mdrrmo-command-7neu.hatchable.site',
];
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function cc_fail(string $message, int $status = 400): never
{
    json_response(['success' => false, 'message' => $message], $status);
}

function cc_body(): array
{
    $raw = file_get_contents('php://input') ?: '{}';
    $data = json_decode($raw, true);
    if (!is_array($data)) cc_fail('Invalid JSON request body.', 400);
    return $data;
}

function cc_schema(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS mdrrmo_cc_users (
            user_id BIGSERIAL PRIMARY KEY,
            username VARCHAR(80) NOT NULL UNIQUE,
            full_name VARCHAR(160) NOT NULL,
            password_hash TEXT NOT NULL,
            role VARCHAR(40) NOT NULL CHECK (role IN ('Administrator','Command Center Operator','Dispatcher')),
            is_active BOOLEAN NOT NULL DEFAULT TRUE,
            created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
            last_login_at TIMESTAMPTZ
        );
        CREATE TABLE IF NOT EXISTS mdrrmo_cc_tokens (
            token_hash CHAR(64) PRIMARY KEY,
            user_id BIGINT NOT NULL REFERENCES mdrrmo_cc_users(user_id) ON DELETE CASCADE,
            expires_at TIMESTAMPTZ NOT NULL,
            created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
        );
        CREATE INDEX IF NOT EXISTS mdrrmo_cc_tokens_expiry_idx ON mdrrmo_cc_tokens(expires_at);
        CREATE TABLE IF NOT EXISTS mdrrmo_responders (
            responder_id BIGSERIAL PRIMARY KEY,
            team_name VARCHAR(160) NOT NULL,
            responder_type VARCHAR(100) NOT NULL,
            contact_information VARCHAR(160),
            is_active BOOLEAN NOT NULL DEFAULT TRUE,
            created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
        );
        CREATE TABLE IF NOT EXISTS mdrrmo_incident_assessments (
            assessment_id BIGSERIAL PRIMARY KEY,
            incident_id BIGINT NOT NULL REFERENCES emergency_incidents(incident_id) ON DELETE CASCADE,
            assessed_by BIGINT NOT NULL REFERENCES mdrrmo_cc_users(user_id),
            status VARCHAR(40) NOT NULL,
            remarks TEXT,
            created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
        );
        CREATE TABLE IF NOT EXISTS mdrrmo_dispatch_records (
            dispatch_id BIGSERIAL PRIMARY KEY,
            incident_id BIGINT NOT NULL REFERENCES emergency_incidents(incident_id) ON DELETE CASCADE,
            responder_id BIGINT NOT NULL REFERENCES mdrrmo_responders(responder_id),
            dispatched_by BIGINT NOT NULL REFERENCES mdrrmo_cc_users(user_id),
            dispatch_remarks TEXT,
            response_status VARCHAR(40) NOT NULL DEFAULT 'dispatched',
            dispatched_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
            updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
        );
        CREATE TABLE IF NOT EXISTS mdrrmo_cc_audit_log (
            audit_id BIGSERIAL PRIMARY KEY,
            user_id BIGINT REFERENCES mdrrmo_cc_users(user_id) ON DELETE SET NULL,
            action VARCHAR(80) NOT NULL,
            incident_id BIGINT,
            details JSONB NOT NULL DEFAULT '{}'::jsonb,
            created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
        );
        CREATE INDEX IF NOT EXISTS mdrrmo_assessments_incident_idx ON mdrrmo_incident_assessments(incident_id, created_at DESC);
        CREATE INDEX IF NOT EXISTS mdrrmo_dispatch_incident_idx ON mdrrmo_dispatch_records(incident_id, dispatched_at DESC);
        CREATE INDEX IF NOT EXISTS mdrrmo_audit_created_idx ON mdrrmo_cc_audit_log(created_at DESC);
    SQL);

    $count = (int)$pdo->query('SELECT COUNT(*) FROM mdrrmo_cc_users')->fetchColumn();
    if ($count === 0) {
        $username = trim((string)getenv('MDRRMO_BOOTSTRAP_ADMIN_USERNAME'));
        $password = (string)getenv('MDRRMO_BOOTSTRAP_ADMIN_PASSWORD');
        if ($username !== '' && $password !== '') {
            $stmt = $pdo->prepare("INSERT INTO mdrrmo_cc_users (username, full_name, password_hash, role) VALUES (:username, 'System Administrator', :password_hash, 'Administrator') ON CONFLICT (username) DO NOTHING");
            $stmt->execute([
                ':username' => $username,
                ':password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ]);
        }
    }
}

function cc_audit(PDO $pdo, int $userId, string $action, ?int $incidentId, array $details = []): void
{
    $stmt = $pdo->prepare('INSERT INTO mdrrmo_cc_audit_log (user_id, action, incident_id, details) VALUES (:user_id, :action, :incident_id, CAST(:details AS JSONB))');
    $stmt->execute([
        ':user_id' => $userId,
        ':action' => $action,
        ':incident_id' => $incidentId,
        ':details' => json_encode($details, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
    ]);
}

function cc_current_user(PDO $pdo): array
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+([a-f0-9]{64})$/i', $header, $matches)) {
        cc_fail('Please sign in to the Command Center.', 401);
    }
    $hash = hash('sha256', strtolower($matches[1]));
    $stmt = $pdo->prepare("SELECT u.user_id, u.username, u.full_name, u.role, u.is_active FROM mdrrmo_cc_tokens t JOIN mdrrmo_cc_users u ON u.user_id = t.user_id WHERE t.token_hash = :token_hash AND t.expires_at > NOW()");
    $stmt->execute([':token_hash' => $hash]);
    $user = $stmt->fetch();
    if (!$user || !$user['is_active']) cc_fail('Your session has expired. Please sign in again.', 401);
    return $user;
}

function cc_require_role(array $user, array $roles): void
{
    if (!in_array($user['role'], $roles, true)) cc_fail('Your account is not authorized to perform this action.', 403);
}

try {
    $pdo = db_connection();
    $action = trim((string)($_GET['action'] ?? ''));
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (in_array($action, ['login', 'bootstrap-status'], true)) {
        cc_schema($pdo);
    }

    if ($action === 'login' && $method === 'POST') {
        $body = cc_body();
        $username = trim((string)($body['username'] ?? ''));
        $password = (string)($body['password'] ?? '');
        if ($username === '' || $password === '') cc_fail('Enter your username and password.', 422);
        $stmt = $pdo->prepare('SELECT user_id, username, full_name, password_hash, role, is_active FROM mdrrmo_cc_users WHERE username = :username LIMIT 1');
        $stmt->execute([':username' => $username]);
        $user = $stmt->fetch();
        if (!$user || !$user['is_active'] || !password_verify($password, $user['password_hash'])) {
            cc_fail('Incorrect username or password.', 401);
        }
        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $pdo->prepare('DELETE FROM mdrrmo_cc_tokens WHERE expires_at <= NOW()')->execute();
        $pdo->prepare('INSERT INTO mdrrmo_cc_tokens (token_hash, user_id, expires_at) VALUES (:token_hash, :user_id, NOW() + INTERVAL \'12 hours\')')
            ->execute([':token_hash' => $tokenHash, ':user_id' => $user['user_id']]);
        $pdo->prepare('UPDATE mdrrmo_cc_users SET last_login_at = NOW() WHERE user_id = :id')->execute([':id' => $user['user_id']]);
        cc_audit($pdo, (int)$user['user_id'], 'login', null);
        json_response(['success' => true, 'token' => $token, 'expires_in' => 43200, 'user' => [
            'user_id' => (int)$user['user_id'], 'username' => $user['username'],
            'full_name' => $user['full_name'], 'role' => $user['role'],
        ]]);
    }

    if ($action === 'bootstrap-status' && $method === 'GET') {
        $count = (int)$pdo->query('SELECT COUNT(*) FROM mdrrmo_cc_users')->fetchColumn();
        json_response(['success' => true, 'initialized' => $count > 0, 'bootstrap_configured' => trim((string)getenv('MDRRMO_BOOTSTRAP_ADMIN_PASSWORD')) !== '']);
    }

    if ($action === 'public-incidents' && $method === 'GET') {
        // Read-only public preview: omit descriptions, exact GPS, affected-person counts and photo links.
        $stmt = $pdo->query("SELECT incident_id AS id, emergency_type, reported_at AS created_at, status, ROUND(latitude::numeric, 2) AS latitude, ROUND(longitude::numeric, 2) AS longitude FROM emergency_incidents ORDER BY reported_at DESC LIMIT 200");
        $incidents = $stmt->fetchAll();
        foreach ($incidents as &$incident) {
            $incident['description'] = 'Incident details are restricted in this public preview.';
            $incident['persons_affected'] = null;
            $incident['photo_url'] = null;
            $incident['barangay'] = 'Unspecified';
        }
        unset($incident);
        json_response(['success' => true, 'incidents' => $incidents]);
    }

    $user = cc_current_user($pdo);

    if ($action === 'me' && $method === 'GET') {
        json_response(['success' => true, 'user' => [
            'user_id' => (int)$user['user_id'], 'username' => $user['username'],
            'full_name' => $user['full_name'], 'role' => $user['role'],
        ]]);
    }

    if ($action === 'logout' && $method === 'POST') {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        preg_match('/^Bearer\s+([a-f0-9]{64})$/i', $header, $matches);
        if (!empty($matches[1])) {
            $pdo->prepare('DELETE FROM mdrrmo_cc_tokens WHERE token_hash = :hash')->execute([':hash' => hash('sha256', strtolower($matches[1]))]);
        }
        cc_audit($pdo, (int)$user['user_id'], 'logout', null);
        json_response(['success' => true]);
    }

    if ($action === 'incidents' && $method === 'GET') {
        $stmt = $pdo->query('SELECT incident_id AS id, emergency_type, description, persons_affected, latitude, longitude, gps_accuracy, reported_at AS created_at, photo_path AS photo_url, status FROM emergency_incidents ORDER BY reported_at DESC LIMIT 200');
        json_response(['success' => true, 'incidents' => $stmt->fetchAll()]);
    }

    if ($action === 'responders' && $method === 'GET') {
        $stmt = $pdo->query('SELECT responder_id, team_name, responder_type, contact_information, is_active, created_at FROM mdrrmo_responders ORDER BY is_active DESC, team_name ASC');
        json_response(['success' => true, 'responders' => $stmt->fetchAll()]);
    }

    if ($action === 'create-responder' && $method === 'POST') {
        cc_require_role($user, ['Administrator']);
        $body = cc_body();
        $team = trim((string)($body['team_name'] ?? ''));
        $type = trim((string)($body['responder_type'] ?? ''));
        $contact = trim((string)($body['contact_information'] ?? ''));
        if ($team === '' || $type === '') cc_fail('Team name and responder type are required.', 422);
        $stmt = $pdo->prepare('INSERT INTO mdrrmo_responders (team_name, responder_type, contact_information) VALUES (:team, :type, :contact) RETURNING responder_id');
        $stmt->execute([':team' => $team, ':type' => $type, ':contact' => $contact ?: null]);
        $id = (int)$stmt->fetchColumn();
        cc_audit($pdo, (int)$user['user_id'], 'create_responder', null, ['responder_id' => $id, 'team_name' => $team]);
        json_response(['success' => true, 'responder_id' => $id], 201);
    }

    if ($action === 'users' && $method === 'GET') {
        cc_require_role($user, ['Administrator']);
        $stmt = $pdo->query('SELECT user_id, username, full_name, role, is_active, created_at, last_login_at FROM mdrrmo_cc_users ORDER BY created_at ASC');
        json_response(['success' => true, 'users' => $stmt->fetchAll()]);
    }

    if ($action === 'create-user' && $method === 'POST') {
        cc_require_role($user, ['Administrator']);
        $body = cc_body();
        $username = trim((string)($body['username'] ?? ''));
        $fullName = trim((string)($body['full_name'] ?? ''));
        $password = (string)($body['password'] ?? '');
        $role = trim((string)($body['role'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9._-]{3,80}$/', $username)) cc_fail('Username must be 3 to 80 characters and use letters, numbers, dots, underscores or hyphens.', 422);
        if ($fullName === '' || mb_strlen($fullName) > 160) cc_fail('Enter the staff member full name.', 422);
        if (strlen($password) < 12) cc_fail('Use a temporary password with at least 12 characters.', 422);
        if (!in_array($role, ['Administrator','Command Center Operator','Dispatcher'], true)) cc_fail('Select a valid staff role.', 422);
        try {
            $stmt = $pdo->prepare('INSERT INTO mdrrmo_cc_users (username, full_name, password_hash, role) VALUES (:username, :full_name, :password_hash, :role) RETURNING user_id');
            $stmt->execute([':username' => $username, ':full_name' => $fullName, ':password_hash' => password_hash($password, PASSWORD_DEFAULT), ':role' => $role]);
            $id = (int)$stmt->fetchColumn();
        } catch (PDOException $e) {
            if ($e->getCode() === '23505') cc_fail('That username is already in use.', 409);
            throw $e;
        }
        cc_audit($pdo, (int)$user['user_id'], 'create_user', null, ['created_user_id' => $id, 'role' => $role]);
        json_response(['success' => true, 'user_id' => $id], 201);
    }

    if ($action === 'assessment-history' && $method === 'GET') {
        $incidentId = filter_var($_GET['incident_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$incidentId || $incidentId < 1) cc_fail('A valid incident id is required.', 422);
        $stmt = $pdo->prepare('SELECT a.assessment_id, a.incident_id, a.status, a.remarks, a.created_at, u.full_name AS assessed_by_name, u.role AS assessed_by_role FROM mdrrmo_incident_assessments a JOIN mdrrmo_cc_users u ON u.user_id = a.assessed_by WHERE a.incident_id = :id ORDER BY a.created_at DESC LIMIT 100');
        $stmt->execute([':id' => $incidentId]);
        json_response(['success' => true, 'assessments' => $stmt->fetchAll()]);
    }

    if ($action === 'dispatches' && $method === 'GET') {
        $stmt = $pdo->query("SELECT d.dispatch_id, d.incident_id, d.response_status, d.dispatch_remarks, d.dispatched_at, d.updated_at, r.team_name, r.responder_type, r.contact_information, u.full_name AS dispatched_by_name FROM mdrrmo_dispatch_records d JOIN mdrrmo_responders r ON r.responder_id = d.responder_id JOIN mdrrmo_cc_users u ON u.user_id = d.dispatched_by ORDER BY d.dispatched_at DESC LIMIT 100");
        json_response(['success' => true, 'dispatches' => $stmt->fetchAll()]);
    }

    if ($action === 'update-status' && $method === 'POST') {
        $body = cc_body();
        $incidentId = filter_var($body['incident_id'] ?? null, FILTER_VALIDATE_INT);
        $next = trim((string)($body['status'] ?? ''));
        $remarks = trim((string)($body['remarks'] ?? ''));
        $valid = ['under_assessment','verified','en_route','resolved','closed'];
        if (!$incidentId || $incidentId < 1 || !in_array($next, $valid, true)) cc_fail('A valid incident and status are required.', 422);
        $roleGroups = [
            'under_assessment' => ['Administrator','Command Center Operator'],
            'verified' => ['Administrator','Command Center Operator'],
            'en_route' => ['Administrator','Dispatcher'],
            'resolved' => ['Administrator','Dispatcher'],
            'closed' => ['Administrator','Dispatcher'],
        ];
        cc_require_role($user, $roleGroups[$next]);
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT status FROM emergency_incidents WHERE incident_id = :id FOR UPDATE');
        $stmt->execute([':id' => $incidentId]);
        $current = $stmt->fetchColumn();
        if ($current === false) { $pdo->rollBack(); cc_fail('Incident not found.', 404); }
        $current = strtolower(str_replace([' ','-'], '_', (string)$current));
        $transitions = [
            'reported' => ['under_assessment'],
            'under_assessment' => ['verified'],
            'verified' => [],
            'dispatched' => ['en_route'],
            'en_route' => ['resolved'],
            'resolved' => ['closed'],
        ];
        if (!in_array($next, $transitions[$current] ?? [], true)) {
            $pdo->rollBack();
            cc_fail('This status change is not allowed from the current incident status.', 409);
        }
        $pdo->prepare('UPDATE emergency_incidents SET status = :status, updated_at = NOW() WHERE incident_id = :id')
            ->execute([':status' => $next, ':id' => $incidentId]);
        $pdo->prepare('INSERT INTO mdrrmo_incident_assessments (incident_id, assessed_by, status, remarks) VALUES (:incident_id, :user_id, :status, :remarks)')
            ->execute([':incident_id' => $incidentId, ':user_id' => $user['user_id'], ':status' => $next, ':remarks' => $remarks ?: null]);
        cc_audit($pdo, (int)$user['user_id'], 'update_status', $incidentId, ['from' => $current, 'to' => $next, 'remarks' => $remarks]);
        $pdo->commit();
        json_response(['success' => true, 'incident_id' => $incidentId, 'status' => $next]);
    }

    if ($action === 'assign-dispatch' && $method === 'POST') {
        cc_require_role($user, ['Administrator','Dispatcher']);
        $body = cc_body();
        $incidentId = filter_var($body['incident_id'] ?? null, FILTER_VALIDATE_INT);
        $responderId = filter_var($body['responder_id'] ?? null, FILTER_VALIDATE_INT);
        $remarks = trim((string)($body['remarks'] ?? ''));
        if (!$incidentId || !$responderId) cc_fail('Select an incident and an active response team.', 422);
        $pdo->beginTransaction();
        $incidentStmt = $pdo->prepare('SELECT status FROM emergency_incidents WHERE incident_id = :id FOR UPDATE');
        $incidentStmt->execute([':id' => $incidentId]);
        $current = $incidentStmt->fetchColumn();
        if ($current === false) { $pdo->rollBack(); cc_fail('Incident not found.', 404); }
        $responderStmt = $pdo->prepare('SELECT responder_id FROM mdrrmo_responders WHERE responder_id = :id AND is_active = TRUE');
        $responderStmt->execute([':id' => $responderId]);
        if (!$responderStmt->fetchColumn()) { $pdo->rollBack(); cc_fail('The selected response team is not active.', 422); }
        $normalized = strtolower(str_replace([' ','-'], '_', (string)$current));
        if ($normalized !== 'verified') {
            $pdo->rollBack();
            cc_fail('This incident is not ready for dispatch from its current status.', 409);
        }
        $stmt = $pdo->prepare("INSERT INTO mdrrmo_dispatch_records (incident_id, responder_id, dispatched_by, dispatch_remarks) VALUES (:incident_id, :responder_id, :user_id, :remarks) RETURNING dispatch_id");
        $stmt->execute([':incident_id' => $incidentId, ':responder_id' => $responderId, ':user_id' => $user['user_id'], ':remarks' => $remarks ?: null]);
        $dispatchId = (int)$stmt->fetchColumn();
        $pdo->prepare("UPDATE emergency_incidents SET status = 'dispatched', updated_at = NOW() WHERE incident_id = :id")->execute([':id' => $incidentId]);
        $pdo->prepare("INSERT INTO mdrrmo_incident_assessments (incident_id, assessed_by, status, remarks) VALUES (:incident_id, :user_id, 'dispatched', :remarks)")
            ->execute([':incident_id' => $incidentId, ':user_id' => $user['user_id'], ':remarks' => $remarks ?: 'Responder assigned and dispatched.']);
        cc_audit($pdo, (int)$user['user_id'], 'assign_and_dispatch', $incidentId, ['dispatch_id' => $dispatchId, 'responder_id' => $responderId]);
        $pdo->commit();
        json_response(['success' => true, 'dispatch_id' => $dispatchId, 'status' => 'dispatched'], 201);
    }

    cc_fail('Unknown action or unsupported HTTP method.', 404);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Command Center API error: ' . $e->getMessage());
    cc_fail('The Command Center service could not complete the request. Check the API logs.', 500);
}

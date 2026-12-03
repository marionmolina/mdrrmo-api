<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, PATCH, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (!in_array($_SERVER['REQUEST_METHOD'], ['POST', 'PATCH'], true)) {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error'   => 'Method not allowed. Use POST or PATCH.'
    ]);
    exit;
}

$rawBody = file_get_contents('php://input');
$input = json_decode($rawBody ?: '', true);
if (!is_array($input)) {
    $input = $_POST;
}

$incidentId = isset($input['incident_id']) ? (int)$input['incident_id'] : 0;
$status = isset($input['status']) ? strtolower(trim((string)$input['status'])) : '';

$allowedStatuses = ['reported', 'resolved'];

if ($incidentId <= 0) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error'   => 'Valid incident_id is required.'
    ]);
    exit;
}

if (!in_array($status, $allowedStatuses, true)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error'   => 'Invalid status. Allowed values: reported, resolved.'
    ]);
    exit;
}

try {
    $pdo = null;
    foreach ([
        __DIR__ . '/../../config/db.php',
        __DIR__ . '/../../db.php',
        __DIR__ . '/../db.php',
    ] as $dbFile) {
        if (file_exists($dbFile)) {
            require_once $dbFile;
            break;
        }
    }

    if (!($pdo instanceof PDO)) {
        $databaseUrl = getenv('DATABASE_URL');
        if ($databaseUrl) {
            $parts = parse_url($databaseUrl);
            $host = $parts['host'] ?? 'localhost';
            $port = $parts['port'] ?? 5432;
            $dbName = ltrim($parts['path'] ?? '', '/');
            $user = $parts['user'] ?? '';
            $pass = $parts['pass'] ?? '';
            $dsn = "pgsql:host={$host};port={$port};dbname={$dbName};sslmode=require";
            $pdo = new PDO($dsn, $user, $pass, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        } else {
            $host = getenv('DB_HOST') ?: 'localhost';
            $port = getenv('DB_PORT') ?: '5432';
            $dbName = getenv('DB_NAME') ?: 'mdrrmo_db';
            $user = getenv('DB_USER') ?: 'mdrrmo_user';
            $pass = getenv('DB_PASS') ?: '';
            $dsn = "pgsql:host={$host};port={$port};dbname={$dbName}";
            $pdo = new PDO($dsn, $user, $pass, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        }
    }

    $stmt = $pdo->prepare(
        "UPDATE public.emergency_incidents
         SET status = :status,
             resolved_at = CASE WHEN :status = 'resolved' THEN NOW() ELSE NULL END
         WHERE incident_id = :incident_id
         RETURNING incident_id, status, resolved_at"
    );
    $stmt->execute([
        ':status'      => $status,
        ':incident_id' => $incidentId,
    ]);

    $updated = $stmt->fetch();

    if (!$updated) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error'   => 'Incident not found.'
        ]);
        exit;
    }

    echo json_encode([
        'success'  => true,
        'incident' => $updated
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => 'Database error while updating incident status.'
    ]);
}
<?php
declare(strict_types=1);

/**
 * MDRRMO Response Emergency System
 * Command Center - Incident Status Update API
 *
 * Endpoint:
 * POST /api/incidents/update_status.php
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, PATCH, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function mdrrmoUpdateStatusResponse(
    int $statusCode,
    array $payload
): void {
    http_response_code($statusCode);

    echo json_encode(
        $payload,
        JSON_UNESCAPED_SLASHES |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (!in_array($_SERVER['REQUEST_METHOD'], ['POST', 'PATCH'], true)) {
    header('Allow: POST, PATCH, OPTIONS');

    mdrrmoUpdateStatusResponse(405, [
        'success' => false,
        'message' => 'Method not allowed. Use POST or PATCH.'
    ]);
}

$rawBody = file_get_contents('php://input');
$input = json_decode($rawBody ?: '', true);
if (!is_array($input)) {
    $input = $_POST;
}

$incidentId = isset($input['incident_id'])
    ? filter_var($input['incident_id'], FILTER_VALIDATE_INT)
    : false;
$status = isset($input['status'])
    ? strtolower(trim((string) $input['status']))
    : '';

$allowedStatuses = ['reported', 'resolved'];

if ($incidentId === false || $incidentId === null || (int) $incidentId <= 0) {
    mdrrmoUpdateStatusResponse(400, [
        'success' => false,
        'message' => 'Valid incident_id is required.'
    ]);
}

if (!in_array($status, $allowedStatuses, true)) {
    mdrrmoUpdateStatusResponse(400, [
        'success' => false,
        'message' => 'Invalid status. Allowed values: reported, resolved.'
    ]);
}

try {
    $databaseFile = dirname(__DIR__, 3)
        . '/src/db_connection.php';

    if (
        !is_file($databaseFile) ||
        !is_readable($databaseFile)
    ) {
        throw new RuntimeException(
            'Database connection helper not found or unreadable: '
            . $databaseFile
        );
    }

    require_once $databaseFile;

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'getDatabaseConnection() is not defined in db_connection.php.'
        );
    }

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Database helper did not return a valid PDO connection.'
        );
    }

    // Check whether resolved_at exists so this works both before and after adding resolved_at.
    $colStmt = $pdo->prepare("
        SELECT 1
        FROM information_schema.columns
        WHERE table_schema = 'public'
          AND table_name = 'emergency_incidents'
          AND column_name = 'resolved_at'
        LIMIT 1
    ");
    $colStmt->execute();
    $hasResolvedAt = (bool) $colStmt->fetchColumn();

    if ($hasResolvedAt) {
        $stmt = $pdo->prepare("
            UPDATE public.emergency_incidents
            SET status = CAST(:status AS VARCHAR),
                resolved_at = CASE WHEN :status = 'resolved' THEN NOW() ELSE NULL END
            WHERE incident_id = :incident_id
            RETURNING incident_id, status, resolved_at
        ");
    } else {
        $stmt = $pdo->prepare('
            UPDATE public.emergency_incidents
            SET status = CAST(:status AS VARCHAR)
            WHERE incident_id = :incident_id
            RETURNING incident_id, status
        ');
    }

    $stmt->execute([
        ':status'      => $status,
        ':incident_id' => (int) $incidentId,
    ]);

    $updated = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$updated) {
        mdrrmoUpdateStatusResponse(404, [
            'success' => false,
            'message' => 'Incident not found.'
        ]);
    }

    $updated['incident_id'] = (int) $updated['incident_id'];

    mdrrmoUpdateStatusResponse(200, [
        'success'  => true,
        'message'  => 'Incident status updated successfully.',
        'data'     => $updated,
        'incident' => $updated
    ]);
} catch (Throwable $e) {
    error_log(
        'MDRRMO incident status update error: ' .
        $e->getMessage()
    );

    mdrrmoUpdateStatusResponse(500, [
        'success' => false,
        'message' => 'Unable to update incident status. Check the server logs.'
    ]);
}
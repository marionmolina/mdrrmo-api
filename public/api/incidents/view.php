<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET, OPTIONS');
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'message' => 'Method not allowed. Use GET to view an incident.'
    ]);
    exit;
}

require_once __DIR__ . '/../../../src/db_connection.php';

try {
    if (
        !isset($_GET['id']) ||
        trim((string) $_GET['id']) === '' ||
        filter_var($_GET['id'], FILTER_VALIDATE_INT) === false
    ) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'A valid numeric incident ID is required.'
        ]);
        exit;
    }

    $id = (int) $_GET['id'];
    if ($id <= 0) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Incident ID must be a positive number.'
        ]);
        exit;
    }

    $pdo = getDatabaseConnection();

    // Safely check if resolved_at exists so SELECT never fails if column is absent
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

    $resolvedColumn = $hasResolvedAt ? 'resolved_at,' : 'NULL AS resolved_at,';

    $sql = "
        SELECT
            incident_id,
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            status,
            photo_url,
            {$resolvedColumn}
            reported_at
        FROM public.emergency_incidents
        WHERE incident_id = :id
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([':id' => $id]);
    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'message' => 'Incident not found.'
        ]);
        exit;
    }

    $incident['incident_id'] = (int) $incident['incident_id'];
    foreach (['persons_affected', 'latitude', 'longitude', 'gps_accuracy'] as $field) {
        if (
            array_key_exists($field, $incident) &&
            $incident[$field] !== null &&
            $incident[$field] !== '' &&
            is_numeric($incident[$field])
        ) {
            $incident[$field] = $field === 'persons_affected'
                ? (int) $incident[$field]
                : (float) $incident[$field];
        }
    }

    echo json_encode([
        'success' => true,
        'data' => $incident
    ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

} catch (Throwable $e) {
    error_log('MDRRMO incident view API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Unable to retrieve incident report. Check the Render server logs.'
    ]);
}
<?php
/**
 * API: api-endpoints.php
 * Query discovered endpoints with filtering, search, pagination, and summary statistics.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

$projectId = (int)($_GET['project_id'] ?? $_GET['id'] ?? 0);
if ($projectId <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID is required.'], 400);
}

try {
    $apiService = new ApiDiscoveryService();

    $filters = [
        'method'     => $_GET['method'] ?? null,
        'framework'  => $_GET['framework'] ?? null,
        'auth'       => $_GET['auth'] ?? null,
        'search'     => $_GET['search'] ?? null,
        'file_id'    => isset($_GET['file_id']) ? (int)$_GET['file_id'] : null,
        'no_callers' => !empty($_GET['no_callers']),
        'page'       => (int)($_GET['page'] ?? 1),
        'per_page'   => (int)($_GET['per_page'] ?? 50),
    ];

    $result = $apiService->getEndpoints($projectId, $filters);
    $stats = $apiService->getStats($projectId);
    $result['stats'] = $stats;

    json_response([
        'ok'   => true,
        'data' => $result,
    ]);

} catch (Throwable $e) {
    json_response([
        'ok'    => false,
        'error' => $e->getMessage(),
    ], 400);
}

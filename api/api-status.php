<?php
/**
 * API: api-status.php
 * Polling endpoint for background API discovery job progress.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

$projectId = (int)($_GET['project_id'] ?? $_GET['id'] ?? 0);
if ($projectId <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID is required.'], 400);
}

try {
    $apiService = new ApiDiscoveryService();
    $status = $apiService->getStatus($projectId);

    json_response([
        'ok'   => true,
        'data' => $status,
    ]);

} catch (Throwable $e) {
    json_response([
        'ok'    => false,
        'error' => $e->getMessage(),
    ], 400);
}

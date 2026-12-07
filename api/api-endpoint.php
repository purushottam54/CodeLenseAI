<?php
/**
 * API: api-endpoint.php
 * Fetches details for a single endpoint (parameters, consumers, handler symbol).
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

$projectId = (int)($_GET['project_id'] ?? 0);
$endpointId = (int)($_GET['id'] ?? $_GET['endpoint_id'] ?? 0);

if ($projectId <= 0 || $endpointId <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID and Endpoint ID are required.'], 400);
}

try {
    $apiService = new ApiDiscoveryService();
    $endpoint = $apiService->getEndpointDetails($projectId, $endpointId);

    if (!$endpoint) {
        json_response(['ok' => false, 'error' => 'Endpoint not found or does not belong to this project.'], 404);
    }

    json_response([
        'ok'   => true,
        'data' => $endpoint,
    ]);

} catch (Throwable $e) {
    json_response([
        'ok'    => false,
        'error' => $e->getMessage(),
    ], 400);
}

<?php
/**
 * API: api-export.php
 * Exports discovered endpoints in OpenAPI 3.0 JSON, CSV, or Markdown format as a downloaded file.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

$projectId = (int)($_GET['project_id'] ?? $_GET['id'] ?? 0);
$format = strtolower(trim($_GET['format'] ?? 'openapi'));

if ($projectId <= 0) {
    header('Content-Type: application/json; charset=utf-8');
    json_response(['ok' => false, 'error' => 'Valid Project ID is required.'], 400);
}

try {
    $apiService = new ApiDiscoveryService();

    if ($format === 'csv') {
        $csv = $apiService->exportCsv($projectId);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="api-endpoints-project-' . $projectId . '.csv"');
        header('Pragma: no-cache');
        header('Expires: 0');
        echo $csv;
        exit;
    }

    if ($format === 'markdown' || $format === 'md') {
        $md = $apiService->exportMarkdown($projectId);
        header('Content-Type: text/markdown; charset=utf-8');
        header('Content-Disposition: attachment; filename="api-endpoints-project-' . $projectId . '.md"');
        header('Pragma: no-cache');
        header('Expires: 0');
        echo $md;
        exit;
    }

    // Default: OpenAPI 3.0 JSON
    $spec = $apiService->exportOpenApi($projectId);
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="openapi-project-' . $projectId . '.json"');
    header('Pragma: no-cache');
    header('Expires: 0');
    echo json_encode($spec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;

} catch (Throwable $e) {
    header('Content-Type: application/json; charset=utf-8');
    json_response(['ok' => false, 'error' => $e->getMessage()], 400);
}

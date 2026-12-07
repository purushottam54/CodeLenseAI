<?php
/**
 * API: language-result.php
 * Fetches language breakdown, primary language, and detected frameworks.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

$projectId = (int)($_GET['project_id'] ?? $_GET['id'] ?? 0);
if ($projectId <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID is required.'], 400);
}

try {
    $service = new LanguageService();
    $summary = $service->getLanguageSummary($projectId);

    json_response([
        'ok'   => true,
        'data' => $summary,
    ]);

} catch (Throwable $e) {
    json_response([
        'ok'    => false,
        'error' => $e->getMessage(),
    ], 404);
}

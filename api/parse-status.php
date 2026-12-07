<?php
/**
 * API: parse-status.php
 * Polls parse status, progress percentage, and current file.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

$projectId = (int)($_GET['project_id'] ?? $_GET['id'] ?? 0);
if ($projectId <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID is required.'], 400);
}

try {
    $parser = new ParserService();
    $data = $parser->getParseStatus($projectId);

    json_response([
        'ok'   => true,
        'data' => $data,
    ]);

} catch (Throwable $e) {
    json_response([
        'ok'    => false,
        'error' => $e->getMessage(),
    ], 500);
}

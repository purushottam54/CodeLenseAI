<?php
/**
 * API: parse-file.php
 * Securely returns raw text content, extracted symbols, imports, and calls for a single file.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

$projectId = (int)($_GET['project_id'] ?? $_GET['id'] ?? 0);
$fileId = (int)($_GET['file_id'] ?? 0);

if ($projectId <= 0 || $fileId <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID and File ID are required.'], 400);
}

try {
    $parser = new ParserService();
    $data = $parser->getFileDetails($projectId, $fileId);

    json_response([
        'ok'   => true,
        'data' => $data,
    ]);

} catch (Throwable $e) {
    json_response([
        'ok'    => false,
        'error' => $e->getMessage(),
    ], 400);
}

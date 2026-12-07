<?php
/**
 * API: file-tree.php
 * Returns folder tree of files with language, parse_status, and symbol count.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

$projectId = (int)($_GET['project_id'] ?? $_GET['id'] ?? 0);
if ($projectId <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID is required.'], 400);
}

try {
    $parser = new ParserService();
    $tree = $parser->getFileTree($projectId);

    json_response([
        'ok'   => true,
        'data' => $tree,
    ]);

} catch (Throwable $e) {
    json_response([
        'ok'    => false,
        'error' => $e->getMessage(),
    ], 500);
}

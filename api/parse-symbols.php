<?php
/**
 * API: parse-symbols.php
 * Returns paginated symbols for a project with optional file, kind, or search filters.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

$projectId = (int)($_GET['project_id'] ?? $_GET['id'] ?? 0);
if ($projectId <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID is required.'], 400);
}

$fileId = isset($_GET['file_id']) ? (int)$_GET['file_id'] : null;
$kind = isset($_GET['kind']) && $_GET['kind'] !== '' ? trim($_GET['kind']) : null;
$search = isset($_GET['search']) && $_GET['search'] !== '' ? trim($_GET['search']) : null;
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = max(1, min(200, (int)($_GET['per_page'] ?? 50)));

try {
    $parser = new ParserService();
    $data = $parser->getSymbols($projectId, $fileId, $kind, $search, $page, $perPage);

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

<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once INCLUDES_PATH . '/services/UmlService.php';

$projectId = (int)($_GET['project_id'] ?? $_GET['id'] ?? 0);
if ($projectId <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID is required.'], 400);
}

$search = trim((string)($_GET['search'] ?? ''));

try {
    $svc = new UmlService();
    json_response(['ok' => true, 'data' => $svc->getOptions($projectId, $search)]);
} catch (Throwable $e) {
    json_response(['ok' => false, 'error' => $e->getMessage()], 400);
}

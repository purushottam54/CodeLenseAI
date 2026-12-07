<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once INCLUDES_PATH . '/services/ArchitectureService.php';

$projectId = (int)($_GET['project_id'] ?? $_GET['id'] ?? 0);
if ($projectId <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID is required.'], 400);
}

$format = strtolower(trim((string)($_GET['format'] ?? 'markdown')));
if (!in_array($format, ['markdown', 'mermaid', 'json', 'csv'], true)) {
    json_response(['ok' => false, 'error' => 'Invalid export format.'], 400);
}

try {
    $svc = new ArchitectureService();
    $res = $svc->exportArchitecture($projectId, $format);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: ' . $res['mime']);
    header('Content-Disposition: attachment; filename="' . $res['filename'] . '"');
    echo $res['body'];
    exit;
} catch (Throwable $e) {
    json_response(['ok' => false, 'error' => $e->getMessage()], 400);
}

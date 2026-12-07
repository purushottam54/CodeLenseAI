<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once INCLUDES_PATH . '/services/ArchitectureService.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'error' => 'Method not allowed. POST required.'], 405);
}
csrf_check();

$projectId = (int)($_POST['project_id'] ?? $_POST['id'] ?? 0);
if ($projectId <= 0) {
    $raw = file_get_contents('php://input');
    $json = $raw ? json_decode($raw, true) : null;
    if (is_array($json)) {
        $projectId = (int)($json['project_id'] ?? $json['id'] ?? 0);
    }
}
if ($projectId <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID is required.'], 400);
}

try {
    $svc = new ArchitectureService();
    json_response(['ok' => true, 'data' => $svc->startArchJob($projectId)]);
} catch (Throwable $e) {
    json_response(['ok' => false, 'error' => $e->getMessage()], 400);
}

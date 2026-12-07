<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once INCLUDES_PATH . '/services/UmlService.php';

$projectId = (int)($_GET['project_id'] ?? $_GET['id'] ?? 0);
if ($projectId <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID is required.'], 400);
}

$params = [
    'type'              => $_GET['type'] ?? 'class',
    'folder'            => $_GET['folder'] ?? null,
    'focus_class_id'    => $_GET['focus_class_id'] ?? 0,
    'depth'             => $_GET['depth'] ?? 1,
    'show_members'      => isset($_GET['show_members']) ? ($_GET['show_members'] !== '0') : true,
    'entry_symbol_id'   => $_GET['entry_symbol_id'] ?? 0,
    'show_files_folder' => $_GET['show_files_folder'] ?? '',
];

try {
    $svc = new UmlService();
    json_response(['ok' => true, 'data' => $svc->getDiagram($projectId, $params)]);
} catch (Throwable $e) {
    json_response(['ok' => false, 'error' => $e->getMessage()], 400);
}

<?php
/**
 * API: project-delete.php
 * Deletes a project record from MySQL (cascades) and purges its storage directory.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'error' => 'Method not allowed. POST required.'], 405);
}

// 1. Security: CSRF
csrf_check();

// 2. Read project id
$id = (int)($_POST['id'] ?? $_POST['project_id'] ?? 0);
if ($id <= 0) {
    $raw = file_get_contents('php://input');
    if ($raw) {
        $json = json_decode($raw, true);
        if (is_array($json)) {
            $id = (int)($json['id'] ?? $json['project_id'] ?? 0);
        }
    }
}

if ($id <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID is required.'], 400);
}

try {
    $service = new ProjectService();
    $deleted = $service->deleteProject($id);

    if (!$deleted) {
        json_response(['ok' => false, 'error' => 'Project not found.'], 404);
    }

    json_response([
        'ok'   => true,
        'data' => [
            'deleted_id' => $id,
            'message'    => 'Project and associated files deleted successfully.',
        ],
    ]);
} catch (Throwable $e) {
    json_response([
        'ok'    => false,
        'error' => $e->getMessage(),
    ], 500);
}

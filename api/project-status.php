<?php
/**
 * API: project-status.php
 * Returns current status, metrics, and error information for a project.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

$id = (int)($_GET['id'] ?? $_GET['project_id'] ?? 0);
if ($id <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID is required.'], 400);
}

try {
    $service = new ProjectService();
    $project = $service->getProject($id);

    if (!$project) {
        json_response(['ok' => false, 'error' => 'Project not found.'], 404);
    }

    json_response([
        'ok'   => true,
        'data' => [
            'id'               => (int)$project['id'],
            'name'             => $project['name'],
            'source_type'      => $project['source_type'],
            'source_url'       => $project['source_url'],
            'branch'           => $project['branch'],
            'status'           => $project['status'],
            'file_count'       => (int)$project['file_count'],
            'total_lines'      => (int)$project['total_lines'],
            'total_size_bytes' => (int)$project['total_size_bytes'],
            'error_message'    => $project['error_message'],
            'commit_hash'      => $project['commit_hash'],
            'created_at'       => $project['created_at'],
            'updated_at'       => $project['updated_at'],
        ],
    ]);
} catch (Throwable $e) {
    json_response([
        'ok'    => false,
        'error' => $e->getMessage(),
    ], 500);
}

<?php
/**
 * API Router — lightweight JSON-only entry point.
 * Maps ?action=xyz to handler functions. Extend as modules are built.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

$action = $_GET['action'] ?? 'index';

match ($action) {
    'health'          => require __DIR__ . '/health.php',
    'engine-health'   => require __DIR__ . '/engine-health.php',
    'upload-zip'      => require __DIR__ . '/upload-zip.php',
    'github-branches' => require __DIR__ . '/github-branches.php',
    'github-import'   => require __DIR__ . '/github-import.php',
    'language-detect' => require __DIR__ . '/language-detect.php',
    'language-result' => require __DIR__ . '/language-result.php',
    'project-delete'  => require __DIR__ . '/project-delete.php',
    'project-status'  => require __DIR__ . '/project-status.php',
    'parse-start'     => require __DIR__ . '/parse-start.php',
    'parse-status'    => require __DIR__ . '/parse-status.php',
    'file-tree'       => require __DIR__ . '/file-tree.php',
    'parse-symbols'   => require __DIR__ . '/parse-symbols.php',
    'parse-file'      => require __DIR__ . '/parse-file.php',
    'graph-start'     => require __DIR__ . '/graph-start.php',
    'graph-status'    => require __DIR__ . '/graph-status.php',
    'graph-data'      => require __DIR__ . '/graph-data.php',
    'graph-node'      => require __DIR__ . '/graph-node.php',
    'graph-cycles'    => require __DIR__ . '/graph-cycles.php',
    'api-start'       => require __DIR__ . '/api-start.php',
    'api-status'      => require __DIR__ . '/api-status.php',
    'api-endpoints'   => require __DIR__ . '/api-endpoints.php',
    'api-endpoint'    => require __DIR__ . '/api-endpoint.php',
    'api-export'      => require __DIR__ . '/api-export.php',
    default  => json_response([
        'app'     => APP_NAME,
        'version' => APP_VERSION,
        'status'  => 'ok',
        'endpoints' => [
            'health'          => url('api/health.php'),
            'engine-health'   => url('api/engine-health.php'),
            'upload-zip'      => url('api/upload-zip.php'),
            'github-branches' => url('api/github-branches.php'),
            'github-import'   => url('api/github-import.php'),
            'language-detect' => url('api/language-detect.php'),
            'language-result' => url('api/language-result.php'),
            'project-delete'  => url('api/project-delete.php'),
            'project-status'  => url('api/project-status.php'),
            'parse-start'     => url('api/parse-start.php'),
            'parse-status'    => url('api/parse-status.php'),
            'file-tree'       => url('api/file-tree.php'),
            'parse-symbols'   => url('api/parse-symbols.php'),
            'parse-file'      => url('api/parse-file.php'),
            'graph-start'     => url('api/graph-start.php'),
            'graph-status'    => url('api/graph-status.php'),
            'graph-data'      => url('api/graph-data.php'),
            'graph-node'      => url('api/graph-node.php'),
            'graph-cycles'    => url('api/graph-cycles.php'),
            'api-start'       => url('api/api-start.php'),
            'api-status'      => url('api/api-status.php'),
            'api-endpoints'   => url('api/api-endpoints.php'),
            'api-endpoint'    => url('api/api-endpoint.php'),
            'api-export'      => url('api/api-export.php'),
        ],
    ]),
};

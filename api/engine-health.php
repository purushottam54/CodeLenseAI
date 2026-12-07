<?php
/**
 * API: engine-health.php
 * Diagnostic endpoint returning status of Python executable and required analysis libraries
 * (tree-sitter, networkx, radon).
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

try {
    $runner = new EngineRunner();
    $health = $runner->getEngineHealth();

    json_response([
        'ok'   => $health['all_ok'],
        'data' => $health,
    ], $health['all_ok'] ? 200 : 503);

} catch (Throwable $e) {
    json_response([
        'ok'    => false,
        'error' => $e->getMessage(),
    ], 500);
}

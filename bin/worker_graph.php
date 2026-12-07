<?php
/**
 * CodeLens AI — Background Dependency Graph Worker CLI
 *
 * Runs graph resolution, metrics computation, and database persistence asynchronously.
 * Usage: php bin/worker_graph.php <projectId>
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';

$projectId = isset($argv[1]) ? (int)$argv[1] : 0;
if ($projectId <= 0) {
    fwrite(STDERR, "Missing or invalid project ID argument.\n");
    exit(1);
}

try {
    $graphService = new GraphService();
    $graphService->processProject($projectId);
    exit(0);
} catch (Throwable $e) {
    $errMsg = "Graph worker failed for project #{$projectId}: " . $e->getMessage() . "\n" . $e->getTraceAsString();
    fwrite(STDERR, $errMsg . "\n");
    error_log($errMsg);
    exit(1);
}

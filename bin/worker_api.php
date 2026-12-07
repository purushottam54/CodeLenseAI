<?php
/**
 * CodeLens AI — Background API Discovery Worker CLI
 *
 * Runs API discovery, consumer extraction, matching, and database persistence asynchronously.
 * Usage: php bin/worker_api.php <projectId>
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';

$projectId = isset($argv[1]) ? (int)$argv[1] : 0;
if ($projectId <= 0) {
    fwrite(STDERR, "Missing or invalid project ID argument.\n");
    exit(1);
}

try {
    $apiService = new ApiDiscoveryService();
    $apiService->processProject($projectId);
    exit(0);
} catch (Throwable $e) {
    $errMsg = "API worker failed for project #{$projectId}: " . $e->getMessage() . "\n" . $e->getTraceAsString();
    fwrite(STDERR, $errMsg . "\n");
    error_log($errMsg);
    exit(1);
}

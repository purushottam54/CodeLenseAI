<?php
/**
 * CodeLens AI — Background Architecture Recovery Worker (CLI ONLY)
 * Usage: php bin/worker_arch.php <projectId>
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI only.');
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDES_PATH . '/services/ArchitectureService.php';

$projectId = isset($argv[1]) ? (int)$argv[1] : 0;
if ($projectId <= 0) {
    fwrite(STDERR, "Missing or invalid project ID argument.\n");
    exit(1);
}

try {
    $svc = new ArchitectureService();
    $svc->processProject($projectId);
    exit(0);
} catch (Throwable $e) {
    $errMsg = "Architecture worker failed for project #{$projectId}: " . $e->getMessage() . "\n" . $e->getTraceAsString();
    fwrite(STDERR, $errMsg . "\n");
    error_log($errMsg);
    exit(1);
}

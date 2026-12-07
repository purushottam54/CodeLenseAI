<?php
/**
 * API: github-import.php
 * Clones a public GitHub repository branch, scans file inventory, and creates project.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'error' => 'Method not allowed. POST required.'], 405);
}

// 1. Security: CSRF & Rate limit
csrf_check();
check_import_rate_limit();

// 2. Read inputs (POST or JSON)
$name   = trim($_POST['name'] ?? '');
$url    = trim($_POST['url'] ?? '');
$branch = trim($_POST['branch'] ?? 'main');

if ($name === '' || $url === '') {
    $raw = file_get_contents('php://input');
    if ($raw) {
        $json = json_decode($raw, true);
        if (is_array($json)) {
            $name   = trim($json['name'] ?? $name);
            $url    = trim($json['url'] ?? $url);
            $branch = trim($json['branch'] ?? $branch);
        }
    }
}

// Validation
if (mb_strlen($name) < 3 || mb_strlen($name) > 60) {
    json_response(['ok' => false, 'error' => 'Project name must be between 3 and 60 characters.'], 400);
}

$projectService = null;
$projectId = 0;
$targetDir = '';

try {
    $projectService = new ProjectService();
    $parsed = GitHubImporter::parseUrl($url);
    $validatedBranch = GitHubImporter::validateBranch($branch);

    // Create project row
    $projectId = $projectService->createProject($name, 'github', $parsed['normalized_url'], $validatedBranch);
    $projectService->updateStatus($projectId, 'analyzing');

    $targetDir = STORAGE_PATH . '/projects/' . $projectId . '/source';

    // Clone repository
    $cloneResult = GitHubImporter::cloneRepo($url, $validatedBranch, $targetDir);
    $commitHash = $cloneResult['commit_hash'];

    // Scan files and populate inventory
    $db = Database::connect();
    $scanner = new FileScanner($db, $projectId, $targetDir);
    $metrics = $scanner->scanAndIndex();

    // Update project row
    $relStoragePath = 'storage/projects/' . $projectId . '/source';
    $projectService->updateMetrics(
        $projectId,
        $metrics['file_count'],
        $metrics['total_lines'],
        $metrics['total_size_bytes'],
        $relStoragePath,
        $commitHash,
        'uploaded'
    );

    // Module 2: Language & Framework Detection
    $langDetected = true;
    $langError = null;
    try {
        $langService = new LanguageService($db);
        $langService->detect($projectId);
    } catch (Throwable $langEx) {
        $langDetected = false;
        $langError = $langEx->getMessage();
        error_log("Language detection failed for GitHub project #{$projectId}: {$langError}");
    }

    $updatedProject = $projectService->getProject($projectId);

    json_response([
        'ok'   => true,
        'data' => [
            'project_id'                => $projectId,
            'name'                      => $name,
            'primary_language'          => $updatedProject['primary_language'] ?? 'Unknown',
            'file_count'                => $metrics['file_count'],
            'total_lines'               => $metrics['total_lines'],
            'total_size_bytes'          => $metrics['total_size_bytes'],
            'commit_hash'               => $commitHash,
            'language_detected'         => $langDetected,
            'language_error'            => $langError,
            'redirect_url'              => url('project.php?id=' . $projectId),
        ],
    ]);

} catch (Throwable $e) {
    if ($projectId > 0) {
        $cleanError = $e->getMessage();
        $projectService->updateStatus($projectId, 'failed', $cleanError);
        if ($targetDir && is_dir($targetDir)) {
            $projectService->deleteDirectory(dirname($targetDir));
        }
    }

    json_response([
        'ok'    => false,
        'error' => $e->getMessage(),
    ], 400);
}

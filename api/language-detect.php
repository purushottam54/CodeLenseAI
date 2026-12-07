<?php
/**
 * API: language-detect.php
 * Triggers re-detection of languages and frameworks for a project.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'error' => 'Method not allowed. POST required.'], 405);
}

// 1. Security: CSRF
csrf_check();

// 2. Read Project ID
$projectId = (int)($_POST['project_id'] ?? $_POST['id'] ?? 0);
if ($projectId <= 0) {
    $raw = file_get_contents('php://input');
    if ($raw) {
        $json = json_decode($raw, true);
        if (is_array($json)) {
            $projectId = (int)($json['project_id'] ?? $json['id'] ?? 0);
        }
    }
}

if ($projectId <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID is required.'], 400);
}

try {
    $service = new LanguageService();
    $result = $service->detect($projectId);
    $summary = $service->getLanguageSummary($projectId);

    json_response([
        'ok'   => true,
        'data' => $summary,
    ]);

} catch (Throwable $e) {
    json_response([
        'ok'    => false,
        'error' => $e->getMessage(),
    ], 500);
}

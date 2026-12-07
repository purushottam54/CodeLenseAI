
<?php
/**
 * API: github-branches.php
 * Fetches branch list and default branch for a public GitHub repository.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'error' => 'Method not allowed. POST required.'], 405);
}

// 1. Security: CSRF
csrf_check();

// 2. Read URL from POST or JSON body
$url = trim($_POST['url'] ?? '');
if ($url === '') {
    $raw = file_get_contents('php://input');
    if ($raw) {
        $json = json_decode($raw, true);
        if (isset($json['url'])) {
            $url = trim($json['url']);
        }
    }
}

if ($url === '') {
    json_response(['ok' => false, 'error' => 'Repository URL is required.'], 400);
}

try {
    $result = GitHubImporter::fetchBranches($url);

    json_response([
        'ok'   => true,
        'data' => [
            'branches' => $result['branches'],
            'default'  => $result['default'],
        ],
    ]);
} catch (Throwable $e) {
    json_response([
        'ok'    => false,
        'error' => $e->getMessage(),
    ], 400);
}

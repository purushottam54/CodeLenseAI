<?php
/**
 * Code Explorer API & Service Acceptance Tests (Checks 2, 3, 7, 8)
 * Run: php tests/test_explorer.php
 */

require_once __DIR__ . '/../includes/bootstrap.php';

$passed = 0;
$failed = 0;

function assert_true(bool $cond, string $label): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

$db = Database::connect();
$parser = new ParserService($db);
$projectId = 49;

// 1. Check 2: File tree returns all 104 files for project 49
$tree = $parser->getFileTree($projectId);
$countFiles = function (array $nodes) use (&$countFiles): int {
    $c = 0;
    foreach ($nodes as $n) {
        if ($n['type'] === 'file') $c++;
        elseif (!empty($n['children'])) $c += $countFiles($n['children']);
    }
    return $c;
};
$totalFiles = $countFiles($tree);
assert_true($totalFiles === 104, "Project 49 file tree contains 104 files (got {$totalFiles})");

// Find a text file, a binary or non-code file, etc.
$stmtText = $db->prepare("SELECT id, path FROM project_files WHERE project_id = ? AND is_binary = 0 AND size_bytes < 1048576 LIMIT 1");
$stmtText->execute([$projectId]);
$textFile = $stmtText->fetch();
assert_true((bool)$textFile, "Found readable text file in project 49");

if ($textFile) {
    $details = $parser->getFileDetails($projectId, (int)$textFile['id']);
    assert_true(isset($details['content']) && is_string($details['content']), "getFileDetails returns string content for text file #{$textFile['id']}");
}

// 2. Check 3: Parsing & Idempotency (re-running leaves no duplicates)
$summary1 = $parser->processProject($projectId);
$stmtSymCount = $db->prepare("SELECT COUNT(*) FROM code_symbols WHERE project_id = ?");
$stmtSymCount->execute([$projectId]);
$symCount1 = (int)$stmtSymCount->fetchColumn();
assert_true($symCount1 > 0, "Parsing project 49 extracted {$symCount1} symbols");

// Re-run parsing and verify no duplicates
$summary2 = $parser->processProject($projectId);
$stmtSymCount->execute([$projectId]);
$symCount2 = (int)$stmtSymCount->fetchColumn();
assert_true($symCount1 === $symCount2, "Re-running parsing is idempotent ({$symCount1} === {$symCount2} symbols)");

// 3. Check 7: Binary, oversized, syntax-error, unsupported-language handling
// Test binary check via getFileDetails on any binary file (or temporarily test in transaction/rollback)
$db->beginTransaction();
try {
    // Insert synthetic binary file row
    $db->prepare("INSERT INTO project_files (project_id, path, language, category, size_bytes, `lines`, is_binary) VALUES (?, 'test_bin.png', 'Unknown', 'other', 512, 0, 1)")
       ->execute([$projectId]);
    $binId = (int)$db->lastInsertId();
    $binBlocked = false;
    try {
        $parser->getFileDetails($projectId, $binId);
    } catch (RuntimeException $e) {
        $binBlocked = str_contains(strtolower($e->getMessage()), 'binary');
    }
    assert_true($binBlocked, "Binary file is rejected by getFileDetails");

    // Insert synthetic oversized file row (> 1MB)
    $db->prepare("INSERT INTO project_files (project_id, path, language, category, size_bytes, `lines`, is_binary) VALUES (?, 'test_huge.js', 'JavaScript', 'source', 2097152, 50000, 0)")
       ->execute([$projectId]);
    $bigId = (int)$db->lastInsertId();
    $bigBlocked = false;
    try {
        $parser->getFileDetails($projectId, $bigId);
    } catch (RuntimeException $e) {
        $bigBlocked = str_contains($e->getMessage(), '1 MB');
    }
    assert_true($bigBlocked, "Oversized (>1 MB) file is rejected by getFileDetails");

    // Check 8: Path traversal tampering (../)
    $db->prepare("INSERT INTO project_files (project_id, path, language, category, size_bytes, `lines`, is_binary) VALUES (?, '../../config/app.php', 'PHP', 'source', 500, 20, 0)")
       ->execute([$projectId]);
    $travId = (int)$db->lastInsertId();
    $travBlocked = false;
    try {
        $parser->getFileDetails($projectId, $travId);
    } catch (RuntimeException $e) {
        $travBlocked = str_contains(strtolower($e->getMessage()), 'security') || str_contains(strtolower($e->getMessage()), 'traversal');
    }
    assert_true($travBlocked, "Path traversal (../) is rejected by getFileDetails");

    $db->rollBack();
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    $failed++;
    echo "[FAIL] Synthetic Check 7/8 exception: {$e->getMessage()}\n";
}

// Check 8b: Another project's file_id is rejected
$stmtOther = $db->prepare("SELECT id FROM project_files WHERE project_id != ? LIMIT 1");
$stmtOther->execute([$projectId]);
$otherFileId = (int)$stmtOther->fetchColumn();
if ($otherFileId > 0) {
    $crossBlocked = false;
    try {
        $parser->getFileDetails($projectId, $otherFileId);
    } catch (RuntimeException $e) {
        $crossBlocked = str_contains($e->getMessage(), 'not found');
    }
    assert_true($crossBlocked, "Cross-project file_id #{$otherFileId} rejected for project #{$projectId}");
} else {
    assert_true(true, "Cross-project file_id check skipped (only project 49 exists in DB)");
}

// Check HTTP endpoint response for api/parse-file.php with invalid/tampered params
$apiUrl = 'http://localhost/Codelense/api/parse-file.php?project_id=49&file_id=9999999';
$ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]);
$resp = @file_get_contents($apiUrl, false, $ctx);
$decoded = $resp ? json_decode($resp, true) : null;
assert_true(is_array($decoded) && $decoded['ok'] === false, "HTTP api/parse-file.php rejects invalid file_id with ok:false");

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);

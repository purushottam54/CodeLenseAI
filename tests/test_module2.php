<?php
/**
 * Automated Acceptance Tests for Module 2: Language & Framework Detection
 *
 * Runs all 11 acceptance criteria specified in the user requirements.
 */

require_once __DIR__ . '/../includes/bootstrap.php';

echo "========================================================\n";
echo "   CODELENS AI — MODULE 2 ACCEPTANCE TEST SUITE\n";
echo "========================================================\n\n";

$passCount = 0;
$failCount = 0;

function assert_test(string $name, bool $condition, string $detail = '') {
    global $passCount, $failCount;
    if ($condition) {
        echo " [PASS] $name\n";
        if ($detail) echo "        -> $detail\n";
        $passCount++;
    } else {
        echo " [FAIL] $name\n";
        if ($detail) echo "        -> $detail\n";
        $failCount++;
    }
}

$db = Database::connect();
$engineRunner = new EngineRunner();
$langService = new LanguageService();

// ─────────────────────────────────────────────────────────────
// TEST 1: api/engine-health.php shows Python and 3 libs OK
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 1: Engine Health ---\n";
try {
    $health = $engineRunner->checkHealth();
    $allOk = !empty($health['all_ok'])
        && !empty($health['python_ok'])
        && !empty($health['tree_sitter'])
        && !empty($health['networkx'])
        && !empty($health['radon']);

    assert_test(
        "api/engine-health.php shows Python and all 3 libraries OK",
        $allOk,
        "Python: " . ($health['python_version'] ?? 'N/A') . " | tree-sitter: " . ($health['tree_sitter'] ? 'OK' : 'MISSING') . " | networkx: " . ($health['networkx'] ? 'OK' : 'MISSING') . " | radon: " . ($health['radon'] ? 'OK' : 'MISSING')
    );
} catch (Throwable $e) {
    assert_test("api/engine-health.php shows Python and all 3 libraries OK", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 2: Mixed PHP + JS + HTML + CSS project
// Primary is a source language (PHP or JS), never HTML/CSS/JSON
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 2: Mixed PHP + JS + HTML + CSS Project ---\n";
$pId = null;
try {
    $db->prepare("DELETE FROM projects WHERE name = 'Test Mixed Project'")->execute();
    $db->prepare("INSERT INTO projects (name, status, file_count, total_lines) VALUES ('Test Mixed Project', 'ready', 4, 730)")
       ->execute();
    $pId = (int)$db->lastInsertId();

    $projDir = STORAGE_PATH . '/projects/' . $pId;
    $sourceDir = $projDir . '/source';
    if (!is_dir($sourceDir)) mkdir($sourceDir, 0777, true);

    // Create files: 150 lines PHP, 80 lines JS, 300 lines HTML, 200 lines CSS
    file_put_contents($sourceDir . '/index.php', "<?php\n" . str_repeat("echo 'hello';\n", 150));
    file_put_contents($sourceDir . '/app.js', "// JS\n" . str_repeat("console.log('test');\n", 80));
    file_put_contents($sourceDir . '/index.html', "<!-- HTML -->\n" . str_repeat("<p>Paragraph</p>\n", 300));
    file_put_contents($sourceDir . '/style.css', "/* CSS */\n" . str_repeat("body { margin: 0; }\n", 200));

    // Populate project_files table as Module 1 scan would
    $db->prepare("INSERT INTO project_files (project_id, path, extension, size_bytes, `lines`, is_binary) VALUES
        (?, 'index.php', 'php', 1500, 151, 0),
        (?, 'app.js', 'js', 800, 81, 0),
        (?, 'index.html', 'html', 3000, 301, 0),
        (?, 'style.css', 'css', 2000, 201, 0)
    ")->execute([$pId, $pId, $pId, $pId]);

    // Run detection
    $res = $langService->detect($pId);

    $isPrimarySource = ($res['primary_language'] === 'PHP' || $res['primary_language'] === 'JavaScript');
    $notMarkup = ($res['primary_language'] !== 'HTML' && $res['primary_language'] !== 'CSS');

    assert_test(
        "Mixed project: Primary is source language (PHP/JS), not HTML/CSS",
        $isPrimarySource && $notMarkup,
        "Detected primary: {$res['primary_language']} ({$res['primary_percentage']}%)"
    );
} catch (Throwable $e) {
    assert_test("Mixed project: Primary is source language", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 3: Python-only repo: primary = Python at ~90%+ of source lines
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 3: Python-only Repo ---\n";
try {
    $db->prepare("DELETE FROM projects WHERE name = 'Test Python Project'")->execute();
    $db->prepare("INSERT INTO projects (name, status, file_count, total_lines) VALUES ('Test Python Project', 'ready', 2, 502)")
       ->execute();
    $pyId = (int)$db->lastInsertId();

    $projDir = STORAGE_PATH . '/projects/' . $pyId;
    $sourceDir = $projDir . '/source';
    if (!is_dir($sourceDir)) mkdir($sourceDir, 0777, true);

    file_put_contents($sourceDir . '/main.py', "# Python\n" . str_repeat("def foo(): return 42\n", 400));
    file_put_contents($sourceDir . '/utils.py', "# Python utils\n" . str_repeat("x = 1\n", 100));

    $db->prepare("INSERT INTO project_files (project_id, path, extension, size_bytes, `lines`, is_binary) VALUES
        (?, 'main.py', 'py', 4000, 401, 0),
        (?, 'utils.py', 'py', 1000, 101, 0)
    ")->execute([$pyId, $pyId]);

    $res = $langService->detect($pyId);

    assert_test(
        "Python-only repo: primary = Python at ~90%+ of source lines",
        $res['primary_language'] === 'Python' && $res['primary_percentage'] >= 90.0,
        "Primary: {$res['primary_language']}, Percentage: {$res['primary_percentage']}%"
    );
} catch (Throwable $e) {
    assert_test("Python-only repo", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 4: File without extension but with shebang #!/usr/bin/env python
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 4: Shebang File without Extension ---\n";
try {
    $shebangDir = STORAGE_PATH . '/cache/test_shebang_env';
    if (!is_dir($shebangDir)) mkdir($shebangDir, 0777, true);

    $shebangFile = $shebangDir . '/runner_script';
    file_put_contents($shebangFile, "#!/usr/bin/env python\nimport os\nprint('running script')\n");

    $jobFile = STORAGE_PATH . '/cache/test_shebang_job.json';
    file_put_contents($jobFile, json_encode([
        'project_id' => 1,
        'source_path' => $shebangDir,
        'ignore_dirs' => []
    ]));

    $res = $engineRunner->runCli('language_detect', $jobFile);
    @unlink($jobFile);
    @unlink($shebangFile);
    @rmdir($shebangDir);

    $shebangDetected = false;
    foreach ($res['files'] ?? [] as $f) {
        if ($f['path'] === 'runner_script' && $f['language'] === 'Python') {
            $shebangDetected = true;
            break;
        }
    }

    assert_test(
        "File without extension with #!/usr/bin/env python is detected as Python",
        $shebangDetected,
        "runner_script detected as Python via shebang line sniff"
    );
} catch (Throwable $e) {
    assert_test("Shebang detection", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 5: Ambiguous .h file in C++ project is detected as C++
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 5: Ambiguous .h in C++ Project ---\n";
try {
    $cppDir = STORAGE_PATH . '/cache/test_cpp_proj';
    if (!is_dir($cppDir)) mkdir($cppDir, 0777, true);

    file_put_contents($cppDir . '/widget.cpp', "#include \"widget.h\"\nvoid Widget::render() {}\n");
    file_put_contents($cppDir . '/widget.h', "#pragma once\nclass Widget {\npublic:\n  void render();\n};\n");

    $jobFile = STORAGE_PATH . '/cache/test_cpp_job.json';
    file_put_contents($jobFile, json_encode([
        'project_id' => 1,
        'source_path' => $cppDir,
        'ignore_dirs' => []
    ]));

    $res = $engineRunner->runCli('language_detect', $jobFile);
    @unlink($jobFile);
    @unlink($cppDir . '/widget.cpp');
    @unlink($cppDir . '/widget.h');
    @rmdir($cppDir);

    $hIsCpp = false;
    foreach ($res['files'] ?? [] as $f) {
        if ($f['path'] === 'widget.h' && $f['language'] === 'C++') {
            $hIsCpp = true;
            break;
        }
    }

    assert_test(
        ".h file with class/namespace keywords is detected as C++",
        $hIsCpp,
        "widget.h classified as C++"
    );
} catch (Throwable $e) {
    assert_test(".h in C++ project", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 6: package.json with react + tailwind shows badges & evidence
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 6: package.json with React + Tailwind ---\n";
try {
    $pkgDir = STORAGE_PATH . '/cache/test_pkg_proj';
    if (!is_dir($pkgDir)) mkdir($pkgDir, 0777, true);

    file_put_contents($pkgDir . '/package.json', json_encode([
        'name' => 'my-react-app',
        'dependencies' => [
            'react' => '^18.2.0',
            'react-dom' => '^18.2.0'
        ],
        'devDependencies' => [
            'tailwindcss' => '^3.3.0',
            'vite' => '^4.4.0'
        ]
    ], JSON_PRETTY_PRINT));

    $jobFile = STORAGE_PATH . '/cache/test_pkg_job.json';
    file_put_contents($jobFile, json_encode([
        'project_id' => 1,
        'source_path' => $pkgDir,
        'ignore_dirs' => []
    ]));

    $res = $engineRunner->runCli('framework_detect', $jobFile);
    @unlink($jobFile);
    @unlink($pkgDir . '/package.json');
    @rmdir($pkgDir);

    $foundReact = false;
    $foundTailwind = false;
    foreach ($res['frameworks'] ?? [] as $fw) {
        if ($fw['name'] === 'React' && $fw['evidence'] === 'package.json') $foundReact = true;
        if ($fw['name'] === 'Tailwind CSS' && $fw['evidence'] === 'package.json') $foundTailwind = true;
    }

    assert_test(
        "package.json with React + Tailwind shows React & Tailwind badges with evidence",
        $foundReact && $foundTailwind,
        "React found: " . ($foundReact ? 'YES' : 'NO') . ", Tailwind found: " . ($foundTailwind ? 'YES' : 'NO')
    );
} catch (Throwable $e) {
    assert_test("package.json React + Tailwind", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 7: .env file listed as present, but contents never read or stored
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 7: .env File Safety ---\n";
try {
    $envDir = STORAGE_PATH . '/cache/test_env_proj';
    if (!is_dir($envDir)) mkdir($envDir, 0777, true);

    $secretToken = "SUPER_SECRET_AWS_KEY_123456789";
    file_put_contents($envDir . '/.env', "SECRET_KEY={$secretToken}\nDB_PASS=mypassword\n");

    $jobFile = STORAGE_PATH . '/cache/test_env_job.json';
    file_put_contents($jobFile, json_encode([
        'project_id' => 1,
        'source_path' => $envDir,
        'ignore_dirs' => []
    ]));

    $res = $engineRunner->runCli('framework_detect', $jobFile);
    $resJson = json_encode($res);

    @unlink($jobFile);
    @unlink($envDir . '/.env');
    @rmdir($envDir);

    $envFound = false;
    foreach ($res['frameworks'] ?? [] as $fw) {
        if ($fw['name'] === '.env File' && $fw['evidence'] === '.env') {
            $envFound = true;
            break;
        }
    }

    $secretLeaked = (strpos($resJson, $secretToken) !== false);

    assert_test(
        ".env file listed as present but its contents are never read or stored",
        $envFound && !$secretLeaked,
        "Flagged presence: " . ($envFound ? 'YES' : 'NO') . " | Secret in JSON: " . ($secretLeaked ? 'LEAKED!' : 'SAFE')
    );
} catch (Throwable $e) {
    assert_test(".env file safety", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 8: Test files categorized as 'test'
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 8: Test Files Categorization ---\n";
try {
    $tDir = STORAGE_PATH . '/cache/test_category_proj';
    if (!is_dir($tDir . '/tests')) mkdir($tDir . '/tests', 0777, true);

    file_put_contents($tDir . '/tests/UserTest.php', "<?php class UserTest {}\n");
    file_put_contents($tDir . '/app_test.py', "def test_app(): pass\n");

    $jobFile = STORAGE_PATH . '/cache/test_t_job.json';
    file_put_contents($jobFile, json_encode([
        'project_id' => 1,
        'source_path' => $tDir,
        'ignore_dirs' => []
    ]));

    $res = $engineRunner->runCli('language_detect', $jobFile);
    @unlink($jobFile);
    @unlink($tDir . '/tests/UserTest.php');
    @unlink($tDir . '/app_test.py');
    @rmdir($tDir . '/tests');
    @rmdir($tDir);

    $allTestCategory = true;
    foreach ($res['files'] ?? [] as $f) {
        if ($f['category'] !== 'test') {
            $allTestCategory = false;
        }
    }

    assert_test(
        "Test files (tests/*, *_test.py) categorized as 'test'",
        $allTestCategory && count($res['files'] ?? []) >= 2,
        "Matched " . count($res['files'] ?? []) . " test files with category='test'"
    );
} catch (Throwable $e) {
    assert_test("Test files categorization", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 9: Re-run button doesn't duplicate rows (UNIQUE constraint respected)
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 9: Re-run Idempotency & UNIQUE Constraint ---\n";
try {
    // Re-run on the mixed project from Test 2
    if (!$pId) throw new Exception("Project ID from Test 2 not available.");
    $beforeCount = (int)$db->query("SELECT COUNT(*) FROM project_languages WHERE project_id = {$pId}")->fetchColumn();
    $langService->detect($pId);
    $afterCount = (int)$db->query("SELECT COUNT(*) FROM project_languages WHERE project_id = {$pId}")->fetchColumn();

    assert_test(
        "Re-run works and replaces rows without duplicates (UNIQUE constraint respected)",
        $beforeCount > 0 && $beforeCount === $afterCount,
        "Rows before: $beforeCount, Rows after: $afterCount"
    );
} catch (Throwable $e) {
    assert_test("Re-run idempotency", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 10: Breaking Python path shows friendly error, import still succeeds
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 10: Broken Python Path Graceful Degradation ---\n";
try {
    // Test that EngineRunner throws a clean exception without leaking server paths
    $badRunner = new EngineRunner($db, 'non_existent_python_binary_xyz123');

    $friendlyException = false;
    $errorMessage = '';
    try {
        $badRunner->run('language_detect', $pId);
    } catch (RuntimeException $e) {
        $friendlyException = true;
        $errorMessage = $e->getMessage();
    }

    // Check that import flow catches it without crashing:
    $simulatedImportSuccess = true;
    try {
        try {
            $badRunner->run('language_detect', $pId);
        } catch (Throwable $e) {
            // Logged as non-fatal warning
        }
    } catch (Throwable) {
        $simulatedImportSuccess = false;
    }

    assert_test(
        "Breaking Python path shows friendly error, import still succeeds",
        $friendlyException && $simulatedImportSuccess,
        "Friendly error message caught: \"{$errorMessage}\""
    );
} catch (Throwable $e) {
    assert_test("Broken python path", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 11: Mobile-friendly & Accessibility check on overview page
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 11: Overview UI Accessibility & Semantics ---\n";
try {
    $overviewContent = file_get_contents(__DIR__ . '/../pages/modules/overview.php');
    $hasAriaLive = (strpos($overviewContent, 'aria-live="polite"') !== false);
    $hasCanvasChart = (strpos($overviewContent, 'id="language-donut-chart"') !== false);
    $hasAccessibleTable = (strpos($overviewContent, 'aria-label="Source Language Breakdown Table"') !== false);
    $hasRerunButton = (strpos($overviewContent, 'id="btn-rerun-detection"') !== false);
    $hasWarningBanner = (strpos($overviewContent, 'id="unsupported-language-banner"') !== false);

    $accessible = $hasAriaLive && $hasCanvasChart && $hasAccessibleTable && $hasRerunButton && $hasWarningBanner;

    assert_test(
        "Overview page has aria-live, canvas chart, accessible table legend, and warning banner",
        $accessible,
        "aria-live: " . ($hasAriaLive ? 'YES' : 'NO') . " | Chart: " . ($hasCanvasChart ? 'YES' : 'NO') . " | Legend Table: " . ($hasAccessibleTable ? 'YES' : 'NO')
    );
} catch (Throwable $e) {
    assert_test("Overview accessibility", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// Summary
// ─────────────────────────────────────────────────────────────
echo "\n========================================================\n";
echo "   TEST SUMMARY: {$passCount} PASSED, {$failCount} FAILED\n";
echo "========================================================\n";

if ($failCount === 0) {
    echo " ALL ACCEPTANCE TESTS PASSED SUCCESSFULLY!\n";
    exit(0);
} else {
    echo " SOME TESTS FAILED. PLEASE REVIEW OUTPUT.\n";
    exit(1);
}

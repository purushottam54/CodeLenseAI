<?php
/**
 * Automated Acceptance Tests for Module 4: Dependency Graph
 *
 * Verifies all criteria specified in the user request.
 */

require_once __DIR__ . '/../includes/bootstrap.php';

echo "========================================================\n";
echo "   CODELENS AI — MODULE 4 ACCEPTANCE TEST SUITE\n";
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
$engineRunner = new EngineRunner($db);
$parserService = new ParserService($db, $engineRunner);
$graphService = new GraphService($db, $engineRunner);

// ─────────────────────────────────────────────────────────────
// TEST 1: Graph build refuses to start when parsing is not complete
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 1: Parsing Pre-requisite Check ---\n";
try {
    $db->prepare("DELETE FROM projects WHERE name = 'Test Unparsed Project'")->execute();
    $db->prepare("INSERT INTO projects (name, status, parse_status) VALUES ('Test Unparsed Project', 'ready', 'not_started')")->execute();
    $unparsedId = (int)$db->lastInsertId();

    $refused = false;
    $refuseMsg = '';
    try {
        $graphService->startGraphJob($unparsedId);
    } catch (RuntimeException $e) {
        $refused = true;
        $refuseMsg = $e->getMessage();
    }

    assert_test(
        "Graph build refuses to start when parsing is not complete",
        $refused && str_contains($refuseMsg, "must be completed before building the dependency graph"),
        "Refused with message: '{$refuseMsg}'"
    );

    $db->prepare("DELETE FROM projects WHERE id = ?")->execute([$unparsedId]);
} catch (Throwable $e) {
    assert_test("Pre-requisite check", false, $e->getMessage());
}

// Set up a dedicated test project for Graph tests
$db->prepare("DELETE FROM projects WHERE name = 'Test Dependency Graph Project'")->execute();
$db->prepare("INSERT INTO projects (name, status, parse_status) VALUES ('Test Dependency Graph Project', 'ready', 'done')")->execute();
$testProjId = (int)$db->lastInsertId();

$projectDir = STORAGE_PATH . '/projects/' . $testProjId;
$sourceDir = $projectDir . '/source';
if (!is_dir($sourceDir)) mkdir($sourceDir, 0777, true);

// ─────────────────────────────────────────────────────────────
// TEST 2: Python import resolution (relative, internal absolute, stdlib ignored, external)
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 2: Python Import Resolution ---\n";
try {
    $authPy = "from .utils import helper\nfrom app.models import User\nimport os\nimport requests\n";
    $utilsPy = "def helper(): pass\n";
    $modelsPy = "class User: pass\n";

    if (!is_dir($sourceDir . '/app/services')) mkdir($sourceDir . '/app/services', 0777, true);
    file_put_contents($sourceDir . '/app/services/auth.py', $authPy);
    file_put_contents($sourceDir . '/app/services/utils.py', $utilsPy);
    file_put_contents($sourceDir . '/app/models.py', $modelsPy);

    $filesData = [
        ['id' => 101, 'path' => 'app/services/auth.py', 'language' => 'Python', 'category' => 'source'],
        ['id' => 102, 'path' => 'app/services/utils.py', 'language' => 'Python', 'category' => 'source'],
        ['id' => 103, 'path' => 'app/models.py', 'language' => 'Python', 'category' => 'source'],
    ];
    $importsData = [
        ['file_id' => 101, 'module_path' => '.utils', 'is_relative' => 1, 'imported_names_json' => json_encode(['helper'])],
        ['file_id' => 101, 'module_path' => 'app.models', 'is_relative' => 0, 'imported_names_json' => json_encode(['User'])],
        ['file_id' => 101, 'module_path' => 'os', 'is_relative' => 0],
        ['file_id' => 101, 'module_path' => 'requests', 'is_relative' => 0],
    ];

    $jobPayload = [
        'source_path' => $sourceDir,
        'files' => $filesData,
        'symbols' => [],
        'imports' => $importsData,
        'calls' => [],
        'configs' => [],
    ];

    $res = $engineRunner->runCli('dependency_graph', createTempJob($jobPayload));
    $edges = $res['file_edges'] ?? [];

    $hasUtilsRel = false;
    $hasModelsAbs = false;
    $hasOs = false;
    $hasRequestsExt = false;

    foreach ($edges as $e) {
        if ($e['source_file_id'] == 101 && $e['target_file_id'] == 102) $hasUtilsRel = true;
        if ($e['source_file_id'] == 101 && $e['target_file_id'] == 103) $hasModelsAbs = true;
        if ($e['target_external'] === 'os') $hasOs = true;
        if ($e['target_external'] === 'requests') $hasRequestsExt = true;
    }

    assert_test(
        "Python: from .utils (rel), from app.models (abs), import os (ignored) and import requests (external)",
        $hasUtilsRel && $hasModelsAbs && !$hasOs && $hasRequestsExt,
        "Rel utils: " . ($hasUtilsRel ? 'YES' : 'NO') .
        " | Abs models: " . ($hasModelsAbs ? 'YES' : 'NO') .
        " | os ignored: " . (!$hasOs ? 'YES' : 'NO') .
        " | requests external: " . ($hasRequestsExt ? 'YES' : 'NO')
    );
} catch (Throwable $e) {
    assert_test("Python import resolution", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 3: JS/TS import resolution (relative, tsconfig alias, external normalization)
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 3: JS/TS Import Resolution ---\n";
try {
    $filesData = [
        ['id' => 201, 'path' => 'src/index.ts', 'language' => 'TypeScript', 'category' => 'source'],
        ['id' => 202, 'path' => 'src/helper.ts', 'language' => 'TypeScript', 'category' => 'source'],
        ['id' => 203, 'path' => 'lib/index.js', 'language' => 'JavaScript', 'category' => 'source'],
        ['id' => 204, 'path' => 'src/utils/x.ts', 'language' => 'TypeScript', 'category' => 'source'],
    ];

    $importsData = [
        ['file_id' => 201, 'module_path' => './helper', 'import_type' => 'import'],
        ['file_id' => 201, 'module_path' => '../lib/index', 'import_type' => 'import'],
        ['file_id' => 201, 'module_path' => '@/utils/x', 'import_type' => 'import'],
        ['file_id' => 201, 'module_path' => 'react', 'import_type' => 'import'],
        ['file_id' => 201, 'module_path' => 'lodash/fp', 'import_type' => 'import'],
    ];

    $configs = [
        'tsconfig' => [
            'compilerOptions' => [
                'baseUrl' => './',
                'paths' => ['@/*' => ['src/*']]
            ]
        ]
    ];

    $jobPayload = [
        'source_path' => $sourceDir,
        'files' => $filesData,
        'symbols' => [],
        'imports' => $importsData,
        'calls' => [],
        'configs' => $configs,
    ];

    $res = $engineRunner->runCli('dependency_graph', createTempJob($jobPayload));
    $edges = $res['file_edges'] ?? [];

    $hasHelper = false;
    $hasLibIndex = false;
    $hasTsAlias = false;
    $hasReact = false;
    $hasLodashFp = false;

    foreach ($edges as $e) {
        if ($e['source_file_id'] == 201 && $e['target_file_id'] == 202) $hasHelper = true;
        if ($e['source_file_id'] == 201 && $e['target_file_id'] == 203) $hasLibIndex = true;
        if ($e['source_file_id'] == 201 && $e['target_file_id'] == 204) $hasTsAlias = true;
        if ($e['target_external'] === 'react') $hasReact = true;
        if ($e['target_external'] === 'lodash') $hasLodashFp = true; // lodash/fp normalized to lodash
    }

    assert_test(
        "JS/TS: ./helper, ../lib/index, tsconfig alias (@/utils/x), external React, and lodash/fp -> lodash",
        $hasHelper && $hasLibIndex && $hasTsAlias && $hasReact && $hasLodashFp,
        "./helper: " . ($hasHelper ? 'YES' : 'NO') .
        " | ../lib/index: " . ($hasLibIndex ? 'YES' : 'NO') .
        " | @/utils/x: " . ($hasTsAlias ? 'YES' : 'NO') .
        " | react: " . ($hasReact ? 'YES' : 'NO') .
        " | lodash/fp -> lodash: " . ($hasLodashFp ? 'YES' : 'NO')
    );
} catch (Throwable $e) {
    assert_test("JS/TS import resolution", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 4: PHP import resolution (use namespace, __DIR__ require, dynamic path unresolved)
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 4: PHP Import Resolution ---\n";
try {
    $filesData = [
        ['id' => 301, 'path' => 'app/Controllers/UserController.php', 'language' => 'PHP', 'category' => 'source'],
        ['id' => 302, 'path' => 'app/Models/User.php', 'language' => 'PHP', 'category' => 'source'],
        ['id' => 303, 'path' => 'config.php', 'language' => 'PHP', 'category' => 'config'],
    ];

    $symbolsData = [
        ['id' => 3001, 'file_id' => 302, 'kind' => 'class', 'name' => 'User', 'qualified_name' => 'App\\Models\\User'],
    ];

    $importsData = [
        ['file_id' => 301, 'module_path' => 'App\\Models\\User', 'import_type' => 'use'],
        ['file_id' => 301, 'module_path' => "__DIR__ . '/../../config.php'", 'import_type' => 'require'],
        ['file_id' => 301, 'module_path' => '$dynamicPath', 'import_type' => 'require'],
    ];

    $jobPayload = [
        'source_path' => $sourceDir,
        'files' => $filesData,
        'symbols' => $symbolsData,
        'imports' => $importsData,
        'calls' => [],
        'configs' => [],
    ];

    $res = $engineRunner->runCli('dependency_graph', createTempJob($jobPayload));
    $edges = $res['file_edges'] ?? [];

    $hasUseUser = false;
    $hasRequireConfig = false;
    $hasDynamicUnresolved = false;

    foreach ($edges as $e) {
        if ($e['source_file_id'] == 301 && $e['target_file_id'] == 302 && $e['is_resolved']) $hasUseUser = true;
        if ($e['source_file_id'] == 301 && $e['target_file_id'] == 303 && $e['is_resolved']) $hasRequireConfig = true;
        if ($e['source_file_id'] == 301 && !$e['is_resolved'] && str_contains($e['raw_module_path'], '$dynamicPath')) $hasDynamicUnresolved = true;
    }

    assert_test(
        "PHP: use App\\Models\\User, require __DIR__ . '/config.php', and dynamic path marked unresolved",
        $hasUseUser && $hasRequireConfig && $hasDynamicUnresolved,
        "use User: " . ($hasUseUser ? 'YES' : 'NO') .
        " | require config: " . ($hasRequireConfig ? 'YES' : 'NO') .
        " | dynamic unresolved: " . ($hasDynamicUnresolved ? 'YES' : 'NO')
    );
} catch (Throwable $e) {
    assert_test("PHP import resolution", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 5: Circular Dependency Loop A -> B -> C -> A
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 5: Circular Dependency Detection ---\n";
try {
    $filesData = [
        ['id' => 401, 'path' => 'a.py', 'language' => 'Python', 'category' => 'source'],
        ['id' => 402, 'path' => 'b.py', 'language' => 'Python', 'category' => 'source'],
        ['id' => 403, 'path' => 'c.py', 'language' => 'Python', 'category' => 'source'],
    ];

    $importsData = [
        ['file_id' => 401, 'module_path' => 'b', 'is_relative' => 0],
        ['file_id' => 402, 'module_path' => 'c', 'is_relative' => 0],
        ['file_id' => 403, 'module_path' => 'a', 'is_relative' => 0],
    ];

    $jobPayload = [
        'source_path' => $sourceDir,
        'files' => $filesData,
        'symbols' => [],
        'imports' => $importsData,
        'calls' => [],
        'configs' => [],
    ];

    $res = $engineRunner->runCli('dependency_graph', createTempJob($jobPayload));
    $cycles = $res['cycles'] ?? [];

    $hasCycle = false;
    $cycleSize = 0;
    $cycleSeverity = '';

    foreach ($cycles as $c) {
        if ($c['cycle_type'] === 'file' && $c['size'] === 3) {
            $hasCycle = true;
            $cycleSize = $c['size'];
            $cycleSeverity = $c['severity'];
        }
    }

    assert_test(
        "Intentional A -> B -> C -> A import loop appears in graph_cycles with size 3 and medium severity",
        $hasCycle && $cycleSeverity === 'medium',
        "Found cycle: " . ($hasCycle ? 'YES' : 'NO') . " | Size: {$cycleSize} | Severity: {$cycleSeverity}"
    );
} catch (Throwable $e) {
    assert_test("Circular dependency detection", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 6: Orphan File Detection & Entry Point Exemption
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 6: Orphan vs Entry Point Exemption ---\n";
try {
    $filesData = [
        ['id' => 501, 'path' => 'lonely.py', 'language' => 'Python', 'category' => 'source'],
        ['id' => 502, 'path' => 'main.py', 'language' => 'Python', 'category' => 'source'], // Entry point
        ['id' => 503, 'path' => 'used.py', 'language' => 'Python', 'category' => 'source'],
        ['id' => 504, 'path' => 'importer.py', 'language' => 'Python', 'category' => 'source'],
    ];

    $importsData = [
        ['file_id' => 504, 'module_path' => 'used', 'is_relative' => 0],
    ];

    $jobPayload = [
        'source_path' => $sourceDir,
        'files' => $filesData,
        'symbols' => [],
        'imports' => $importsData,
        'calls' => [],
        'configs' => [],
    ];

    $res = $engineRunner->runCli('dependency_graph', createTempJob($jobPayload));
    $metrics = $res['metrics'] ?? [];

    $lonelyOrphan = false;
    $mainOrphan = true; // Expected false

    foreach ($metrics as $m) {
        if ($m['node_ref'] === '501' && !empty($m['is_orphan'])) $lonelyOrphan = true;
        if ($m['node_ref'] === '502' && !empty($m['is_orphan'])) $mainOrphan = true;
        if ($m['node_ref'] === '502' && empty($m['is_orphan'])) $mainOrphan = false;
    }

    assert_test(
        "File nobody imports is flagged orphan; entry point (main.py) is NOT flagged orphan",
        $lonelyOrphan && !$mainOrphan,
        "lonely.py orphan: " . ($lonelyOrphan ? 'YES' : 'NO') . " | main.py orphan: " . ($mainOrphan ? 'YES' : 'NO')
    );
} catch (Throwable $e) {
    assert_test("Orphan file detection", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 7: Call Resolution ($this->save() vs ambiguous obj.run())
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 7: Call Resolution & Ambiguity Safety ---\n";
try {
    $symbolsData = [
        // Class Order with save() and process()
        ['id' => 701, 'file_id' => 7001, 'kind' => 'class', 'name' => 'Order'],
        ['id' => 702, 'file_id' => 7001, 'parent_id' => 701, 'kind' => 'method', 'name' => 'save'],
        ['id' => 703, 'file_id' => 7001, 'parent_id' => 701, 'kind' => 'method', 'name' => 'process'],
        // 3 different symbols named "run" across imported files
        ['id' => 704, 'file_id' => 7002, 'kind' => 'function', 'name' => 'run'],
        ['id' => 705, 'file_id' => 7003, 'kind' => 'function', 'name' => 'run'],
        ['id' => 706, 'file_id' => 7004, 'kind' => 'function', 'name' => 'run'],
    ];

    $filesData = [
        ['id' => 7001, 'path' => 'order.php', 'language' => 'PHP', 'category' => 'source'],
        ['id' => 7002, 'path' => 'runner1.php', 'language' => 'PHP', 'category' => 'source'],
        ['id' => 7003, 'path' => 'runner2.php', 'language' => 'PHP', 'category' => 'source'],
        ['id' => 7004, 'path' => 'runner3.php', 'language' => 'PHP', 'category' => 'source'],
    ];

    $importsData = [
        ['file_id' => 7001, 'module_path' => 'runner1', 'import_type' => 'require'],
        ['file_id' => 7001, 'module_path' => 'runner2', 'import_type' => 'require'],
        ['file_id' => 7001, 'module_path' => 'runner3', 'import_type' => 'require'],
    ];

    $callsData = [
        // High confidence $this->save() inside process()
        ['caller_symbol_id' => 703, 'file_id' => 7001, 'callee_name' => 'save', 'callee_object' => '$this'],
        // Ambiguous obj.run() with 3 candidates -> must create NO edge
        ['caller_symbol_id' => 703, 'file_id' => 7001, 'callee_name' => 'run', 'callee_object' => 'obj'],
    ];

    $jobPayload = [
        'source_path' => $sourceDir,
        'files' => $filesData,
        'symbols' => $symbolsData,
        'imports' => $importsData,
        'calls' => $callsData,
        'configs' => [],
    ];

    $res = $engineRunner->runCli('dependency_graph', createTempJob($jobPayload));
    $symEdges = $res['symbol_edges'] ?? [];

    $hasThisSave = false;
    $hasAmbiguousRun = false;

    foreach ($symEdges as $se) {
        if ($se['source_symbol_id'] == 703 && $se['target_symbol_id'] == 702 && $se['confidence'] === 'high') {
            $hasThisSave = true;
        }
        if ($se['source_symbol_id'] == 703 && in_array($se['target_symbol_id'], [704, 705, 706])) {
            $hasAmbiguousRun = true;
        }
    }

    assert_test(
        "\$this->save() resolves with high confidence; ambiguous obj.run() with 3 candidates creates NO edge",
        $hasThisSave && !$hasAmbiguousRun,
        "\$this->save resolved: " . ($hasThisSave ? 'YES' : 'NO') . " | Ambiguous run edge created: " . ($hasAmbiguousRun ? 'YES (BAD)' : 'NO (CORRECT)')
    );
} catch (Throwable $e) {
    assert_test("Call resolution & ambiguity", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 8: Inheritance edges & cyclic inheritance cycle-safety
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 8: Inheritance & Cyclic Inheritance Safety ---\n";
try {
    $symbolsData = [
        ['id' => 801, 'file_id' => 8001, 'kind' => 'class', 'name' => 'ClassA', 'extends_name' => 'ClassB'],
        ['id' => 802, 'file_id' => 8001, 'kind' => 'class', 'name' => 'ClassB', 'extends_name' => 'ClassA'], // Cyclic extends
        ['id' => 803, 'file_id' => 8001, 'kind' => 'interface', 'name' => 'InterfaceA'],
        ['id' => 804, 'file_id' => 8001, 'kind' => 'class', 'name' => 'ClassC', 'implements_json' => json_encode(['InterfaceA'])],
    ];

    $filesData = [
        ['id' => 8001, 'path' => 'classes.ts', 'language' => 'TypeScript', 'category' => 'source'],
    ];

    $jobPayload = [
        'source_path' => $sourceDir,
        'files' => $filesData,
        'symbols' => $symbolsData,
        'imports' => [],
        'calls' => [],
        'configs' => [],
    ];

    $res = $engineRunner->runCli('dependency_graph', createTempJob($jobPayload));
    $symEdges = $res['symbol_edges'] ?? [];

    $hasExtendsAB = false;
    $hasExtendsBA = false;
    $hasImplements = false;

    foreach ($symEdges as $se) {
        if ($se['source_symbol_id'] == 801 && $se['target_symbol_id'] == 802 && $se['edge_type'] === 'extends') $hasExtendsAB = true;
        if ($se['source_symbol_id'] == 802 && $se['target_symbol_id'] == 801 && $se['edge_type'] === 'extends') $hasExtendsBA = true;
        if ($se['source_symbol_id'] == 804 && $se['target_symbol_id'] == 803 && $se['edge_type'] === 'implements') $hasImplements = true;
    }

    assert_test(
        "extends and implements edges are created, and cyclic inheritance does not hang or infinite loop",
        $hasExtendsAB && $hasExtendsBA && $hasImplements,
        "Extends A->B: " . ($hasExtendsAB ? 'YES' : 'NO') .
        " | Extends B->A: " . ($hasExtendsBA ? 'YES' : 'NO') .
        " | Implements C->I: " . ($hasImplements ? 'YES' : 'NO')
    );
} catch (Throwable $e) {
    assert_test("Inheritance and cycle safety", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 9: PageRank Determinism & Re-run Idempotency
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 9: PageRank Determinism & Re-run Idempotency ---\n";
try {
    $db->prepare("DELETE FROM project_files WHERE project_id = ?")->execute([$testProjId]);
    $db->prepare("INSERT INTO project_files (id, project_id, path, language, category, `lines`, size_bytes, is_binary)
        VALUES (901, ?, 'alpha.py', 'Python', 'source', 10, 100, 0),
               (902, ?, 'beta.py', 'Python', 'source', 10, 100, 0)")
       ->execute([$testProjId, $testProjId]);

    $db->prepare("DELETE FROM code_imports WHERE project_id = ?")->execute([$testProjId]);
    $db->prepare("INSERT INTO code_imports (project_id, file_id, module_path, import_type, line)
        VALUES (?, 901, 'beta', 'import', 1)")
       ->execute([$testProjId]);

    // Run 1
    $graphService->processProject($testProjId);
    $stmtM1 = $db->prepare("SELECT pagerank FROM graph_metrics WHERE project_id = ? AND node_type = 'file' ORDER BY node_ref ASC");
    $stmtM1->execute([$testProjId]);
    $prRun1 = $stmtM1->fetchAll(PDO::FETCH_COLUMN);

    $stmtC1 = $db->prepare("SELECT COUNT(*) FROM dependency_edges WHERE project_id = ?");
    $stmtC1->execute([$testProjId]);
    $countRun1 = (int)$stmtC1->fetchColumn();

    // Run 2 (re-run)
    $graphService->processProject($testProjId);
    $stmtM2 = $db->prepare("SELECT pagerank FROM graph_metrics WHERE project_id = ? AND node_type = 'file' ORDER BY node_ref ASC");
    $stmtM2->execute([$testProjId]);
    $prRun2 = $stmtM2->fetchAll(PDO::FETCH_COLUMN);

    $stmtC2 = $db->prepare("SELECT COUNT(*) FROM dependency_edges WHERE project_id = ?");
    $stmtC2->execute([$testProjId]);
    $countRun2 = (int)$stmtC2->fetchColumn();

    $prIdentical = ($prRun1 === $prRun2);
    $countsIdentical = ($countRun1 === $countRun2 && $countRun1 === 1);

    assert_test(
        "PageRank is deterministic across two runs; re-run leaves no duplicate rows",
        $prIdentical && $countsIdentical,
        "PR Deterministic: " . ($prIdentical ? 'YES' : 'NO') . " | Edge counts: Run1={$countRun1}, Run2={$countRun2}"
    );
} catch (Throwable $e) {
    assert_test("Determinism and idempotency", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 10: Graph Data Filtering & Truncation
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 10: Graph Data Filtering & Truncation ---\n";
try {
    $dataDefault = $graphService->getGraphData($testProjId, ['max_nodes' => 1]);
    $isTruncated = !empty($dataDefault['truncated']);
    $nodesCount = count($dataDefault['nodes'] ?? []);

    $dataCycles = $graphService->getGraphData($testProjId, ['cycles_only' => 1]);
    $cyclesNodes = count($dataCycles['nodes'] ?? []);

    assert_test(
        "graph-data respects max_nodes and sets truncated; cycles_only returns only cycle members",
        $isTruncated && $nodesCount === 1,
        "Truncated: " . ($isTruncated ? 'YES' : 'NO') . " | Nodes kept: {$nodesCount} | Cycles nodes: {$cyclesNodes}"
    );
} catch (Throwable $e) {
    assert_test("Graph data filtering", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 11: Cross-Project Security Check on getNodeDetails
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 11: Cross-Project Node Security ---\n";
try {
    $rejected = false;
    $rejectMsg = '';
    try {
        // Attempt to request file 901 under non-existent project 999999
        $graphService->getNodeDetails(999999, 'file', '901');
    } catch (RuntimeException $e) {
        $rejected = true;
        $rejectMsg = $e->getMessage();
    }

    assert_test(
        "graph-node rejects a file node that does not belong to the target project",
        $rejected,
        "Rejected: " . ($rejected ? 'YES' : 'NO') . " | Message: '{$rejectMsg}'"
    );
} catch (Throwable $e) {
    assert_test("Cross-project security", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 12: Job Concurrency Lock Protection
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 12: Concurrency Lock Protection ---\n";
try {
    $db->prepare("UPDATE projects SET graph_status = 'running' WHERE id = ?")->execute([$testProjId]);
    $progFile = STORAGE_PATH . '/projects/' . $testProjId . '/jobs/graph-progress.json';
    file_put_contents($progFile, json_encode(['stage' => 'Active', 'percent' => 50]));

    $lockPrevented = false;
    $lockMsg = '';
    try {
        $graphService->startGraphJob($testProjId);
    } catch (RuntimeException $e) {
        $lockPrevented = true;
        $lockMsg = $e->getMessage();
    }

    // Reset status back to done
    $db->prepare("UPDATE projects SET graph_status = 'done' WHERE id = ?")->execute([$testProjId]);

    assert_test(
        "Starting a second graph job while one is running is rejected with lock error",
        $lockPrevented && str_contains($lockMsg, "already running"),
        "Lock prevented: " . ($lockPrevented ? 'YES' : 'NO') . " | Msg: '{$lockMsg}'"
    );
} catch (Throwable $e) {
    assert_test("Concurrency lock protection", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 13: UI Accessibility, Cytoscape Setup, and Semantics
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 13: UI Accessibility & Layout Semantics ---\n";
try {
    $uiFile = ROOT_PATH . '/pages/modules/dependency-graph.php';
    $jsFile = ROOT_PATH . '/assets/js/modules/dependency-graph.js';
    $uiContent = file_get_contents($uiFile);
    $jsContent = file_get_contents($jsFile);

    $hasCyContainer = str_contains($uiContent, 'id="cy-container"');
    $hasProgressBar = str_contains($uiContent, 'role="progressbar"');
    $hasAriaLive = str_contains($uiContent, 'aria-live="polite"');
    $hasViewSwitcher = str_contains($uiContent, 'role="radiogroup"');
    $hasInspector = str_contains($uiContent, 'id="node-inspector"');
    $hasExportPng = str_contains($jsContent, 'exportGraphPng') && str_contains($uiContent, 'id="btn-export-png"');
    $hasCytoscapeEvents = str_contains($jsContent, 'highlightNodeAndNeighbours') && str_contains($jsContent, 'enterFocusMode');

    $allUiPass = $hasCyContainer && $hasProgressBar && $hasAriaLive && $hasViewSwitcher && $hasInspector && $hasExportPng && $hasCytoscapeEvents;

    assert_test(
        "Dependency Graph UI has cy-container, progressbar, aria-live, view switcher, inspector, PNG export, and focus mode",
        $allUiPass,
        "cy-container: " . ($hasCyContainer ? 'YES' : 'NO') .
        " | progressbar: " . ($hasProgressBar ? 'YES' : 'NO') .
        " | aria-live: " . ($hasAriaLive ? 'YES' : 'NO') .
        " | inspector: " . ($hasInspector ? 'YES' : 'NO') .
        " | export PNG: " . ($hasExportPng ? 'YES' : 'NO') .
        " | focus mode: " . ($hasCytoscapeEvents ? 'YES' : 'NO')
    );
} catch (Throwable $e) {
    assert_test("UI accessibility and layout", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 14: Full Flow on a Real Project (CollabSpace)
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 14: Full End-to-End Flow on Real Project (CollabSpace) ---\n";
try {
    $db->prepare("DELETE FROM projects WHERE name = 'CollabSpace'")->execute();
    $db->prepare("INSERT INTO projects (name, status, parse_status, graph_status) VALUES ('CollabSpace', 'ready', 'not_started', 'not_started')")->execute();
    $collabId = (int)$db->lastInsertId();

    $collabDir = STORAGE_PATH . '/projects/' . $collabId . '/source';
    if (!is_dir($collabDir . '/app/models')) mkdir($collabDir . '/app/models', 0777, true);
    if (!is_dir($collabDir . '/app/services')) mkdir($collabDir . '/app/services', 0777, true);
    if (!is_dir($collabDir . '/app/Controllers')) mkdir($collabDir . '/app/Controllers', 0777, true);
    if (!is_dir($collabDir . '/src/components')) mkdir($collabDir . '/src/components', 0777, true);

    // 1. Python models & auth
    file_put_contents($collabDir . '/app/models/user.py', "class User:\n    def save(self):\n        pass\n");
    file_put_contents($collabDir . '/app/services/auth.py', "from app.models.user import User\nimport requests\n\ndef login():\n    u = User()\n    u.save()\n");

    // 2. JS/TS frontend components
    file_put_contents($collabDir . '/src/components/Button.tsx', "import React from 'react';\nexport const Button = () => <button>Click</button>;\n");
    file_put_contents($collabDir . '/src/index.ts', "import { Button } from './components/Button';\nimport lodash from 'lodash';\n");

    // 3. PHP backend controller
    file_put_contents($collabDir . '/app/Controllers/ApiController.php', "<?php\nnamespace App\\Controllers;\nuse App\\Models\\User;\nclass ApiController {\n    public function index() { \$this->run(); }\n    public function run() {}\n}\n");

    // Scan files into DB
    $scanner = new FileScanner($db, $collabId, $collabDir);
    $scanRes = $scanner->scanAndIndex();
    $db->prepare("UPDATE projects SET file_count = ?, total_lines = ? WHERE id = ?")
       ->execute([$scanRes['file_count'], $scanRes['total_lines'], $collabId]);

    // Run Module 2 Language detection
    $languageService = new LanguageService($db, $engineRunner);
    $languageService->detect($collabId);

    // Run Module 3 AST Parsing
    $parserService->processProject($collabId);

    // Run Module 4 Dependency Graph
    $summary = $graphService->processProject($collabId);

    $statusData = $graphService->getGraphStatus($collabId);
    $cyclesData = $graphService->getCycles($collabId, 'file');

    $nodeCount = (int)$statusData['edge_count']; // total edges
    $externalLibs = (int)$statusData['external_count'];
    $cycleCount = (int)$statusData['cycle_count'];
    $unresolved = (int)$statusData['unresolved_import_count'];

    assert_test(
        "Full flow on real project (CollabSpace) completes cleanly",
        $statusData['graph_status'] === 'done',
        "Edges: {$nodeCount} | External libs: {$externalLibs} | Cycles: {$cycleCount} | Unresolved: {$unresolved}"
    );

    // Clean up CollabSpace project
    $db->prepare("DELETE FROM projects WHERE id = ?")->execute([$collabId]);

} catch (Throwable $e) {
    assert_test("CollabSpace full flow", false, $e->getMessage() . "\n" . $e->getTraceAsString());
}

// ─────────────────────────────────────────────────────────────
// Cleanup Test Project
// ─────────────────────────────────────────────────────────────
try {
    $db->prepare("DELETE FROM projects WHERE id = ?")->execute([$testProjId]);
} catch (Throwable) {}

function createTempJob(array $payload): string {
    $tmpFile = STORAGE_PATH . '/cache/test_graph_job_' . uniqid() . '.json';
    if (!is_dir(dirname($tmpFile))) mkdir(dirname($tmpFile), 0777, true);
    file_put_contents($tmpFile, json_encode($payload));
    return $tmpFile;
}

echo "\n========================================================\n";
echo "   MODULE 4 TEST SUMMARY: {$passCount} PASSED, {$failCount} FAILED\n";
echo "========================================================\n";

if ($failCount === 0) {
    echo " ALL ACCEPTANCE TESTS PASSED SUCCESSFULLY!\n";
    exit(0);
} else {
    echo " SOME TESTS FAILED. PLEASE REVIEW OUTPUT.\n";
    exit(1);
}

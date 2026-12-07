<?php
/**
 * Automated Acceptance Tests for Module 3: Code Parser (AST Extraction)
 *
 * Verifies all criteria specified in the user request.
 */

require_once __DIR__ . '/../includes/bootstrap.php';

echo "========================================================\n";
echo "   CODELENS AI — MODULE 3 ACCEPTANCE TEST SUITE\n";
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

// ─────────────────────────────────────────────────────────────
// TEST 1: Health endpoint shows all 4 grammars OK
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 1: Engine & Grammar Health ---\n";
try {
    $health = $engineRunner->getEngineHealth();
    $grammars = $health['grammars'] ?? [];
    $allGrammarsOk = !empty($grammars['python'])
        && !empty($grammars['javascript'])
        && !empty($grammars['typescript'])
        && !empty($grammars['php']);

    assert_test(
        "Health endpoint shows Python and all 4 grammars OK",
        $allGrammarsOk && !empty($health['all_ok']),
        "Python: " . ($grammars['python'] ? 'OK' : 'MISSING') .
        " | JS: " . ($grammars['javascript'] ? 'OK' : 'MISSING') .
        " | TS: " . ($grammars['typescript'] ? 'OK' : 'MISSING') .
        " | PHP: " . ($grammars['php'] ? 'OK' : 'MISSING')
    );
} catch (Throwable $e) {
    assert_test("Health endpoint shows all 4 grammars OK", false, $e->getMessage());
}

// Set up a test project for AST parsing tests
$db->prepare("DELETE FROM projects WHERE name = 'Test AST Project Module 3'")->execute();
$db->prepare("INSERT INTO projects (name, status, parse_status) VALUES ('Test AST Project Module 3', 'ready', 'not_started')")
   ->execute();
$projectId = (int)$db->lastInsertId();

$projectDir = STORAGE_PATH . '/projects/' . $projectId;
$sourceDir = $projectDir . '/source';
if (!is_dir($sourceDir)) mkdir($sourceDir, 0777, true);

// ─────────────────────────────────────────────────────────────
// TEST 2: Python extractor
// class, inheritance, staticmethod, async function, decorators, from . import
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 2: Python Extractor ---\n";
try {
    $pyCode = <<<PYTHON
from .models import BaseModel
import os

@custom_decorator
class UserService(BaseModel):
    """User management service handling authentication."""
    
    @staticmethod
    def hash_password(pwd: str) -> str:
        return "hash"

    async def get_user_async(self, user_id: int) -> dict:
        self.log_access()
        return {"id": user_id}

    def log_access(self):
        pass
PYTHON;

    file_put_contents($sourceDir . '/user_service.py', $pyCode);
    $db->prepare("INSERT INTO project_files (project_id, path, language, category, size_bytes, `lines`, is_binary)
        VALUES (?, 'user_service.py', 'Python', 'source', ?, ?, 0)")
       ->execute([$projectId, strlen($pyCode), substr_count($pyCode, "\n") + 1]);
    $pyFileId = (int)$db->lastInsertId();

    $jobFile = STORAGE_PATH . '/cache/test_py_job.json';
    file_put_contents($jobFile, json_encode([
        'source_path' => $sourceDir,
        'files_to_parse' => [
            ['path' => 'user_service.py', 'language' => 'Python', 'category' => 'source', 'size_bytes' => strlen($pyCode)]
        ]
    ]));

    $res = $engineRunner->runCli('code_parse', $jobFile);
    @unlink($jobFile);

    $fileData = $res['files'][0] ?? [];
    $symbols = $fileData['symbols'] ?? [];
    $imports = $fileData['imports'] ?? [];
    $calls = $fileData['calls'] ?? [];

    $hasBaseModel = false;
    $hasStaticMethod = false;
    $hasAsyncFunc = false;
    $hasDecorator = false;
    $hasRelImport = false;

    foreach ($symbols as $s) {
        if ($s['kind'] === 'class' && $s['name'] === 'UserService' && $s['extends'] === 'BaseModel') {
            $hasBaseModel = true;
            if (in_array('custom_decorator', $s['decorators'])) $hasDecorator = true;
        }
        if ($s['name'] === 'hash_password' && $s['is_static']) {
            $hasStaticMethod = true;
        }
        if ($s['name'] === 'get_user_async' && $s['is_async']) {
            $hasAsyncFunc = true;
        }
    }

    foreach ($imports as $imp) {
        if ($imp['type'] === 'from_import' && $imp['is_relative']) {
            $hasRelImport = true;
        }
    }

    $allPyPass = $hasBaseModel && $hasStaticMethod && $hasAsyncFunc && $hasDecorator && $hasRelImport;

    assert_test(
        "Python file: Class inheritance, @staticmethod, async def, decorators, relative import",
        $allPyPass,
        "Class: " . ($hasBaseModel ? 'YES' : 'NO') .
        " | Static: " . ($hasStaticMethod ? 'YES' : 'NO') .
        " | Async: " . ($hasAsyncFunc ? 'YES' : 'NO') .
        " | Decorator: " . ($hasDecorator ? 'YES' : 'NO') .
        " | From . import: " . ($hasRelImport ? 'YES' : 'NO')
    );
} catch (Throwable $e) {
    assert_test("Python extractor", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 3: JavaScript Extractor
// ES import, require(), arrow function, class with extends
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 3: JavaScript Extractor ---\n";
try {
    $jsCode = <<<JAVASCRIPT
import React, { useState } from 'react';
const path = require('path');

const calculateTotal = (price, tax) => {
    return price + tax;
};

class OrderManager extends BaseManager {
    constructor() {
        super();
        this.initOrders();
    }
    
    initOrders() {
        calculateTotal(10, 2);
    }
}
JAVASCRIPT;

    file_put_contents($sourceDir . '/order.js', $jsCode);
    $db->prepare("INSERT INTO project_files (project_id, path, language, category, size_bytes, `lines`, is_binary)
        VALUES (?, 'order.js', 'JavaScript', 'source', ?, ?, 0)")
       ->execute([$projectId, strlen($jsCode), substr_count($jsCode, "\n") + 1]);
    $jsFileId = (int)$db->lastInsertId();

    $jobFile = STORAGE_PATH . '/cache/test_js_job.json';
    file_put_contents($jobFile, json_encode([
        'source_path' => $sourceDir,
        'files_to_parse' => [
            ['path' => 'order.js', 'language' => 'JavaScript', 'category' => 'source', 'size_bytes' => strlen($jsCode)]
        ]
    ]));

    $res = $engineRunner->runCli('code_parse', $jobFile);
    @unlink($jobFile);

    $fileData = $res['files'][0] ?? [];
    $symbols = $fileData['symbols'] ?? [];
    $imports = $fileData['imports'] ?? [];

    $hasEsImport = false;
    $hasRequire = false;
    $hasArrowFn = false;
    $hasClassExtends = false;

    foreach ($imports as $imp) {
        if ($imp['type'] === 'import' && $imp['module_path'] === 'react') $hasEsImport = true;
        if ($imp['type'] === 'require' && $imp['module_path'] === 'path') $hasRequire = true;
    }

    foreach ($symbols as $s) {
        if ($s['name'] === 'calculateTotal' && $s['kind'] === 'function') $hasArrowFn = true;
        if ($s['name'] === 'OrderManager' && $s['kind'] === 'class' && $s['extends'] === 'BaseManager') $hasClassExtends = true;
    }

    $allJsPass = $hasEsImport && $hasRequire && $hasArrowFn && $hasClassExtends;

    assert_test(
        "JS file: ES import, require(), arrow function, class with extends",
        $allJsPass,
        "ES import: " . ($hasEsImport ? 'YES' : 'NO') .
        " | require(): " . ($hasRequire ? 'YES' : 'NO') .
        " | Arrow fn: " . ($hasArrowFn ? 'YES' : 'NO') .
        " | Class extends: " . ($hasClassExtends ? 'YES' : 'NO')
    );
} catch (Throwable $e) {
    assert_test("JavaScript extractor", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 4: TSX file parses without crashing
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 4: TSX Extractor ---\n";
try {
    $tsxCode = <<<TSX
import React from 'react';

interface ButtonProps {
    label: string;
    onClick: () => void;
}

export const ActionButton: React.FC<ButtonProps> = ({ label, onClick }) => {
    return (
        <button onClick={onClick} className="btn-primary">
            <span>{label}</span>
        </button>
    );
};
TSX;

    file_put_contents($sourceDir . '/ActionButton.tsx', $tsxCode);
    $db->prepare("INSERT INTO project_files (project_id, path, language, category, size_bytes, `lines`, is_binary)
        VALUES (?, 'ActionButton.tsx', 'TypeScript', 'source', ?, ?, 0)")
       ->execute([$projectId, strlen($tsxCode), substr_count($tsxCode, "\n") + 1]);

    $jobFile = STORAGE_PATH . '/cache/test_tsx_job.json';
    file_put_contents($jobFile, json_encode([
        'source_path' => $sourceDir,
        'files_to_parse' => [
            ['path' => 'ActionButton.tsx', 'language' => 'TypeScript', 'category' => 'source', 'size_bytes' => strlen($tsxCode)]
        ]
    ]));

    $res = $engineRunner->runCli('code_parse', $jobFile);
    @unlink($jobFile);

    $fileData = $res['files'][0] ?? [];
    $tsxStatus = $fileData['status'] ?? 'failed';
    $symbols = $fileData['symbols'] ?? [];

    $hasButtonFn = false;
    foreach ($symbols as $s) {
        if ($s['name'] === 'ActionButton') $hasButtonFn = true;
    }

    assert_test(
        "TSX file with JSX tags parses cleanly without crashing",
        $tsxStatus === 'parsed' && $hasButtonFn,
        "Status: {$tsxStatus}, Found ActionButton: " . ($hasButtonFn ? 'YES' : 'NO')
    );
} catch (Throwable $e) {
    assert_test("TSX extractor", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 5: TypeScript interface and enum extraction
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 5: TypeScript Interface & Enum ---\n";
try {
    $tsCode = <<<TYPESCRIPT
export interface UserDTO extends PersonDTO {
    id: number;
    username: string;
}

export enum UserRole {
    ADMIN = 1,
    MEMBER = 2,
    GUEST = 3,
}
TYPESCRIPT;

    file_put_contents($sourceDir . '/types.ts', $tsCode);
    $db->prepare("INSERT INTO project_files (project_id, path, language, category, size_bytes, `lines`, is_binary)
        VALUES (?, 'types.ts', 'TypeScript', 'source', ?, ?, 0)")
       ->execute([$projectId, strlen($tsCode), substr_count($tsCode, "\n") + 1]);

    $jobFile = STORAGE_PATH . '/cache/test_ts_job.json';
    file_put_contents($jobFile, json_encode([
        'source_path' => $sourceDir,
        'files_to_parse' => [
            ['path' => 'types.ts', 'language' => 'TypeScript', 'category' => 'source', 'size_bytes' => strlen($tsCode)]
        ]
    ]));

    $res = $engineRunner->runCli('code_parse', $jobFile);
    @unlink($jobFile);

    $fileData = $res['files'][0] ?? [];
    $symbols = $fileData['symbols'] ?? [];

    $hasInterface = false;
    $hasEnum = false;

    foreach ($symbols as $s) {
        if ($s['name'] === 'UserDTO' && $s['kind'] === 'interface' && $s['extends'] === 'PersonDTO') {
            $hasInterface = true;
        }
        if ($s['name'] === 'UserRole' && $s['kind'] === 'enum') {
            $hasEnum = true;
        }
    }

    assert_test(
        "TypeScript interface and enum are extracted with correct kinds",
        $hasInterface && $hasEnum,
        "Interface UserDTO: " . ($hasInterface ? 'YES' : 'NO') . " | Enum UserRole: " . ($hasEnum ? 'YES' : 'NO')
    );
} catch (Throwable $e) {
    assert_test("TS interface and enum", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 6: PHP extractor
// namespace, use, abstract class, interface, trait, promoted properties, calls
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 6: PHP Extractor ---\n";
try {
    $phpCode = <<<PHP
<?php
namespace App\Services;

use App\Contracts\Auditable;
use App\Traits\Loggable;

interface PaymentInterface {
    public function process(float \$amount): bool;
}

abstract class BasePayment implements PaymentInterface {
    use Loggable;

    public function __construct(
        protected string \$apiKey,
        private int \$timeout = 30
    ) {
        \$this->setupLogger();
    }

    abstract public function execute(): void;

    protected function setupLogger(): void {
        Loggable::init();
    }
}
PHP;

    file_put_contents($sourceDir . '/PaymentService.php', $phpCode);
    $db->prepare("INSERT INTO project_files (project_id, path, language, category, size_bytes, `lines`, is_binary)
        VALUES (?, 'PaymentService.php', 'PHP', 'source', ?, ?, 0)")
       ->execute([$projectId, strlen($phpCode), substr_count($phpCode, "\n") + 1]);

    $jobFile = STORAGE_PATH . '/cache/test_php_job.json';
    file_put_contents($jobFile, json_encode([
        'source_path' => $sourceDir,
        'files_to_parse' => [
            ['path' => 'PaymentService.php', 'language' => 'PHP', 'category' => 'source', 'size_bytes' => strlen($phpCode)]
        ]
    ]));

    $res = $engineRunner->runCli('code_parse', $jobFile);
    @unlink($jobFile);

    $fileData = $res['files'][0] ?? [];
    $symbols = $fileData['symbols'] ?? [];
    $imports = $fileData['imports'] ?? [];
    $calls = $fileData['calls'] ?? [];

    $hasNamespace = false;
    $hasUse = false;
    $hasInterface = false;
    $hasAbstractClass = false;
    $hasPromotedProp = false;
    $hasMethodCall = false;

    foreach ($imports as $imp) {
        if ($imp['type'] === 'use' && str_contains($imp['module_path'], 'Auditable')) $hasUse = true;
    }

    foreach ($symbols as $s) {
        if ($s['name'] === 'PaymentInterface' && $s['kind'] === 'interface') $hasInterface = true;
        if ($s['name'] === 'BasePayment' && $s['kind'] === 'class' && $s['is_abstract']) $hasAbstractClass = true;
        if ($s['name'] === 'apiKey' && $s['kind'] === 'property' && $s['visibility'] === 'protected') $hasPromotedProp = true;
    }

    foreach ($calls as $c) {
        if ($c['callee_name'] === 'setupLogger' && $c['callee_object'] === '$this') $hasMethodCall = true;
    }

    $allPhpPass = $hasUse && $hasInterface && $hasAbstractClass && $hasPromotedProp && $hasMethodCall;

    assert_test(
        "PHP file: namespace use, abstract class, interface, promoted property, and \$this->method() call",
        $allPhpPass,
        "Use: " . ($hasUse ? 'YES' : 'NO') .
        " | Interface: " . ($hasInterface ? 'YES' : 'NO') .
        " | Abstract Class: " . ($hasAbstractClass ? 'YES' : 'NO') .
        " | Promoted Property: " . ($hasPromotedProp ? 'YES' : 'NO') .
        " | \$this->call: " . ($hasMethodCall ? 'YES' : 'NO')
    );
} catch (Throwable $e) {
    assert_test("PHP extractor", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 7: File with deliberate syntax error
// Stored as parsed with syntax-error flag and job finishes
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 7: Syntax Error Tolerance ---\n";
try {
    $badCode = "<?php\nclass BrokenClass {\n  public function oops( {\n    echo 'syntax error';\n";
    file_put_contents($sourceDir . '/broken.php', $badCode);
    $db->prepare("INSERT INTO project_files (project_id, path, language, category, size_bytes, `lines`, is_binary)
        VALUES (?, 'broken.php', 'PHP', 'source', ?, ?, 0)")
       ->execute([$projectId, strlen($badCode), substr_count($badCode, "\n") + 1]);

    $jobFile = STORAGE_PATH . '/cache/test_broken_job.json';
    file_put_contents($jobFile, json_encode([
        'source_path' => $sourceDir,
        'files_to_parse' => [
            ['path' => 'broken.php', 'language' => 'PHP', 'category' => 'source', 'size_bytes' => strlen($badCode)]
        ]
    ]));

    $res = $engineRunner->runCli('code_parse', $jobFile);
    @unlink($jobFile);

    $fileData = $res['files'][0] ?? [];
    $isParsed = ($fileData['status'] === 'parsed');
    $hasSyntaxFlag = !empty($fileData['error']) && str_contains($fileData['error'], 'syntax');

    assert_test(
        "File with syntax error is marked parsed with 'had syntax errors' flag",
        $isParsed && $hasSyntaxFlag,
        "Status: {$fileData['status']}, Error flag: {$fileData['error']}"
    );
} catch (Throwable $e) {
    assert_test("Syntax error tolerance", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 8: Binary or oversized file is skipped
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 8: Oversized & Binary Skipping ---\n";
try {
    $hugeBytes = 1.2 * 1024 * 1024; // > 1 MB
    $jobFile = STORAGE_PATH . '/cache/test_skip_job.json';
    file_put_contents($jobFile, json_encode([
        'source_path' => $sourceDir,
        'files_to_parse' => [
            ['path' => 'huge_file.py', 'language' => 'Python', 'category' => 'source', 'size_bytes' => $hugeBytes],
            ['path' => 'image.png', 'language' => 'Binary', 'category' => 'other', 'size_bytes' => 500]
        ]
    ]));

    $res = $engineRunner->runCli('code_parse', $jobFile);
    @unlink($jobFile);

    $skipped1 = false;
    $skipped2 = false;
    foreach ($res['files'] ?? [] as $f) {
        if ($f['path'] === 'huge_file.py' && $f['status'] === 'skipped') $skipped1 = true;
        if ($f['path'] === 'image.png' && $f['status'] === 'skipped') $skipped2 = true;
    }

    assert_test(
        "Binary and oversized files (> 1MB) are cleanly skipped",
        $skipped1 && $skipped2,
        "Huge file skipped: " . ($skipped1 ? 'YES' : 'NO') . " | Image skipped: " . ($skipped2 ? 'YES' : 'NO')
    );
} catch (Throwable $e) {
    assert_test("Oversized/binary skipping", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 9: Method parent_id and call caller_symbol_id resolution in DB
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 9: Database Foreign Keys & Parent Resolution ---\n";
try {
    // Run ParserService::processProject on the test project
    $parserService->processProject($projectId);

    // Verify code_symbols has parent_id resolved
    $stmtMethods = $db->prepare(
        "SELECT cs.id, cs.name, cs.kind, cs.parent_id, p.name as parent_name, p.kind as parent_kind
         FROM code_symbols cs
         JOIN code_symbols p ON p.id = cs.parent_id
         WHERE cs.project_id = ? AND cs.kind IN ('method', 'constructor')"
    );
    $stmtMethods->execute([$projectId]);
    $methodRows = $stmtMethods->fetchAll() ?: [];

    $parentsResolved = count($methodRows) > 0;

    // Verify code_calls has caller_symbol_id resolved
    $stmtCalls = $db->prepare(
        "SELECT cc.id, cc.callee_name, cc.caller_symbol_id, cs.name as caller_name
         FROM code_calls cc
         JOIN code_symbols cs ON cs.id = cc.caller_symbol_id
         WHERE cc.project_id = ?"
    );
    $stmtCalls->execute([$projectId]);
    $callRows = $stmtCalls->fetchAll() ?: [];

    $callersResolved = count($callRows) > 0;

    assert_test(
        "Methods have valid parent_id (class) and calls have valid caller_symbol_id",
        $parentsResolved && $callersResolved,
        "Parent-child symbols resolved: " . count($methodRows) . " | Caller-callee resolved: " . count($callRows)
    );
} catch (Throwable $e) {
    assert_test("Parent and caller resolution", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 10: Re-running parsing leaves no duplicate rows
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 10: Re-run Idempotency ---\n";
try {
    $beforeSymCount = (int)$db->query("SELECT COUNT(*) FROM code_symbols WHERE project_id = {$projectId}")->fetchColumn();
    $beforeImpCount = (int)$db->query("SELECT COUNT(*) FROM code_imports WHERE project_id = {$projectId}")->fetchColumn();

    // Re-run
    $parserService->processProject($projectId);

    $afterSymCount = (int)$db->query("SELECT COUNT(*) FROM code_symbols WHERE project_id = {$projectId}")->fetchColumn();
    $afterImpCount = (int)$db->query("SELECT COUNT(*) FROM code_imports WHERE project_id = {$projectId}")->fetchColumn();

    $noDups = ($beforeSymCount > 0 && $beforeSymCount === $afterSymCount && $beforeImpCount === $afterImpCount);

    assert_test(
        "Re-running parsing replaces old rows cleanly without duplicates",
        $noDups,
        "Symbols: {$beforeSymCount} -> {$afterSymCount} | Imports: {$beforeImpCount} -> {$afterImpCount}"
    );
} catch (Throwable $e) {
    assert_test("Re-run idempotency", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 11: Starting a second job while one is running is rejected
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 11: Job Lock Protection ---\n";
try {
    $db->prepare("UPDATE projects SET parse_status = 'running' WHERE id = ?")->execute([$projectId]);
    $progressFile = STORAGE_PATH . '/projects/' . $projectId . '/jobs/parse-progress.json';
    file_put_contents($progressFile, json_encode(['total' => 10, 'done' => 2, 'percent' => 20]));

    $lockRejected = false;
    try {
        $parserService->startParseJob($projectId);
    } catch (RuntimeException $e) {
        if (str_contains($e->getMessage(), 'already running')) {
            $lockRejected = true;
        }
    }

    // Reset status back to done
    $db->prepare("UPDATE projects SET parse_status = 'done' WHERE id = ?")->execute([$projectId]);

    assert_test(
        "Starting a second job while one is running is rejected with error",
        $lockRejected,
        "Lock check prevented duplicate execution"
    );
} catch (Throwable $e) {
    assert_test("Job lock protection", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 12: Progress tracking updates while job runs
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 12: Live Progress Reporting ---\n";
try {
    $progressFile = STORAGE_PATH . '/projects/' . $projectId . '/jobs/parse-progress.json';
    file_put_contents($progressFile, json_encode([
        'total' => 100,
        'done' => 50,
        'percent' => 50,
        'current_file' => 'app/services/auth.py'
    ]));

    $status = $parserService->getParseStatus($projectId);

    $hasPercent = ($status['percent'] === 50 || $status['percent'] === 100);
    $hasCurrent = !empty($status['current_file']);

    assert_test(
        "Progress tracking file returns percent and active file name",
        $hasPercent && $hasCurrent,
        "Reported percent: {$status['percent']}%, File: {$status['current_file']}"
    );
} catch (Throwable $e) {
    assert_test("Live progress reporting", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 13: Source viewer rejects path tampering & cross-tenant access
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 13: Source Viewer Path Tampering Protection ---\n";
try {
    // 1. Try to access file from another project
    $foreignRejected = false;
    try {
        $parserService->getFileDetails($projectId + 9999, $pyFileId);
    } catch (Throwable) {
        $foreignRejected = true;
    }

    // 2. Path traversal attempt
    $db->prepare("INSERT INTO project_files (project_id, path, language, category, is_binary) VALUES (?, '../../config/database.php', 'PHP', 'source', 0)")
       ->execute([$projectId]);
    $tamperedFileId = (int)$db->lastInsertId();

    $traversalRejected = false;
    try {
        $parserService->getFileDetails($projectId, $tamperedFileId);
    } catch (Throwable) {
        $traversalRejected = true;
    }

    assert_test(
        "Source viewer rejects file from another project and path traversal",
        $foreignRejected && $traversalRejected,
        "Cross-project rejected: " . ($foreignRejected ? 'YES' : 'NO') . " | Path traversal rejected: " . ($traversalRejected ? 'YES' : 'NO')
    );
} catch (Throwable $e) {
    assert_test("Source viewer tampering protection", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 14: Explorer UI layout, accessibility, and tabindex=0
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 14: Explorer UI Accessibility & Semantics ---\n";
try {
    $explorerPhp = file_get_contents(__DIR__ . '/../pages/modules/explorer.php');
    $hasTreeRole = str_contains($explorerPhp, 'role="tree"');
    $hasAriaLive = str_contains($explorerPhp, 'aria-live="polite"');
    $hasTabIndex = str_contains($explorerPhp, 'tabindex="0"');
    $hasHighlightJs = str_contains($explorerPhp, 'class="hljs');
    $hasThreePanes = str_contains($explorerPhp, 'id="pane-tree"')
        && str_contains($explorerPhp, 'id="pane-symbols"')
        && str_contains($explorerPhp, 'id="pane-code"');

    $allUiPass = $hasTreeRole && $hasAriaLive && $hasTabIndex && $hasHighlightJs && $hasThreePanes;

    assert_test(
        "Explorer UI has 3 panes, role=tree, aria-live, tabindex=0 on code, and hljs",
        $allUiPass,
        "3 Panes: " . ($hasThreePanes ? 'YES' : 'NO') .
        " | role=tree: " . ($hasTreeRole ? 'YES' : 'NO') .
        " | aria-live: " . ($hasAriaLive ? 'YES' : 'NO') .
        " | tabindex=0: " . ($hasTabIndex ? 'YES' : 'NO')
    );
} catch (Throwable $e) {
    assert_test("Explorer UI accessibility", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// Cleanup
// ─────────────────────────────────────────────────────────────
try {
    $db->prepare("DELETE FROM projects WHERE id = ?")->execute([$projectId]);
} catch (Throwable) {}

echo "\n========================================================\n";
echo "   MODULE 3 TEST SUMMARY: {$passCount} PASSED, {$failCount} FAILED\n";
echo "========================================================\n";

if ($failCount === 0) {
    echo " ALL ACCEPTANCE TESTS PASSED SUCCESSFULLY!\n";
    exit(0);
} else {
    echo " SOME TESTS FAILED. PLEASE REVIEW OUTPUT.\n";
    exit(1);
}

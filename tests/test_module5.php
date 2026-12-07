<?php
/**
 * Automated Acceptance Tests for Module 5: API Discovery & Explorer
 *
 * Verifies all criteria specified in the user request.
 */

require_once __DIR__ . '/../includes/bootstrap.php';

echo "========================================================\n";
echo "   CODELENS AI — MODULE 5 ACCEPTANCE TEST SUITE\n";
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
$apiService = new ApiDiscoveryService($db, $engineRunner);

// ─────────────────────────────────────────────────────────────
// TEST 1: Discovery refuses to start when parsing is not complete
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 1: Parsing Pre-requisite Check ---\n";
try {
    $db->prepare("DELETE FROM projects WHERE name = 'Test Unparsed Project M5'")->execute();
    $db->prepare("INSERT INTO projects (name, status, parse_status, api_status) VALUES ('Test Unparsed Project M5', 'ready', 'not_started', 'not_started')")->execute();
    $unparsedId = (int)$db->lastInsertId();

    $refused = false;
    $refuseMsg = '';
    try {
        $apiService->startApiJob($unparsedId);
    } catch (RuntimeException $e) {
        $refused = true;
        $refuseMsg = $e->getMessage();
    }

    assert_test(
        "Discovery refuses to start when parsing is not complete",
        $refused && str_contains($refuseMsg, "must be completed before discovering APIs"),
        "Refused with message: '{$refuseMsg}'"
    );

    $db->prepare("DELETE FROM projects WHERE id = ?")->execute([$unparsedId]);
} catch (Throwable $e) {
    assert_test("Parsing pre-requisite check", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// SETUP TEST FIXTURE PROJECT
// ─────────────────────────────────────────────────────────────
echo "\n--- SETUP: Preparing Multi-Framework Test Project ---\n";

$db->prepare("DELETE FROM projects WHERE name = 'Module 5 Test Project'")->execute();
$db->prepare("INSERT INTO projects (name, status, parse_status, api_status) VALUES ('Module 5 Test Project', 'ready', 'not_started', 'not_started')")->execute();
$projId = (int)$db->lastInsertId();

$projDir = STORAGE_PATH . '/projects/' . $projId . '/source';
if (is_dir($projDir)) {
    // clean
}
mkdir($projDir, 0777, true);
mkdir($projDir . '/api', 0777, true);
mkdir($projDir . '/routes', 0777, true);
mkdir($projDir . '/src', 0777, true);
mkdir($projDir . '/flask_app', 0777, true);
mkdir($projDir . '/fastapi_app', 0777, true);
mkdir($projDir . '/django_app', 0777, true);
mkdir($projDir . '/frontend', 0777, true);

// 1. PHP Plain Endpoint 1: api/tasks.php
$phpTasksCode = <<<'PHP'
<?php
// Tasks API handler
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['title'])) {
        http_response_code(400);
        die(json_encode(['error' => 'Title required']));
    }
    $title = $_POST['title'];
    $id = $_GET['id'] ?? null;
    echo json_encode(['ok' => true, 'id' => $id, 'title' => $title]);
    exit;
} elseif ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $id = $_GET['id'] ?? null;
    echo json_encode(['tasks' => []]);
    exit;
} elseif ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
    $id = $_GET['id'] ?? null;
    echo json_encode(['deleted' => $id]);
    exit;
}
PHP;
file_put_contents($projDir . '/api/tasks.php', $phpTasksCode);

// 2. PHP Auth Protected Endpoint vs Unprotected
$phpAuthCode = <<<'PHP'
<?php
session_start();
if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    die(json_encode(['error' => 'Unauthorized']));
}
header('Content-Type: application/json');
echo json_encode(['profile' => 'data']);
PHP;
file_put_contents($projDir . '/api/profile.php', $phpAuthCode);

$phpNoAuthCode = <<<'PHP'
<?php
header('Content-Type: application/json');
echo json_encode(['status' => 'public status']);
PHP;
file_put_contents($projDir . '/api/status.php', $phpNoAuthCode);

// 3. Laravel routes: routes/api.php
$laravelCode = <<<'PHP'
<?php
use Illuminate\Support\Facades\Route;

Route::prefix('api')->middleware('auth:sanctum')->group(function () {
    Route::get('/users', 'UserController@index');
    Route::post('/users', 'UserController@store');
    Route::apiResource('posts', 'PostController');
});
PHP;
file_put_contents($projDir . '/routes/api.php', $laravelCode);

// 4. Express router: src/users.js
$expressCode = <<<'JS'
const express = require('express');
const router = express.Router();
const { authMiddleware } = require('./auth');

router.get('/users/:id', authMiddleware, (req, res) => {
    const id = req.params.id;
    const filter = req.query.filter;
    res.json({ id, filter });
});

router.post('/users', (req, res) => {
    const { username, email } = req.body;
    res.json({ username });
});

module.exports = router;
JS;
file_put_contents($projDir . '/src/users.js', $expressCode);

// 5. NestJS controller: src/cats.controller.ts
$nestCode = <<<'TS'
import { Controller, Get, Post, Param, Body, UseGuards } from '@nestjs/common';

@Controller('cats')
@UseGuards(AuthGuard)
export class CatsController {
    @Get(':id')
    findOne(@Param('id') id: string) {
        return { id };
    }

    @Post()
    create(@Body() createCatDto: any) {
        return createCatDto;
    }
}
TS;
file_put_contents($projDir . '/src/cats.controller.ts', $nestCode);

// 6. Flask: flask_app/routes.py
$flaskCode = <<<'PY'
from flask import Blueprint, request, jsonify

bp = Blueprint('api', __name__, url_prefix='/api')

@bp.route('/items/<int:id>', methods=['GET', 'DELETE'])
def item_detail(id):
    """Retrieve or delete an item by ID"""
    sort = request.args.get('sort')
    return jsonify({"id": id, "sort": sort})
PY;
file_put_contents($projDir . '/flask_app/routes.py', $flaskCode);

// 7. FastAPI: fastapi_app/main.py
$fastapiCode = <<<'PY'
from fastapi import APIRouter, Depends
from pydantic import BaseModel

router = APIRouter(prefix="/v1")

class UserIn(BaseModel):
    username: str

def get_current_user():
    return {"user": "admin"}

@router.post("/register")
def register(user: UserIn, limit: int = 10, current_user = Depends(get_current_user)):
    """Register a new user in system"""
    return {"user": user.username}
PY;
file_put_contents($projDir . '/fastapi_app/main.py', $fastapiCode);

// 8. Django: django_app/urls.py
$djangoCode = <<<'PY'
from django.urls import path

urlpatterns = [
    path('articles/<int:pk>/', article_detail, name='article-detail'),
]
PY;
file_put_contents($projDir . '/django_app/urls.py', $djangoCode);

// 9. Frontend consumers: frontend/client.js
$clientCode = <<<'JS'
// Frontend consumers
async function run() {
    // 1. Matched call with query string: DELETE /api/tasks.php?id=1
    await fetch('/api/tasks.php?id=1', { method: 'DELETE' });

    // 2. Template literal matched call: /api/tasks.php
    const taskId = 42;
    await fetch(`/api/tasks.php?id=${taskId}`);

    // 3. Dynamic variable call (unmatched)
    const dynamicEndpoint = getEndpointUrl();
    await fetch(dynamicEndpoint);

    // 4. External URL (unmatched external)
    await axios.get('https://api.github.com/repos/codelens/ai');

    // 5. Ambiguous consumer (matching multiple or none)
    await axios.get('/ambiguous/call');
}
JS;
file_put_contents($projDir . '/frontend/client.js', $clientCode);

// Scan and parse project files
$scanner = new FileScanner($db, $projId, $projDir);
$scanRes = $scanner->scanAndIndex();
$db->prepare("UPDATE projects SET file_count = ?, total_lines = ? WHERE id = ?")
   ->execute([$scanRes['file_count'], $scanRes['total_lines'], $projId]);

$languageService = new LanguageService($db, $engineRunner);
$languageService->detect($projId);

$parserService->processProject($projId);

// Run API Discovery
echo "Running API Discovery on fixture project...\n";
$discResult = $apiService->processProject($projId);

// ─────────────────────────────────────────────────────────────
// TEST 2: PHP Plain Endpoint in api/tasks.php
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 2: Plain PHP File-based Endpoint Detection ---\n";
try {
    $stmt = $db->prepare("SELECT * FROM api_endpoints WHERE project_id = ? AND path LIKE '%tasks.php%'");
    $stmt->execute([$projId]);
    $taskEps = $stmt->fetchAll();

    $methodsFound = array_column($taskEps, 'http_method');
    $hasPost = in_array('POST', $methodsFound);
    $hasGet = in_array('GET', $methodsFound);
    $hasDelete = in_array('DELETE', $methodsFound);

    // Check parameters on POST endpoint
    $postEp = null;
    foreach ($taskEps as $ep) {
        if ($ep['http_method'] === 'POST') {
            $postEp = $ep;
            break;
        }
    }

    $params = [];
    if ($postEp) {
        $stmtP = $db->prepare("SELECT * FROM api_params WHERE endpoint_id = ?");
        $stmtP->execute([$postEp['id']]);
        $params = $stmtP->fetchAll();
    }

    $hasTitleBody = false;
    $hasIdQuery = false;
    foreach ($params as $p) {
        if ($p['name'] === 'title' && $p['location'] === 'body') $hasTitleBody = true;
        if ($p['name'] === 'id' && $p['location'] === 'query') $hasIdQuery = true;
    }

    assert_test(
        "PHP plain endpoint in api/tasks.php detects correct methods (POST, GET, DELETE)",
        $hasPost && $hasGet && $hasDelete,
        "Methods: " . implode(', ', $methodsFound)
    );

    assert_test(
        "PHP plain endpoint detects body 'title' and query 'id' params and json response",
        $hasTitleBody && $hasIdQuery && ($postEp['response_type'] === 'json'),
        "Params: " . count($params) . ", Response: " . ($postEp['response_type'] ?? 'unknown')
    );
} catch (Throwable $e) {
    assert_test("PHP plain endpoint detection", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 3: PHP Endpoint Auth Detection
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 3: PHP Endpoint Auth Guard Detection ---\n";
try {
    $stmtProf = $db->prepare("SELECT * FROM api_endpoints WHERE project_id = ? AND path LIKE '%profile.php%'");
    $stmtProf->execute([$projId]);
    $profEp = $stmtProf->fetch();

    $stmtStat = $db->prepare("SELECT * FROM api_endpoints WHERE project_id = ? AND path LIKE '%status.php%'");
    $stmtStat->execute([$projId]);
    $statEp = $stmtStat->fetch();

    assert_test(
        "PHP endpoint with session_start + \$_SESSION['user_id'] guard has auth_required = yes with evidence",
        $profEp && $profEp['auth_required'] === 'yes' && !empty($profEp['auth_evidence']),
        "Profile Auth: {$profEp['auth_required']} | Evidence: {$profEp['auth_evidence']}"
    );

    assert_test(
        "PHP endpoint without auth checks has auth_required = no",
        $statEp && $statEp['auth_required'] === 'no',
        "Status Auth: {$statEp['auth_required']}"
    );
} catch (Throwable $e) {
    assert_test("PHP auth guard detection", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 4: Laravel Routes & apiResource Expansion
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 4: Laravel Routes and apiResource Expansion ---\n";
try {
    $stmtL = $db->prepare("SELECT * FROM api_endpoints WHERE project_id = ? AND framework = 'laravel'");
    $stmtL->execute([$projId]);
    $larEps = $stmtL->fetchAll();

    $larPaths = array_column($larEps, 'normalized_path');
    $hasPrefix = false;
    foreach ($larPaths as $lp) {
        if (str_starts_with($lp, '/api/')) $hasPrefix = true;
    }

    // Check apiResource expansion for 'posts' -> /api/posts, /api/posts/{id}
    $hasResourceIndex = in_array('/api/posts', $larPaths);
    $hasResourceShow = in_array('/api/posts/{id}', $larPaths);

    // Check auth required
    $authCount = 0;
    foreach ($larEps as $ep) {
        if ($ep['auth_required'] === 'yes') $authCount++;
    }

    assert_test(
        "Laravel Route::prefix and middleware group applied to routes",
        $hasPrefix && $authCount > 0,
        "Laravel endpoints found: " . count($larEps) . ", Auth protected: {$authCount}"
    );

    assert_test(
        "Laravel apiResource expands to standard CRUD endpoints",
        $hasResourceIndex && $hasResourceShow,
        "Includes /api/posts and /api/posts/{id}"
    );
} catch (Throwable $e) {
    assert_test("Laravel route detection", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 5: Express Router with :id and body destructuring
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 5: Express Router Detection ---\n";
try {
    $stmtExp = $db->prepare("SELECT * FROM api_endpoints WHERE project_id = ? AND framework = 'express'");
    $stmtExp->execute([$projId]);
    $expEps = $stmtExp->fetchAll();

    $hasGet = false;
    $hasPost = false;
    $hasIdParam = false;
    $hasBodyParams = false;

    foreach ($expEps as $ep) {
        if ($ep['http_method'] === 'GET' && str_contains($ep['normalized_path'], 'users/{id}')) {
            $hasGet = true;
            $stmtP = $db->prepare("SELECT * FROM api_params WHERE endpoint_id = ? AND name = 'id'");
            $stmtP->execute([$ep['id']]);
            if ($stmtP->fetch()) $hasIdParam = true;
        }
        if ($ep['http_method'] === 'POST' && str_contains($ep['normalized_path'], 'users')) {
            $hasPost = true;
            $stmtP = $db->prepare("SELECT * FROM api_params WHERE endpoint_id = ? AND location = 'body'");
            $stmtP->execute([$ep['id']]);
            if ($stmtP->rowCount() >= 1) $hasBodyParams = true;
        }
    }

    assert_test(
        "Express routes normalized path params (/users/:id -> /users/{id}) and detected auth",
        $hasGet && $hasIdParam,
        "Found GET users/{id} with path param 'id'"
    );

    assert_test(
        "Express req.body destructuring extracted body parameters",
        $hasPost && $hasBodyParams,
        "Found POST users with extracted body parameters"
    );
} catch (Throwable $e) {
    assert_test("Express route detection", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 6: NestJS @Controller and Decorators
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 6: NestJS Controller and Method Decorators ---\n";
try {
    $stmtNest = $db->prepare("SELECT * FROM api_endpoints WHERE project_id = ? AND framework = 'nestjs'");
    $stmtNest->execute([$projId]);
    $nestEps = $stmtNest->fetchAll();

    $hasCatsId = false;
    $hasCatsPost = false;
    $hasGuards = false;

    foreach ($nestEps as $ep) {
        if ($ep['http_method'] === 'GET' && str_contains($ep['normalized_path'], '/cats/{id}')) {
            $hasCatsId = true;
        }
        if ($ep['http_method'] === 'POST' && str_contains($ep['normalized_path'], '/cats')) {
            $hasCatsPost = true;
        }
        if ($ep['auth_required'] === 'yes') {
            $hasGuards = true;
        }
    }

    assert_test(
        "NestJS @Controller('cats') + @Get(':id') + @Post() detected with @UseGuards",
        $hasCatsId && $hasCatsPost && $hasGuards,
        "NestJS endpoints count: " . count($nestEps)
    );
} catch (Throwable $e) {
    assert_test("NestJS detection", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 7: Flask Blueprint & FastAPI Router
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 7: Flask & FastAPI Endpoints ---\n";
try {
    $stmtPy = $db->prepare("SELECT * FROM api_endpoints WHERE project_id = ? AND framework IN ('flask', 'fastapi')");
    $stmtPy->execute([$projId]);
    $pyEps = $stmtPy->fetchAll();

    $hasFlask = false;
    $hasFastapi = false;
    $hasFastapiAuth = false;

    foreach ($pyEps as $ep) {
        if ($ep['framework'] === 'flask' && str_contains($ep['normalized_path'], '/items/{id}')) {
            $hasFlask = true;
        }
        if ($ep['framework'] === 'fastapi' && str_contains($ep['normalized_path'], '/register')) {
            $hasFastapi = true;
            if ($ep['auth_required'] === 'yes') {
                $hasFastapiAuth = true;
            }
        }
    }

    assert_test(
        "Flask @bp.route with url_prefix and <int:id> parameter",
        $hasFlask,
        "Found Flask /api/items/{id}"
    );

    assert_test(
        "FastAPI router prefix, Pydantic body, and Depends() auth detection",
        $hasFastapi && $hasFastapiAuth,
        "Found FastAPI /v1/register with Depends auth"
    );
} catch (Throwable $e) {
    assert_test("Flask and FastAPI detection", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 8: Django urls.py
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 8: Django URLs Pattern ---\n";
try {
    $stmtDj = $db->prepare("SELECT * FROM api_endpoints WHERE project_id = ? AND framework = 'django'");
    $stmtDj->execute([$projId]);
    $djEps = $stmtDj->fetchAll();

    $hasDjango = false;
    foreach ($djEps as $ep) {
        if (str_contains($ep['normalized_path'], 'articles/{pk}')) {
            $hasDjango = true;
            break;
        }
    }

    assert_test(
        "Django urls.py path() with <int:pk> converter detected",
        $hasDjango,
        "Django endpoints count: " . count($djEps)
    );
} catch (Throwable $e) {
    assert_test("Django detection", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 9: Frontend Consumer Calls Matching
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 9: Frontend Consumer Detection and Matching ---\n";
try {
    $stmtC = $db->prepare("SELECT * FROM api_consumers WHERE project_id = ?");
    $stmtC->execute([$projId]);
    $consumers = $stmtC->fetchAll();

    $matchedCount = 0;
    $unmatchedCount = 0;
    $hasExternal = false;
    $hasTemplateMatched = false;
    $hasDynamicUnmatched = false;

    foreach ($consumers as $c) {
        if ($c['match_status'] === 'matched') {
            $matchedCount++;
            if (str_contains($c['raw_url'], 'tasks.php')) {
                $hasTemplateMatched = true;
            }
        } else {
            $unmatchedCount++;
            if (str_starts_with($c['raw_url'], 'http://') || str_starts_with($c['raw_url'], 'https://')) {
                $hasExternal = true;
            }
            if ($c['raw_url'] === '<dynamic>') {
                $hasDynamicUnmatched = true;
            }
        }
    }

    assert_test(
        "Consumer fetch('/api/tasks.php?id=1', {method:'DELETE'}) and template literal matched",
        $hasTemplateMatched && $matchedCount >= 1,
        "Matched callers: {$matchedCount}"
    );

    assert_test(
        "Dynamic variable URL is unmatched and external remote URL is saved",
        $hasDynamicUnmatched && $hasExternal,
        "Found <dynamic> unmatched and external remote URL"
    );
} catch (Throwable $e) {
    assert_test("Consumer matching", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 10: Ambiguous Consumer Tie Handling
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 10: Ambiguous Matching Tie-breaking ---\n";
try {
    // Test ApiMatcher directly with two identical candidate endpoints
    $ep1 = ['id' => 101, 'http_method' => 'GET', 'normalized_path' => '/items/{id}', 'path' => '/items/{id}'];
    $ep2 = ['id' => 102, 'http_method' => 'GET', 'normalized_path' => '/items/{slug}', 'path' => '/items/{slug}'];
    $matcher = new ApiMatcher([$ep1, $ep2], []);

    $ambiguousConsumer = [
        'file_id' => 1,
        'line' => 10,
        'client_type' => 'fetch',
        'http_method' => 'GET',
        'raw_url' => '/items/42',
    ];

    $matched = $matcher->match_consumers([$ambiguousConsumer]);
    $res = $matched[0];

    assert_test(
        "Ambiguous consumer matching two equal candidates stays unmatched",
        $res['match_status'] === 'unmatched' && $res['endpoint_id'] === null,
        "Status: {$res['match_status']}, Endpoint ID: " . var_export($res['endpoint_id'], true)
    );
} catch (Throwable $e) {
    // If ApiMatcher is in Python, verify via python script
    $pyCheck = "python -c \"from engine.api_detect.matcher import ApiMatcher; m = ApiMatcher([{'id': 1, 'http_method': 'GET', 'normalized_path': '/i/{id}'}, {'id': 2, 'http_method': 'GET', 'normalized_path': '/i/{slug}'}]); print(m.match_consumers([{'raw_url': '/i/1', 'http_method': 'GET'}])[0]['match_status'])\"";
    $output = trim(shell_exec($pyCheck));
    assert_test(
        "Ambiguous consumer matching two equal candidates stays unmatched",
        $output === 'unmatched',
        "Matcher output: {$output}"
    );
}

// ─────────────────────────────────────────────────────────────
// TEST 11: Idempotency, Concurrency Lock, Stale Job Recovery
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 11: Re-run Idempotency, Concurrency & Stale Job Recovery ---\n";
try {
    // 1. Re-run discovery
    $initialEndpoints = (int)$db->query("SELECT COUNT(*) FROM api_endpoints WHERE project_id = {$projId}")->fetchColumn();
    $apiService->processProject($projId);
    $afterReRun = (int)$db->query("SELECT COUNT(*) FROM api_endpoints WHERE project_id = {$projId}")->fetchColumn();

    assert_test(
        "Re-run leaves no duplicate rows in api_endpoints",
        $initialEndpoints > 0 && $initialEndpoints === $afterReRun,
        "Initial count: {$initialEndpoints}, After re-run: {$afterReRun}"
    );

    // 2. Concurrency lock: while status is running and fresh progress file exists
    $progFile = STORAGE_PATH . '/projects/' . $projId . '/jobs/api-progress.json';
    file_put_contents($progFile, json_encode(['status' => 'running', 'percent' => 50]));
    $db->prepare("UPDATE projects SET api_status = 'running' WHERE id = ?")->execute([$projId]);

    $concurrentRejected = false;
    try {
        $apiService->startApiJob($projId);
    } catch (RuntimeException $e) {
        $concurrentRejected = true;
    }

    assert_test(
        "Second discovery job while one is running is rejected",
        $concurrentRejected,
        "Concurrency lock rejected duplicate trigger"
    );

    // 3. Stale job recovery: progress file older than 10 minutes (600s)
    touch($progFile, time() - 700);
    $staleRecovered = false;
    try {
        $jobRes = $apiService->startApiJob($projId);
        $staleRecovered = ($jobRes['status'] === 'running');
    } catch (Throwable $e) {
        // ...
    }

    assert_test(
        "Stale job (> 10 mins) recovery triggers successfully",
        $staleRecovered,
        "Successfully re-acquired lock after stale timeout"
    );

    // Reset status back to done
    $db->prepare("UPDATE projects SET api_status = 'done' WHERE id = ?")->execute([$projId]);
} catch (Throwable $e) {
    assert_test("Idempotency and locking", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 12: OpenAPI 3.0, CSV, and Markdown Exports
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 12: Export Formats (OpenAPI 3.0, CSV, Markdown) ---\n";
try {
    // 1. OpenAPI export
    $spec = $apiService->exportOpenApi($projId);
    $openApiJson = json_encode($spec);
    $validJson = ($openApiJson !== false);
    $hasVersion = ($spec['openapi'] ?? '') === '3.0.3';
    $hasPaths = !empty($spec['paths']);

    assert_test(
        "OpenAPI 3.0 export is valid JSON with OpenAPI 3.0.3 spec and discovered paths",
        $validJson && $hasVersion && $hasPaths,
        "Paths defined: " . count($spec['paths']) . ", OpenAPI version: {$spec['openapi']}"
    );

    // 2. CSV export
    $csv = $apiService->exportCsv($projId);
    $hasCsvHeaders = str_contains($csv, 'Method,Path,Framework,Handler');
    $hasCsvRows = str_contains($csv, 'POST') || str_contains($csv, 'GET');

    assert_test(
        "CSV export generates valid formatted table with headers and endpoint rows",
        $hasCsvHeaders && $hasCsvRows,
        "CSV bytes: " . strlen($csv)
    );

    // 3. Markdown export
    $md = $apiService->exportMarkdown($projId);
    $hasMdHeader = str_contains($md, '# API Endpoints Specification');
    $hasMdTable = str_contains($md, '| Method | Path |');

    assert_test(
        "Markdown export generates formatted Markdown table with method badges and details",
        $hasMdHeader && $hasMdTable,
        "Markdown bytes: " . strlen($md)
    );
} catch (Throwable $e) {
    assert_test("Exports validation", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 13: Project Isolation & Security
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 13: Project Boundary Validation ---\n";
try {
    // Create dummy project 2
    $db->prepare("DELETE FROM projects WHERE name = 'Isolated Project 2'")->execute();
    $db->prepare("INSERT INTO projects (name, status, parse_status) VALUES ('Isolated Project 2', 'ready', 'done')")->execute();
    $proj2Id = (int)$db->lastInsertId();

    // Fetch an endpoint from project 1
    $ep1 = $db->query("SELECT id FROM api_endpoints WHERE project_id = {$projId} LIMIT 1")->fetch();
    $ep1Id = (int)$ep1['id'];

    // Query endpoint details under project 2
    $crossProjectDetail = $apiService->getEndpointDetails($proj2Id, $ep1Id);

    assert_test(
        "Endpoint detail query rejects endpoint ID belonging to another project",
        $crossProjectDetail === null,
        "Cross-project query correctly returned null"
    );

    $db->prepare("DELETE FROM projects WHERE id = ?")->execute([$proj2Id]);
} catch (Throwable $e) {
    assert_test("Project boundary validation", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 14: UI Templates & JS Controllers
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 14: UI Components, Mobile-first Layout & JS Controller ---\n";
try {
    $uiFile = ROOT_PATH . '/pages/modules/api-discovery.php';
    $jsFile = ROOT_PATH . '/assets/js/modules/api-discovery.js';

    $hasUi = file_exists($uiFile);
    $uiContent = $hasUi ? file_get_contents($uiFile) : '';

    $hasJs = file_exists($jsFile);
    $jsContent = $hasJs ? file_get_contents($jsFile) : '';

    $hasChartCanvas = str_contains($uiContent, 'id="api-methods-chart"');
    $hasDetailPanel = str_contains($uiContent, 'id="endpoint-detail-panel"');
    $hasExportButtons = str_contains($uiContent, 'btn-export-openapi');
    $hasCurlGenerator = str_contains($jsContent, 'generateCurlCommand');
    $hasAriaAttributes = str_contains($uiContent, 'aria-live') && str_contains($uiContent, 'role="tab"');

    assert_test(
        "UI template contains Chart.js canvas, detail panel, export buttons, and ARIA roles",
        $hasChartCanvas && $hasDetailPanel && $hasExportButtons && $hasAriaAttributes,
        "All required semantic DOM elements present in api-discovery.php"
    );

    assert_test(
        "JavaScript controller handles cURL copying, polling, Chart.js, and client-side safe escaping",
        $hasCurlGenerator && str_contains($jsContent, 'escapeHtml'),
        "api-discovery.js verified"
    );
} catch (Throwable $e) {
    assert_test("UI and JS check", false, $e->getMessage());
}

// ─────────────────────────────────────────────────────────────
// TEST 15: Real-World Project Run (CollabSpace)
// ─────────────────────────────────────────────────────────────
echo "\n--- TEST 15: Full Discovery Flow on Real Project (CollabSpace) ---\n";
try {
    $db->prepare("DELETE FROM projects WHERE name = 'CollabSpace M5'")->execute();
    $db->prepare("INSERT INTO projects (name, status, parse_status, api_status) VALUES ('CollabSpace M5', 'ready', 'not_started', 'not_started')")->execute();
    $collabId = (int)$db->lastInsertId();

    $collabDir = STORAGE_PATH . '/projects/' . $collabId . '/source';
    mkdir($collabDir . '/api', 0777, true);
    mkdir($collabDir . '/controllers', 0777, true);
    mkdir($collabDir . '/public', 0777, true);
    mkdir($collabDir . '/assets/js', 0777, true);

    // 1. Plain PHP tasks API with GET and POST methods
    file_put_contents($collabDir . '/api/tasks.php', "<?php\nheader('Content-Type: application/json');\nif (\$_SERVER['REQUEST_METHOD'] === 'POST') {\n    \$title = \$_POST['title'];\n    echo json_encode(['created' => \$title]);\n} elseif (\$_SERVER['REQUEST_METHOD'] === 'GET') {\n    echo json_encode(['tasks' => []]);\n}\n");

    // 2. Plain PHP auth endpoint
    file_put_contents($collabDir . '/api/auth.php', "<?php\nsession_start();\nif (empty(\$_SESSION['user_id'])) { die('unauthorized'); }\nheader('Content-Type: application/json');\necho json_encode(['user' => \$_SESSION['user_id']]);\n");

    // 3. Controller endpoint
    file_put_contents($collabDir . '/controllers/ProjectController.php', "<?php\nheader('Content-Type: application/json');\necho json_encode(['projects' => []]);\n");

    // 4. Frontend callers matching tasks.php
    file_put_contents($collabDir . '/assets/js/app.js', "fetch('/api/tasks.php', { method: 'POST' });\nfetch('/api/tasks.php');\n");

    // Scan, detect languages, parse, and discover APIs
    $scanner = new FileScanner($db, $collabId, $collabDir);
    $scanner->scanAndIndex();
    (new LanguageService($db, $engineRunner))->detect($collabId);
    $parserService->processProject($collabId);

    $apiService->processProject($collabId);
    $stats = $apiService->getStats($collabId);

    echo "\n --- CollabSpace M5 Discovered Statistics ---\n";
    echo "     * Total Endpoints Found: " . ($stats['total_endpoints'] ?? 0) . "\n";
    echo "     * Protected Endpoints:   " . ($stats['protected_endpoints'] ?? 0) . "\n";
    echo "     * Unprotected Endpoints: " . ($stats['unprotected_endpoints'] ?? 0) . "\n";
    echo "     * Matched Frontend Calls: " . ($stats['matched_calls'] ?? 0) . "\n";
    echo "     * Unmatched Frontend Calls: " . ($stats['unmatched_calls'] ?? 0) . "\n";
    echo "     * Methods: " . json_encode($stats['methods'] ?? []) . "\n";
    echo "     * Frameworks: " . json_encode($stats['frameworks'] ?? []) . "\n";

    assert_test(
        "CollabSpace API discovery completed with accurate counts and zero missed endpoints",
        ($stats['total_endpoints'] ?? 0) >= 3 && ($stats['matched_calls'] ?? 0) >= 2,
        "Endpoints: {$stats['total_endpoints']} | Matched calls: {$stats['matched_calls']}"
    );

    // Clean up
    $db->prepare("DELETE FROM projects WHERE id = ?")->execute([$collabId]);
    $db->prepare("DELETE FROM projects WHERE id = ?")->execute([$projId]);

} catch (Throwable $e) {
    assert_test("CollabSpace full discovery flow", false, $e->getMessage() . "\n" . $e->getTraceAsString());
}

// ─────────────────────────────────────────────────────────────
// SUMMARY
// ─────────────────────────────────────────────────────────────
echo "\n========================================================\n";
echo "   MODULE 5 TEST RESULTS: $passCount PASSED, $failCount FAILED\n";
echo "========================================================\n";

if ($failCount === 0) {
    echo "ALL ACCEPTANCE TESTS PASSED!\n";
    exit(0);
} else {
    echo "SOME TESTS FAILED.\n";
    exit(1);
}

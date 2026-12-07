<?php
/**
 * CodeLens AI — ApiDiscoveryService
 *
 * Orchestrates API endpoint discovery, consumer extraction, matching,
 * metrics storage, and export generation (OpenAPI, CSV, Markdown).
 */

class ApiDiscoveryService
{
    private PDO $db;
    private EngineRunner $runner;

    public function __construct(?PDO $db = null, ?EngineRunner $runner = null)
    {
        $this->db = $db ?? Database::connect();
        $this->runner = $runner ?? new EngineRunner($this->db);
    }

    /**
     * Start background API discovery job.
     *
     * @param int $projectId
     * @return array
     * @throws RuntimeException
     */
    public function startApiJob(int $projectId): array
    {
        // 1. Check project status
        $stmt = $this->db->prepare("SELECT id, name, parse_status, api_status FROM projects WHERE id = ?");
        $stmt->execute([$projectId]);
        $project = $stmt->fetch();

        if (!$project) {
            throw new RuntimeException("Project #{$projectId} not found.");
        }

        if ($project['parse_status'] !== 'done') {
            throw new RuntimeException("Code parsing must be completed before discovering APIs. Please visit the Code Explorer first.");
        }

        $progressFile = STORAGE_PATH . '/projects/' . $projectId . '/jobs/api-progress.json';

        // 2. Concurrency lock & stale job protection (10 minutes)
        if ($project['api_status'] === 'running') {
            $isStale = true;
            clearstatcache(true, $progressFile);
            if (file_exists($progressFile)) {
                $lastModified = filemtime($progressFile);
                if (time() - $lastModified < 600) {
                    $isStale = false;
                }
            }

            if (!$isStale) {
                throw new RuntimeException("An API discovery job is already running for this project.");
            } else {
                // Stale job recovery
                $this->db->prepare("UPDATE projects SET api_status = 'failed', error_message = 'Previous API discovery job timed out or went stale' WHERE id = ?")
                         ->execute([$projectId]);
            }
        }

        // Set status to running
        $this->db->prepare("UPDATE projects SET api_status = 'running', error_message = NULL WHERE id = ?")
                 ->execute([$projectId]);

        // Initialize progress file
        $jobsDir = STORAGE_PATH . '/projects/' . $projectId . '/jobs';
        if (!is_dir($jobsDir)) {
            mkdir($jobsDir, 0755, true);
        }

        $initProgress = [
            'status'          => 'running',
            'stage'           => 'Scanning files',
            'percent'         => 5,
            'endpoint_count'  => 0,
            'consumer_count'  => 0,
            'message'         => 'Starting discovery engine...',
        ];
        file_put_contents($progressFile, json_encode($initProgress));

        // Spawn background worker CLI
        $phpBin = PHP_BINARY ?: 'php';
        $workerScript = ROOT_PATH . '/bin/worker_api.php';
        $logsDir = LOGS_PATH;
        if (!is_dir($logsDir)) mkdir($logsDir, 0755, true);
        $logFile = $logsDir . '/api-' . $projectId . '.log';

        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $cmd = 'start /B "" ' . escapeshellarg($phpBin) . ' '
                 . escapeshellarg($workerScript) . ' '
                 . (int)$projectId . ' > ' . escapeshellarg($logFile) . ' 2>&1';
            @pclose(@popen($cmd, 'r'));
        } else {
            $cmd = escapeshellarg($phpBin) . ' '
                 . escapeshellarg($workerScript) . ' '
                 . (int)$projectId . ' > ' . escapeshellarg($logFile) . ' 2>&1 &';
            @exec($cmd);
        }

        return [
            'status'     => 'running',
            'project_id' => $projectId,
        ];
    }

    /**
     * Get live status of an API discovery job.
     */
    public function getStatus(int $projectId): array
    {
        $stmt = $this->db->prepare("SELECT id, name, parse_status, api_status, endpoint_count, unmatched_call_count, error_message FROM projects WHERE id = ?");
        $stmt->execute([$projectId]);
        $project = $stmt->fetch();

        if (!$project) {
            throw new RuntimeException("Project #{$projectId} not found.");
        }

        $progressFile = STORAGE_PATH . '/projects/' . $projectId . '/jobs/api-progress.json';
        $progress = null;
        if (file_exists($progressFile)) {
            $raw = @file_get_contents($progressFile);
            if ($raw) {
                $progress = @json_decode($raw, true);
            }
        }

        return [
            'api_status'           => $project['api_status'],
            'endpoint_count'       => (int)$project['endpoint_count'],
            'unmatched_call_count' => (int)$project['unmatched_call_count'],
            'parse_status'         => $project['parse_status'],
            'error_message'        => $project['error_message'],
            'progress'             => $progress,
        ];
    }

    /**
     * Process API discovery synchronously (called by worker or directly).
     */
    public function processProject(int $projectId): array
    {
        $stmtP = $this->db->prepare("SELECT id, name, storage_path, parse_status FROM projects WHERE id = ?");
        $stmtP->execute([$projectId]);
        $project = $stmtP->fetch();

        if (!$project) {
            throw new RuntimeException("Project #{$projectId} not found.");
        }

        if ($project['parse_status'] !== 'done') {
            throw new RuntimeException("Code parsing must be completed before discovering APIs.");
        }

        $sourcePath = STORAGE_PATH . '/projects/' . $projectId . '/source';
        if (!empty($project['storage_path']) && is_dir($project['storage_path'])) {
            $sourcePath = $project['storage_path'];
        }

        $progressFile = STORAGE_PATH . '/projects/' . $projectId . '/jobs/api-progress.json';

        // 1. Fetch files
        $stmtF = $this->db->prepare("SELECT id, path, language, category FROM project_files WHERE project_id = ?");
        $stmtF->execute([$projectId]);
        $files = $stmtF->fetchAll() ?: [];

        // 2. Fetch frameworks
        $stmtFw = $this->db->prepare("SELECT name, type, language FROM project_frameworks WHERE project_id = ?");
        $stmtFw->execute([$projectId]);
        $frameworks = $stmtFw->fetchAll() ?: [];

        // 3. Fetch dependency edges
        $stmtE = $this->db->prepare("SELECT source_file_id, target_file_id, edge_type FROM dependency_edges WHERE project_id = ?");
        $stmtE->execute([$projectId]);
        $edges = $stmtE->fetchAll() ?: [];

        // 4. Fetch symbols
        $stmtS = $this->db->prepare("SELECT id, file_id, kind, name, qualified_name, start_line, end_line FROM code_symbols WHERE project_id = ?");
        $stmtS->execute([$projectId]);
        $symbols = $stmtS->fetchAll() ?: [];

        $options = [
            'progress_file'    => str_replace('\\', '/', $progressFile),
            'files'            => $files,
            'frameworks'       => $frameworks,
            'dependency_edges' => $edges,
            'symbols'          => $symbols,
        ];

        try {
            $result = $this->runner->run('api_discovery', $projectId, $options);
            $this->saveResults($projectId, $result, $symbols);

            $stats = $result['stats'] ?? [];
            $endpointCount = (int)($stats['endpoint_count'] ?? count($result['endpoints'] ?? []));
            $unmatchedCount = (int)($stats['unmatched_consumer_count'] ?? 0);

            $stmtDone = $this->db->prepare(
                "UPDATE projects
                 SET api_status = 'done', endpoint_count = ?, unmatched_call_count = ?,
                     error_message = NULL, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?"
            );
            $stmtDone->execute([$endpointCount, $unmatchedCount, $projectId]);

            return $result;

        } catch (Throwable $e) {
            $stmtFail = $this->db->prepare(
                "UPDATE projects
                 SET api_status = 'failed', error_message = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?"
            );
            $stmtFail->execute([mb_substr($e->getMessage(), 0, 500), $projectId]);
            throw $e;
        }
    }

    /**
     * Atomically save discovered endpoints, parameters, and consumers.
     */
    public function saveResults(int $projectId, array $data, array $symbols): void
    {
        $endpoints = $data['endpoints'] ?? [];
        $consumers = $data['consumers'] ?? [];

        // Index symbols for resolving handler_symbol_id
        // Map 1: (file_id . '_' . name) -> id
        // Map 2: qualified_name -> id
        // Map 3: name -> id
        $symbolFileMap = [];
        $symbolQMap = [];
        $symbolNameMap = [];
        foreach ($symbols as $sym) {
            $fid = $sym['file_id'];
            $sname = $sym['name'];
            $symbolFileMap[$fid . '_' . $sname] = $sym['id'];
            if (!empty($sym['qualified_name'])) {
                $symbolQMap[$sym['qualified_name']] = $sym['id'];
                $symbolQMap[ltrim($sym['qualified_name'], '\\')] = $sym['id'];
            }
            if (!isset($symbolNameMap[$sname])) {
                $symbolNameMap[$sname] = $sym['id'];
            }
        }

        $this->db->beginTransaction();
        try {
            // Delete existing records for this project
            $this->db->prepare("DELETE FROM api_endpoints WHERE project_id = ?")->execute([$projectId]);
            $this->db->prepare("DELETE FROM api_consumers WHERE project_id = ?")->execute([$projectId]);

            // 1. Prepare and insert api_endpoints
            $endpointRows = [];
            foreach ($endpoints as $ep) {
                $fileId = (int)($ep['file_id'] ?? 0);
                $handlerName = !empty($ep['handler_name']) ? mb_substr((string)$ep['handler_name'], 0, 255) : null;
                $handlerSymId = null;

                if ($handlerName) {
                    if (isset($symbolFileMap[$fileId . '_' . $handlerName])) {
                        $handlerSymId = $symbolFileMap[$fileId . '_' . $handlerName];
                    } elseif (isset($symbolQMap[$handlerName])) {
                        $handlerSymId = $symbolQMap[$handlerName];
                    } elseif (isset($symbolNameMap[$handlerName])) {
                        $handlerSymId = $symbolNameMap[$handlerName];
                    }
                }

                $endpointRows[] = [
                    $projectId,
                    $fileId,
                    $handlerSymId,
                    $ep['http_method'] ?? 'GET',
                    mb_substr((string)($ep['path'] ?? '/'), 0, 500),
                    mb_substr((string)($ep['normalized_path'] ?? '/'), 0, 500),
                    mb_substr((string)($ep['framework'] ?? 'generic'), 0, 40),
                    $handlerName,
                    (int)($ep['start_line'] ?? 1),
                    isset($ep['end_line']) ? (int)$ep['end_line'] : null,
                    $ep['auth_required'] ?? 'unknown',
                    !empty($ep['auth_evidence']) ? mb_substr((string)$ep['auth_evidence'], 0, 255) : null,
                    !empty($ep['middleware_json']) ? (string)$ep['middleware_json'] : null,
                    $ep['response_type'] ?? 'unknown',
                    !empty($ep['summary']) ? mb_substr((string)$ep['summary'], 0, 255) : null,
                    $ep['detection'] ?? 'route_definition',
                    $ep['confidence'] ?? 'medium',
                ];
            }

            if (!empty($endpointRows)) {
                $this->batchInsertRows(
                    'api_endpoints',
                    [
                        'project_id', 'file_id', 'handler_symbol_id', 'http_method', 'path',
                        'normalized_path', 'framework', 'handler_name', 'start_line', 'end_line',
                        'auth_required', 'auth_evidence', 'middleware_json', 'response_type',
                        'summary', 'detection', 'confidence'
                    ],
                    $endpointRows,
                    500
                );
            }

            // Query back inserted endpoints to build accurate (method, norm_path, file_id, start_line) -> real_db_id map
            $stmtEps = $this->db->prepare("SELECT id, http_method, normalized_path, file_id, start_line FROM api_endpoints WHERE project_id = ?");
            $stmtEps->execute([$projectId]);
            $dbEndpoints = $stmtEps->fetchAll() ?: [];

            $dbEndpointMap = [];
            foreach ($dbEndpoints as $dbEp) {
                $key = $dbEp['http_method'] . '|' . $dbEp['normalized_path'] . '|' . $dbEp['file_id'] . '|' . $dbEp['start_line'];
                $dbEndpointMap[$key] = (int)$dbEp['id'];
            }

            // Map original temporary index to DB ID
            $tempIdToDbId = [];
            foreach ($endpoints as $idx => $ep) {
                $tempId = $ep['id'] ?? ($idx + 1);
                $key = ($ep['http_method'] ?? 'GET') . '|' . ($ep['normalized_path'] ?? '/') . '|' . ($ep['file_id'] ?? 0) . '|' . ($ep['start_line'] ?? 1);
                if (isset($dbEndpointMap[$key])) {
                    $tempIdToDbId[$tempId] = $dbEndpointMap[$key];
                }
            }

            // 2. Prepare and insert api_params
            $paramRows = [];
            foreach ($endpoints as $ep) {
                $tempId = $ep['id'] ?? null;
                $realEpId = $tempId ? ($tempIdToDbId[$tempId] ?? null) : null;
                if (!$realEpId) continue;

                $paramsList = $ep['params'] ?? [];
                foreach ($paramsList as $p) {
                    $paramRows[] = [
                        $realEpId,
                        $p['location'] ?? 'query',
                        mb_substr((string)($p['name'] ?? ''), 0, 120),
                        !empty($p['data_type']) ? mb_substr((string)$p['data_type'], 0, 40) : null,
                        !empty($p['required']) ? 1 : 0,
                        !empty($p['evidence']) ? mb_substr((string)$p['evidence'], 0, 120) : null,
                    ];
                }
            }

            if (!empty($paramRows)) {
                $this->batchInsertRows(
                    'api_params',
                    ['endpoint_id', 'location', 'name', 'data_type', 'required', 'evidence'],
                    $paramRows,
                    500
                );
            }

            // 3. Prepare and insert api_consumers
            $consumerRows = [];
            foreach ($consumers as $c) {
                $matchedTempId = $c['endpoint_id'] ?? null;
                $realEpId = ($matchedTempId && isset($tempIdToDbId[$matchedTempId])) ? $tempIdToDbId[$matchedTempId] : null;

                $consumerRows[] = [
                    $projectId,
                    $realEpId,
                    (int)($c['file_id'] ?? 0),
                    (int)($c['line'] ?? 1),
                    $c['client_type'] ?? 'other',
                    !empty($c['http_method']) ? mb_substr((string)$c['http_method'], 0, 10) : null,
                    mb_substr((string)($c['raw_url'] ?? ''), 0, 500),
                    $realEpId ? 'matched' : 'unmatched',
                ];
            }

            if (!empty($consumerRows)) {
                $this->batchInsertRows(
                    'api_consumers',
                    ['project_id', 'endpoint_id', 'file_id', 'line', 'client_type', 'http_method', 'raw_url', 'match_status'],
                    $consumerRows,
                    500
                );
            }

            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw new RuntimeException("Database error saving API discovery results: " . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Query discovered endpoints with flexible filtering and pagination.
     */
    public function getEndpoints(int $projectId, array $filters = []): array
    {
        $method     = $filters['method'] ?? null;
        $framework  = $filters['framework'] ?? null;
        $auth       = $filters['auth'] ?? null;
        $search     = $filters['search'] ?? null;
        $fileId     = isset($filters['file_id']) ? (int)$filters['file_id'] : null;
        $noCallers  = !empty($filters['no_callers']);
        $page       = max(1, (int)($filters['page'] ?? 1));
        $perPage    = max(0, (int)($filters['per_page'] ?? 50));

        $where = ["ep.project_id = ?"];
        $params = [$projectId];

        if ($method && strtoupper($method) !== 'ALL') {
            $where[] = "ep.http_method = ?";
            $params[] = strtoupper($method);
        }

        if ($framework && $framework !== 'all') {
            $where[] = "ep.framework = ?";
            $params[] = $framework;
        }

        if ($auth && in_array($auth, ['yes', 'no', 'unknown'], true)) {
            $where[] = "ep.auth_required = ?";
            $params[] = $auth;
        }

        if ($fileId) {
            $where[] = "ep.file_id = ?";
            $params[] = $fileId;
        }

        if ($search) {
            $term = '%' . $search . '%';
            $where[] = "(ep.path LIKE ? OR ep.normalized_path LIKE ? OR ep.handler_name LIKE ? OR pf.path LIKE ?)";
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
        }

        $whereClause = implode(" AND ", $where);

        // Subquery for caller count
        $having = "";
        if ($noCallers) {
            $having = "HAVING caller_count = 0";
        }

        // Count total matching
        $countSql = "
            SELECT COUNT(*) FROM (
                SELECT ep.id,
                       (SELECT COUNT(*) FROM api_consumers ac WHERE ac.endpoint_id = ep.id) AS caller_count
                FROM api_endpoints ep
                JOIN project_files pf ON pf.id = ep.file_id
                WHERE {$whereClause}
                {$having}
            ) sub
        ";
        $stmtCount = $this->db->prepare($countSql);
        $stmtCount->execute($params);
        $total = (int)$stmtCount->fetchColumn();

        // Query rows
        $sql = "
            SELECT ep.*,
                   pf.path AS file_path,
                   cs.name AS symbol_name,
                   (SELECT COUNT(*) FROM api_consumers ac WHERE ac.endpoint_id = ep.id) AS caller_count,
                   (SELECT COUNT(*) FROM api_params ap WHERE ap.endpoint_id = ep.id) AS param_count
            FROM api_endpoints ep
            JOIN project_files pf ON pf.id = ep.file_id
            LEFT JOIN code_symbols cs ON cs.id = ep.handler_symbol_id
            WHERE {$whereClause}
            {$having}
            ORDER BY ep.normalized_path ASC, ep.http_method ASC
        ";

        if ($perPage > 0) {
            $offset = ($page - 1) * $perPage;
            $sql .= " LIMIT {$perPage} OFFSET {$offset}";
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $endpoints = $stmt->fetchAll() ?: [];

        return [
            'endpoints' => $endpoints,
            'total'     => $total,
            'page'      => $page,
            'per_page'  => $perPage,
        ];
    }

    /**
     * Get single endpoint details including parameters and consumers.
     */
    public function getEndpointDetails(int $projectId, int $endpointId): ?array
    {
        $stmt = $this->db->prepare("
            SELECT ep.*,
                   pf.path AS file_path,
                   cs.name AS symbol_name,
                   cs.kind AS symbol_kind,
                   cs.start_line AS symbol_start_line,
                   cs.docstring AS symbol_docstring
            FROM api_endpoints ep
            JOIN project_files pf ON pf.id = ep.file_id
            LEFT JOIN code_symbols cs ON cs.id = ep.handler_symbol_id
            WHERE ep.id = ? AND ep.project_id = ?
        ");
        $stmt->execute([$endpointId, $projectId]);
        $endpoint = $stmt->fetch();

        if (!$endpoint) {
            return null;
        }

        // Fetch params
        $stmtP = $this->db->prepare("SELECT * FROM api_params WHERE endpoint_id = ? ORDER BY location, name");
        $stmtP->execute([$endpointId]);
        $params = $stmtP->fetchAll() ?: [];

        // Fetch consumers
        $stmtC = $this->db->prepare("
            SELECT ac.*, pf.path AS file_path
            FROM api_consumers ac
            JOIN project_files pf ON pf.id = ac.file_id
            WHERE ac.endpoint_id = ?
            ORDER BY ac.line ASC
        ");
        $stmtC->execute([$endpointId]);
        $consumers = $stmtC->fetchAll() ?: [];

        $endpoint['params'] = $params;
        $endpoint['consumers'] = $consumers;

        return $endpoint;
    }

    /**
     * Query frontend consumers (matched, unmatched, external).
     */
    public function getConsumers(int $projectId, array $filters = []): array
    {
        $status = $filters['status'] ?? 'all'; // all, matched, unmatched, external
        $search = $filters['search'] ?? null;

        $where = ["ac.project_id = ?"];
        $params = [$projectId];

        if ($status === 'matched') {
            $where[] = "ac.match_status = 'matched'";
        } elseif ($status === 'unmatched') {
            $where[] = "ac.match_status = 'unmatched'";
        } elseif ($status === 'external') {
            $where[] = "(ac.raw_url LIKE 'http://%' OR ac.raw_url LIKE 'https://%')";
        }

        if ($search) {
            $term = '%' . $search . '%';
            $where[] = "(ac.raw_url LIKE ? OR pf.path LIKE ?)";
            $params[] = $term;
            $params[] = $term;
        }

        $whereClause = implode(" AND ", $where);

        $sql = "
            SELECT ac.*,
                   pf.path AS file_path,
                   ep.http_method AS endpoint_method,
                   ep.normalized_path AS endpoint_path
            FROM api_consumers ac
            JOIN project_files pf ON pf.id = ac.file_id
            LEFT JOIN api_endpoints ep ON ep.id = ac.endpoint_id
            WHERE {$whereClause}
            ORDER BY ac.match_status ASC, ac.id ASC
            LIMIT 500
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll() ?: [];
    }

    /**
     * Get aggregate statistics for API discovery.
     */
    public function getStats(int $projectId): array
    {
        $stmtP = $this->db->prepare("SELECT endpoint_count, unmatched_call_count, api_status FROM projects WHERE id = ?");
        $stmtP->execute([$projectId]);
        $proj = $stmtP->fetch();

        if (!$proj) {
            return [];
        }

        // Methods breakdown
        $stmtM = $this->db->prepare("SELECT http_method, COUNT(*) AS count FROM api_endpoints WHERE project_id = ? GROUP BY http_method");
        $stmtM->execute([$projectId]);
        $methods = [];
        while ($r = $stmtM->fetch()) {
            $methods[$r['http_method']] = (int)$r['count'];
        }

        // Frameworks breakdown
        $stmtF = $this->db->prepare("SELECT framework, COUNT(*) AS count FROM api_endpoints WHERE project_id = ? GROUP BY framework");
        $stmtF->execute([$projectId]);
        $frameworks = [];
        while ($r = $stmtF->fetch()) {
            $frameworks[$r['framework']] = (int)$r['count'];
        }

        // Auth counts
        $stmtAuth = $this->db->prepare("SELECT auth_required, COUNT(*) AS count FROM api_endpoints WHERE project_id = ? GROUP BY auth_required");
        $stmtAuth->execute([$projectId]);
        $authCounts = ['yes' => 0, 'no' => 0, 'unknown' => 0];
        while ($r = $stmtAuth->fetch()) {
            $authCounts[$r['auth_required']] = (int)$r['count'];
        }

        // Unprotected write endpoints
        $stmtWrite = $this->db->prepare("
            SELECT COUNT(*) FROM api_endpoints
            WHERE project_id = ? AND auth_required = 'no'
              AND http_method IN ('POST', 'PUT', 'PATCH', 'DELETE')
        ");
        $stmtWrite->execute([$projectId]);
        $unprotectedWrite = (int)$stmtWrite->fetchColumn();

        // Consumers breakdown
        $stmtC = $this->db->prepare("
            SELECT match_status, COUNT(*) as count
            FROM api_consumers
            WHERE project_id = ?
            GROUP BY match_status
        ");
        $stmtC->execute([$projectId]);
        $callStats = ['matched' => 0, 'unmatched' => 0];
        while ($r = $stmtC->fetch()) {
            $callStats[$r['match_status']] = (int)$r['count'];
        }

        return [
            'total_endpoints'        => (int)$proj['endpoint_count'],
            'protected_endpoints'    => $authCounts['yes'],
            'unprotected_endpoints'  => $authCounts['no'],
            'unknown_auth'           => $authCounts['unknown'],
            'unprotected_write'      => $unprotectedWrite,
            'methods'                => $methods,
            'frameworks'             => $frameworks,
            'matched_calls'          => $callStats['matched'],
            'unmatched_calls'        => (int)$proj['unmatched_call_count'],
            'total_calls'            => $callStats['matched'] + (int)$proj['unmatched_call_count'],
        ];
    }

    /**
     * Export OpenAPI 3.0 specification array.
     */
    public function exportOpenApi(int $projectId): array
    {
        $stmtP = $this->db->prepare("SELECT name FROM projects WHERE id = ?");
        $stmtP->execute([$projectId]);
        $pName = $stmtP->fetchColumn() ?: "Project";

        // Query all endpoints with params
        $stmt = $this->db->prepare("
            SELECT ep.*, pf.path as file_path
            FROM api_endpoints ep
            JOIN project_files pf ON pf.id = ep.file_id
            WHERE ep.project_id = ?
            ORDER BY ep.normalized_path ASC
        ");
        $stmt->execute([$projectId]);
        $endpoints = $stmt->fetchAll() ?: [];

        $spec = [
            'openapi' => '3.0.3',
            'info' => [
                'title'       => "{$pName} API",
                'version'     => '1.0.0',
                'description' => "Exported by CodeLens AI API Discovery module.",
            ],
            'servers' => [
                ['url' => '/', 'description' => 'Default server']
            ],
            'paths' => [],
            'components' => [
                'securitySchemes' => [
                    'ApiKeyAuth' => [
                        'type' => 'apiKey',
                        'in'   => 'header',
                        'name' => 'Authorization'
                    ]
                ]
            ]
        ];

        $hasAuth = false;

        foreach ($endpoints as $ep) {
            $normPath = $ep['normalized_path'] ?: '/';
            if (!isset($spec['paths'][$normPath])) {
                $spec['paths'][$normPath] = [];
            }

            // Fetch params
            $stmtPr = $this->db->prepare("SELECT * FROM api_params WHERE endpoint_id = ?");
            $stmtPr->execute([$ep['id']]);
            $params = $stmtPr->fetchAll() ?: [];

            $parameters = [];
            $bodyParams = [];
            $fileParams = [];

            foreach ($params as $p) {
                $loc = $p['location'];
                if (in_array($loc, ['path', 'query', 'header', 'cookie'], true)) {
                    $schemaType = 'string';
                    $dtype = strtolower($p['data_type'] ?? '');
                    if (in_array($dtype, ['int', 'integer'])) $schemaType = 'integer';
                    elseif (in_array($dtype, ['bool', 'boolean'])) $schemaType = 'boolean';
                    elseif (in_array($dtype, ['float', 'number'])) $schemaType = 'number';

                    $parameters[] = [
                        'name'        => $p['name'],
                        'in'          => $loc,
                        'required'    => $loc === 'path' ? true : (bool)$p['required'],
                        'schema'      => ['type' => $schemaType],
                        'description' => $p['evidence'] ?: ''
                    ];
                } elseif ($loc === 'body') {
                    $bodyParams[] = $p;
                } elseif ($loc === 'file') {
                    $fileParams[] = $p;
                }
            }

            $segments = array_values(array_filter(explode('/', trim($normPath, '/'))));
            $tag = (!empty($segments) && !str_starts_with($segments[0], '{')) ? $segments[0] : 'default';

            $methodList = ($ep['http_method'] === 'ANY') ? ['get', 'post', 'put', 'delete'] : [strtolower($ep['http_method'])];

            foreach ($methodList as $m) {
                $operation = [
                    'tags'        => [$tag],
                    'summary'     => $ep['summary'] ?: "{$ep['http_method']} {$normPath}",
                    'description' => "Handler: " . ($ep['handler_name'] ?: 'unknown') . " ({$ep['framework']})",
                    'responses'   => [
                        '200' => [
                            'description' => $ep['response_type'] !== 'unknown' ? strtoupper($ep['response_type']) . " response" : "Successful response"
                        ]
                    ]
                ];

                if (!empty($parameters)) {
                    $operation['parameters'] = $parameters;
                }

                if (!empty($fileParams)) {
                    $fileProps = [];
                    foreach ($fileParams as $fp) {
                        $fileProps[$fp['name']] = ['type' => 'string', 'format' => 'binary'];
                    }
                    $operation['requestBody'] = [
                        'required' => true,
                        'content'  => [
                            'multipart/form-data' => [
                                'schema' => [
                                    'type'       => 'object',
                                    'properties' => $fileProps
                                ]
                            ]
                        ]
                    ];
                } elseif (!empty($bodyParams)) {
                    $bodyProps = [];
                    $reqList = [];
                    foreach ($bodyParams as $bp) {
                        $bname = $bp['name'];
                        $bodyProps[$bname] = ['type' => 'string'];
                        if (!empty($bp['required'])) {
                            $reqList[] = $bname;
                        }
                    }
                    $schemaObj = ['type' => 'object', 'properties' => $bodyProps];
                    if (!empty($reqList)) {
                        $schemaObj['required'] = $reqList;
                    }

                    $operation['requestBody'] = [
                        'required' => !empty($reqList),
                        'content'  => [
                            'application/json' => [
                                'schema' => $schemaObj
                            ]
                        ]
                    ];
                }

                if ($ep['auth_required'] === 'yes') {
                    $operation['security'] = [['ApiKeyAuth' => []]];
                    $hasAuth = true;
                }

                $spec['paths'][$normPath][$m] = $operation;
            }
        }

        if (!$hasAuth) {
            unset($spec['components']['securitySchemes']);
        }

        return $spec;
    }

    /**
     * Export discovered endpoints as CSV string.
     */
    public function exportCsv(int $projectId): string
    {
        $stmt = $this->db->prepare("
            SELECT ep.http_method, ep.normalized_path, ep.framework, ep.handler_name,
                   ep.auth_required, ep.auth_evidence, ep.response_type, pf.path as file_path, ep.start_line,
                   (SELECT COUNT(*) FROM api_consumers ac WHERE ac.endpoint_id = ep.id) AS callers
            FROM api_endpoints ep
            JOIN project_files pf ON pf.id = ep.file_id
            WHERE ep.project_id = ?
            ORDER BY ep.normalized_path ASC, ep.http_method ASC
        ");
        $stmt->execute([$projectId]);
        $rows = $stmt->fetchAll() ?: [];

        $fp = fopen('php://temp', 'r+');
        fputcsv($fp, ['Method', 'Path', 'Framework', 'Handler', 'Auth Required', 'Auth Evidence', 'Response Type', 'File', 'Line', 'Frontend Callers']);
        foreach ($rows as $r) {
            fputcsv($fp, [
                $r['http_method'],
                $r['normalized_path'],
                $r['framework'],
                $r['handler_name'],
                $r['auth_required'],
                $r['auth_evidence'],
                $r['response_type'],
                $r['file_path'],
                $r['start_line'],
                $r['callers'],
            ]);
        }
        rewind($fp);
        $csv = stream_get_contents($fp);
        fclose($fp);

        return $csv ?: '';
    }

    /**
     * Export discovered endpoints as Markdown table string.
     */
    public function exportMarkdown(int $projectId): string
    {
        $stmt = $this->db->prepare("
            SELECT ep.http_method, ep.normalized_path, ep.framework, ep.handler_name,
                   ep.auth_required, ep.response_type, pf.path as file_path, ep.start_line,
                   (SELECT COUNT(*) FROM api_consumers ac WHERE ac.endpoint_id = ep.id) AS callers
            FROM api_endpoints ep
            JOIN project_files pf ON pf.id = ep.file_id
            WHERE ep.project_id = ?
            ORDER BY ep.normalized_path ASC, ep.http_method ASC
        ");
        $stmt->execute([$projectId]);
        $rows = $stmt->fetchAll() ?: [];

        $md = "# API Endpoints Specification\n\n";
        $md .= "| Method | Path | Framework | Handler | Auth | Response | Location | Callers |\n";
        $md .= "|:---|:---|:---|:---|:---|:---|:---|:---|\n";

        foreach ($rows as $r) {
            $loc = "`{$r['file_path']}:{$r['start_line']}`";
            $handler = $r['handler_name'] ? "`{$r['handler_name']}`" : "—";
            $auth = $r['auth_required'] === 'yes' ? "🔒 Yes" : ($r['auth_required'] === 'no' ? "🔓 No" : "❓ Unknown");
            $md .= "| **{$r['http_method']}** | `{$r['normalized_path']}` | {$r['framework']} | {$handler} | {$auth} | {$r['response_type']} | {$loc} | {$r['callers']} |\n";
        }

        return $md;
    }

    private function batchInsertRows(string $table, array $columns, array $rows, int $chunkSize = 500): void
    {
        $colCount = count($columns);
        $colNames = '`' . implode('`, `', $columns) . '`';
        $rowPlaceholders = '(' . implode(', ', array_fill(0, $colCount, '?')) . ')';

        $chunks = array_chunk($rows, $chunkSize);
        foreach ($chunks as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), $rowPlaceholders));
            $sql = "INSERT INTO `{$table}` ({$colNames}) VALUES {$placeholders}";
            $params = [];
            foreach ($chunk as $row) {
                foreach ($row as $val) {
                    $params[] = $val;
                }
            }
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
        }
    }
}
